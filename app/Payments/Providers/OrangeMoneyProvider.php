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
 * Orange Money Cameroun — paiement marchand « push » (le client valide avec son code secret).
 *
 * ⚠ À ÉCRIRE par le développeur qui a les accès marchands Orange (ou l'agrégateur choisi).
 * L'API exacte dépend du contrat (API Orange Money Cameroun directe, ou agrégateur).
 * Tant que ce fichier n'est pas complété, laissez PAYMENT_ORANGE_DRIVER=simulated en test.
 *
 * Variables .env prévues : ORANGE_API_BASE, ORANGE_CLIENT_ID, ORANGE_CLIENT_SECRET,
 * ORANGE_MERCHANT_KEY, ORANGE_CALLBACK_SECRET (ajoutez-en si besoin, jamais dans le code).
 *
 * Ce que chaque méthode doit faire est décrit dans App\Payments\PaymentProvider.
 * Exemple complet de structure : MtnMomoProvider.
 */
final class OrangeMoneyProvider implements PaymentProvider
{
    public function operator(): string
    {
        return 'orange';
    }

    public function initiate(PaymentRequest $request): InitiateResult
    {
        $http = new HttpClient();

        // TODO 1. Obtenir un jeton d'accès (OAuth client_credentials avec ORANGE_CLIENT_ID / SECRET).
        // TODO 2. Créer la demande de paiement : montant $request->amount (XAF), numéro $request->localPhone(),
        //         référence $request->reference, URL de notification $request->callbackUrl.
        // TODO 3. Renvoyer InitiateResult::accepted(<référence Orange>) si la demande est acceptée.
        //         Exemple :
        //         $res = $http->request('initiate', 'POST', Config::get('ORANGE_API_BASE') . '/…', [...], [...]);
        //         if ($res['status'] === 200) { return InitiateResult::accepted($res['json']['…'])->withExchanges($http->exchanges); }

        return InitiateResult::error('Orange Money n\'est pas encore branché (OrangeMoneyProvider à compléter).')
            ->withExchanges($http->exchanges);
    }

    public function checkStatus(string $reference, ?string $operatorReference): StatusResult
    {
        // TODO Interroger le statut de la transaction et convertir :
        //   succès              → StatusResult::paid(<montant confirmé>, <référence Orange>)
        //   en attente          → StatusResult::pending()
        //   refus / annulation  → StatusResult::failed(FailureReason::REFUSED | INSUFFICIENT_FUNDS | CANCELLED | TIMEOUT)
        //   erreur, format inconnu → StatusResult::unknown('…')
        return StatusResult::unknown('OrangeMoneyProvider à compléter');
    }

    public function parseCallback(array $headers, string $rawBody, string $remoteIp): CallbackResult
    {
        $data = json_decode($rawBody, true) ?: [];

        // TODO Si Orange signe ses notifications (HMAC, jeton…), vérifiez-la ici avec ORANGE_CALLBACK_SECRET
        //      et passez trusted à true avec le statut annoncé. Sinon laissez trusted = false :
        //      la plateforme revérifiera avec checkStatus() avant de créer un ticket.
        $trusted = false;

        return new CallbackResult(
            $data['order_id'] ?? $data['reference'] ?? null,   // TODO nom exact du champ
            $data['txnid'] ?? $data['pay_token'] ?? null,      // TODO nom exact du champ
            $trusted
        );
    }
}
