<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;

final class Plans
{
    public const COUNT_MODES = [
        'consumed' => 'Seulement pendant la connexion (temps consommé)',
        'fixed' => 'Dès la première connexion (durée fixe)',
    ];

    /** Grille du cahier des charges (prix à fixer par MUSS Digital). */
    public const SPEC_DEFAULTS = [
        ['name' => '1 heure',  'minutes' => 60,    'mode' => 'consumed'],
        ['name' => '3 heures', 'minutes' => 180,   'mode' => 'consumed'],
        ['name' => 'Journée',  'minutes' => 1440,  'mode' => 'fixed'],
        ['name' => 'Semaine',  'minutes' => 10080, 'mode' => 'fixed'],
        ['name' => 'Mois',     'minutes' => 43200, 'mode' => 'fixed'],
    ];

    public static function forSite(?int $siteId, bool $portalOnly = false): array
    {
        $sql = 'SELECT p.*, (SELECT COUNT(*) FROM tickets t WHERE t.plan_id = p.id) AS sold_count FROM plans p WHERE '
            . ($siteId === null ? 'p.site_id IS NULL' : 'p.site_id = ?')
            . ($portalOnly ? ' AND p.sold_on_portal = 1' : '')
            . ' ORDER BY p.sort_order, p.duration_minutes';
        return Db::all($sql, $siteId === null ? [] : [$siteId]);
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM plans WHERE id = ?', [$id]);
    }

    /**
     * Valide et normalise les champs d'un forfait.
     * @return array{0: array, 1: array<string,string>} [données, erreurs]
     */
    public static function validate(array $in, ?int $siteId, ?int $ignoreId = null): array
    {
        $e = [];
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 30) {
            $e['name'] = 'Nom obligatoire, 30 caractères maximum.';
        } else {
            $dup = Db::value(
                'SELECT id FROM plans WHERE name = ? AND ' . ($siteId === null ? 'site_id IS NULL' : 'site_id = ?') . ' AND id <> ?',
                $siteId === null ? [$name, $ignoreId ?? 0] : [$name, $siteId, $ignoreId ?? 0]
            );
            if ($dup) {
                $e['name'] = 'Un forfait porte déjà ce nom.';
            }
        }
        $price = (int) ($in['price'] ?? 0);
        if ($price <= 0) {
            $e['price'] = 'Le prix doit être supérieur à 0.';
        }
        $value = (int) ($in['duration_value'] ?? 0);
        $unit = $in['duration_unit'] ?? 'hours';
        $multiplier = ['minutes' => 1, 'hours' => 60, 'days' => 1440][$unit] ?? 0;
        $minutes = $value * $multiplier;
        if ($minutes <= 0) {
            $e['duration'] = 'Durée obligatoire.';
        }
        $mode = $in['count_mode'] ?? '';
        if (!isset(self::COUNT_MODES[$mode])) {
            $e['count_mode'] = 'Choisissez un mode de décompte.';
        }
        $useWithin = (int) ($in['use_within_days'] ?? 30);
        if ($useWithin < 1 || $useWithin > 3650) {
            $e['use_within_days'] = 'Entre 1 et 3650 jours.';
        }
        $devices = (int) ($in['devices'] ?? 1);
        if ($devices < 1 || $devices > 10) {
            $e['devices'] = 'Entre 1 et 10 appareils.';
        }
        $allDay = !empty($in['all_day']);
        $hs = $allDay ? null : (($in['hours_start'] ?? '') ?: null);
        $he = $allDay ? null : (($in['hours_end'] ?? '') ?: null);
        if (!$allDay && (!$hs || !$he || !preg_match('/^\d{2}:\d{2}$/', $hs) || !preg_match('/^\d{2}:\d{2}$/', $he) || $hs >= $he)) {
            $e['hours'] = 'Plage horaire invalide (début avant fin, même journée).';
        }
        $limit = !empty($in['limit_enabled']);
        $nullable = static fn($v) => ($v === '' || $v === null || (int) $v <= 0) ? null : (int) $v;

        return [[
            'name' => $name,
            'price' => $price,
            'duration_minutes' => $minutes,
            'count_mode' => $mode,
            'use_within_days' => $useWithin,
            'devices' => $devices,
            'hours_start' => $hs,
            'hours_end' => $he,
            'rate_down_kbps' => $limit ? $nullable($in['rate_down_kbps'] ?? null) : null,
            'rate_up_kbps' => $limit ? $nullable($in['rate_up_kbps'] ?? null) : null,
            'volume_mb' => $limit ? $nullable($in['volume_mb'] ?? null) : null,
            'sold_on_portal' => !empty($in['sold_on_portal']) ? 1 : 0,
            'sort_order' => (int) ($in['sort_order'] ?? 0),
        ], $e];
    }

    public static function save(?int $siteId, array $d, ?int $id = null): array
    {
        $cols = ['name', 'price', 'duration_minutes', 'count_mode', 'use_within_days', 'devices', 'hours_start', 'hours_end',
                 'rate_down_kbps', 'rate_up_kbps', 'volume_mb', 'sold_on_portal', 'sort_order'];
        $values = array_map(static fn($c) => $d[$c], $cols);
        return Db::transaction(function () use ($siteId, $cols, $values, $id) {
            if ($id === null) {
                $id = Db::insert(
                    'INSERT INTO plans (site_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')',
                    array_merge([$siteId], $values)
                );
            } else {
                Db::run('UPDATE plans SET ' . implode(' = ?, ', $cols) . ' = ? WHERE id = ?', array_merge($values, [$id]));
            }
            $plan = self::find($id);
            RadiusSync::syncPlan($plan);
            return $plan;
        });
    }

    /** Un forfait vendu ne se supprime pas : on le masque. */
    public static function delete(array $plan): string
    {
        $used = Db::value('SELECT 1 FROM tickets WHERE plan_id = ? UNION SELECT 1 FROM payments WHERE plan_id = ? LIMIT 1', [$plan['id'], $plan['id']]);
        if ($used) {
            Db::run('UPDATE plans SET sold_on_portal = 0 WHERE id = ?', [$plan['id']]);
            return 'hidden';
        }
        Db::transaction(function () use ($plan) {
            if ($plan['radius_group']) {
                Db::run('DELETE FROM radgroupcheck WHERE groupname = ?', [$plan['radius_group']]);
                Db::run('DELETE FROM radgroupreply WHERE groupname = ?', [$plan['radius_group']]);
            }
            Db::run('DELETE FROM plans WHERE id = ?', [$plan['id']]);
        });
        return 'deleted';
    }

    /** Copie la grille par défaut dans un nouveau site. */
    public static function copyDefaultsToSite(int $siteId): void
    {
        foreach (self::forSite(null) as $p) {
            unset($p['id'], $p['site_id'], $p['radius_group'], $p['created_at'], $p['updated_at'], $p['sold_count']);
            self::save($siteId, $p);
        }
    }

    public static function durationParts(int $minutes): array
    {
        if ($minutes % 1440 === 0) {
            return [$minutes / 1440, 'days'];
        }
        if ($minutes % 60 === 0) {
            return [$minutes / 60, 'hours'];
        }
        return [$minutes, 'minutes'];
    }
}
