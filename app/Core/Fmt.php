<?php
declare(strict_types=1);

namespace App\Core;

use App\Domain\Codes;

/** Mise en forme pour l'affichage (heure du Cameroun, FCFA, numéros masqués). */
final class Fmt
{
    public const TZ = 'Africa/Douala';

    public static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function local(?string $utc, string $format = 'd/m/Y H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }
        $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone(self::TZ))->format($format);
    }

    public static function date(?string $utc): string
    {
        return self::local($utc, 'd/m/Y');
    }

    public static function nowLocal(string $format = 'd/m/Y'): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone(self::TZ)))->format($format);
    }

    public static function money(int|string|null $amount): string
    {
        return number_format((int) $amount, 0, ',', ' ') . ' F';
    }

    /** 237699123407 → 6XX XX 41 07 */
    public static function maskPhone(?string $phone): string
    {
        if (!$phone) {
            return '—';
        }
        $local = substr(preg_replace('/\D/', '', $phone), -9);
        return $local[0] . 'XX XX ' . substr($local, 5, 2) . ' ' . substr($local, 7, 2);
    }

    /** 237699123407 → +237 6 99 12 34 07 */
    public static function phone(?string $phone): string
    {
        if (!$phone) {
            return '—';
        }
        $local = substr(preg_replace('/\D/', '', $phone), -9);
        return '+237 ' . $local[0] . ' ' . implode(' ', str_split(substr($local, 1), 2));
    }

    public static function code(?string $code): string
    {
        return $code ? Codes::format($code) : '—';
    }

    /** Durée lisible : 125 min → « 2 h 05 », 4320 min → « 3 j 00 h ». */
    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return 'Sans limite';
        }
        $seconds = max(0, $seconds);
        $m = intdiv($seconds, 60);
        $d = intdiv($m, 1440);
        $h = intdiv($m % 1440, 60);
        $min = $m % 60;
        if ($d > 0) {
            return sprintf('%d j %02d h', $d, $h);
        }
        return sprintf('%d h %02d', $h, $min);
    }

    /** Libellé de durée d'un forfait : 60 → « 1 heure », 1440 → « 24 heures », 10080 → « 7 jours ». */
    public static function planDuration(int $minutes): string
    {
        if ($minutes % 1440 === 0 && $minutes >= 2880) {
            return ($minutes / 1440) . ' jours';
        }
        if ($minutes % 60 === 0) {
            $h = $minutes / 60;
            return $h . ($h > 1 ? ' heures' : ' heure');
        }
        return $minutes . ' min';
    }

    public static function bps(int|float|null $bps): string
    {
        $bps = (float) $bps;
        if ($bps >= 1_000_000) {
            return number_format($bps / 1_000_000, 1, ',', ' ') . ' Mb/s';
        }
        return number_format($bps / 1000, 0, ',', ' ') . ' kb/s';
    }

    public static function operator(?string $op): string
    {
        return match ($op) {
            'orange' => 'Orange Money',
            'mtn' => 'MTN MoMo',
            default => '—',
        };
    }
}
