<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\ActivityLogger;
use App\Core\Db;
use App\Core\Fmt;

final class Tickets
{
    /**
     * Crée le ticket d'un paiement confirmé. Idempotent : un seul ticket par paiement
     * (contrainte UNIQUE sur payment_id), même si l'opérateur confirme plusieurs fois.
     * Doit être appelé dans la même transaction que le passage du paiement à « payé ».
     */
    public static function createForPayment(array $payment): array
    {
        $existing = Db::one('SELECT * FROM tickets WHERE payment_id = ?', [$payment['id']]);
        if ($existing) {
            return $existing;
        }
        $plan = Db::one('SELECT * FROM plans WHERE id = ?', [$payment['plan_id']]);
        if (!$plan) {
            throw new \RuntimeException('Forfait introuvable pour le paiement ' . $payment['reference']);
        }
        $code = Codes::generate('sold');
        $id = Db::insert(
            'INSERT INTO tickets (site_id, code, type, plan_id, payment_id, price, duration_minutes, count_mode, devices, phone,
                                  status, issued_at, use_before)
             VALUES (?, ?, \'sold\', ?, ?, ?, ?, ?, ?, ?, \'active\', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? DAY)',
            [
                $payment['site_id'], $code, $plan['id'], $payment['id'], $payment['amount'],
                $plan['duration_minutes'], $plan['count_mode'], $plan['devices'], $payment['phone'],
                (int) $plan['use_within_days'],
            ]
        );
        Db::run('UPDATE payments SET ticket_id = ? WHERE id = ?', [$id, $payment['id']]);
        $ticket = self::find($id);
        RadiusSync::syncTicket($ticket);
        return $ticket;
    }

    public static function createUnlimited(array $data, ?int $adminId): array
    {
        $code = Codes::generate('unlimited');
        $id = Db::insert(
            'INSERT INTO tickets (site_id, code, type, devices, phone, status, issued_at, expires_at, beneficiary, reason,
                                  allowed_sites, all_hours, rate_down_kbps, rate_up_kbps, volume_mb, created_by)
             VALUES (?, ?, \'unlimited\', ?, ?, \'active\', UTC_TIMESTAMP(), ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $data['site_id'], $code, $data['devices'], $data['phone'] ?: null, $data['expires_at'],
                $data['beneficiary'], $data['reason'], json_encode($data['allowed_sites']), $data['all_hours'] ? 1 : 0,
                $data['rate_down_kbps'], $data['rate_up_kbps'], $data['volume_mb'], $adminId,
            ]
        );
        $t = self::find($id);
        RadiusSync::syncTicket($t);
        ActivityLogger::log('Tickets', 'A créé le ticket illimité ' . Codes::format($t['code']) . " pour {$data['beneficiary']} ({$data['devices']} appareil(s))", $code, (int) $data['site_id']);
        return $t;
    }

    /** Accès Wi-Fi personnel d'un admin (un seul actif par admin ; « Nouveau code » remplace l'ancien). */
    public static function createStaff(array $admin, int $devices, ?int $byAdminId): array
    {
        $siteIds = array_map('intval', array_column(Db::all('SELECT site_id FROM admin_sites WHERE admin_id = ?', [$admin['id']]), 'site_id'));
        $siteId = $siteIds[0] ?? (int) Db::value('SELECT MIN(id) FROM sites');
        foreach (Db::all("SELECT * FROM tickets WHERE type = 'staff' AND owner_admin_id = ? AND status = 'active'", [$admin['id']]) as $old) {
            self::setStatus($old, 'archived', 'Remplacé par un nouveau code');
        }
        $code = Codes::generate('staff');
        $id = Db::insert(
            'INSERT INTO tickets (site_id, code, type, devices, status, issued_at, beneficiary, owner_admin_id, allowed_sites, all_hours, created_by)
             VALUES (?, ?, \'staff\', ?, \'active\', UTC_TIMESTAMP(), ?, ?, ?, 0, ?)',
            [$siteId, $code, $devices, $admin['name'], $admin['id'], json_encode($siteIds), $byAdminId]
        );
        $t = self::find($id);
        RadiusSync::syncTicket($t);
        ActivityLogger::log('Admins', "A créé l'accès Wi-Fi personnel de {$admin['name']} ($devices appareils)", $code, $siteId);
        return $t;
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM tickets WHERE id = ?', [$id]);
    }

    public static function findByCode(string $code): ?array
    {
        return Db::one('SELECT * FROM tickets WHERE code = ?', [Codes::normalize($code)]);
    }

    /** Change l'état administratif ; la réauthentification pfSense coupe la session dans la minute. */
    public static function setStatus(array $t, string $status, ?string $reason = null): array
    {
        Db::run('UPDATE tickets SET status = ?, status_reason = ? WHERE id = ?', [$status, $reason, $t['id']]);
        $t = self::find((int) $t['id']);
        RadiusSync::syncTicket($t);
        return $t;
    }

    /**
     * Ajouter du temps : temps consommé → crédit au compteur ; durée fixe → recule l'expiration.
     * Dans les deux cas FreeRADIUS lit la nouvelle limite à la réauthentification suivante.
     */
    public static function addTime(array $t, int $minutes): array
    {
        if ($t['type'] !== 'sold') {
            throw new \DomainException('Les tickets illimités et personnels n\'ont pas de limite de temps.');
        }
        Db::run('UPDATE tickets SET added_minutes = added_minutes + ?, expires_at = IF(expires_at IS NULL, NULL, expires_at + INTERVAL ? MINUTE) WHERE id = ?',
            [$minutes, $minutes, $t['id']]);
        $t = self::find((int) $t['id']);
        if ($t['status'] === 'expired') {
            $t = self::setStatus($t, 'active');
        } else {
            RadiusSync::syncTicket($t);
        }
        return $t;
    }

    /** Supprimer : seulement sans historique de connexion ; sinon archivage. */
    public static function deleteOrArchive(array $t): string
    {
        $hasHistory = (bool) Db::value('SELECT 1 FROM radacct WHERE username = ? LIMIT 1', [$t['code']]);
        if ($hasHistory || $t['payment_id'] !== null) {
            self::setStatus($t, 'archived', 'Archivé par le SuperAdmin');
            return 'archived';
        }
        Db::transaction(function () use ($t) {
            foreach (['radcheck', 'radreply', 'radusergroup'] as $table) {
                Db::run("DELETE FROM $table WHERE username = ?", [$t['code']]);
            }
            Db::run('DELETE FROM sms_messages WHERE ticket_id = ?', [$t['id']]);
            Db::run('DELETE FROM tickets WHERE id = ?', [$t['id']]);
        });
        return 'deleted';
    }

    // ---- Utilisation (calculée à partir de radacct, comme les compteurs FreeRADIUS) ----

    /**
     * @return array{state:string,label:string,used_seconds:int,remaining_seconds:?int,online:int,first_login:?string}
     */
    public static function usage(array $t): array
    {
        $u = Db::one(
            'SELECT MIN(acctstarttime) AS first_login,
                    COALESCE(SUM(acctsessiontime), 0)
                      + COALESCE(SUM(CASE WHEN acctstoptime IS NULL
                            THEN GREATEST(0, TIMESTAMPDIFF(SECOND, COALESCE(acctupdatetime, acctstarttime), UTC_TIMESTAMP())) ELSE 0 END), 0) AS used,
                    SUM(acctstoptime IS NULL) AS online
             FROM radacct WHERE username = ?',
            [$t['code']]
        );
        $first = $u['first_login'] ?? null;
        $used = (int) ($u['used'] ?? 0);
        $online = (int) ($u['online'] ?? 0);
        $remaining = null;

        if ($t['type'] === 'sold') {
            $limit = ((int) $t['duration_minutes'] + (int) $t['added_minutes']) * 60;
            if ($t['count_mode'] === 'consumed') {
                $remaining = max(0, $limit - $used);
            } else {
                $remaining = $first === null ? $limit : max(0, $limit - (time() - strtotime($first . ' UTC')));
            }
        } elseif ($t['expires_at'] !== null) {
            $remaining = max(0, strtotime($t['expires_at'] . ' UTC') - time());
        }

        $state = match (true) {
            $t['status'] === 'suspended' => 'suspended',
            $t['status'] === 'refunded' => 'refunded',
            $t['status'] === 'archived' => 'archived',
            $t['status'] === 'expired' => 'expired',
            $remaining === 0 && $t['type'] === 'sold' && $t['count_mode'] === 'consumed' => 'exhausted',
            $remaining === 0 => 'expired',
            $first === null => 'unused',
            default => 'active',
        };
        return [
            'state' => $state,
            'label' => self::stateLabel($state),
            'used_seconds' => $used,
            'remaining_seconds' => $remaining,
            'online' => $online,
            'first_login' => $first,
        ];
    }

    public static function stateLabel(string $state): string
    {
        return [
            'pending' => 'En attente', 'unused' => 'Non utilisé', 'active' => 'Actif', 'exhausted' => 'Épuisé',
            'expired' => 'Expiré', 'suspended' => 'Suspendu', 'refunded' => 'Remboursé', 'archived' => 'Archivé',
        ][$state] ?? $state;
    }

    /** Texte de validité (écran « Paiement reçu » et SMS). */
    public static function validityText(array $t, string $planName): string
    {
        $date = Fmt::date($t['use_before']);
        $dur = Fmt::planDuration((int) $t['duration_minutes']);
        return $t['count_mode'] === 'consumed'
            ? "$dur à utiliser avant le $date"
            : "$dur à partir de la première connexion, à utiliser avant le $date";
    }
}
