<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;
use App\Core\Fmt;

/** Chiffres des tableaux de bord. Ventes = paiements « Payé » seulement (illimités et personnel exclus). */
final class Stats
{
    public static function localDayStartUtc(int $daysAgo = 0): string
    {
        $d = new \DateTimeImmutable('today', new \DateTimeZone(Fmt::TZ));
        return $d->modify("-$daysAgo day")->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function localMonthStartUtc(): string
    {
        $d = new \DateTimeImmutable('first day of this month 00:00', new \DateTimeZone(Fmt::TZ));
        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Sessions ouvertes d'un site, avec ticket et débit estimé. */
    public static function activeSessions(array $site, int $limit = 200): array
    {
        $rows = Db::all(
            "SELECT r.radacctid, r.username, r.callingstationid AS mac, r.framedipaddress AS ip, r.acctstarttime,
                    r.acctupdatetime, r.acctinputoctets, r.acctoutputoctets, r.acctsessiontime,
                    t.id AS ticket_id, t.type, t.plan_id, t.beneficiary, p.name AS plan_name,
                    ds.rate_down_bps
               FROM radacct r
          LEFT JOIN tickets t ON t.code = r.username
          LEFT JOIN plans p ON p.id = t.plan_id
          LEFT JOIN device_stats ds ON ds.site_id = ? AND ds.mac = LOWER(REPLACE(r.callingstationid, '-', ':'))
              WHERE r.acctstoptime IS NULL AND r.nasipaddress = ?
           ORDER BY r.acctstarttime DESC LIMIT " . (int) $limit,
            [$site['id'], $site['router_ip'] ?? '']
        );
        foreach ($rows as &$r) {
            $r['remaining'] = null;
            if ($r['ticket_id']) {
                $r['remaining'] = Tickets::usage(Tickets::find((int) $r['ticket_id']))['remaining_seconds'];
            }
            // Débit moyen depuis le début de la session si pfSense ne fournit pas de statistique par appareil.
            if ($r['rate_down_bps'] === null && (int) $r['acctsessiontime'] > 0) {
                $r['rate_down_bps'] = (int) (((int) $r['acctoutputoctets']) * 8 / max(1, (int) $r['acctsessiontime']));
            }
        }
        return $rows;
    }

    public static function onlineCount(array $site): int
    {
        return (int) Db::value('SELECT COUNT(*) FROM radacct WHERE acctstoptime IS NULL AND nasipaddress = ?', [$site['router_ip'] ?? '']);
    }

    public static function salesSince(array $siteIds, string $sinceUtc): array
    {
        if ($siteIds === []) {
            return ['amount' => 0, 'n' => 0];
        }
        $in = implode(',', array_fill(0, count($siteIds), '?'));
        return Db::one(
            "SELECT COALESCE(SUM(amount),0) AS amount, COUNT(*) AS n FROM payments WHERE status = 'paid' AND site_id IN ($in) AND paid_at >= ?",
            array_merge($siteIds, [$sinceUtc])
        );
    }

    public static function salesByPlan(int $siteId, string $sinceUtc): array
    {
        return Db::all(
            "SELECT p.name, COUNT(*) AS n FROM payments pay JOIN plans p ON p.id = pay.plan_id
              WHERE pay.site_id = ? AND pay.status = 'paid' AND pay.paid_at >= ? GROUP BY p.id, p.name ORDER BY n DESC",
            [$siteId, $sinceUtc]
        );
    }

    /** Courbe des connectés sur 24 h (instantanés de la tâche statistiques). */
    public static function onlineCurve(int $siteId): array
    {
        return Db::all(
            'SELECT taken_at, online_count FROM stats_snapshots WHERE site_id = ? AND taken_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR ORDER BY taken_at',
            [$siteId]
        );
    }
}
