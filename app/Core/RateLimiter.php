<?php
declare(strict_types=1);

namespace App\Core;

final class RateLimiter
{
    /** Vrai si la limite est atteinte (sans compter un nouvel essai). */
    public static function tooMany(string $bucket, int $max, int $windowSeconds): bool
    {
        $count = (int) Db::value(
            'SELECT COUNT(*) FROM rate_hits WHERE bucket = ? AND created_at > (UTC_TIMESTAMP() - INTERVAL ? SECOND)',
            [$bucket, $windowSeconds]
        );
        return $count >= $max;
    }

    public static function hit(string $bucket): void
    {
        Db::run('INSERT INTO rate_hits (bucket, created_at) VALUES (?, UTC_TIMESTAMP())', [$bucket]);
    }

    /** Compte un essai et indique s'il est autorisé. */
    public static function attempt(string $bucket, int $max, int $windowSeconds): bool
    {
        if (self::tooMany($bucket, $max, $windowSeconds)) {
            return false;
        }
        self::hit($bucket);
        return true;
    }

    public static function clear(string $bucket): void
    {
        Db::run('DELETE FROM rate_hits WHERE bucket = ?', [$bucket]);
    }
}
