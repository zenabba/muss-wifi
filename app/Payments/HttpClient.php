<?php
declare(strict_types=1);

namespace App\Payments;

/**
 * Petit client HTTP (cURL) pour les opérateurs. Chaque appel est mémorisé dans $exchanges
 * (en-têtes sensibles masqués) pour être enregistré dans payment_events.
 */
final class HttpClient
{
    /** @var Exchange[] */
    public array $exchanges = [];

    private const SENSITIVE_HEADERS = ['authorization', 'ocp-apim-subscription-key', 'x-api-key', 'x-auth-token'];

    /**
     * @return array{status:int, body:string, json:?array, error:?string}
     */
    public function request(string $kind, string $method, string $url, array $headers = [], array|string|null $body = null, int $timeout = 20): array
    {
        $payload = is_array($body) ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $body;
        if (is_array($body)) {
            $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/json';
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $response === false ? curl_error($ch) : null;
        curl_close($ch);
        $response = $response === false ? '' : (string) $response;

        $this->exchanges[] = new Exchange(
            $kind,
            $status ?: null,
            $method . ' ' . $url . "\n" . $this->redactHeaders($headers) . "\n\n" . (string) $payload,
            $error !== null ? 'ERREUR cURL : ' . $error : $response
        );
        $json = json_decode($response, true);
        return ['status' => $status, 'body' => $response, 'json' => is_array($json) ? $json : null, 'error' => $error];
    }

    private function redactHeaders(array $headers): string
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[] = in_array(strtolower($k), self::SENSITIVE_HEADERS, true) ? "$k: ****" . substr((string) $v, -4) : "$k: $v";
        }
        return implode("\n", $out);
    }
}
