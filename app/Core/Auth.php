<?php
declare(strict_types=1);

namespace App\Core;

use App\Domain\Settings;

/**
 * Authentification (e-mail + mot de passe + TOTP) et autorisation.
 * Toute lecture ou écriture d'une donnée de site passe par Auth::siteId() ou Auth::requireSite().
 */
final class Auth
{
    public const PERMISSIONS = [
        'print_tickets'   => 'Créer des tickets à imprimer',
        'edit_plans'      => 'Modifier les forfaits (durée et prix)',
        'disconnect'      => 'Déconnecter ou bloquer des clients',
        'add_time'        => 'Ajouter du temps à un client',
        'view_sales'      => 'Voir les ventes du site',
        'export_reports'  => 'Exporter les rapports',
    ];

    public const DEFAULT_PERMISSIONS = [
        'print_tickets' => false,
        'edit_plans' => true,
        'disconnect' => true,
        'add_time' => true,
        'view_sales' => true,
        'export_reports' => false,
    ];

    private static ?array $admin = null;
    private static bool $loaded = false;

    public static function user(): ?array
    {
        if (!self::$loaded) {
            self::$loaded = true;
            $id = Session::get('admin_id');
            if ($id && Session::get('2fa_ok') === true) {
                $row = Db::one('SELECT * FROM admins WHERE id = ? AND active = 1', [$id]);
                self::$admin = $row ?: null;
                if (!$row) {
                    Session::destroy();
                }
            }
        }
        return self::$admin;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int) self::user()['id'] : null;
    }

    public static function label(): string
    {
        $u = self::user();
        if (!$u) {
            return 'Système';
        }
        return $u['role'] === 'superadmin' ? 'SuperAdmin' : $u['name'];
    }

    public static function isSuper(): bool
    {
        return (self::user()['role'] ?? null) === 'superadmin';
    }

    public static function can(string $permission): bool
    {
        if (self::isSuper()) {
            return true;
        }
        $perms = json_decode(self::user()['permissions'] ?? '[]', true) ?: [];
        return (bool) ($perms[$permission] ?? self::DEFAULT_PERMISSIONS[$permission] ?? false);
    }

    /** @return int[] */
    public static function siteIds(): array
    {
        if (self::isSuper()) {
            return array_map('intval', array_column(Db::all('SELECT id FROM sites ORDER BY id'), 'id'));
        }
        $id = self::id();
        if ($id === null) {
            return [];
        }
        return array_map('intval', array_column(Db::all('SELECT site_id FROM admin_sites WHERE admin_id = ? ORDER BY site_id', [$id]), 'site_id'));
    }

    /** Site courant de l'espace admin, toujours parmi les sites autorisés. */
    public static function siteId(): int
    {
        $allowed = self::siteIds();
        if ($allowed === []) {
            Response::abort(403, 'Aucun site ne vous est attribué. Demandez au SuperAdmin de vous attribuer un site.');
        }
        $current = (int) Session::get('site_id', 0);
        if (!in_array($current, $allowed, true)) {
            $current = $allowed[0];
            Session::set('site_id', $current);
        }
        return $current;
    }

    public static function requireSite(int $siteId): void
    {
        if (!in_array($siteId, self::siteIds(), true)) {
            Response::abort(404, 'Introuvable');
        }
    }

    // ---- Connexion ---------------------------------------------------------

    /** @return array{ok:bool, error?:string, admin_id?:int} */
    public static function attemptPassword(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $ipBucket = 'login-ip:' . Request::ip();
        if (RateLimiter::tooMany($ipBucket, 30, 900)) {
            return ['ok' => false, 'error' => 'Trop d\'essais depuis cette adresse. Réessayez plus tard.'];
        }
        RateLimiter::hit($ipBucket);

        $admin = Db::one('SELECT * FROM admins WHERE email = ?', [$email]);
        $generic = 'E-mail ou mot de passe incorrect.';
        if (!$admin) {
            password_verify($password, '$2y$10$ZPNAO2re5/XXEc5TGqzPC.iZMsTKHHhxm9s7rdzD4NNbYRC6Jbjna'); // temps constant
            return ['ok' => false, 'error' => $generic];
        }
        if (!$admin['active']) {
            return ['ok' => false, 'error' => 'Ce compte est désactivé.'];
        }
        if ($admin['locked_until'] !== null && strtotime($admin['locked_until'] . ' UTC') > time()) {
            return ['ok' => false, 'error' => 'Compte bloqué temporairement après plusieurs échecs. Réessayez plus tard.'];
        }
        if (!password_verify($password, $admin['password_hash'])) {
            $max = (int) Settings::get('admin_lockout_failures');
            $minutes = (int) Settings::get('admin_lockout_minutes');
            $fails = (int) $admin['failed_logins'] + 1;
            if ($fails >= $max) {
                Db::run('UPDATE admins SET failed_logins = 0, locked_until = UTC_TIMESTAMP() + INTERVAL ? MINUTE WHERE id = ?', [$minutes, $admin['id']]);
                ActivityLogger::system('Connexion', "Compte {$admin['email']} bloqué $minutes min après $max échecs");
            } else {
                Db::run('UPDATE admins SET failed_logins = ? WHERE id = ?', [$fails, $admin['id']]);
            }
            return ['ok' => false, 'error' => $generic];
        }
        if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
            Db::run('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $admin['id']]);
        }
        Session::regenerate();
        Session::set('admin_id', (int) $admin['id']);
        Session::set('2fa_ok', false);
        return ['ok' => true, 'admin_id' => (int) $admin['id']];
    }

    public static function pendingAdmin(): ?array
    {
        $id = Session::get('admin_id');
        return $id ? Db::one('SELECT * FROM admins WHERE id = ? AND active = 1', [$id]) : null;
    }

    public static function completeSecondFactor(array $admin): void
    {
        Db::run('UPDATE admins SET failed_logins = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$admin['id']]);
        Session::regenerate();
        Session::set('2fa_ok', true);
        self::$loaded = false;
        ActivityLogger::log('Connexion', 'S\'est connecté à l\'espace ' . ($admin['role'] === 'superadmin' ? 'SuperAdmin' : 'admin'), null, null);
    }

    public static function logout(): void
    {
        Session::destroy();
        self::$admin = null;
    }
}
