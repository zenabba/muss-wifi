<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\ActivityLogger;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Fmt;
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
use App\Payments\PaymentGateway;
use App\Payments\PaymentService;
use App\RouterControl\Router;
use App\Sms\SmsService;

final class SuperController
{
    private function view(string $view, string $page, string $title, array $data = []): void
    {
        View::render('super/' . $view, $data + ['area' => 'super', 'page' => $page, 'title' => $title], 'layouts/app');
    }

    private function findPayment(int $id): array
    {
        return PaymentService::find($id) ?? Response::abort(404, 'Paiement introuvable');
    }

    // ---- Vue globale --------------------------------------------------------------

    public function overview(): void
    {
        $sites = Sites::all();
        $ids = array_map(static fn($s) => (int) $s['id'], $sites);
        $today = Stats::localDayStartUtc();
        foreach ($sites as &$s) {
            $s['online_count'] = Stats::onlineCount($s);
            $s['sales_today'] = Stats::salesSince([(int) $s['id']], $today)['amount'];
            $s['admins'] = implode(', ', array_column(Db::all('SELECT a.name FROM admins a JOIN admin_sites x ON x.admin_id = a.id WHERE x.site_id = ? AND a.active = 1 AND a.role = \'admin\'', [$s['id']]), 'name'));
        }
        unset($s);
        $month = Stats::localMonthStartUtc();
        $split = Db::all("SELECT operator, SUM(amount) AS amount FROM payments WHERE status = 'paid' AND paid_at >= ? GROUP BY operator", [$month]);
        $review = Db::all(
            "SELECT p.*, s.name AS site_name, r.id AS refund_id FROM payments p JOIN sites s ON s.id = p.site_id
               LEFT JOIN refunds r ON r.payment_id = p.id AND r.decision = 'pending'
              WHERE p.review_reason IS NOT NULL AND p.reviewed_at IS NULL ORDER BY p.updated_at DESC LIMIT 30"
        );
        $this->view('overview', 'overview', 'Vue globale', [
            'sites' => $sites,
            'online' => array_sum(array_column($sites, 'online_count')),
            'monthSales' => Stats::salesSince($ids, $month),
            'split' => $split,
            'review' => $review,
            'alerts' => Db::all('SELECT a.*, s.name AS site_name FROM alerts a LEFT JOIN sites s ON s.id = a.site_id WHERE a.resolved_at IS NULL ORDER BY a.id DESC LIMIT 20'),
            'crons' => Db::all('SELECT * FROM cron_runs ORDER BY task'),
            'smsBalance' => SmsService::provider()->balance(),
            'simulated' => array_filter(['orange', 'mtn'], [PaymentGateway::class, 'isSimulated']),
        ]);
    }

    public function resolveAlert(string $id): void
    {
        Db::run('UPDATE alerts SET resolved_at = UTC_TIMESTAMP() WHERE id = ?', [(int) $id]);
        Response::back('/super');
    }

    // ---- Paiements à vérifier ----------------------------------------------------------------

    public function createTicket(string $id): void
    {
        $p = $this->findPayment((int) $id);
        try {
            $t = PaymentService::createMissingTicket($p);
            Session::flash('success', 'Ticket ' . Codes::format($t['code']) . ' créé et envoyé par SMS.');
        } catch (\DomainException $e) {
            Session::flash('error', $e->getMessage());
        }
        Response::back('/super');
    }

    /** « Vérifier » : interroge l'opérateur maintenant. */
    public function verifyPayment(string $id): void
    {
        $p = $this->findPayment((int) $id);
        if (in_array($p['status'], ['initiated', 'pending'], true)) {
            $p = PaymentService::refresh($p);
        }
        if (!in_array($p['status'], ['initiated', 'pending'], true) && $p['review_reason'] === 'no_answer') {
            PaymentService::markReviewed($p);
        }
        ActivityLogger::log('Paiements', 'A revérifié le paiement ' . $p['reference'] . ' : ' . PaymentService::statusLabel($p['status']), $p['reference'], (int) $p['site_id']);
        Session::flash('info', 'Statut chez l\'opérateur : ' . PaymentService::statusLabel($p['status']) . '.');
        Response::back('/super');
    }

    public function dismissReview(string $id): void
    {
        $p = $this->findPayment((int) $id);
        $note = trim(Request::str('note'));
        if ($note === '') {
            Session::flash('error', 'Indiquez ce qui a été fait.');
            Response::back('/super');
        }
        PaymentService::markReviewed($p);
        ActivityLogger::log('Paiements', 'A classé le paiement ' . $p['reference'] . ' : ' . mb_substr($note, 0, 150), $p['reference'], (int) $p['site_id']);
        Session::flash('success', 'Paiement classé.');
        Response::back('/super');
    }

    public function payments(): void
    {
        $from = Request::str('from') ?: Fmt::nowLocal('Y-m-01');
        $to = Request::str('to') ?: Fmt::nowLocal('Y-m-d');
        $tz = new \DateTimeZone(Fmt::TZ);
        $where = ['p.created_at BETWEEN ? AND ?'];
        $params = [
            (new \DateTimeImmutable("$from 00:00", $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            (new \DateTimeImmutable("$to 23:59:59", $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
        foreach (['operator' => ['orange', 'mtn'], 'status' => ['initiated', 'pending', 'paid', 'failed', 'expired', 'refunded', 'to_verify']] as $k => $allowed) {
            if (in_array(Request::str($k), $allowed, true)) {
                $where[] = "p.$k = ?";
                $params[] = Request::str($k);
            }
        }
        $rows = AdminController::paymentsQuery($where, $params, Request::str('csv') ? 50000 : 500);
        if (Request::str('csv')) {
            ActivityLogger::log('Paiements', "A exporté les paiements de tous les sites du $from au $to");
            AdminController::csv($rows, "paiements_tous_sites_{$from}_{$to}.csv");
        }
        $totals = ['paid' => 0, 'n' => 0, 'orange' => 0, 'mtn' => 0];
        foreach ($rows as $r) {
            if ($r['status'] === 'paid') {
                $totals['paid'] += (int) $r['amount'];
                $totals['n']++;
                $totals[$r['operator']] += (int) $r['amount'];
            }
        }
        View::render('admin/payments', [
            'area' => 'super', 'page' => 'spayments', 'title' => 'Paiements', 'heading' => 'Paiements de tous les sites',
            'rows' => $rows, 'totals' => $totals, 'from' => $from, 'to' => $to, 'showSite' => true,
            'csvUrl' => '/super/payments?' . http_build_query($_GET + ['csv' => 1]), 'detailBase' => '/super/payments/',
        ], 'layouts/app');
    }

    public function payment(string $id): void
    {
        $p = Db::one('SELECT p.*, pl.name AS plan_name, s.name AS site_name FROM payments p JOIN plans pl ON pl.id = p.plan_id JOIN sites s ON s.id = p.site_id WHERE p.id = ?', [(int) $id])
            ?? Response::abort(404);
        $this->view('payment', 'spayments', 'Paiement ' . $p['reference'], [
            'p' => $p,
            'ticket' => $p['ticket_id'] ? Tickets::find((int) $p['ticket_id']) : null,
            'events' => Db::all('SELECT * FROM payment_events WHERE payment_id = ? ORDER BY id', [$p['id']]),
            'sms' => $p['ticket_id'] ? Db::all('SELECT * FROM sms_messages WHERE ticket_id = ? ORDER BY id', [$p['ticket_id']]) : [],
            'refund' => Db::one('SELECT * FROM refunds WHERE payment_id = ?', [$p['id']]),
        ]);
    }

    // ---- Remboursements -----------------------------------------------------------------------

    public function refund(string $id): void
    {
        $r = Db::one('SELECT r.*, a.name AS requester FROM refunds r LEFT JOIN admins a ON a.id = r.requested_by WHERE r.id = ?', [(int) $id]) ?? Response::abort(404);
        $p = Db::one('SELECT p.*, pl.name AS plan_name, s.name AS site_name FROM payments p JOIN plans pl ON pl.id = p.plan_id JOIN sites s ON s.id = p.site_id WHERE p.id = ?', [$r['payment_id']]);
        $t = $p['ticket_id'] ? Tickets::find((int) $p['ticket_id']) : null;
        $this->view('refund', 'overview', 'Examiner un remboursement', [
            'r' => $r, 'p' => $p, 't' => $t, 'usage' => $t ? Tickets::usage($t) : null,
            'onlyUnused' => Settings::get('refund_only_unused', (int) $p['site_id']),
        ]);
    }

    public function decideRefund(string $id): void
    {
        $r = Db::one("SELECT * FROM refunds WHERE id = ? AND decision = 'pending'", [(int) $id]) ?? Response::abort(404, 'Demande déjà traitée');
        $p = $this->findPayment((int) $r['payment_id']);
        $decision = Request::str('decision');
        $reason = trim(Request::str('reason'));
        if (!in_array($decision, ['accepted', 'refused'], true) || $reason === '') {
            Session::flash('error', 'Le motif de la décision est obligatoire.');
            Response::redirect('/super/refunds/' . $r['id']);
        }
        $t = $p['ticket_id'] ? Tickets::find((int) $p['ticket_id']) : null;
        if ($decision === 'accepted' && $t && Settings::get('refund_only_unused', (int) $p['site_id']) && Tickets::usage($t)['first_login'] !== null) {
            Session::flash('error', 'Ce ticket a déjà été utilisé : la règle « rembourser seulement les tickets jamais utilisés » est active.');
            Response::redirect('/super/refunds/' . $r['id']);
        }
        Db::transaction(function () use ($r, $p, $t, $decision, $reason) {
            Db::run('UPDATE refunds SET decision = ?, decision_reason = ?, decided_by = ?, decided_at = UTC_TIMESTAMP() WHERE id = ?',
                [$decision, mb_substr($reason, 0, 255), Auth::id(), $r['id']]);
            if ($decision === 'accepted') {
                Db::run("UPDATE payments SET status = 'refunded' WHERE id = ?", [$p['id']]);
                if ($t) {
                    Tickets::setStatus($t, 'refunded', 'Remboursé : ' . $reason);
                }
            }
            Db::run('UPDATE payments SET reviewed_at = UTC_TIMESTAMP(), reviewed_by = ? WHERE id = ?', [Auth::id(), $p['id']]);
        });
        if ($decision === 'accepted' && $t) {
            $site = Sites::find((int) $t['site_id']);
            Router::control()->disconnect($site, $t['code']);
        }
        ActivityLogger::log('Paiements', ($decision === 'accepted' ? 'A accepté' : 'A refusé') . ' le remboursement du paiement ' . $p['reference'] . ' : ' . $reason, $p['reference'], (int) $p['site_id']);
        Session::flash('success', $decision === 'accepted'
            ? 'Remboursement accepté : ticket désactivé. Effectuez le remboursement chez l\'opérateur.'
            : 'Remboursement refusé.');
        Response::redirect('/super');
    }

    // ---- Tickets illimités -----------------------------------------------------------------------

    public function unlimited(): void
    {
        $filter = Request::str('filter', 'all');
        $sql = "SELECT * FROM tickets WHERE type = 'unlimited' AND status <> 'archived'";
        if ($filter === 'active') {
            $sql .= " AND status = 'active'";
        } elseif ($filter === 'suspended') {
            $sql .= " AND status = 'suspended'";
        }
        $tickets = Db::all($sql . ' ORDER BY issued_at DESC');
        foreach ($tickets as &$t) {
            $t['online'] = (int) Db::value('SELECT COUNT(*) FROM radacct WHERE username = ? AND acctstoptime IS NULL', [$t['code']]);
        }
        unset($t);
        $this->view('unlimited', 'unlimited', 'Tickets illimités', [
            'tickets' => $tickets, 'filter' => $filter, 'sites' => Sites::all(),
            'stats' => Db::one("SELECT SUM(status = 'active') AS active, SUM(status = 'suspended') AS suspended FROM tickets WHERE type = 'unlimited'"),
            'connected' => (int) Db::value("SELECT COUNT(DISTINCT r.username) FROM radacct r JOIN tickets t ON t.code = r.username WHERE t.type = 'unlimited' AND r.acctstoptime IS NULL"),
            'maxDevices' => (int) Settings::get('unlimited_max_devices'),
        ]);
    }

    public function createUnlimited(): void
    {
        $sites = Request::input('sites', []);
        $allSites = in_array('all', (array) $sites, true);
        $siteIds = array_values(array_filter(array_map('intval', (array) $sites)));
        $siteIds = array_values(array_intersect($siteIds, array_map('intval', array_column(Sites::all(), 'id'))));
        $max = (int) Settings::get('unlimited_max_devices');
        $devices = Request::int('devices', 2);
        $beneficiary = trim(Request::str('beneficiary'));
        $phone = Request::str('phone') !== '' ? PaymentService::normalizePhone(Request::str('phone')) : null;
        $until = Request::str('validity') === 'date' ? Request::str('until') : null;

        $errors = [];
        if ($beneficiary === '') { $errors[] = 'Le bénéficiaire est obligatoire.'; }
        if (Request::str('phone') !== '' && $phone === null) { $errors[] = 'Numéro de téléphone invalide.'; }
        if ($devices < 1 || $devices > $max) { $errors[] = "Entre 1 et $max appareils."; }
        if (!$allSites && !$siteIds) { $errors[] = 'Choisissez au moins un site.'; }
        if ($until !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) || $until < Fmt::nowLocal('Y-m-d'))) { $errors[] = 'Date de fin invalide.'; }
        if ($errors) {
            Session::flash('error', implode(' ', $errors));
            Response::redirect('/super/unlimited');
        }
        $expires = $until ? (new \DateTimeImmutable("$until 23:59:59", new \DateTimeZone(Fmt::TZ)))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
        $rate = Request::int('rate_kbps');
        $t = Tickets::createUnlimited([
            'site_id' => $siteIds[0] ?? (int) Sites::all()[0]['id'],
            'devices' => $devices, 'phone' => $phone, 'expires_at' => $expires,
            'beneficiary' => mb_substr($beneficiary, 0, 80), 'reason' => mb_substr(Request::str('reason') ?: 'Autre', 0, 80),
            'allowed_sites' => $allSites ? [] : $siteIds,
            'all_hours' => Request::str('hours') === '24h',
            'rate_down_kbps' => $rate > 0 ? $rate : null, 'rate_up_kbps' => $rate > 0 ? $rate : null,
            'volume_mb' => Request::int('volume_mb') > 0 ? Request::int('volume_mb') : null,
        ], Auth::id());
        Session::flash('success', 'Ticket illimité créé : ' . Codes::format($t['code']));
        Response::redirect('/super/unlimited');
    }

    public function ticketStatus(string $id): void
    {
        $t = Tickets::find((int) $id) ?? Response::abort(404);
        if ($t['type'] === 'sold') {
            Response::abort(422, 'Un ticket vendu se désactive par un remboursement.');
        }
        $status = Request::str('status') === 'suspended' ? 'suspended' : 'active';
        Tickets::setStatus($t, $status, $status === 'suspended' ? 'Suspendu par le SuperAdmin' : null);
        if ($status === 'suspended') {
            // La réauthentification coupe en moins d'une minute ; on coupe aussi tout de suite si possible.
            foreach (Db::all('SELECT DISTINCT nasipaddress FROM radacct WHERE username = ? AND acctstoptime IS NULL', [$t['code']]) as $row) {
                $site = Db::one('SELECT * FROM sites WHERE router_ip = ?', [$row['nasipaddress']]);
                if ($site) {
                    Router::control()->disconnect($site, $t['code']);
                }
            }
        }
        $what = $t['type'] === 'staff' ? "l'accès Wi-Fi personnel de " . $t['beneficiary'] : 'le ticket illimité ' . Codes::format($t['code']);
        ActivityLogger::log($t['type'] === 'staff' ? 'Admins' : 'Tickets', ($status === 'suspended' ? 'A suspendu ' : 'A réactivé ') . $what, $t['code'], (int) $t['site_id']);
        Session::flash('success', $status === 'suspended' ? 'Suspendu : nouvelles connexions refusées, sessions coupées.' : 'Réactivé.');
        Response::back('/super/unlimited');
    }

    public function deleteTicket(string $id): void
    {
        $t = Tickets::find((int) $id) ?? Response::abort(404);
        if ($t['type'] === 'sold') {
            Response::abort(422);
        }
        $r = Tickets::deleteOrArchive($t);
        ActivityLogger::log('Tickets', ($r === 'deleted' ? 'A supprimé' : 'A archivé') . ' le ticket ' . Codes::format($t['code']), $t['code'], (int) $t['site_id']);
        Session::flash('success', $r === 'deleted' ? 'Ticket supprimé.' : 'Ce ticket a un historique : il est archivé (désactivé) au lieu d\'être supprimé.');
        Response::back('/super/unlimited');
    }

    // ---- Admins ---------------------------------------------------------------------------------------

    public function admins(): void
    {
        $admins = Db::all('SELECT * FROM admins ORDER BY role DESC, name');
        foreach ($admins as &$a) {
            $a['sites'] = array_map('intval', array_column(Db::all('SELECT site_id FROM admin_sites WHERE admin_id = ?', [$a['id']]), 'site_id'));
            $a['staff'] = Db::one("SELECT * FROM tickets WHERE type = 'staff' AND owner_admin_id = ? AND status IN ('active','suspended') ORDER BY id DESC LIMIT 1", [$a['id']]);
        }
        unset($a);
        $sel = Request::str('id');
        $current = null;
        foreach ($admins as $a) {
            if ((string) $a['id'] === $sel) {
                $current = $a;
            }
        }
        if ($sel !== 'new') {
            $current ??= $admins[0] ?? null;
        }
        $this->view('admins', 'admins', 'Admins', [
            'admins' => $admins, 'current' => $current, 'isNew' => $sel === 'new', 'sites' => Sites::all(),
            'siteNames' => array_column(Sites::all(), 'name', 'id'),
            'log' => Db::all('SELECT * FROM activity_log ORDER BY id DESC LIMIT 15'),
            'staffMax' => (int) Settings::get('staff_max_devices'),
        ]);
    }

    public function saveAdmin(): void
    {
        $id = Request::intOrNull('id');
        $email = strtolower(trim(Request::str('email')));
        $name = trim(Request::str('name'));
        $phone = Request::str('phone') !== '' ? PaymentService::normalizePhone(Request::str('phone')) : null;
        $role = Request::str('role') === 'superadmin' ? 'superadmin' : 'admin';
        $siteIds = array_values(array_intersect(array_map('intval', (array) Request::input('sites', [])), array_map('intval', array_column(Sites::all(), 'id'))));
        $perms = [];
        foreach (array_keys(Auth::PERMISSIONS) as $p) {
            $perms[$p] = Request::bool('perm_' . $p);
        }
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Session::flash('error', 'Nom et e-mail valides obligatoires.');
            Response::redirect('/super/admins?id=' . ($id ?? 'new'));
        }
        if (Db::value('SELECT id FROM admins WHERE email = ? AND id <> ?', [$email, $id ?? 0])) {
            Session::flash('error', 'Cet e-mail est déjà utilisé.');
            Response::redirect('/super/admins?id=' . ($id ?? 'new'));
        }
        if ($id === Auth::id() && $role !== 'superadmin') {
            Session::flash('error', 'Vous ne pouvez pas retirer votre propre rôle SuperAdmin.');
            Response::redirect('/super/admins?id=' . $id);
        }
        if ($role === 'admin' && !$siteIds) {
            Session::flash('error', Sites::all()
                ? 'Cochez au moins un site : un admin ne voit que les sites qui lui sont attribués.'
                : 'Aucun site n\'existe encore. Créez d\'abord le site dans « Sites et intégrations », puis l\'admin.');
            Response::redirect('/super/admins?id=' . ($id ?? 'new'));
        }
        $tempPassword = null;
        Db::transaction(function () use (&$id, $email, $name, $phone, $role, $perms, $siteIds, &$tempPassword) {
            if ($id === null) {
                $tempPassword = Crypto::randomString(14, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
                $id = Db::insert('INSERT INTO admins (name, email, phone, role, password_hash, permissions) VALUES (?, ?, ?, ?, ?, ?)',
                    [$name, $email, $phone, $role, password_hash($tempPassword, PASSWORD_DEFAULT), json_encode($perms)]);
            } else {
                Db::run('UPDATE admins SET name = ?, email = ?, phone = ?, role = ?, permissions = ? WHERE id = ?', [$name, $email, $phone, $role, json_encode($perms), $id]);
            }
            Db::run('DELETE FROM admin_sites WHERE admin_id = ?', [$id]);
            foreach ($siteIds as $s) {
                Db::run('INSERT INTO admin_sites (admin_id, site_id) VALUES (?, ?)', [$id, $s]);
            }
        });
        ActivityLogger::log('Admins', ($tempPassword ? 'A créé' : 'A modifié') . " le compte admin de $name", $email);
        Session::flash('success', $tempPassword
            ? "Compte créé. Mot de passe provisoire à transmettre en main propre : $tempPassword"
              . (AuthController::twoFactorRequired() ? ' (la double authentification sera configurée à la 1re connexion).' : '')
            : 'Compte enregistré.');
        Response::redirect('/super/admins?id=' . $id);
    }

    public function toggleAdmin(string $id): void
    {
        $a = Db::one('SELECT * FROM admins WHERE id = ?', [(int) $id]) ?? Response::abort(404);
        if ((int) $a['id'] === Auth::id()) {
            Response::abort(422, 'Vous ne pouvez pas désactiver votre propre compte.');
        }
        $active = $a['active'] ? 0 : 1;
        Db::run('UPDATE admins SET active = ? WHERE id = ?', [$active, $a['id']]);
        if (!$active) {
            foreach (Db::all("SELECT * FROM tickets WHERE type = 'staff' AND owner_admin_id = ? AND status = 'active'", [$a['id']]) as $t) {
                Tickets::setStatus($t, 'suspended', 'Compte admin désactivé');
            }
        }
        ActivityLogger::log('Admins', ($active ? 'A réactivé' : 'A désactivé') . ' le compte de ' . $a['name'], $a['email']);
        Session::flash('success', $active ? 'Compte réactivé.' : 'Compte désactivé et accès Wi-Fi personnel suspendu.');
        Response::redirect('/super/admins?id=' . $a['id']);
    }

    public function reset2fa(string $id): void
    {
        $a = Db::one('SELECT * FROM admins WHERE id = ?', [(int) $id]) ?? Response::abort(404);
        Db::run('UPDATE admins SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?', [$a['id']]);
        ActivityLogger::log('Admins', 'A réinitialisé la double authentification de ' . $a['name'], $a['email']);
        Session::flash('success', 'Double authentification réinitialisée : elle sera reconfigurée à la prochaine connexion.');
        Response::redirect('/super/admins?id=' . $a['id']);
    }

    public function staffCode(string $id): void
    {
        $a = Db::one('SELECT * FROM admins WHERE id = ?', [(int) $id]) ?? Response::abort(404);
        $action = Request::str('action');
        $current = Db::one("SELECT * FROM tickets WHERE type = 'staff' AND owner_admin_id = ? AND status IN ('active','suspended') ORDER BY id DESC LIMIT 1", [$a['id']]);
        if ($action === 'suspend' && $current) {
            Tickets::setStatus($current, 'suspended', 'Suspendu par le SuperAdmin');
            ActivityLogger::log('Admins', "A suspendu l'accès Wi-Fi de {$a['name']}", $current['code']);
        } elseif ($action === 'resume' && $current) {
            Tickets::setStatus($current, 'active');
            ActivityLogger::log('Admins', "A réactivé l'accès Wi-Fi de {$a['name']}", $current['code']);
        } else {
            $devices = max(1, min((int) Settings::get('staff_max_devices'), Request::int('devices', 2)));
            Tickets::createStaff($a, $devices, Auth::id());
        }
        Session::flash('success', 'Accès Wi-Fi personnel mis à jour.');
        Response::redirect('/super/admins?id=' . $a['id']);
    }

    public function journal(): void
    {
        $cat = Request::str('category');
        $params = [];
        $sql = 'SELECT l.*, s.name AS site_name FROM activity_log l LEFT JOIN sites s ON s.id = l.site_id WHERE 1=1';
        if ($cat !== '') {
            $sql .= ' AND l.category = ?';
            $params[] = $cat;
        }
        if (Request::str('q') !== '') {
            $sql .= ' AND (l.action LIKE ? OR l.target LIKE ? OR l.actor_label LIKE ?)';
            $like = '%' . Request::str('q') . '%';
            array_push($params, $like, $like, $like);
        }
        $this->view('journal', 'journal', 'Journal d’activité', [
            'rows' => Db::all($sql . ' ORDER BY l.id DESC LIMIT 300', $params), 'category' => $cat, 'q' => Request::str('q'),
        ]);
    }

    // ---- Forfaits par défaut ---------------------------------------------------------------------------

    public function defaultPlans(): void
    {
        $plans = Plans::forSite(null);
        $id = Request::str('id');
        $current = null;
        if ($id === 'new') {
            $current = ['id' => null, 'name' => '', 'price' => '', 'duration_minutes' => 60, 'count_mode' => 'consumed', 'use_within_days' => 30,
                'devices' => 1, 'hours_start' => null, 'hours_end' => null, 'rate_down_kbps' => null, 'rate_up_kbps' => null,
                'volume_mb' => null, 'sold_on_portal' => 1, 'sort_order' => count($plans) + 1, 'sold_count' => 0];
        } else {
            foreach ($plans as $p) {
                if ((string) $p['id'] === $id) {
                    $current = $p;
                }
            }
            $current ??= $plans[0] ?? null;
        }
        View::render('admin/plans', [
            'area' => 'super', 'page' => 'default-plans', 'title' => 'Forfaits par défaut', 'heading' => 'Forfaits par défaut',
            'subtitle' => 'Grille copiée à la création d’un nouveau site. Elle ne change pas les forfaits des sites existants.',
            'plans' => $plans, 'current' => $current, 'errors' => Session::get('plan_errors', []), 'canEdit' => true,
            'action' => View::url('/super/default-plans'), 'listUrl' => '/super/default-plans', 'deleteBase' => '/super/default-plans/',
        ], 'layouts/app');
        Session::forget('plan_errors');
    }

    public function deleteDefaultPlan(string $id): void
    {
        $plan = Plans::find((int) $id);
        if (!$plan || $plan['site_id'] !== null) {
            Response::abort(404);
        }
        Plans::delete($plan);
        ActivityLogger::log('Forfaits', 'A retiré de la grille par défaut : ' . $plan['name'], $plan['name']);
        Session::flash('success', 'Forfait retiré de la grille par défaut.');
        Response::redirect('/super/default-plans');
    }

    public function saveDefaultPlan(): void
    {
        $id = Request::intOrNull('id');
        if ($id !== null && (Plans::find($id)['site_id'] ?? 'x') !== null) {
            Response::abort(404);
        }
        [$data, $errors] = Plans::validate($_POST, null, $id);
        if ($errors) {
            Session::set('plan_errors', $errors);
            Response::redirect('/super/default-plans?id=' . ($id ?? 'new'));
        }
        $plan = Plans::save(null, $data, $id);
        ActivityLogger::log('Forfaits', 'A modifié la grille par défaut : ' . $plan['name'], $plan['name']);
        Session::flash('success', 'Forfait par défaut enregistré.');
        Response::redirect('/super/default-plans?id=' . $plan['id']);
    }

    // ---- Règles et réglages ---------------------------------------------------------------------------

    public function rules(): void
    {
        $siteId = Request::int('site');
        $this->view('rules', 'rules', 'Règles et réglages', ['siteId' => $siteId, 'sites' => Sites::all()]);
    }

    public function saveRules(): void
    {
        $siteId = Request::int('site');
        if ($siteId !== 0 && !Sites::find($siteId)) {
            Response::abort(404);
        }
        $radius = false;
        $changed = 0;
        try {
            foreach (Settings::DEFINITIONS as $key => $def) {
                if (!array_key_exists($key, $_POST)) {
                    continue;
                }
                if ($siteId !== 0 && Request::bool('inherit_' . $key)) {
                    if (Settings::stored($key, $siteId) !== null) {
                        Settings::reset($key, $siteId);
                        $changed++;
                        $radius = $radius || in_array($key, Settings::RADIUS_KEYS, true);
                    }
                    continue;
                }
                $new = Settings::cast($def['type'], $_POST[$key]);
                $changedValue = $siteId === 0
                    ? $new !== Settings::get($key)
                    : Settings::stored($key, $siteId) === null || Settings::cast($def['type'], Settings::stored($key, $siteId)) !== $new;
                if ($changedValue) {
                    Settings::set($key, $new, $siteId, Auth::id());
                    ActivityLogger::log('Réglages', 'A modifié « ' . $def['label'] . ' »' . ($siteId ? '' : ' (tous les sites)'), $key, $siteId ?: null);
                    $changed++;
                    $radius = $radius || in_array($key, Settings::RADIUS_KEYS, true);
                }
            }
        } catch (\InvalidArgumentException $e) {
            Session::flash('error', $e->getMessage());
            Response::redirect('/super/rules?site=' . $siteId);
        }
        if ($radius) {
            foreach ($siteId ? [$siteId] : array_column(Sites::all(), 'id') as $s) {
                RadiusSync::syncSite((int) $s);
            }
        }
        Session::flash('success', $changed ? "$changed réglage(s) enregistré(s)." : 'Aucun changement.');
        Response::redirect('/super/rules?site=' . $siteId);
    }

    // ---- Sites et intégrations --------------------------------------------------------------------------

    public function sites(): void
    {
        $sel = Request::str('id');
        $sites = Sites::all();
        $current = null;
        foreach ($sites as $s) {
            if ((string) $s['id'] === $sel) {
                $current = $s;
            }
        }
        if ($sel !== 'new') {
            $current ??= $sites[0] ?? null;
        }
        $this->view('sites', 'sites', 'Sites et intégrations', [
            'sites' => $sites, 'current' => $current, 'isNew' => $sel === 'new' || !$sites,
            'secret' => $current ? Crypto::decrypt($current['radius_secret']) : null,
            'integrations' => [
                'Orange Money' => [Config::get('PAYMENT_ORANGE_DRIVER', 'simulated'), Config::mask(Config::get('ORANGE_CLIENT_SECRET'))],
                'MTN MoMo' => [Config::get('PAYMENT_MTN_DRIVER', 'simulated'), Config::mask(Config::get('MTN_API_KEY'))],
                'SMS' => [Config::get('SMS_DRIVER', 'log') . ' · expéditeur « ' . Config::get('SMS_SENDER', 'MUSS WIFI') . ' »', Config::mask(Config::get('SMS_API_KEY'))],
                'Routeur (commandes)' => [Config::get('ROUTER_DRIVER', 'null'), Config::get('ROUTER_SSH_KEY', '')],
            ],
            'smsBalance' => SmsService::provider()->balance(),
        ]);
    }

    public function saveSite(): void
    {
        $id = Request::intOrNull('id');
        $data = [
            'name' => trim(Request::str('name')),
            'city' => trim(Request::str('city')),
            'nas_identifier' => trim(Request::str('nas_identifier')),
            'router_ip' => trim(Request::str('router_ip')),
            'radius_secret' => trim(Request::str('radius_secret')),
        ];
        $errors = [];
        if ($data['name'] === '') { $errors[] = 'Nom obligatoire.'; }
        if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $data['nas_identifier'])) { $errors[] = 'NAS-Identifier : lettres, chiffres, . _ - uniquement.'; }
        if ($data['router_ip'] !== '' && !filter_var($data['router_ip'], FILTER_VALIDATE_IP)) { $errors[] = 'Adresse Tailscale invalide (ex. 100.101.102.103).'; }
        if ($data['radius_secret'] !== '' && strlen($data['radius_secret']) < 20) { $errors[] = 'Le secret RADIUS doit faire au moins 20 caractères.'; }
        if (Db::value('SELECT id FROM sites WHERE nas_identifier = ? AND id <> ?', [$data['nas_identifier'], $id ?? 0])) { $errors[] = 'Ce NAS-Identifier est déjà utilisé.'; }
        if ($errors) {
            Session::flash('error', implode(' ', $errors));
            Response::redirect('/super/sites?id=' . ($id ?? 'new'));
        }
        if ($id === null) {
            $site = Sites::create($data['name'], $data['city'], $data['nas_identifier'], $data['router_ip']);
            if ($data['radius_secret'] !== '') {
                $site = Sites::update($site, $data);
            }
            ActivityLogger::log('Réglages', 'A ajouté le site ' . $site['name'], $site['nas_identifier'], (int) $site['id']);
        } else {
            $site = Sites::find($id) ?? Response::abort(404);
            $site = Sites::update($site, $data);
            ActivityLogger::log('Réglages', 'A modifié les paramètres du site ' . $site['name'], $site['nas_identifier'], (int) $site['id']);
        }
        Session::flash('success', 'Site enregistré. Après un changement d\'adresse ou de secret, redémarrez FreeRADIUS (systemctl restart freeradius).');
        Response::redirect('/super/sites?id=' . $site['id']);
    }

    public function testSite(string $id): void
    {
        $site = Sites::find((int) $id) ?? Response::abort(404);
        $what = Request::str('what');
        if ($what === 'router') {
            $ok = Router::control()->ping($site);
            $last = Db::value('SELECT MAX(COALESCE(acctupdatetime, acctstarttime)) FROM radacct WHERE nasipaddress = ?', [$site['router_ip'] ?? '']);
            Session::flash($ok ? 'success' : 'error', ($ok ? 'Le routeur répond aux commandes.' : 'Le routeur ne répond pas aux commandes (vérifiez Tailscale, la clé SSH et ROUTER_DRIVER).')
                . ' Dernier accounting RADIUS : ' . Fmt::local($last) . '.');
        } elseif (in_array($what, ['orange', 'mtn'], true)) {
            try {
                $r = PaymentGateway::provider($what)->checkStatus('TEST-CONNEXION', null);
                Session::flash('info', 'Réponse ' . Fmt::operator($what) . ' : ' . $r->status . ($r->message ? ' (' . $r->message . ')' : '') . '. Un « unknown » sur une référence de test est normal : vérifiez dans le détail que l\'API a répondu.');
            } catch (\Throwable $e) {
                Session::flash('error', $e->getMessage());
            }
        }
        Response::redirect('/super/sites?id=' . $site['id']);
    }

    public function smsTest(): void
    {
        $phone = PaymentService::normalizePhone(Request::str('phone'));
        if ($phone === null) {
            Session::flash('error', 'Numéro invalide.');
            Response::redirect('/super/sites');
        }
        $r = SmsService::provider()->send($phone, 'Test MUSS Wi-Fi : la passerelle SMS fonctionne.', (string) Config::get('SMS_SENDER', 'MUSS WIFI'));
        ActivityLogger::log('Réglages', 'A envoyé un SMS de test au ' . Fmt::maskPhone($phone));
        Session::flash($r->ok ? 'success' : 'error', $r->ok ? 'SMS de test envoyé.' : 'Échec : ' . mb_substr($r->raw, 0, 200));
        Response::redirect('/super/sites');
    }
}
