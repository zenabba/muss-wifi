<?php
declare(strict_types=1);

namespace App\Domain;

use App\Core\Db;

/**
 * Règles métier modifiables depuis l'espace SuperAdmin (écran « Règles et réglages »).
 * Chaque règle a une valeur par défaut (celle du cahier des charges), une valeur globale
 * optionnelle (site_id = 0) et une valeur par site optionnelle. Le site l'emporte.
 *
 * Pour ajouter une règle : ajoutez-la dans DEFINITIONS, elle apparaît automatiquement à l'écran.
 */
final class Settings
{
    /** type: int | bool | string | time | text | list (liste de chaînes, une par ligne) */
    public const DEFINITIONS = [
        // --- Horaires et temps
        'open_24h'                 => ['group' => 'Horaires et temps', 'type' => 'bool',   'default' => false, 'label' => 'Wi-Fi ouvert 24 h/24'],
        'opening_start'            => ['group' => 'Horaires et temps', 'type' => 'time',   'default' => '06:00', 'label' => 'Ouverture du Wi-Fi'],
        'opening_end'              => ['group' => 'Horaires et temps', 'type' => 'time',   'default' => '23:00', 'label' => 'Fermeture du Wi-Fi', 'help' => 'Les sessions sont coupées à cette heure (sauf tickets 24 h/24).'],
        'idle_timeout_minutes'     => ['group' => 'Horaires et temps', 'type' => 'int',    'default' => 15, 'label' => 'Déconnexion si inactif (min)', 'help' => 'Valeur à reporter dans pfSense (Idle timeout).'],
        'default_use_within_days'  => ['group' => 'Horaires et temps', 'type' => 'int',    'default' => 30, 'label' => 'Délai d\'utilisation par défaut d\'un nouveau forfait (jours)'],
        'late_purchase_hour'       => ['group' => 'Horaires et temps', 'type' => 'time',   'default' => '20:00', 'label' => 'Avertir avant l\'achat d\'un forfait à durée fixe après', 'help' => 'Le portail prévient que la durée court pendant la fermeture.'],

        // --- Portail
        'portal_title'             => ['group' => 'Portail', 'type' => 'string', 'default' => 'Wi-Fi MUSS', 'label' => 'Titre du portail'],
        'whatsapp_numbers'         => ['group' => 'Portail', 'type' => 'list',   'default' => ['+237655669575', '+237699966619'], 'label' => 'Numéros d\'aide WhatsApp (un par ligne)'],
        'redirect_url'             => ['group' => 'Portail', 'type' => 'string', 'default' => 'https://muss.digital/', 'label' => 'Page ouverte après connexion', 'help' => 'Information : se règle aussi dans pfSense.'],
        'sell_orange'              => ['group' => 'Portail', 'type' => 'bool',   'default' => true, 'label' => 'Vente par Orange Money'],
        'sell_mtn'                 => ['group' => 'Portail', 'type' => 'bool',   'default' => true, 'label' => 'Vente par MTN Mobile Money'],
        'code_max_failures'        => ['group' => 'Portail', 'type' => 'int',    'default' => 5, 'label' => 'Codes faux avant blocage de l\'appareil'],
        'code_lock_minutes'        => ['group' => 'Portail', 'type' => 'int',    'default' => 10, 'label' => 'Durée du blocage de l\'appareil (min)'],

        // --- Paiement
        'payment_wait_minutes'     => ['group' => 'Paiement', 'type' => 'int', 'default' => 5,  'label' => 'Minuteur de l\'écran d\'attente (min)'],
        'payment_recheck_minutes'  => ['group' => 'Paiement', 'type' => 'int', 'default' => 2,  'label' => 'Relancer l\'opérateur après (min)'],
        'payment_expire_minutes'   => ['group' => 'Paiement', 'type' => 'int', 'default' => 10, 'label' => 'Paiement expiré après (min)'],
        'payment_review_minutes'   => ['group' => 'Paiement', 'type' => 'int', 'default' => 20, 'label' => 'Envoyer dans « Paiements à vérifier » après (min)'],
        'refund_only_unused'       => ['group' => 'Paiement', 'type' => 'bool','default' => true, 'label' => 'Rembourser seulement les tickets jamais utilisés'],

        // --- SMS
        'sms_template'             => ['group' => 'SMS', 'type' => 'text', 'default' => 'Wi-Fi MUSS : votre code {code}, forfait {plan}, a utiliser avant le {date}.', 'label' => 'Texte du SMS', 'help' => 'Variables : {code} {plan} {date}. Sans accents pour rester dans 1 SMS.'],
        'sms_max_retries'          => ['group' => 'SMS', 'type' => 'int',  'default' => 2,   'label' => 'Nouvelles tentatives après un échec'],
        'sms_balance_alert'        => ['group' => 'SMS', 'type' => 'int',  'default' => 100, 'label' => 'Alerte si le solde SMS passe sous'],

        // --- Tickets
        'unlimited_max_devices'    => ['group' => 'Tickets', 'type' => 'int',  'default' => 5,  'label' => 'Appareils max. d\'un ticket illimité'],
        'staff_max_devices'        => ['group' => 'Tickets', 'type' => 'int',  'default' => 3,  'label' => 'Appareils max. d\'un accès personnel'],
        'ticket_valid_all_sites'   => ['group' => 'Tickets', 'type' => 'bool', 'default' => false, 'label' => 'Un ticket vendu fonctionne sur tous les sites', 'help' => 'Par défaut : seulement sur le site d\'achat.'],
        'printed_tickets_enabled'  => ['group' => 'Tickets', 'type' => 'bool', 'default' => false, 'label' => 'Tickets imprimés (V2)', 'help' => 'Bloqué en V1.'],

        // --- Sécurité et surveillance
        'admin_lockout_failures'   => ['group' => 'Sécurité', 'type' => 'int', 'default' => 5,  'label' => 'Échecs de connexion admin avant blocage'],
        'admin_lockout_minutes'    => ['group' => 'Sécurité', 'type' => 'int', 'default' => 15, 'label' => 'Durée du blocage admin (min)'],
        'ticket_search_per_hour'   => ['group' => 'Sécurité', 'type' => 'int', 'default' => 20, 'label' => 'Recherches par numéro par heure et par admin'],
        'router_offline_minutes'   => ['group' => 'Sécurité', 'type' => 'int', 'default' => 5,  'label' => 'Alerte « Routeur hors ligne » après (min)'],
        'stale_session_minutes'    => ['group' => 'Sécurité', 'type' => 'int', 'default' => 15, 'label' => 'Fermer une session sans nouvelles après (min)'],

        // --- Droits des admins par bloc (écran Réseau et routeurs)
        'admin_can_hours'          => ['group' => 'Droits des admins', 'type' => 'bool', 'default' => true,  'label' => 'Les admins peuvent modifier : Horaires et temps'],
        'admin_can_bandwidth'      => ['group' => 'Droits des admins', 'type' => 'bool', 'default' => true,  'label' => 'Les admins peuvent modifier : Bande passante'],
        'admin_can_devices'        => ['group' => 'Droits des admins', 'type' => 'bool', 'default' => true,  'label' => 'Les admins peuvent modifier : Appareils et accès'],
        'admin_can_portal'         => ['group' => 'Droits des admins', 'type' => 'bool', 'default' => false, 'label' => 'Les admins peuvent modifier : Portail et paiement'],
        'admin_can_router'         => ['group' => 'Droits des admins', 'type' => 'bool', 'default' => true,  'label' => 'Les admins peuvent modifier : Routeur'],

        // --- Réseau (valeurs informatives ou appliquées par RADIUS)
        'total_bandwidth_mbps'     => ['group' => 'Bande passante', 'type' => 'int', 'default' => 0, 'label' => 'Débit total de la connexion (Mb/s, 0 = inconnu)'],
        'default_rate_down_kbps'   => ['group' => 'Bande passante', 'type' => 'int', 'default' => 0, 'label' => 'Débit max. par client si le forfait n\'en a pas (kbit/s, 0 = non limité)'],
        'default_rate_up_kbps'     => ['group' => 'Bande passante', 'type' => 'int', 'default' => 0, 'label' => 'Débit montant max. par client par défaut (kbit/s, 0 = non limité)'],
    ];

    /** Règles qui changent les attributs RADIUS : leur modification relance la synchronisation. */
    public const RADIUS_KEYS = ['open_24h', 'opening_start', 'opening_end', 'default_rate_down_kbps', 'default_rate_up_kbps', 'ticket_valid_all_sites'];

    private static array $cache = [];

    public static function get(string $key, ?int $siteId = null): mixed
    {
        $def = self::DEFINITIONS[$key] ?? throw new \InvalidArgumentException("Règle inconnue : $key");
        $cacheKey = ($siteId ?? 0) . ':' . $key;
        if (array_key_exists($cacheKey, self::$cache)) {
            return self::$cache[$cacheKey];
        }
        $rows = Db::all('SELECT site_id, value FROM settings WHERE `key` = ? AND site_id IN (0, ?)', [$key, $siteId ?? 0]);
        $byScope = [];
        foreach ($rows as $r) {
            $byScope[(int) $r['site_id']] = json_decode($r['value'], true);
        }
        $value = $def['default'];
        if (array_key_exists(0, $byScope)) {
            $value = $byScope[0];
        }
        if ($siteId && array_key_exists($siteId, $byScope)) {
            $value = $byScope[$siteId];
        }
        return self::$cache[$cacheKey] = self::cast($def['type'], $value);
    }

    /** Valeur explicitement enregistrée pour ce périmètre (null = hérite). */
    public static function stored(string $key, int $siteId): mixed
    {
        $v = Db::value('SELECT value FROM settings WHERE `key` = ? AND site_id = ?', [$key, $siteId]);
        return $v === null ? null : json_decode($v, true);
    }

    public static function set(string $key, mixed $value, int $siteId = 0, ?int $adminId = null): void
    {
        $def = self::DEFINITIONS[$key] ?? throw new \InvalidArgumentException("Règle inconnue : $key");
        $value = self::cast($def['type'], $value);
        Db::run(
            'INSERT INTO settings (site_id, `key`, value, updated_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)',
            [$siteId, $key, json_encode($value, JSON_UNESCAPED_UNICODE), $adminId]
        );
        self::$cache = [];
    }

    public static function reset(string $key, int $siteId): void
    {
        Db::run('DELETE FROM settings WHERE `key` = ? AND site_id = ?', [$key, $siteId]);
        self::$cache = [];
    }

    public static function cast(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int' => max(0, (int) $value),
            'bool' => in_array($value, [true, 1, '1', 'on', 'true', 'yes'], true),
            'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value) ? (string) $value : throw new \InvalidArgumentException('Heure invalide (HH:MM)'),
            'list' => array_values(array_filter(array_map('trim', is_array($value) ? $value : preg_split('/\R/', (string) $value)), 'strlen')),
            default => trim((string) $value),
        };
    }

    public static function groups(): array
    {
        $out = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $out[$def['group']][$key] = $def;
        }
        return $out;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
