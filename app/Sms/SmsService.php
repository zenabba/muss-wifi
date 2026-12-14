<?php
declare(strict_types=1);

namespace App\Sms;

use App\Core\ActivityLogger;
use App\Core\Config;
use App\Core\Db;
use App\Core\Fmt;
use App\Domain\Codes;
use App\Domain\Settings;
use App\Sms\Providers\HttpSmsProvider;
use App\Sms\Providers\LogSmsProvider;

final class SmsService
{
    public static function provider(): SmsProvider
    {
        return match (Config::get('SMS_DRIVER', 'log')) {
            'http' => new HttpSmsProvider(),
            default => new LogSmsProvider(),
        };
    }

    public static function ticketText(array $ticket): string
    {
        $plan = Db::value('SELECT name FROM plans WHERE id = ?', [$ticket['plan_id']]) ?? '';
        return strtr(Settings::get('sms_template', (int) $ticket['site_id']), [
            '{code}' => Codes::format($ticket['code']),
            '{plan}' => $plan,
            '{date}' => Fmt::date($ticket['use_before']),
        ]);
    }

    /** Envoi du code après paiement : une seule fois par ticket (clé d'idempotence). */
    public static function sendTicket(array $ticket): void
    {
        if (empty($ticket['phone'])) {
            return;
        }
        $key = 'ticket:' . $ticket['id'] . ':initial';
        Db::run(
            'INSERT IGNORE INTO sms_messages (site_id, ticket_id, phone, body, idempotency_key) VALUES (?, ?, ?, ?, ?)',
            [$ticket['site_id'], $ticket['id'], $ticket['phone'], self::ticketText($ticket), $key]
        );
        $msg = Db::one("SELECT * FROM sms_messages WHERE idempotency_key = ? AND status = 'pending' AND attempts = 0", [$key]);
        if ($msg) {
            self::attempt($msg);
        }
    }

    /** « Renvoyer par SMS » : toujours vers le numéro qui a payé, jamais un autre. */
    public static function resendTicket(array $ticket, ?int $adminId): bool
    {
        if (empty($ticket['phone'])) {
            return false;
        }
        $id = Db::insert(
            'INSERT INTO sms_messages (site_id, ticket_id, phone, body, created_by) VALUES (?, ?, ?, ?, ?)',
            [$ticket['site_id'], $ticket['id'], $ticket['phone'], self::ticketText($ticket), $adminId]
        );
        $ok = self::attempt(Db::one('SELECT * FROM sms_messages WHERE id = ?', [$id]));
        ActivityLogger::log('Tickets', 'A renvoyé le ticket ' . Codes::format($ticket['code']) . ' par SMS au numéro du client', $ticket['code'], (int) $ticket['site_id']);
        return $ok;
    }

    public static function attempt(array $msg): bool
    {
        // Verrou optimiste : un seul processus envoie un même message.
        $claimed = Db::run(
            "UPDATE sms_messages SET attempts = attempts + 1, last_attempt_at = UTC_TIMESTAMP()
             WHERE id = ? AND attempts = ? AND status IN ('pending','failed')",
            [$msg['id'], $msg['attempts']]
        )->rowCount();
        if ($claimed === 0) {
            return false;
        }
        try {
            $r = self::provider()->send($msg['phone'], $msg['body'], (string) Config::get('SMS_SENDER', 'MUSS WIFI'));
        } catch (\Throwable $e) {
            $r = SmsResult::failed($e->getMessage());
        }
        Db::run('UPDATE sms_messages SET status = ?, provider_id = ?, provider_response = ? WHERE id = ?',
            [$r->ok ? 'sent' : 'failed', $r->providerId, mb_substr($r->raw, 0, 2000), $msg['id']]);
        return $r->ok;
    }

    /** Tâche « renvoi des SMS en échec » (toutes les 5 minutes). */
    public static function retryFailed(): string
    {
        $max = 1 + (int) Settings::get('sms_max_retries');
        $retried = 0;
        $gaveUp = 0;
        foreach (Db::all("SELECT * FROM sms_messages WHERE status = 'failed' AND last_attempt_at < UTC_TIMESTAMP() - INTERVAL 4 MINUTE LIMIT 100") as $msg) {
            if ((int) $msg['attempts'] >= $max) {
                Db::run("UPDATE sms_messages SET status = 'gave_up' WHERE id = ?", [$msg['id']]);
                Db::run('INSERT INTO alerts (site_id, kind, message) VALUES (?, \'sms_failed\', ?)',
                    [$msg['site_id'], 'SMS non envoyé à ' . Fmt::maskPhone($msg['phone']) . ' après ' . $msg['attempts'] . ' essais. Renvoyez-le depuis Tickets.']);
                $gaveUp++;
                continue;
            }
            self::attempt($msg);
            $retried++;
        }
        return "retried=$retried gave_up=$gaveUp";
    }

    public static function statusLabel(?string $s): string
    {
        return ['pending' => 'En cours', 'sent' => 'Envoyé', 'failed' => 'En échec', 'gave_up' => 'Abandonné'][$s] ?? '—';
    }
}
