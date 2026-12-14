<?php
declare(strict_types=1);

namespace App\Payments;

use App\Core\ActivityLogger;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\RateLimiter;
use App\Domain\Settings;
use App\Domain\Tickets;
use App\Sms\SmsService;

/**
 * Cycle de vie d'un paiement : initié → en attente → payé | échoué | expiré (| remboursé, à vérifier).
 * Garanties :
 *  - un ticket n'est créé qu'après confirmation de l'opérateur, une seule fois par paiement ;
 *  - un callback non signé est revérifié auprès de l'API avant d'y croire ;
 *  - un montant confirmé différent du prix part dans « Paiements à vérifier » ;
 *  - chaque appel et chaque callback est enregistré dans payment_events.
 */
final class PaymentService
{
    /** Numéro camerounais : 9 chiffres commençant par 6, avec ou sans +237. Renvoie 2376XXXXXXXX ou null. */
    public static function normalizePhone(string $input): ?string
    {
        $d = preg_replace('/\D/', '', $input);
        if (strlen($d) === 12 && str_starts_with($d, '237')) {
            $d = substr($d, 3);
        }
        return preg_match('/^6\d{8}$/', $d) ? '237' . $d : null;
    }

    /**
     * Lance un paiement depuis le portail.
     * @return array{ok:bool, error?:string, payment?:array}
     */
    public static function start(int $siteId, int $planId, string $operator, string $phoneInput, string $ip): array
    {
        if (!isset(PaymentGateway::OPERATORS[$operator]) || !Settings::get('sell_' . $operator, $siteId) || !PaymentGateway::available($operator)) {
            return ['ok' => false, 'error' => 'Ce moyen de paiement n\'est pas disponible.'];
        }
        $phone = self::normalizePhone($phoneInput);
        if ($phone === null) {
            return ['ok' => false, 'error' => 'Numéro invalide. Exemple : 6XX XX XX XX.'];
        }
        $plan = Db::one('SELECT * FROM plans WHERE id = ? AND site_id = ? AND sold_on_portal = 1', [$planId, $siteId]);
        if (!$plan) {
            return ['ok' => false, 'error' => 'Ce forfait n\'est plus en vente.'];
        }
        // Tous les clients d'un site sortent par la même IP (NAT pfSense / Starlink) : la limite par IP n'est
        // qu'un garde-fou contre l'abus massif ; la vraie limite est par navigateur et par numéro.
        if (!RateLimiter::attempt('pay-ip:' . $ip, 200, 600)
            || !RateLimiter::attempt('pay-session:' . session_id(), 6, 600)
            || !RateLimiter::attempt('pay-phone:' . $phone, 5, 600)) {
            return ['ok' => false, 'error' => 'Trop de demandes de paiement. Réessayez dans quelques minutes.'];
        }

        $reference = 'P' . gmdate('ymd') . Crypto::randomString(14, '23456789ABCDEFGHJKMNPQRSTUVWXYZ');
        $id = Db::insert(
            'INSERT INTO payments (site_id, reference, operator, phone, plan_id, amount, status, client_ip)
             VALUES (?, ?, ?, ?, ?, ?, \'initiated\', ?)',
            [$siteId, $reference, $operator, $phone, $plan['id'], $plan['price'], $ip]
        );

        $request = new PaymentRequest(
            $reference,
            (int) $plan['price'],
            $phone,
            Settings::get('portal_title', $siteId) . ' - ' . $plan['name'],
            rtrim((string) Config::get('APP_URL'), '/') . '/api/payments/callback/' . $operator
        );

        try {
            $result = PaymentGateway::provider($operator)->initiate($request);
        } catch (\Throwable $e) {
            error_log('Paiement ' . $reference . ' : ' . $e->getMessage());
            $result = InitiateResult::error($e->getMessage());
        }
        self::logExchanges($id, $operator, 'out', $result->exchanges);

        if ($result->accepted) {
            Db::run("UPDATE payments SET status = 'pending', operator_reference = ? WHERE id = ? AND status = 'initiated'",
                [$result->operatorReference, $id]);
        } else {
            Db::run("UPDATE payments SET status = 'failed', failure_reason = ? WHERE id = ?", [$result->failureReason, $id]);
        }
        return ['ok' => true, 'payment' => self::find($id)];
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM payments WHERE id = ?', [$id]);
    }

    public static function findByReference(string $reference): ?array
    {
        return Db::one('SELECT * FROM payments WHERE reference = ?', [$reference]);
    }

    /** Le client annule sur l'écran d'attente. S'il valide quand même ensuite, l'opérateur confirmera et le ticket sera créé. */
    public static function cancel(array $payment): array
    {
        Db::run("UPDATE payments SET status = 'failed', failure_reason = 'cancelled' WHERE id = ? AND status IN ('initiated','pending')", [$payment['id']]);
        return self::find((int) $payment['id']);
    }

    /** Interroge l'opérateur et applique le résultat. */
    public static function refresh(array $payment): array
    {
        if (!in_array($payment['status'], ['pending', 'initiated'], true)) {
            return $payment;
        }
        try {
            $status = PaymentGateway::provider($payment['operator'])->checkStatus($payment['reference'], $payment['operator_reference']);
        } catch (\Throwable $e) {
            $status = StatusResult::unknown($e->getMessage());
        }
        self::logExchanges((int) $payment['id'], $payment['operator'], 'out', $status->exchanges);
        Db::run('UPDATE payments SET check_count = check_count + 1, last_checked_at = UTC_TIMESTAMP() WHERE id = ?', [$payment['id']]);
        return self::apply(self::find((int) $payment['id']), $status);
    }

    /** Callback reçu de l'opérateur. Renvoie le paiement concerné (ou null s'il est introuvable). */
    public static function handleCallback(string $operator, array $headers, string $rawBody, string $ip): ?array
    {
        $eventId = Db::insert(
            'INSERT INTO payment_events (operator, direction, kind, request_body, remote_ip) VALUES (?, \'in\', \'callback\', ?, ?)',
            [$operator, mb_substr($rawBody, 0, 65000), $ip]
        );
        $provider = PaymentGateway::provider($operator);
        $cb = $provider->parseCallback($headers, $rawBody, $ip);

        $payment = null;
        if ($cb->reference) {
            $payment = Db::one('SELECT * FROM payments WHERE reference = ? AND operator = ?', [$cb->reference, $operator]);
        }
        if (!$payment && $cb->operatorReference) {
            $payment = Db::one('SELECT * FROM payments WHERE operator_reference = ? AND operator = ?', [$cb->operatorReference, $operator]);
        }
        if (!$payment) {
            return null;
        }
        Db::run('UPDATE payment_events SET payment_id = ? WHERE id = ?', [$payment['id'], $eventId]);

        if ($cb->trusted && $cb->status !== null) {
            return self::apply($payment, $cb->status);
        }
        // Callback non signé : on ne le croit pas, on revérifie auprès de l'API.
        $status = $provider->checkStatus($payment['reference'], $payment['operator_reference'] ?? $cb->operatorReference);
        self::logExchanges((int) $payment['id'], $operator, 'out', $status->exchanges);
        return self::apply($payment, $status);
    }

    /**
     * Applique un statut opérateur. Verrouille la ligne pour qu'un callback et la relance
     * simultanés ne créent jamais deux tickets.
     */
    public static function apply(array $payment, StatusResult $status): array
    {
        if ($status->status === StatusResult::PAID) {
            return self::markPaid($payment, (int) $status->amount, $status->operatorReference);
        }
        if ($status->status === StatusResult::FAILED) {
            Db::run("UPDATE payments SET status = 'failed', failure_reason = ? WHERE id = ? AND status IN ('initiated','pending')",
                [$status->failureReason ?? FailureReason::REFUSED, $payment['id']]);
        }
        return self::find((int) $payment['id']);
    }

    private static function markPaid(array $payment, int $amount, ?string $operatorReference): array
    {
        $ticket = null;
        try {
            $ticket = Db::transaction(function () use ($payment, $amount, $operatorReference) {
                $p = Db::one('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$payment['id']]);
                if ($p['status'] === 'paid' || $p['status'] === 'refunded' || $p['status'] === 'to_verify') {
                    return null; // déjà traité
                }
                $late = in_array($p['status'], ['failed', 'expired'], true);
                if ($amount !== (int) $p['amount']) {
                    Db::run("UPDATE payments SET status = 'to_verify', confirmed_amount = ?, review_reason = 'amount_mismatch' WHERE id = ?", [$amount, $p['id']]);
                    return null;
                }
                Db::run(
                    "UPDATE payments SET status = 'paid', confirmed_amount = ?, paid_at = UTC_TIMESTAMP(), failure_reason = NULL,
                            operator_reference = COALESCE(operator_reference, ?), review_reason = ? WHERE id = ?",
                    [$amount, $operatorReference, $late ? 'late_payment' : null, $p['id']]
                );
                return Tickets::createForPayment(Db::one('SELECT * FROM payments WHERE id = ?', [$p['id']]));
            });
        } catch (\Throwable $e) {
            // Argent reçu mais ticket non créé : le paiement remonte dans « Paiements à vérifier ».
            error_log('Ticket non créé pour ' . $payment['reference'] . ' : ' . $e->getMessage());
            Db::run(
                "UPDATE payments SET status = 'paid', confirmed_amount = ?, paid_at = COALESCE(paid_at, UTC_TIMESTAMP()), review_reason = 'ticket_not_created'
                 WHERE id = ? AND ticket_id IS NULL",
                [$amount, $payment['id']]
            );
        }
        if ($ticket) {
            SmsService::sendTicket($ticket);
        }
        return self::find((int) $payment['id']);
    }

    /** Bouton « Créer le ticket » (SuperAdmin) : idempotent. */
    public static function createMissingTicket(array $payment): array
    {
        if ($payment['status'] !== 'paid' && $payment['status'] !== 'to_verify') {
            throw new \DomainException('Le paiement n\'est pas confirmé.');
        }
        $ticket = Db::transaction(function () use ($payment) {
            $p = Db::one('SELECT * FROM payments WHERE id = ? FOR UPDATE', [$payment['id']]);
            Db::run("UPDATE payments SET status = 'paid', paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?", [$p['id']]);
            return Tickets::createForPayment(Db::one('SELECT * FROM payments WHERE id = ?', [$p['id']]));
        });
        self::markReviewed($payment);
        SmsService::sendTicket($ticket);
        ActivityLogger::log('Paiements', 'A créé le ticket du paiement ' . $payment['reference'], $ticket['code'], (int) $payment['site_id']);
        return $ticket;
    }

    public static function markReviewed(array $payment): void
    {
        Db::run('UPDATE payments SET reviewed_at = UTC_TIMESTAMP(), reviewed_by = ? WHERE id = ?', [\App\Core\Auth::id(), $payment['id']]);
    }

    /** Tâche « relance des paiements » (toutes les minutes). */
    public static function recheckPending(): string
    {
        $recheck = (int) Settings::get('payment_recheck_minutes');
        $expire = (int) Settings::get('payment_expire_minutes');
        $review = (int) Settings::get('payment_review_minutes');
        $rows = Db::all(
            "SELECT * FROM payments WHERE status IN ('initiated','pending')
               AND created_at < UTC_TIMESTAMP() - INTERVAL ? MINUTE
               AND (last_checked_at IS NULL OR last_checked_at < UTC_TIMESTAMP() - INTERVAL 50 SECOND)
             ORDER BY created_at LIMIT 100",
            [$recheck]
        );
        $n = ['checked' => 0, 'expired' => 0, 'review' => 0];
        foreach ($rows as $p) {
            $p = self::refresh($p);
            $n['checked']++;
            if (!in_array($p['status'], ['initiated', 'pending'], true)) {
                continue;
            }
            $age = (time() - strtotime($p['created_at'] . ' UTC')) / 60;
            // Réponse claire « pas payé » après le délai → expiré ; pas de réponse claire après 20 min → à vérifier.
            $lastStatus = self::lastStatusWasClear((int) $p['id']);
            if ($age >= $expire && $lastStatus) {
                Db::run("UPDATE payments SET status = 'expired', failure_reason = 'timeout' WHERE id = ? AND status IN ('initiated','pending')", [$p['id']]);
                $n['expired']++;
            } elseif ($age >= $review && $p['review_reason'] === null) {
                Db::run("UPDATE payments SET review_reason = 'no_answer' WHERE id = ?", [$p['id']]);
                $n['review']++;
            }
        }
        return json_encode($n);
    }

    private static function lastStatusWasClear(int $paymentId): bool
    {
        $row = Db::one("SELECT http_status FROM payment_events WHERE payment_id = ? AND direction = 'out' AND kind = 'status' ORDER BY id DESC LIMIT 1", [$paymentId]);
        return $row !== null && (int) $row['http_status'] >= 200 && (int) $row['http_status'] < 300;
    }

    /** @param Exchange[] $exchanges */
    public static function logExchanges(?int $paymentId, string $operator, string $direction, array $exchanges): void
    {
        foreach ($exchanges as $x) {
            Db::run(
                'INSERT INTO payment_events (payment_id, operator, direction, kind, http_status, request_body, response_body) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$paymentId, $operator, $direction, $x->kind, $x->httpStatus, mb_substr($x->request, 0, 65000), mb_substr($x->response, 0, 65000)]
            );
        }
    }

    public static function statusLabel(string $status): string
    {
        return [
            'initiated' => 'Initié', 'pending' => 'En cours de validation', 'paid' => 'Paiement effectué',
            'failed' => 'Échoué', 'expired' => 'Expiré', 'refunded' => 'Remboursé', 'to_verify' => 'À vérifier',
        ][$status] ?? $status;
    }

    public static function reviewLabel(?string $reason): string
    {
        return [
            'ticket_not_created' => 'Paiement reçu, ticket non créé',
            'no_answer' => 'Paiement en attente sans réponse claire',
            'amount_mismatch' => 'Montant confirmé différent du prix',
            'late_payment' => 'Paiement confirmé après annulation ou expiration',
            'refund_request' => 'Demande de remboursement',
        ][$reason] ?? (string) $reason;
    }
}
