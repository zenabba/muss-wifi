<?php
declare(strict_types=1);

namespace App\Sms\Providers;

use App\Core\Config;
use App\Payments\HttpClient;
use App\Sms\SmsProvider;
use App\Sms\SmsResult;

/**
 * Passerelle SMS par API HTTP.
 *
 * ⚠ À COMPLÉTER quand le fournisseur SMS sera choisi (questions ouvertes du cahier des charges).
 * Variables .env : SMS_API_BASE, SMS_API_KEY, SMS_SENDER (nom d'expéditeur, 11 caractères max).
 */
final class HttpSmsProvider implements SmsProvider
{
    public function send(string $phone, string $text, string $sender): SmsResult
    {
        $http = new HttpClient();

        // TODO Adapter l'URL, les en-têtes et le corps à l'API du fournisseur. Exemple générique :
        $res = $http->request('sms', 'POST', rtrim((string) Config::get('SMS_API_BASE'), '/') . '/messages', [
            'Authorization' => 'Bearer ' . Config::get('SMS_API_KEY'),
        ], [
            'from' => $sender,
            'to' => '+' . $phone,
            'text' => $text,
        ]);

        // TODO Adapter la lecture de la réponse (identifiant du message, code de succès).
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return SmsResult::sent($res['json']['id'] ?? null, $res['body']);
        }
        return SmsResult::failed('HTTP ' . $res['status'] . ' ' . ($res['error'] ?? $res['body']));
    }

    public function balance(): ?int
    {
        // TODO Interroger le solde si l'API le permet, sinon renvoyer null.
        return null;
    }
}
