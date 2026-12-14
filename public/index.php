<?php
declare(strict_types=1);

// Serveur de test PHP (php -S) : laisser servir les fichiers existants (CSS, JS, images).
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($file !== __DIR__ . '/' && is_file($file)) {
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ApiController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DevController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\SuperController;

$path = Request::path();

// Le callback opérateur n'a ni session ni jeton CSRF.
if (!str_starts_with($path, '/api/payments/callback/')) {
    Session::start();
}

$r = new Router();

// ---- Portail client (public) ------------------------------------------------
$r->get('/', [PortalController::class, 'index']);
$r->get('/portail', [PortalController::class, 'index']);
$r->post('/api/payments', [ApiController::class, 'start'], ['csrf']);
$r->get('/api/payments/{ref}', [ApiController::class, 'status']);
$r->post('/api/payments/{ref}/cancel', [ApiController::class, 'cancel'], ['csrf']);
$r->post('/api/payments/callback/{operator}', [ApiController::class, 'callback']);
$r->add('PUT', '/api/payments/callback/{operator}', [ApiController::class, 'callback']);
$r->get('/api/health', [ApiController::class, 'health']);

// ---- Outils de test (APP_ENV=local seulement) --------------------------------
$r->get('/dev/payments', [DevController::class, 'payments']);
$r->post('/dev/payments/{id}', [DevController::class, 'force'], ['csrf']);
$r->post('/dev/login-test', [DevController::class, 'loginTest'], ['csrf']);

// ---- Connexion ------------------------------------------------------------------
$r->get('/login', [AuthController::class, 'loginForm']);
$r->post('/login', [AuthController::class, 'login'], ['csrf']);
$r->get('/login/2fa', [AuthController::class, 'twoFactorForm']);
$r->post('/login/2fa', [AuthController::class, 'twoFactor'], ['csrf']);
$r->post('/logout', [AuthController::class, 'logout'], ['csrf']);

// ---- Espace admin (un site) ----------------------------------------------------
$r->get('/admin', [AdminController::class, 'dashboard'], ['auth']);
$r->get('/admin/live', [AdminController::class, 'live'], ['auth']);
$r->post('/admin/site', [AdminController::class, 'switchSite'], ['auth', 'csrf']);
$r->get('/admin/sessions', [AdminController::class, 'sessions'], ['auth']);
$r->post('/admin/sessions/{id}/disconnect', [AdminController::class, 'disconnect'], ['perm:disconnect', 'csrf']);
$r->post('/admin/sessions/{id}/block', [AdminController::class, 'block'], ['perm:disconnect', 'csrf']);
$r->post('/admin/sessions/{id}/add-time', [AdminController::class, 'addTime'], ['perm:add_time', 'csrf']);
$r->post('/admin/sessions/{id}/rate', [AdminController::class, 'limitRate'], ['perm:disconnect', 'csrf']);
$r->get('/admin/plans', [AdminController::class, 'plans'], ['auth']);
$r->post('/admin/plans', [AdminController::class, 'savePlan'], ['perm:edit_plans', 'csrf']);
$r->post('/admin/plans/{id}/delete', [AdminController::class, 'deletePlan'], ['perm:edit_plans', 'csrf']);
$r->get('/admin/tickets', [AdminController::class, 'tickets'], ['auth']);
$r->post('/admin/tickets/{id}/resend', [AdminController::class, 'resendSms'], ['auth', 'csrf']);
$r->get('/admin/tickets/{id}/print', [AdminController::class, 'printTicket'], ['auth']);
$r->post('/admin/tickets/{id}/refund-request', [AdminController::class, 'requestRefund'], ['auth', 'csrf']);
$r->get('/admin/payments', [AdminController::class, 'payments'], ['perm:view_sales']);
$r->get('/admin/payments.csv', [AdminController::class, 'paymentsCsv'], ['perm:export_reports']);
$r->get('/admin/network', [AdminController::class, 'network'], ['auth']);
$r->post('/admin/network', [AdminController::class, 'saveNetwork'], ['auth', 'csrf']);
$r->post('/admin/network/action', [AdminController::class, 'routerAction'], ['auth', 'csrf']);
$r->post('/admin/blocked/{id}/remove', [AdminController::class, 'unblock'], ['perm:disconnect', 'csrf']);
$r->get('/admin/settings', [AdminController::class, 'settings'], ['auth']);
$r->post('/admin/settings/profile', [AdminController::class, 'saveProfile'], ['auth', 'csrf']);
$r->post('/admin/settings/password', [AdminController::class, 'savePassword'], ['auth', 'csrf']);

// ---- Espace SuperAdmin ------------------------------------------------------------
$r->get('/super', [SuperController::class, 'overview'], ['super']);
$r->post('/super/payments/{id}/create-ticket', [SuperController::class, 'createTicket'], ['super', 'csrf']);
$r->post('/super/payments/{id}/verify', [SuperController::class, 'verifyPayment'], ['super', 'csrf']);
$r->post('/super/payments/{id}/dismiss', [SuperController::class, 'dismissReview'], ['super', 'csrf']);
$r->get('/super/payments', [SuperController::class, 'payments'], ['super']);
$r->get('/super/payments/{id}', [SuperController::class, 'payment'], ['super']);
$r->get('/super/refunds/{id}', [SuperController::class, 'refund'], ['super']);
$r->post('/super/refunds/{id}', [SuperController::class, 'decideRefund'], ['super', 'csrf']);
$r->get('/super/unlimited', [SuperController::class, 'unlimited'], ['super']);
$r->post('/super/unlimited', [SuperController::class, 'createUnlimited'], ['super', 'csrf']);
$r->post('/super/tickets/{id}/status', [SuperController::class, 'ticketStatus'], ['super', 'csrf']);
$r->post('/super/tickets/{id}/delete', [SuperController::class, 'deleteTicket'], ['super', 'csrf']);
$r->get('/super/admins', [SuperController::class, 'admins'], ['super']);
$r->post('/super/admins', [SuperController::class, 'saveAdmin'], ['super', 'csrf']);
$r->post('/super/admins/{id}/staff-code', [SuperController::class, 'staffCode'], ['super', 'csrf']);
$r->post('/super/admins/{id}/toggle', [SuperController::class, 'toggleAdmin'], ['super', 'csrf']);
$r->post('/super/admins/{id}/reset-2fa', [SuperController::class, 'reset2fa'], ['super', 'csrf']);
$r->get('/super/journal', [SuperController::class, 'journal'], ['super']);
$r->get('/super/default-plans', [SuperController::class, 'defaultPlans'], ['super']);
$r->post('/super/default-plans', [SuperController::class, 'saveDefaultPlan'], ['super', 'csrf']);
$r->post('/super/default-plans/{id}/delete', [SuperController::class, 'deleteDefaultPlan'], ['super', 'csrf']);
$r->get('/super/rules', [SuperController::class, 'rules'], ['super']);
$r->post('/super/rules', [SuperController::class, 'saveRules'], ['super', 'csrf']);
$r->get('/super/sites', [SuperController::class, 'sites'], ['super']);
$r->post('/super/sites', [SuperController::class, 'saveSite'], ['super', 'csrf']);
$r->post('/super/sites/{id}/test', [SuperController::class, 'testSite'], ['super', 'csrf']);
$r->post('/super/sms-test', [SuperController::class, 'smsTest'], ['super', 'csrf']);
$r->post('/super/alerts/{id}/resolve', [SuperController::class, 'resolveAlert'], ['super', 'csrf']);

try {
    $r->dispatch(Request::method(), $path);
} catch (\Throwable $e) {
    error_log((string) $e);
    if (\App\Core\Config::get('APP_ENV') === 'local') {
        throw $e;
    }
    Response::abort(500, 'Erreur interne. L\'incident a été enregistré.');
}
