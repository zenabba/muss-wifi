<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\ActivityLogger;
use App\Core\Db;
use App\Payments\PaymentService;
use App\RouterControl\Router;
use App\Sms\SmsService;

/**
 * Les 6 tâches automatiques. Chacune est idempotente : la relancer ne crée ni double ticket ni double SMS.
 * Lancement : php bin/cron.php <tâche>   (voir deploy/crontab)
 */
final class Cron
{
    /** tâche => [période en minutes, méthode] */
    public const TASKS = [
        'payments' => [1, 'payments', 'Relance des paiements'],
        'sms'      => [5, 'sms', 'Renvoi des SMS en échec'],
        'expire'   => [5, 'expire', 'Expiration des tickets'],
        'sessions' => [10, 'sessions', 'Nettoyage des sessions'],
        'router'   => [1, 'router', 'Surveillance du routeur'],
        'stats'    => [15, 'stats', 'Statistiques'],
    ];

    public static function run(string $task): void
    {
        if (!isset(self::TASKS[$task])) {
            throw new \InvalidArgumentException("Tâche inconnue : $task");
        }
        if ((int) Db::value('SELECT GET_LOCK(?, 0)', ['muss_cron_' . $task]) !== 1) {
            return; // déjà en cours
        }
        Db::run("INSERT INTO cron_runs (task, last_started_at, last_status) VALUES (?, UTC_TIMESTAMP(), 'running')
                 ON DUPLICATE KEY UPDATE last_started_at = UTC_TIMESTAMP(), last_status = 'running'", [$task]);
        try {
            $method = self::TASKS[$task][1];
            $msg = self::$method();
            Db::run("UPDATE cron_runs SET last_finished_at = UTC_TIMESTAMP(), last_status = 'ok', last_message = ? WHERE task = ?", [$msg, $task]);
        } catch (\Throwable $e) {
            Db::run("UPDATE cron_runs SET last_finished_at = UTC_TIMESTAMP(), last_status = 'error', last_message = ? WHERE task = ?",
                [mb_substr($e->getMessage(), 0, 1000), $task]);
            throw $e;
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', ['muss_cron_' . $task]);
        }
    }

    private static function payments(): string
    {
        return PaymentService::recheckPending();
    }

    private static function sms(): string
    {
        return SmsService::retryFailed();
    }

    private static function expire(): string
    {
        $n = 0;
        // 1re connexion des tickets à durée fixe : on fige expires_at (affichage et contrôle).
        Db::run(
            "UPDATE tickets t
               JOIN (SELECT username, MIN(acctstarttime) AS first FROM radacct GROUP BY username) r ON r.username = t.code
                SET t.first_login_at = r.first,
                    t.expires_at = IF(t.type = 'sold' AND t.count_mode = 'fixed',
                                      r.first + INTERVAL (t.duration_minutes + t.added_minutes) MINUTE, t.expires_at)
              WHERE t.first_login_at IS NULL"
        );
        // Tickets jamais utilisés après leur délai, durée fixe arrivée à terme, illimités arrivés à leur date.
        $rows = Db::all(
            "SELECT * FROM tickets WHERE status = 'active' AND (
                 (type = 'sold' AND first_login_at IS NULL AND use_before < UTC_TIMESTAMP())
              OR (type = 'sold' AND count_mode = 'fixed' AND expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP())
              OR (type IN ('unlimited','staff') AND expires_at IS NOT NULL AND expires_at < UTC_TIMESTAMP()))"
        );
        foreach ($rows as $t) {
            if ($t['first_login_at'] === null && $t['type'] === 'sold') {
                Db::run('UPDATE tickets SET expires_at = use_before WHERE id = ?', [$t['id']]);
                $t['expires_at'] = $t['use_before'];
            }
            Tickets::setStatus($t, 'expired', 'Expiré automatiquement');
            $n++;
        }
        return "expired=$n";
    }

    private static function sessions(): string
    {
        $minutes = (int) Settings::get('stale_session_minutes');
        // Coupure du routeur ou de Starlink : sans fermeture, le ticket resterait « déjà connecté ».
        $closed = Db::run(
            "UPDATE radacct
                SET acctstoptime = COALESCE(acctupdatetime, acctstarttime),
                    acctsessiontime = GREATEST(COALESCE(acctsessiontime, 0), TIMESTAMPDIFF(SECOND, acctstarttime, COALESCE(acctupdatetime, acctstarttime))),
                    acctterminatecause = 'Stale-Session'
              WHERE acctstoptime IS NULL
                AND COALESCE(acctupdatetime, acctstarttime) < UTC_TIMESTAMP() - INTERVAL ? MINUTE",
            [$minutes]
        )->rowCount();
        Db::run('DELETE FROM auth_failures WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        Db::run('DELETE FROM rate_hits WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY');
        return "closed=$closed";
    }

    private static function router(): string
    {
        $threshold = (int) Settings::get('router_offline_minutes');
        $control = Router::control();
        $out = [];
        foreach (Db::all('SELECT * FROM sites') as $site) {
            $lastAcct = Db::value(
                'SELECT MAX(GREATEST(COALESCE(acctupdatetime, acctstarttime), COALESCE(acctstoptime, acctstarttime))) FROM radacct WHERE nasipaddress = ?',
                [$site['router_ip'] ?? '']
            );
            $pingOk = $control->ping($site);
            if ($pingOk) {
                Db::run('UPDATE sites SET last_seen_at = UTC_TIMESTAMP() WHERE id = ?', [$site['id']]);
            } elseif ($lastAcct !== null) {
                Db::run('UPDATE sites SET last_seen_at = GREATEST(COALESCE(last_seen_at, ?), ?) WHERE id = ?', [$lastAcct, $lastAcct, $site['id']]);
            }
            $seen = Db::value('SELECT last_seen_at FROM sites WHERE id = ?', [$site['id']]);
            $online = $seen !== null && strtotime($seen . ' UTC') > time() - $threshold * 60;

            if (!$online && $site['is_online']) {
                Db::run("INSERT INTO alerts (site_id, kind, message) VALUES (?, 'router_offline', ?)",
                    [$site['id'], $site['name'] . ' ne répond plus. Les clients de ce site ne peuvent pas se connecter.']);
                ActivityLogger::system('Système', 'Routeur hors ligne : ' . $site['name'], null, (int) $site['id']);
            }
            if ($online && !$site['is_online']) {
                Db::run("UPDATE alerts SET resolved_at = UTC_TIMESTAMP() WHERE site_id = ? AND kind = 'router_offline' AND resolved_at IS NULL", [$site['id']]);
            }
            Db::run('UPDATE sites SET is_online = ? WHERE id = ?', [$online ? 1 : 0, $site['id']]);
            $out[] = $site['nas_identifier'] . '=' . ($online ? 'on' : 'off');
        }

        // Surveillance des autres tâches : alerte si l'une ne tourne plus.
        foreach (self::TASKS as $task => [$period, , $label]) {
            if ($task === 'router') {
                continue;
            }
            $last = Db::value('SELECT last_finished_at FROM cron_runs WHERE task = ?', [$task]);
            $late = $last === null || strtotime($last . ' UTC') < time() - max(5, $period * 3) * 60;
            $open = Db::value("SELECT id FROM alerts WHERE kind = ? AND resolved_at IS NULL", ['cron_' . $task]);
            if ($late && !$open) {
                Db::run('INSERT INTO alerts (kind, message) VALUES (?, ?)', ['cron_' . $task, "La tâche « $label » ne tourne plus."]);
            } elseif (!$late && $open) {
                Db::run('UPDATE alerts SET resolved_at = UTC_TIMESTAMP() WHERE id = ?', [$open]);
            }
        }
        return implode(' ', $out);
    }

    private static function stats(): string
    {
        $control = Router::control();
        foreach (Db::all('SELECT * FROM sites') as $site) {
            $online = (int) Db::value('SELECT COUNT(*) FROM radacct WHERE acctstoptime IS NULL AND nasipaddress = ?', [$site['router_ip'] ?? '']);
            $sales = Db::one(
                "SELECT COALESCE(SUM(amount),0) AS amount, COUNT(*) AS n FROM payments
                  WHERE site_id = ? AND status = 'paid' AND paid_at >= ?",
                [$site['id'], Stats::localDayStartUtc()]
            );
            $bw = $control->stats($site);
            Db::run(
                'INSERT IGNORE INTO stats_snapshots (site_id, taken_at, online_count, sales_amount, tickets_sold, bandwidth_bps) VALUES (?, ?, ?, ?, ?, ?)',
                [$site['id'], gmdate('Y-m-d H:i:00'), $online, $sales['amount'], $sales['n'], (int) ($bw['down_bps'] ?? 0)]
            );
        }
        Db::run('DELETE FROM stats_snapshots WHERE taken_at < UTC_TIMESTAMP() - INTERVAL 90 DAY');
        return 'ok';
    }
}
