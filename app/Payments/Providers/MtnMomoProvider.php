<?php
declare(strict_types=1);

namespace App\Payments\Providers;

use App\Core\Config;
use App\Payments\CallbackResult;
use App\Payments\FailureReason;
use App\Payments\HttpClient;
use App\Payments\InitiateResult;
use App\Payments\PaymentProvider;
use App\Payments\PaymentRequest;
use App\Payments\StatusResult;

/**
 * MTN Mobile Money — API « Collection » (https://momodeveloper.mtn.com).
 *
 * ⚠ À COMPLÉTER / VALIDER par le développeur qui a les accès marchands MTN.
 * Le squelette suit le parcours documenté (requesttopay) mais n'a pas été testé
 * avec de vrais identifiants. Points à vérifier sont marqués TODO.
 *
 * Variables .env : MTN_API_BASE (ex. https://proxy.momoapi.mtn.com), MTN_SUBSCRIPTION_KEY,
 * MTN_API_USER, MTN_API_KEY, MTN_TARGET_ENVIRONMENT (ex. mtncameroon), MTN_CALLBACK_SECRET.
 *
 * Si vous passez par un agrégateur (CinetPay, Campay, Notch Pay…), créez plutôt un
 * AggregatorProvider qui implémente PaymentProvider, et pointez PAYMENT_MTN_DRIVER dessus
 * dans App\Payments\PaymentGateway::provider().
 */
final class MtnMomoProvider implements PaymentProvider
{
    public function operator(): string
    {
        return 'mtn';
    }

    public function initiate(PaymentRequest $request): InitiateResult
    {
        $http = new HttpClient();
        $token = $this->token($http);
        if ($token === null) {
            return InitiateResult::error('Jeton MTN indisponible')->withExchanges($http->exchanges);
        }
        // MTN exige un UUID v4 comme X-Reference-Id : il devient la référence opérateur.
        $referenceId = self::uuid4();
        $res = $http->request('initiate', 'POST', $this->base() . '/collection/v1_0/requesttopay', [
            'Authorization' => 'Bearer ' . $token,
            'X-Reference-Id' => $referenceId,
            'X-Target-Environment' => (string) Config::get('MTN_TARGET_ENVIRONMENT'),
            'X-Callback-Url' => $request->callbackUrl,
            'Ocp-Apim-Subscription-Key' => (string) Config::get('MTN_SUBSCRIPTION_KEY'),
        ], [
            'amount' => (string) $request->amount,
            'currency' => 'XAF', // TODO : « EUR » en sandbox
            'externalId' => $request->reference,
            'payer' => ['partyIdType' => 'MSISDN', 'partyId' => $request->phone],
            'payerMessage' => $request->description,
            'payeeNote' => $request->reference,
        ]);

        if ($res['status'] === 202) {
            return InitiateResult::accepted($referenceId)->withExchanges($http->exchanges);
        }
        if ($res['status'] >= 400 && $res['status'] < 500) {
            return InitiateResult::refused(FailureReason::REFUSED, $res['json']['message'] ?? null)->withExchanges($http->exchanges);
        }
        return InitiateResult::error('MTN HTTP ' . $res['status'])->withExchanges($http->exchanges);
    }

    public function checkStatus(string $reference, ?string $operatorReference): StatusResult
    {
        if ($operatorReference === null) {
            return StatusResult::unknown('Pas de référence MTN');
        }
        $http = new HttpClient();
        $token = $this->token($http);
        if ($token === null) {
            return StatusResult::unknown('Jeton MTN indisponible')->withExchanges($http->exchanges);
        }
        $res = $http->request('status', 'GET', $this->base() . '/collection/v1_0/requesttopay/' . rawurlencode($operatorReference), [
            'Authorization' => 'Bearer ' . $token,
            'X-Target-Environment' => (string) Config::get('MTN_TARGET_ENVIRONMENT'),
            'Ocp-Apim-Subscription-Key' => (string) Config::get('MTN_SUBSCRIPTION_KEY'),
        ]);
        $j = $res['json'];
        if ($res['status'] !== 200 || $j === null) {
            return StatusResult::unknown('MTN HTTP ' . $res['status'])->withExchanges($http->exchanges);
        }
        $result = match ($j['status'] ?? '') {
            'SUCCESSFUL' => StatusResult::paid((int) round((float) ($j['amount'] ?? 0)), $j['financialTransactionId'] ?? $operatorReference),
            'PENDING' => StatusResult::pending(),
            'FAILED', 'REJECTED' => StatusResult::failed(self::mapReason($j['reason'] ?? null), $j['reason'] ?? null),
            'TIMEOUT' => StatusResult::failed(FailureReason::TIMEOUT),
            default => StatusResult::unknown('Statut MTN inattendu : ' . ($j['status'] ?? '?')),
        };
        return $result->withExchanges($http->exchanges);
    }

    public function parseCallback(array $headers, string $rawBody, string $remoteIp): CallbackResult
    {
        // Les callbacks MTN ne sont pas signés : trusted = false → la plateforme revérifie via checkStatus().
        // TODO : filtrer $remoteIp si MTN publie ses adresses.
        $j = json_decode($rawBody, true) ?: [];
        return new CallbackResult($j['externalId'] ?? null, $j['referenceId'] ?? null, false);
    }

    // ---------------------------------------------------------------------------

    private function base(): string
    {
        return rtrim((string) Config::get('MTN_API_BASE'), '/');
    }

    /** Jeton OAuth (valable ~1 h). TODO : le mettre en cache (fichier ou APCu) pour éviter un appel par requête. */
    private function token(HttpClient $http): ?string
    {
        $res = $http->request('token', 'POST', $this->base() . '/collection/token/', [
            'Authorization' => 'Basic ' . base64_encode(Config::get('MTN_API_USER') . ':' . Config::get('MTN_API_KEY')),
            'Ocp-Apim-Subscription-Key' => (string) Config::get('MTN_SUBSCRIPTION_KEY'),
        ], '');
        return $res['json']['access_token'] ?? null;
    }

    private static function mapReason(?string $reason): string
    {
        return match ($reason) {
            'NOT_ENOUGH_FUNDS', 'PAYER_LIMIT_REACHED' => FailureReason::INSUFFICIENT_FUNDS,
            'EXPIRED' => FailureReason::TIMEOUT,
            'APPROVAL_REJECTED' => FailureReason::REFUSED,
            default => FailureReason::REFUSED,
        };
    }

    private static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
