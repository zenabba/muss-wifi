<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Crypto;
use App\Core\Db;

/**
 * Codes de ticket : préfixe + 2 groupes de 4 caractères (MUSS-7K4P-29QX).
 * Alphabet sans 0, O, 1, I, L : 31 caractères, 31^8 ≈ 852 milliards de combinaisons.
 * En base et dans RADIUS, le code est stocké sans tirets (MUSS7K4P29QX).
 */
final class Codes
{
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const PREFIXES = ['sold' => 'MUSS', 'unlimited' => 'ILLIM', 'staff' => 'PERSO'];

    public static function generate(string $type): string
    {
        $prefix = self::PREFIXES[$type] ?? throw new \InvalidArgumentException("Type inconnu : $type");
        for ($i = 0; $i < 10; $i++) {
            $code = $prefix . Crypto::randomString(8, self::ALPHABET);
            if (!Db::value('SELECT 1 FROM tickets WHERE code = ?', [$code])) {
                return $code;
            }
        }
        throw new \RuntimeException('Impossible de générer un code unique');
    }

    /** Saisie tolérante : majuscules/minuscules, tirets et espaces ignorés. */
    public static function normalize(string $input): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input));
    }

    public static function format(string $code): string
    {
        $code = self::normalize($code);
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($code, $prefix) && strlen($code) === strlen($prefix) + 8) {
                $rest = substr($code, strlen($prefix));
                return $prefix . '-' . substr($rest, 0, 4) . '-' . substr($rest, 4, 4);
            }
        }
        return $code;
    }
}
