<?php
declare(strict_types=1);

namespace App\Payments\Providers;

use App\Core\Db;
use App\Payments\CallbackResult;
use App\Payments\Exchange;
use App\Payments\FailureReason;
use App\Payments\InitiateResult;
use App\Payments\PaymentProvider;
use App\Payments\PaymentRequest;
use App\Payments\StatusResult;

/**
 * Faux opérateur pour tester tout le parcours sans argent réel.
 * Le résultat dépend des 2 derniers chiffres du numéro :
 *   …00 → refusé   …11 → solde insuffisant   …22 → ne répond jamais (délai dépassé)
 *   …33 → payé avec un mauvais montant (part dans « à vérifier »)
 *   autre → payé environ 8 secondes après la demande.
 * On peut aussi forcer un résultat depuis la page /dev/payments (APP_ENV=local).
 *
 * Interdit en production sauf si ALLOW_SIMULATED_PAYMENTS=1 (sinon Wi-Fi gratuit pour tous !).
 */
final class SimulatedProvider implements PaymentProvider
{
    public function __construct(private readonly string $operator)
    {
    }

    public function operator(): string
    {
        return $this->operator;
    }

    public function initiate(PaymentRequest $request): InitiateResult
    {
        $opRef = 'SIM-' . strtoupper(bin2hex(random_bytes(6)));
        return InitiateResult::accepted($opRef)->withExchanges([
            new Exchange('initiate', 200, json_encode(['reference' => $request->reference, 'amount' => $request->amount, 'phone' => $request->phone]), json_encode(['status' => 'PENDING', 'id' => $opRef])),
        ]);
    }

    public function checkStatus(string $reference, ?string $operatorReference): StatusResult
    {
        $p = Db::one('SELECT * FROM payments WHERE reference = ?', [$reference]);
        if (!$p) {
            return StatusResult::unknown('Paiement inconnu');
        }
        $forced = Db::value("SELECT response_body FROM payment_events WHERE payment_id = ? AND kind = 'sim_force' ORDER BY id DESC LIMIT 1", [$p['id']]);
        $suffix = substr($p['phone'], -2);
        $age = time() - strtotime($p['created_at'] . ' UTC');

        $decision = $forced ?: match ($suffix) {
            '00' => 'refused',
            '11' => 'insufficient_funds',
            '22' => 'pending',
            '33' => 'wrong_amount',
            default => $age >= 8 ? 'paid' : 'pending',
        };
        $result = match ($decision) {
            'paid' => StatusResult::paid((int) $p['amount'], $operatorReference),
            'wrong_amount' => StatusResult::paid(max(1, (int) $p['amount'] - 50), $operatorReference),
            'refused' => StatusResult::failed(FailureReason::REFUSED),
            'insufficient_funds' => StatusResult::failed(FailureReason::INSUFFICIENT_FUNDS),
            default => StatusResult::pending(),
        };
        return $result->withExchanges([new Exchange('status', 200, "GET status $reference", json_encode(['decision' => $decision]))]);
    }

    public function parseCallback(array $headers, string $rawBody, string $remoteIp): CallbackResult
    {
        $data = json_decode($rawBody, true) ?: [];
        // Non signé : la plateforme revérifiera avec checkStatus().
        return new CallbackResult($data['reference'] ?? null, $data['operator_reference'] ?? null, false);
    }
}
