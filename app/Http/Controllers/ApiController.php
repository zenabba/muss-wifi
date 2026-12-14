<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Db;
use App\Core\Fmt;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Domain\Codes;
use App\Domain\Sites;
use App\Domain\Tickets;
use App\Payments\FailureReason;
use App\Payments\PaymentService;

final class ApiController
{
    public function start(): void
    {
        $site = Sites::forPortal(Session::get('portal_site'));
        if (!$site) {
            Response::json(['error' => 'Site inconnu'], 400);
        }
        $r = PaymentService::start((int) $site['id'], Request::int('plan_id'), Request::str('operator'), Request::str('phone'), Request::ip());
        if (!$r['ok']) {
            Response::json(['error' => $r['error']], 422);
        }
        // Le portail ne suit que les paiements lancés depuis ce navigateur.
        $mine = Session::get('payments', []);
        $mine[] = $r['payment']['reference'];
        Session::set('payments', array_slice($mine, -10));
        Response::json(self::present($r['payment']));
    }

    public function status(string $ref): void
    {
        $p = $this->mine($ref);
        // Interrogation opportuniste de l'opérateur (au plus toutes les 10 s) en plus du callback et de la relance.
        if (in_array($p['status'], ['initiated', 'pending'], true)
            && ($p['last_checked_at'] === null || strtotime($p['last_checked_at'] . ' UTC') < time() - 10)) {
            $p = PaymentService::refresh($p);
        }
        Response::json(self::present($p));
    }

    public function cancel(string $ref): void
    {
        Response::json(self::present(PaymentService::cancel($this->mine($ref))));
    }

    /** Callback opérateur : toujours 200 si traité (évite les renvois en boucle), aucune donnée sensible en retour. */
    public function callback(string $operator): void
    {
        if (!in_array($operator, ['orange', 'mtn'], true)) {
            Response::json(['error' => 'unknown'], 404);
        }
        $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
        try {
            $p = PaymentService::handleCallback($operator, $headers, Request::rawBody(), Request::ip());
        } catch (\Throwable $e) {
            error_log('Callback ' . $operator . ' : ' . $e);
            Response::json(['received' => false], 500);
        }
        Response::json(['received' => true, 'found' => $p !== null]);
    }

    public function health(): void
    {
        try {
            Db::value('SELECT 1');
            Response::json(['ok' => true, 'time' => gmdate('c')]);
        } catch (\Throwable) {
            Response::json(['ok' => false], 503);
        }
    }

    private function mine(string $ref): array
    {
        if (!in_array($ref, Session::get('payments', []), true)) {
            Response::json(['error' => 'Paiement introuvable'], 404);
        }
        $p = PaymentService::findByReference($ref);
        if (!$p) {
            Response::json(['error' => 'Paiement introuvable'], 404);
        }
        return $p;
    }

    private static function present(array $p): array
    {
        $out = [
            'reference' => $p['reference'],
            'status' => match ($p['status']) {
                'paid' => $p['ticket_id'] ? 'paid' : 'processing',
                'to_verify' => 'processing',
                'initiated', 'pending' => 'pending',
                'refunded' => 'failed',
                default => 'failed',
            },
            'created_at' => $p['created_at'],
        ];
        if ($out['status'] === 'failed') {
            $reason = $p['failure_reason'] ?? ($p['status'] === 'expired' ? FailureReason::TIMEOUT : FailureReason::REFUSED);
            $out['reason'] = $reason;
            $out['message'] = FailureReason::MESSAGES[$reason] ?? FailureReason::MESSAGES[FailureReason::REFUSED];
        }
        if ($out['status'] === 'processing') {
            $out['message'] = 'Paiement reçu. Votre ticket est en cours de création, il vous sera envoyé par SMS. En cas de souci, contactez l\'agence.';
        }
        if ($out['status'] === 'paid') {
            $t = Tickets::find((int) $p['ticket_id']);
            $planName = (string) Db::value('SELECT name FROM plans WHERE id = ?', [$t['plan_id']]);
            $out['ticket'] = [
                'code' => Codes::format($t['code']),
                'plan' => $planName,
                'devices' => (int) $t['devices'] === 1 ? '1 à la fois' : $t['devices'] . ' à la fois',
                'validity' => Tickets::validityText($t, $planName),
                'phone' => Fmt::maskPhone($t['phone']),
            ];
        }
        return $out;
    }
}
