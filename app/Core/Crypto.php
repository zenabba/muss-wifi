<?php
declare(strict_types=1);

namespace App\Core;

/** Chiffrement des secrets stockés en base (secret RADIUS, secret 2FA) avec APP_KEY — AES-256-GCM (OpenSSL). */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    private static function key(): string
    {
        $key = base64_decode(Config::require('APP_KEY'), true);
        if ($key === false || strlen($key) !== 32) {
            throw new \RuntimeException('APP_KEY invalide : lancez php bin/console.php key:generate');
        }
        return $key;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($cipher === false) {
            throw new \RuntimeException('Chiffrement impossible');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) {
            return null;
        }
        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $plain = openssl_decrypt(substr($raw, self::IV_LEN + self::TAG_LEN), self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }

    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    /** Chaîne aléatoire sûre sur un alphabet donné. */
    public static function randomString(int $length, string $alphabet): string
    {
        $out = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}
