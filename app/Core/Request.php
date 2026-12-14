<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    private static ?array $json = null;

    public static function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public static function path(): string
    {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Permet de servir l'application dans un sous-dossier (ex. XAMPP : /muss-wifi/public).
        $base = View::base();
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base));
        }
        return '/' . trim($path, '/');
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_POST)) {
            return $_POST[$key];
        }
        $json = self::json();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }
        return $_GET[$key] ?? $default;
    }

    public static function str(string $key, string $default = ''): string
    {
        $v = self::input($key, $default);
        return is_scalar($v) ? trim((string) $v) : $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $v = self::input($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public static function intOrNull(string $key): ?int
    {
        $v = self::input($key);
        return (is_numeric($v) && $v !== '') ? (int) $v : null;
    }

    public static function bool(string $key): bool
    {
        $v = self::input($key);
        return in_array($v, [true, 1, '1', 'on', 'true', 'yes'], true);
    }

    public static function json(): array
    {
        if (self::$json === null) {
            self::$json = [];
            if (str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
                $data = json_decode(self::rawBody(), true);
                self::$json = is_array($data) ? $data : [];
            }
        }
        return self::$json;
    }

    public static function rawBody(): string
    {
        static $raw = null;
        return $raw ??= (string) file_get_contents('php://input');
    }

    public static function ip(): string
    {
        // Derrière nginx sur la même machine : REMOTE_ADDR est fiable.
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public static function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return $_SERVER[$key] ?? null;
    }

    public static function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
            || str_starts_with(self::path(), '/api/');
    }
}
