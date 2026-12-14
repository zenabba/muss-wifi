<?php
declare(strict_types=1);

namespace App\Core;

/** Lit le fichier .env (secrets, connexions). Les règles métier vivent en base (table settings). */
final class Config
{
    private static array $values = [];

    public static function load(string $file): void
    {
        if (is_file($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $value = trim(preg_replace('/\s+#.*$/', '', $value));
                if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                    $value = substr($value, 1, -1);
                }
                self::$values[trim($key)] = $value;
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $env = getenv($key);
        if ($env !== false && $env !== '') {
            return $env;
        }
        $v = self::$values[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public static function require(string $key): string
    {
        $v = self::get($key);
        if ($v === null) {
            throw new \RuntimeException("Configuration manquante : $key");
        }
        return $v;
    }

    /** Affichage d'un secret : seulement les 4 derniers caractères. */
    public static function mask(?string $secret): string
    {
        if ($secret === null || $secret === '') {
            return '— non défini —';
        }
        return str_repeat('•', 8) . substr($secret, -4);
    }
}
