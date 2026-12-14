<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;
use App\Core\Crypto;

/**
 * Écrit dans les tables FreeRADIUS ce que la plateforme a décidé.
 * FreeRADIUS décide ensuite à chaque connexion (et à chaque réauthentification, toutes les minutes).
 *
 *  - Forfait  = groupe RADIUS « plan_<id> » : Simultaneous-Use, Login-Time (radgroupcheck), débit (radgroupreply).
 *  - Ticket   = lignes radcheck/radreply au nom du code :
 *      Cleartext-Password, Max-All-Session (temps consommé) ou Expire-After (durée fixe),
 *      NAS-Identifier (sites autorisés), Expiration (illimité jusqu'à une date)…
 *  - Ticket désactivé = Auth-Type := Reject + Reply-Message lisible.
 */
final class RadiusSync
{
    public static function groupName(int $planId): string
    {
        return 'plan_' . $planId;
    }

    // ---- Forfaits ------------------------------------------------------------

    public static function syncPlan(array $plan): void
    {
        if ($plan['site_id'] === null) {
            return; // grille par défaut : pas de groupe RADIUS
        }
        $group = self::groupName((int) $plan['id']);
        $siteId = (int) $plan['site_id'];

        Db::transaction(function () use ($plan, $group, $siteId) {
            Db::run('DELETE FROM radgroupcheck WHERE groupname = ?', [$group]);
            Db::run('DELETE FROM radgroupreply WHERE groupname = ?', [$group]);

            Db::run('INSERT INTO radgroupcheck (groupname, attribute, op, value) VALUES (?, \'Simultaneous-Use\', \':=\', ?)',
                [$group, (string) max(1, (int) $plan['devices'])]);

            $loginTime = self::loginTime($siteId, $plan['hours_start'], $plan['hours_end']);
            if ($loginTime !== null) {
                Db::run('INSERT INTO radgroupcheck (groupname, attribute, op, value) VALUES (?, \'Login-Time\', \':=\', ?)', [$group, $loginTime]);
            }

            $down = $plan['rate_down_kbps'] ?: Settings::get('default_rate_down_kbps', $siteId);
            $up = $plan['rate_up_kbps'] ?: Settings::get('default_rate_up_kbps', $siteId);
            // Opérateur « = » : n'ajoute que si le ticket n'a pas sa propre limite (radreply « := »).
            if ($down > 0) {
                Db::run('INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES (?, \'WISPr-Bandwidth-Max-Down\', \'=\', ?)', [$group, (string) ($down * 1000)]);
            }
            if ($up > 0) {
                Db::run('INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES (?, \'WISPr-Bandwidth-Max-Up\', \'=\', ?)', [$group, (string) ($up * 1000)]);
            }
            if (!empty($plan['volume_mb'])) {
                Db::run('INSERT INTO radgroupreply (groupname, attribute, op, value) VALUES (?, \'pfSense-Max-Total-Octets\', \'=\', ?)', [$group, (string) ((int) $plan['volume_mb'] * 1048576)]);
            }
            Db::run('UPDATE plans SET radius_group = ? WHERE id = ?', [$group, $plan['id']]);
        });
    }

    /** Relance tout un site (après un changement d'horaires ou de débit par défaut). */
    public static function syncSite(int $siteId): void
    {
        foreach (Db::all('SELECT * FROM plans WHERE site_id = ?', [$siteId]) as $plan) {
            self::syncPlan($plan);
        }
        foreach (Db::all("SELECT * FROM tickets WHERE type IN ('unlimited','staff') AND status = 'active'") as $t) {
            self::syncTicket($t);
        }
    }

    /**
     * Login-Time FreeRADIUS (« Al0600-2300 ») = heures du forfait ∩ heures d'ouverture du site.
     * null = aucune restriction.
     */
    public static function loginTime(int $siteId, ?string $planStart, ?string $planEnd): ?string
    {
        $ranges = [];
        if (!Settings::get('open_24h', $siteId)) {
            $ranges[] = [Settings::get('opening_start', $siteId), Settings::get('opening_end', $siteId)];
        }
        if ($planStart !== null && $planEnd !== null) {
            $ranges[] = [substr($planStart, 0, 5), substr($planEnd, 0, 5)];
        }
        if ($ranges === []) {
            return null;
        }
        $start = max(array_column($ranges, 0));
        $end = min(array_column($ranges, 1));
        if ($start >= $end) {
            // Plage vide (ou qui passe minuit) : on garde la plage du forfait telle quelle.
            [$start, $end] = end($ranges);
        }
        return 'Al' . str_replace(':', '', $start) . '-' . str_replace(':', '', $end);
    }

    // ---- Tickets ---------------------------------------------------------------

    public static function syncTicket(array $t): void
    {
        $user = $t['code'];
        Db::transaction(function () use ($t, $user) {
            Db::run('DELETE FROM radcheck WHERE username = ?', [$user]);
            Db::run('DELETE FROM radreply WHERE username = ?', [$user]);
            Db::run('DELETE FROM radusergroup WHERE username = ?', [$user]);

            if ($t['status'] !== 'active') {
                self::check($user, 'Auth-Type', ':=', 'Reject');
                self::reply($user, 'Reply-Message', ':=', self::refusalMessage($t));
                return;
            }

            self::check($user, 'Cleartext-Password', ':=', $user);

            // Sites où le ticket fonctionne.
            $nasIds = self::allowedNasIdentifiers($t);
            if ($nasIds !== null) {
                // Identifiants limités à [A-Za-z0-9._-] (validés à la saisie) : seul le point doit être neutralisé,
                // sans antislash (interprété différemment selon les couches SQL / FreeRADIUS).
                $regex = '^(' . implode('|', array_map(static fn($n) => str_replace('.', '[.]', $n), $nasIds)) . ')$';
                self::check($user, 'NAS-Identifier', '=~', $regex);
            }

            if ($t['type'] === 'sold') {
                $seconds = ((int) $t['duration_minutes'] + (int) $t['added_minutes']) * 60;
                if ($t['count_mode'] === 'consumed') {
                    self::check($user, 'Max-All-Session', ':=', (string) $seconds);
                } else {
                    self::check($user, 'Expire-After', ':=', (string) $seconds);
                }
                Db::run('INSERT INTO radusergroup (username, groupname, priority) VALUES (?, ?, 1)', [$user, self::groupName((int) $t['plan_id'])]);
            } else {
                // Illimité / personnel : tout est porté par le ticket.
                self::check($user, 'Simultaneous-Use', ':=', (string) max(1, (int) $t['devices']));
                if (!$t['all_hours']) {
                    $lt = self::loginTime((int) $t['site_id'], null, null);
                    if ($lt !== null) {
                        self::check($user, 'Login-Time', ':=', $lt);
                    }
                }
                if ($t['expires_at'] !== null) {
                    // rlm_expiration : format « Jan 31 2027 23:59:59 » (heure du serveur = UTC).
                    self::check($user, 'Expiration', ':=', gmdate('M d Y H:i:s', strtotime($t['expires_at'] . ' UTC')));
                }
                if (!empty($t['volume_mb'])) {
                    self::reply($user, 'pfSense-Max-Total-Octets', ':=', (string) ((int) $t['volume_mb'] * 1048576));
                }
            }

            // Limite de débit propre au ticket (illimité, ou « Limiter le débit de cet appareil »).
            if (!empty($t['rate_down_kbps'])) {
                self::reply($user, 'WISPr-Bandwidth-Max-Down', ':=', (string) ((int) $t['rate_down_kbps'] * 1000));
            }
            if (!empty($t['rate_up_kbps'])) {
                self::reply($user, 'WISPr-Bandwidth-Max-Up', ':=', (string) ((int) $t['rate_up_kbps'] * 1000));
            }
        });
    }

    /** null = tous les sites. */
    private static function allowedNasIdentifiers(array $t): ?array
    {
        $allowed = $t['allowed_sites'] !== null ? json_decode($t['allowed_sites'], true) : null;
        if ($allowed === null) {
            if ($t['type'] === 'sold' && Settings::get('ticket_valid_all_sites', (int) $t['site_id'])) {
                return null;
            }
            $allowed = [(int) $t['site_id']];
        }
        if ($allowed === []) {
            return null;
        }
        $in = implode(',', array_fill(0, count($allowed), '?'));
        $ids = array_column(Db::all("SELECT nas_identifier FROM sites WHERE id IN ($in)", array_map('intval', $allowed)), 'nas_identifier');
        return $ids ?: ['__aucun_site__'];
    }

    public static function refusalMessage(array $t): string
    {
        return match ($t['status']) {
            'expired' => 'Ce ticket a expiré le ' . \App\Core\Fmt::date($t['expires_at'] ?? $t['use_before'] ?? null) . '.',
            'suspended' => 'Ce ticket est suspendu. Contactez l\'agence.',
            'refunded' => 'Ce ticket a été remboursé et n\'est plus valable.',
            default => 'Ce ticket n\'est plus valable. Contactez l\'agence.',
        };
    }

    private static function check(string $user, string $attr, string $op, string $value): void
    {
        Db::run('INSERT INTO radcheck (username, attribute, op, value) VALUES (?, ?, ?, ?)', [$user, $attr, $op, $value]);
    }

    private static function reply(string $user, string $attr, string $op, string $value): void
    {
        Db::run('INSERT INTO radreply (username, attribute, op, value) VALUES (?, ?, ?, ?)', [$user, $attr, $op, $value]);
    }

    // ---- Sites (clients RADIUS) --------------------------------------------------

    /** Déclare le pfSense du site dans la table nas (lue par FreeRADIUS au démarrage : read_clients = yes). */
    public static function syncNas(array $site): void
    {
        $secret = Crypto::decrypt($site['radius_secret']);
        Db::run('DELETE FROM nas WHERE shortname = ?', [$site['nas_identifier']]);
        if (!empty($site['router_ip']) && $secret) {
            Db::run(
                'INSERT INTO nas (nasname, shortname, type, secret, description) VALUES (?, ?, \'other\', ?, ?)',
                [$site['router_ip'], $site['nas_identifier'], $secret, 'pfSense ' . $site['name']]
            );
        }
    }
}
