<?php
declare(strict_types=1);

/**
 * Outils en ligne de commande.
 *   php bin/console.php key:generate              Génère APP_KEY (à copier dans .env)
 *   php bin/console.php install [--dev]           Crée les tables et les données de départ (forfaits, SuperAdmin)
 *   php bin/console.php site:create <nom> <nas> [ip]
 *   php bin/console.php ticket:create <plan_id> [téléphone]   Crée un ticket à la main (étape 1 : test RADIUS)
 *   php bin/console.php admin:reset-password <email> [--2fa]   Mot de passe provisoire (et 2FA à refaire)
 *   php bin/console.php radius:resync              Réécrit toutes les lignes RADIUS (forfaits et tickets)
 *   php bin/console.php payment:test <orange|mtn> <numéro> <montant>
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Fmt;
use App\Domain\Codes;
use App\Domain\Plans;
use App\Domain\RadiusSync;
use App\Domain\Sites;
use App\Domain\Tickets;
use App\Payments\PaymentGateway;
use App\Payments\PaymentRequest;

$cmd = $argv[1] ?? 'help';
$args = array_slice($argv, 2);

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, 'Erreur : ' . $s . PHP_EOL); exit(1); }

function runSqlFile(string $file): void
{
    $sql = file_get_contents($file);
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        try {
            Db::pdo()->exec($statement);
        } catch (PDOException $e) {
            // Rejouable : on ignore « existe déjà ».
            if (!preg_match('/already exists|Duplicate (key name|foreign key)|errno: 121/i', $e->getMessage())) {
                throw $e;
            }
        }
    }
}

switch ($cmd) {
    case 'key:generate':
        out('APP_KEY=' . Crypto::generateKey());
        break;

    case 'install':
        $dev = in_array('--dev', $args, true);
        $seedOnly = in_array('--seed-only', $args, true); // tables déjà créées par deploy/install.sh (compte root)
        if ($seedOnly) {
            // rien : on passe directement aux données de départ
        } elseif ($dev) {
            out('→ Tables FreeRADIUS (copie de développement)');
            runSqlFile(BASE_PATH . '/database/radius-dev.sql');
        } elseif (!Db::value("SHOW TABLES LIKE 'radcheck'")) {
            fail('Tables FreeRADIUS absentes. Importez d\'abord le schéma de FreeRADIUS (voir deploy/install.sh) ou utilisez --dev.');
        }
        if (!$seedOnly) {
            out('→ Tables métier');
            runSqlFile(BASE_PATH . '/database/schema.sql');
        }

        if (!Db::value('SELECT COUNT(*) FROM plans WHERE site_id IS NULL')) {
            out('→ Forfaits par défaut (prix provisoires à 100 F : à corriger dans l\'interface)');
            foreach (Plans::SPEC_DEFAULTS as $i => $p) {
                Plans::save(null, [
                    'name' => $p['name'], 'price' => 100, 'duration_minutes' => $p['minutes'], 'count_mode' => $p['mode'],
                    'use_within_days' => 30, 'devices' => 1, 'hours_start' => null, 'hours_end' => null,
                    'rate_down_kbps' => null, 'rate_up_kbps' => null, 'volume_mb' => null, 'sold_on_portal' => 1, 'sort_order' => $i + 1,
                ]);
            }
        }
        $email = strtolower((string) Config::get('SUPERADMIN_EMAIL'));
        if ($email !== '' && !Db::value('SELECT id FROM admins WHERE email = ?', [$email])) {
            $password = Crypto::randomString(16, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
            Db::insert("INSERT INTO admins (name, email, role, password_hash) VALUES (?, ?, 'superadmin', ?)",
                [Config::get('SUPERADMIN_NAME', 'SuperAdmin'), $email, password_hash($password, PASSWORD_DEFAULT)]);
            out("→ SuperAdmin créé : $email");
            out("  Mot de passe provisoire : $password   (à changer après la 1re connexion ; la 2FA sera demandée)");
        } elseif ($email === '') {
            out('  (SUPERADMIN_EMAIL vide dans .env : aucun SuperAdmin créé)');
        }
        out('Installation terminée.');
        break;

    case 'site:create':
        [$name, $nas, $ip] = array_pad($args, 3, null);
        if (!$name || !$nas) {
            fail('usage : site:create <nom> <nas_identifier> [adresse_tailscale]');
        }
        $site = Sites::create($name, '', $nas, $ip);
        out("Site #{$site['id']} créé. Secret RADIUS : " . Crypto::decrypt($site['radius_secret']));
        break;

    case 'ticket:create':
        $plan = Plans::find((int) ($args[0] ?? 0)) ?? fail('Forfait introuvable (utilisez l\'id d\'un forfait de site).');
        if ($plan['site_id'] === null) {
            fail('Choisissez un forfait de site, pas de la grille par défaut.');
        }
        // Ticket de test : un faux paiement « payé » sert d'ancre (ne compte pas comme une vente réelle : opérateur de test).
        $code = Codes::generate('sold');
        $id = Db::insert(
            "INSERT INTO tickets (site_id, code, type, plan_id, price, duration_minutes, count_mode, devices, phone, status, issued_at, use_before)
             VALUES (?, ?, 'sold', ?, 0, ?, ?, ?, ?, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ? DAY)",
            [$plan['site_id'], $code, $plan['id'], $plan['duration_minutes'], $plan['count_mode'], $plan['devices'], $args[1] ?? null, $plan['use_within_days']]
        );
        RadiusSync::syncTicket(Tickets::find($id));
        out('Ticket créé : ' . Codes::format($code) . "  (identifiant et mot de passe RADIUS : $code)");
        break;

    case 'admin:reset-password':
        // Mot de passe oublié / perdu : nouveau mot de passe provisoire, déblocage, et 2FA à reconfigurer si --2fa.
        $email = strtolower(trim($args[0] ?? ''));
        $admin = Db::one('SELECT id, name FROM admins WHERE email = ?', [$email]) ?? fail("Aucun admin avec l'e-mail « $email ».");
        $temp = Crypto::randomString(14, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
        Db::run('UPDATE admins SET password_hash = ?, failed_logins = 0, locked_until = NULL, active = 1 WHERE id = ?',
            [password_hash($temp, PASSWORD_DEFAULT), $admin['id']]);
        if (in_array('--2fa', $args, true)) {
            Db::run('UPDATE admins SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?', [$admin['id']]);
        }
        \App\Core\ActivityLogger::system('Admins', "Mot de passe de {$admin['name']} réinitialisé depuis le serveur"
            . (in_array('--2fa', $args, true) ? ' (2FA à reconfigurer)' : ''), $email);
        out("Nouveau mot de passe provisoire pour $email : $temp");
        break;

    case 'radius:resync':
        foreach (Sites::all() as $s) {
            RadiusSync::syncNas($s);
            RadiusSync::syncSite((int) $s['id']);
        }
        $n = 0;
        foreach (Db::all('SELECT * FROM tickets') as $t) {
            RadiusSync::syncTicket($t);
            $n++;
        }
        out("RADIUS resynchronisé ($n tickets).");
        break;

    case 'payment:test':
        [$op, $phone, $amount] = array_pad($args, 3, null);
        $provider = PaymentGateway::provider((string) $op);
        $req = new PaymentRequest('TEST' . time(), (int) $amount, '237' . substr(preg_replace('/\D/', '', (string) $phone), -9), 'Test MUSS', rtrim((string) Config::get('APP_URL'), '/') . '/api/payments/callback/' . $op);
        $r = $provider->initiate($req);
        out('initiate : ' . ($r->accepted ? 'accepté, réf. ' . $r->operatorReference : 'refusé (' . $r->failureReason . ') ' . $r->message));
        foreach ($r->exchanges as $x) {
            out("--- {$x->kind} HTTP {$x->httpStatus}\n{$x->request}\n>>> {$x->response}");
        }
        break;

    default:
        out(file_get_contents(__FILE__, false, null, 0, 900));
}
