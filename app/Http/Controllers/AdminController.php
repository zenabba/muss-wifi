<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\ActivityLogger;
use App\Core\Auth;
use App\Core\Db;
use App\Core\Fmt;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Domain\Codes;
use App\Domain\Plans;
use App\Domain\RadiusSync;
use App\Domain\Settings;
use App\Domain\Sites;
use App\Domain\Stats;
use App\Domain\Tickets;
use App\Payments\PaymentService;
use App\RouterControl\Router;
use App\Sms\SmsService;

/** Espace admin d'un site. Chaque lecture/écriture est limitée au site courant de l'admin. */
final class AdminController
{
    private function site(): array
    {
        return Sites::find(Auth::siteId());
    }

    /** Ticket du site courant, sinon 404 (pas d'accès en changeant l'identifiant). */
    private function ticket(int $id): array
    {
        $t = Tickets::find($id);
        if (!$t || (int) $t['site_id'] !== Auth::siteId()) {
            Response::abort(404, 'Ticket introuvable');
        }
        return $t;
    }

    /** Session radacct ouverte sur le routeur du site courant. */
    private function session(int $id): array
    {
        $site = $this->site();
        $s = Db::one('SELECT * FROM radacct WHERE radacctid = ? AND nasipaddress = ?', [$id, $site['router_ip'] ?? '']);
        if (!$s) {
            Response::abort(404, 'Session introuvable');
        }
        return $s;
    }

    // ---- Tableau de bord ---------------------------------------------------------

    public function dashboard(): void
    {
        $site = $this->site();
        $today = Stats::localDayStartUtc();
        $sales = Stats::salesSince([(int) $site['id']], $today);
        View::render('admin/dashboard', [
            'area' => 'admin', 'page' => 'dashboard', 'title' => 'Tableau de bord',
            'site' => $site,
            'online' => Stats::onlineCount($site),
            'sales' => $sales,
            'byPlan' => Stats::salesByPlan((int) $site['id'], $today),
            'sessions' => array_slice(Stats::activeSessions($site, 8), 0, 8),
            'curve' => Stats::onlineCurve((int) $site['id']),
            'bandwidth' => Db::value('SELECT bandwidth_bps FROM stats_snapshots WHERE site_id = ? ORDER BY taken_at DESC LIMIT 1', [$site['id']]),
            'alerts' => Db::all('SELECT * FROM alerts WHERE resolved_at IS NULL AND (site_id = ? OR site_id IS NULL) ORDER BY id DESC LIMIT 5', [$site['id']]),
        ], 'layouts/app');
    }

    public function live(): void
    {
        $site = $this->site();
        $sales = Stats::salesSince([(int) $site['id']], Stats::localDayStartUtc());
        Response::json([
            'online' => Stats::onlineCount($site),
            'sales' => Fmt::money($sales['amount']),
            'tickets' => (int) $sales['n'],
        ]);
    }

    public function switchSite(): void
    {
        $id = Request::int('site_id');
        Auth::requireSite($id);
        Session::set('site_id', $id);
        Response::back('/admin');
    }

    // ---- Utilisateurs connectés --------------------------------------------------------

    public function sessions(): void
    {
        $site = $this->site();
        $sessions = Stats::activeSessions($site);
        $selected = null;
        $selId = Request::int('id');
        foreach ($sessions as $s) {
            if ((int) $s['radacctid'] === $selId) {
                $selected = $s;
            }
        }
        $selected ??= $sessions[0] ?? null;
        $ticket = $selected && $selected['ticket_id'] ? Tickets::find((int) $selected['ticket_id']) : null;
        View::render('admin/sessions', [
            'area' => 'admin', 'page' => 'sessions', 'title' => 'Utilisateurs connectés',
            'site' => $site, 'sessions' => $sessions, 'selected' => $selected, 'ticket' => $ticket,
            'staffCount' => count(array_filter($sessions, static fn($s) => $s['type'] === 'staff')),
            'siteId' => (int) $site['id'],
        ], 'layouts/app');
    }

    public function disconnect(string $id): void
    {
        $s = $this->session((int) $id);
        $r = Router::control()->disconnect($this->site(), $s['username'], $s['callingstationid'] ?: null);
        ActivityLogger::log('Clients', 'A déconnecté ' . Codes::format($s['username']), $s['username'], Auth::siteId());
        Session::flash($r->ok ? 'success' : 'error', $r->ok ? 'Appareil déconnecté. Le ticket reste valable.' : 'Déconnexion impossible : ' . $r->message);
        Response::back('/admin/sessions');
    }

    public function block(string $id): void
    {
        $s = $this->session((int) $id);
        $mac = strtolower(str_replace('-', ':', $s['callingstationid']));
        if (!preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac)) {
            Session::flash('error', 'Adresse MAC inconnue pour cet appareil.');
            Response::back('/admin/sessions');
        }
        Db::run('INSERT IGNORE INTO blocked_devices (site_id, mac, reason, admin_id) VALUES (?, ?, ?, ?)',
            [Auth::siteId(), $mac, Request::str('reason') ?: 'Bloqué depuis Utilisateurs connectés', Auth::id()]);
        $control = Router::control();
        $r = $control->blockMac($this->site(), $mac);
        $control->disconnect($this->site(), $s['username'], $mac);
        ActivityLogger::log('Clients', "A bloqué l'appareil $mac (" . Codes::format($s['username']) . ')', $mac, Auth::siteId());
        Session::flash($r->ok ? 'success' : 'error', $r->ok ? 'Appareil bloqué.' : 'Enregistré, mais le routeur n\'a pas confirmé : ' . $r->message);
        Response::back('/admin/sessions');
    }

    public function unblock(string $id): void
    {
        $b = Db::one('SELECT * FROM blocked_devices WHERE id = ? AND site_id = ?', [(int) $id, Auth::siteId()]) ?? Response::abort(404);
        Router::control()->unblockMac($this->site(), $b['mac']);
        Db::run('DELETE FROM blocked_devices WHERE id = ?', [$b['id']]);
        ActivityLogger::log('Clients', "A débloqué l'appareil {$b['mac']}", $b['mac'], Auth::siteId());
        Session::flash('success', 'Appareil débloqué.');
        Response::back('/admin/network');
    }

    public function addTime(string $id): void
    {
        $s = $this->session((int) $id);
        $minutes = ['30' => 30, '60' => 60, '1440' => 1440][Request::str('minutes')] ?? null;
        $t = Tickets::findByCode($s['username']);
        if ($minutes === null || !$t || (int) $t['site_id'] !== Auth::siteId()) {
            Response::abort(422, 'Demande invalide');
        }
        try {
            Tickets::addTime($t, $minutes);
        } catch (\DomainException $e) {
            Session::flash('error', $e->getMessage());
            Response::back('/admin/sessions');
        }
        ActivityLogger::log('Clients', 'A ajouté ' . Fmt::duration($minutes * 60) . ' à ' . Codes::format($t['code']), $t['code'], Auth::siteId());
        Session::flash('success', 'Temps ajouté. Il est pris en compte à la prochaine vérification du routeur (moins d\'une minute).');
        Response::back('/admin/sessions');
    }

    public function limitRate(string $id): void
    {
        $s = $this->session((int) $id);
        $t = Tickets::findByCode($s['username']);
        if (!$t || (int) $t['site_id'] !== Auth::siteId()) {
            Response::abort(404);
        }
        $down = Request::bool('enabled') ? max(0, Request::int('rate_down_kbps')) ?: null : null;
        $up = Request::bool('enabled') ? max(0, Request::int('rate_up_kbps')) ?: null : null;
        Db::run('UPDATE tickets SET rate_down_kbps = ?, rate_up_kbps = ? WHERE id = ?', [$down, $up, $t['id']]);
        RadiusSync::syncTicket(Tickets::find((int) $t['id']));
        // pfSense n'applique un nouveau débit qu'à la connexion : on déconnecte, l'appareil se reconnecte avec son code.
        Router::control()->disconnect($this->site(), $s['username'], $s['callingstationid'] ?: null);
        ActivityLogger::log('Clients', 'A ' . ($down ? "limité le débit de " . Codes::format($t['code']) . " à $down kbit/s" : 'retiré la limite de débit de ' . Codes::format($t['code'])), $t['code'], Auth::siteId());
        Session::flash('success', 'Débit modifié. Le client doit retaper son code pour se reconnecter.');
        Response::back('/admin/sessions');
    }

    // ---- Forfaits -------------------------------------------------------------------------

    public function plans(): void
    {
        $site = $this->site();
        $plans = Plans::forSite((int) $site['id']);
        $id = Request::str('id');
        $current = null;
        if ($id === 'new') {
            $current = ['id' => null, 'name' => '', 'price' => '', 'duration_minutes' => 60, 'count_mode' => 'consumed',
                'use_within_days' => Settings::get('default_use_within_days', (int) $site['id']), 'devices' => 1,
                'hours_start' => null, 'hours_end' => null, 'rate_down_kbps' => null, 'rate_up_kbps' => null,
                'volume_mb' => null, 'sold_on_portal' => 1, 'sort_order' => count($plans) + 1, 'sold_count' => 0];
        } else {
            foreach ($plans as $p) {
                if ((int) $p['id'] === (int) $id) {
                    $current = $p;
                }
            }
            $current ??= $plans[0] ?? null;
        }
        View::render('admin/plans', [
            'area' => 'admin', 'page' => 'plans', 'title' => 'Forfaits', 'site' => $site,
            'plans' => $plans, 'current' => $current, 'errors' => Session::get('plan_errors', []),
            'action' => View::url('/admin/plans'), 'canEdit' => Auth::can('edit_plans'), 'deleteBase' => '/admin/plans/',
        ], 'layouts/app');
        Session::forget('plan_errors');
    }

    public function savePlan(): void
    {
        $siteId = Auth::siteId();
        $id = Request::intOrNull('id');
        $old = null;
        if ($id !== null) {
            $old = Plans::find($id);
            if (!$old || (int) $old['site_id'] !== $siteId) {
                Response::abort(404);
            }
        }
        [$data, $errors] = Plans::validate($_POST, $siteId, $id);
        if ($errors) {
            Session::set('plan_errors', $errors);
            Session::flash('error', 'Corrigez les champs en rouge.');
            Response::redirect('/admin/plans?id=' . ($id ?? 'new'));
        }
        $plan = Plans::save($siteId, $data, $id);
        $what = $old === null ? 'A créé le forfait ' . $plan['name']
            : ($old['price'] != $plan['price'] ? "A changé le prix du forfait {$plan['name']} ({$old['price']} → {$plan['price']} F)" : 'A modifié le forfait ' . $plan['name']);
        ActivityLogger::log('Forfaits', $what, $plan['name'], $siteId);
        Session::flash('success', 'Forfait enregistré. Le prix et la durée changent seulement pour les nouvelles ventes.');
        Response::redirect('/admin/plans?id=' . $plan['id']);
    }

    public function deletePlan(string $id): void
    {
        $plan = Plans::find((int) $id);
        if (!$plan || (int) $plan['site_id'] !== Auth::siteId()) {
            Response::abort(404);
        }
        $r = Plans::delete($plan);
        ActivityLogger::log('Forfaits', ($r === 'hidden' ? 'A masqué' : 'A supprimé') . ' le forfait ' . $plan['name'], $plan['name'], Auth::siteId());
        Session::flash('success', $r === 'hidden' ? 'Ce forfait a déjà été vendu : il est masqué du portail (les tickets émis restent valables).' : 'Forfait supprimé.');
        Response::redirect('/admin/plans');
    }

    // ---- Tickets ------------------------------------------------------------------------------

    public function tickets(): void
    {
        $site = $this->site();
        $siteId = (int) $site['id'];
        $filter = Request::str('filter', 'all');

        // Recherche par numéro complet uniquement, 20 par heure et par admin.
        $phoneInput = Request::str('phone');
        $found = null;
        $searchError = null;
        if ($phoneInput !== '') {
            $phone = PaymentService::normalizePhone($phoneInput);
            if ($phone === null) {
                $searchError = 'Tapez le numéro complet (9 chiffres).';
            } elseif (!RateLimiter::attempt('search:' . Auth::id(), (int) Settings::get('ticket_search_per_hour', $siteId), 3600)) {
                $searchError = 'Limite de recherches atteinte pour cette heure.';
            } else {
                $found = Db::all(
                    "SELECT t.*, p.name AS plan_name, pay.operator, pay.paid_at FROM tickets t
                       LEFT JOIN plans p ON p.id = t.plan_id LEFT JOIN payments pay ON pay.id = t.payment_id
                      WHERE t.site_id = ? AND t.type = 'sold' AND t.phone = ? ORDER BY t.issued_at DESC LIMIT 20",
                    [$siteId, $phone]
                );
                ActivityLogger::log('Tickets', 'A cherché les tickets du ' . Fmt::maskPhone($phone) . ' (' . count($found) . ' trouvé(s))', null, $siteId);
            }
        }

        // Liste : paiements en attente + tickets vendus.
        $pending = in_array($filter, ['all', 'pending'], true) ? Db::all(
            "SELECT p.*, pl.name AS plan_name FROM payments p JOIN plans pl ON pl.id = p.plan_id
              WHERE p.site_id = ? AND p.status IN ('initiated','pending') ORDER BY p.created_at DESC LIMIT 50", [$siteId]) : [];
        $rows = [];
        if ($filter !== 'pending') {
            $rows = Db::all(
                "SELECT t.*, p.name AS plan_name, pay.operator, pay.status AS pay_status FROM tickets t
                   LEFT JOIN plans p ON p.id = t.plan_id LEFT JOIN payments pay ON pay.id = t.payment_id
                  WHERE t.site_id = ? AND t.type = 'sold' ORDER BY t.issued_at DESC LIMIT 300", [$siteId]);
            foreach ($rows as &$r) {
                $r['usage'] = Tickets::usage($r);
            }
            unset($r);
            if ($filter !== 'all') {
                $map = ['unused' => ['unused'], 'active' => ['active'], 'expired' => ['expired', 'exhausted']];
                $rows = array_values(array_filter($rows, static fn($r) => in_array($r['usage']['state'], $map[$filter] ?? [], true)));
            }
        }
        if ($found) {
            foreach ($found as &$f) {
                $f['usage'] = Tickets::usage($f);
            }
            unset($f);
        }
        View::render('admin/tickets', [
            'area' => 'admin', 'page' => 'tickets', 'title' => 'Tickets', 'site' => $site,
            'filter' => $filter, 'pending' => $pending, 'rows' => $rows,
            'phoneInput' => $phoneInput, 'found' => $found, 'searchError' => $searchError,
            'printEnabled' => Settings::get('printed_tickets_enabled', $siteId) && Auth::can('print_tickets'),
        ], 'layouts/app');
    }

    public function resendSms(string $id): void
    {
        $t = $this->ticket((int) $id);
        $ok = SmsService::resendTicket($t, Auth::id());
        Session::flash($ok ? 'success' : 'error', $ok ? 'SMS renvoyé au ' . Fmt::maskPhone($t['phone']) . '.' : 'Échec de l\'envoi : nouvelle tentative automatique dans 5 minutes.');
        Response::back('/admin/tickets');
    }

    public function printTicket(string $id): void
    {
        $t = $this->ticket((int) $id);
        $plan = $t['plan_id'] ? Plans::find((int) $t['plan_id']) : null;
        ActivityLogger::log('Tickets', 'A imprimé le ticket ' . Codes::format($t['code']), $t['code'], Auth::siteId());
        View::render('admin/print', ['t' => $t, 'plan' => $plan, 'site' => $this->site(),
            'validity' => $plan ? Tickets::validityText($t, $plan['name']) : ''], 'layouts/bare');
    }

    public function requestRefund(string $id): void
    {
        $t = $this->ticket((int) $id);
        if (!$t['payment_id']) {
            Response::abort(422);
        }
        $reason = trim(Request::str('reason'));
        if ($reason === '') {
            Session::flash('error', 'Indiquez le motif de la demande.');
            Response::back('/admin/tickets');
        }
        Db::run('INSERT IGNORE INTO refunds (payment_id, request_reason, requested_by) VALUES (?, ?, ?)', [$t['payment_id'], mb_substr($reason, 0, 255), Auth::id()]);
        Db::run("UPDATE payments SET review_reason = 'refund_request', reviewed_at = NULL WHERE id = ?", [$t['payment_id']]);
        ActivityLogger::log('Paiements', 'A demandé le remboursement du ticket ' . Codes::format($t['code']), $t['code'], Auth::siteId());
        Session::flash('success', 'Demande envoyée au SuperAdmin.');
        Response::back('/admin/tickets');
    }

    // ---- Ventes et paiements --------------------------------------------------------------------

    private function paymentFilters(): array
    {
        $from = Request::str('from') ?: Fmt::nowLocal('Y-m-01');
        $to = Request::str('to') ?: Fmt::nowLocal('Y-m-d');
        $tz = new \DateTimeZone(Fmt::TZ);
        $fromUtc = (new \DateTimeImmutable($from . ' 00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $toUtc = (new \DateTimeImmutable($to . ' 23:59:59', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $where = ['p.created_at BETWEEN ? AND ?'];
        $params = [$fromUtc, $toUtc];
        if (in_array(Request::str('operator'), ['orange', 'mtn'], true)) {
            $where[] = 'p.operator = ?';
            $params[] = Request::str('operator');
        }
        if (Request::str('status') !== '' && isset(array_flip(['initiated', 'pending', 'paid', 'failed', 'expired', 'refunded', 'to_verify'])[Request::str('status')])) {
            $where[] = 'p.status = ?';
            $params[] = Request::str('status');
        }
        return [$from, $to, $where, $params];
    }

    public static function paymentsQuery(array $where, array $params, int $limit = 500): array
    {
        return Db::all(
            'SELECT p.*, pl.name AS plan_name, s.name AS site_name, t.code AS ticket_code,
                    (SELECT status FROM sms_messages m WHERE m.ticket_id = p.ticket_id ORDER BY m.id DESC LIMIT 1) AS sms_status
               FROM payments p JOIN plans pl ON pl.id = p.plan_id JOIN sites s ON s.id = p.site_id
          LEFT JOIN tickets t ON t.id = p.ticket_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY p.created_at DESC LIMIT ' . $limit,
            $params
        );
    }

    public function payments(): void
    {
        [$from, $to, $where, $params] = $this->paymentFilters();
        $where[] = 'p.site_id = ?';
        $params[] = Auth::siteId();
        $rows = self::paymentsQuery($where, $params);
        $totals = ['paid' => 0, 'n' => 0, 'orange' => 0, 'mtn' => 0];
        foreach ($rows as $r) {
            if ($r['status'] === 'paid') {
                $totals['paid'] += (int) $r['amount'];
                $totals['n']++;
                $totals[$r['operator']] += (int) $r['amount'];
            }
        }
        View::render('admin/payments', [
            'area' => 'admin', 'page' => 'payments', 'title' => 'Ventes et paiements', 'site' => $this->site(),
            'rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to,
            'csvUrl' => Auth::can('export_reports') ? '/admin/payments.csv?' . http_build_query($_GET) : null, 'showSite' => false,
        ], 'layouts/app');
    }

    public function paymentsCsv(): void
    {
        [$from, $to, $where, $params] = $this->paymentFilters();
        $where[] = 'p.site_id = ?';
        $params[] = Auth::siteId();
        ActivityLogger::log('Paiements', "A exporté les paiements du $from au $to", null, Auth::siteId());
        self::csv(self::paymentsQuery($where, $params, 50000), "paiements_{$from}_{$to}.csv");
    }

    public static function csv(array $rows, string $name): never
    {
        Response::csv($name, ['Date', 'Site', 'Numéro', 'Opérateur', 'Référence opérateur', 'Forfait', 'Montant', 'État', 'Ticket', 'SMS'],
            array_map(static fn($r) => [
                Fmt::local($r['created_at']), $r['site_name'], Fmt::maskPhone($r['phone']), Fmt::operator($r['operator']),
                $r['operator_reference'], $r['plan_name'], $r['amount'], PaymentService::statusLabel($r['status']),
                $r['ticket_code'] ? Codes::format($r['ticket_code']) : '', SmsService::statusLabel($r['sms_status']),
            ], $rows));
    }

    // ---- Routeur et réseau --------------------------------------------------------------------------

    public const NETWORK_BLOCKS = [
        'hours' => ['open_24h', 'opening_start', 'opening_end', 'idle_timeout_minutes'],
        'bandwidth' => ['total_bandwidth_mbps', 'default_rate_down_kbps', 'default_rate_up_kbps'],
        'portal' => ['portal_title', 'whatsapp_numbers', 'sell_orange', 'sell_mtn'],
    ];

    public static function canEditBlock(string $block, int $siteId): bool
    {
        return Auth::isSuper() || (bool) Settings::get('admin_can_' . $block, $siteId);
    }

    public function network(): void
    {
        $site = $this->site();
        $siteId = (int) $site['id'];
        View::render('admin/network', [
            'area' => 'admin', 'page' => 'network', 'title' => 'Routeur et réseau', 'site' => $site, 'siteId' => $siteId,
            'online' => Stats::onlineCount($site),
            'blocked' => Db::all('SELECT b.*, a.name AS admin_name FROM blocked_devices b LEFT JOIN admins a ON a.id = b.admin_id WHERE b.site_id = ? ORDER BY b.created_at DESC', [$siteId]),
            'lastBackup' => Db::value("SELECT MAX(created_at) FROM activity_log WHERE site_id = ? AND action LIKE 'A sauvegardé la configuration%'", [$siteId]),
        ], 'layouts/app');
    }

    public function saveNetwork(): void
    {
        $siteId = Auth::siteId();
        $block = Request::str('block');
        if (!isset(self::NETWORK_BLOCKS[$block]) || !self::canEditBlock($block, $siteId)) {
            Response::abort(403, 'Ce bloc est géré par le SuperAdmin.');
        }
        $radius = false;
        try {
            foreach (self::NETWORK_BLOCKS[$block] as $key) {
                $type = Settings::DEFINITIONS[$key]['type'];
                $value = $type === 'bool' ? Request::bool($key) : Request::input($key, '');
                if (Settings::cast($type, $value) !== Settings::get($key, $siteId)) {
                    Settings::set($key, $value, $siteId, Auth::id());
                    $radius = $radius || in_array($key, Settings::RADIUS_KEYS, true);
                    ActivityLogger::log('Réglages', 'A modifié « ' . Settings::DEFINITIONS[$key]['label'] . ' »', $key, $siteId);
                }
            }
        } catch (\InvalidArgumentException $e) {
            Session::flash('error', $e->getMessage());
            Response::redirect('/admin/network');
        }
        if ($radius) {
            RadiusSync::syncSite($siteId);
        }
        Session::flash('success', 'Réglages enregistrés.');
        Response::redirect('/admin/network');
    }

    public function routerAction(): void
    {
        $site = $this->site();
        if (!self::canEditBlock('router', (int) $site['id'])) {
            Response::abort(403, 'Ce bloc est géré par le SuperAdmin.');
        }
        $control = Router::control();
        $action = Request::str('action');
        $r = match ($action) {
            'reboot' => $control->reboot($site),
            'disconnect_all' => Auth::can('disconnect') ? $control->disconnectAll($site) : Response::abort(403),
            'backup' => $control->backupConfig($site),
            default => Response::abort(422),
        };
        $labels = ['reboot' => 'A redémarré le routeur', 'disconnect_all' => 'A déconnecté tous les clients', 'backup' => 'A sauvegardé la configuration du routeur'];
        if ($r->ok) {
            ActivityLogger::log('Clients', $labels[$action], $site['name'], (int) $site['id']);
            if ($action === 'backup') {
                header('Content-Type: application/xml');
                header('Content-Disposition: attachment; filename="pfsense-' . preg_replace('/\W/', '', $site['nas_identifier']) . '-' . gmdate('Ymd-His') . '.xml"');
                echo $r->output;
                exit;
            }
        }
        Session::flash($r->ok ? 'success' : 'error', $r->ok ? 'Commande envoyée au routeur.' : 'Le routeur n\'a pas exécuté la commande : ' . $r->message);
        Response::redirect('/admin/network');
    }

    // ---- Paramètres du compte ---------------------------------------------------------------------------

    public function settings(): void
    {
        // Accessible même sans site (SuperAdmin juste après l'installation) : changer son mot de passe.
        View::render('admin/settings', ['area' => 'admin', 'page' => 'settings', 'title' => 'Paramètres', 'user' => Auth::user(), 'site' => Auth::siteIds() ? $this->site() : null], 'layouts/app');
    }

    public function saveProfile(): void
    {
        $name = trim(Request::str('name'));
        $phone = Request::str('phone');
        if ($name === '') {
            Session::flash('error', 'Le nom est obligatoire.');
            Response::redirect('/admin/settings');
        }
        Db::run('UPDATE admins SET name = ?, phone = ? WHERE id = ?', [mb_substr($name, 0, 80), $phone !== '' ? PaymentService::normalizePhone($phone) : null, Auth::id()]);
        ActivityLogger::log('Admins', 'A modifié son profil');
        Session::flash('success', 'Profil enregistré.');
        Response::redirect('/admin/settings');
    }

    public function savePassword(): void
    {
        $u = Auth::user();
        $new = (string) Request::input('new_password', '');
        if (!password_verify((string) Request::input('current_password', ''), $u['password_hash'])) {
            Session::flash('error', 'Mot de passe actuel incorrect.');
        } elseif (strlen($new) < 10 || $new !== Request::input('new_password_confirm')) {
            Session::flash('error', 'Le nouveau mot de passe doit faire au moins 10 caractères et être confirmé.');
        } else {
            Db::run('UPDATE admins SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            ActivityLogger::log('Admins', 'A changé son mot de passe');
            Session::regenerate();
            Session::flash('success', 'Mot de passe changé.');
        }
        Response::redirect('/admin/settings');
    }
}
