<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\View;
use App\Domain\Codes;
use App\Domain\Tickets;

/** Outils de test, disponibles uniquement avec APP_ENV=local. */
final class DevController
{
    public function __construct()
    {
        if (Config::get('APP_ENV') !== 'local') {
            Response::abort(404, 'Page introuvable');
        }
    }

    public function payments(): void
    {
        $payments = Db::all('SELECT p.*, pl.name AS plan_name FROM payments p JOIN plans pl ON pl.id = p.plan_id ORDER BY p.id DESC LIMIT 30');
        $sms = is_file(BASE_PATH . '/storage/logs/sms.log')
            ? array_slice(file(BASE_PATH . '/storage/logs/sms.log'), -15) : [];
        View::render('dev/payments', ['payments' => $payments, 'sms' => $sms, 'csrf' => Session::csrfToken(), 'result' => Session::takeFlashes()], 'layouts/bare');
    }

    /** Force le résultat d'un paiement simulé, puis déclenche un « callback ». */
    public function force(string $id): void
    {
        $decision = Request::str('decision');
        if (!in_array($decision, ['paid', 'refused', 'insufficient_funds', 'wrong_amount', 'pending'], true)) {
            Response::abort(422);
        }
        $p = Db::one('SELECT * FROM payments WHERE id = ?', [(int) $id]);
        Db::run("INSERT INTO payment_events (payment_id, operator, direction, kind, response_body) VALUES (?, ?, 'in', 'sim_force', ?)", [$p['id'], $p['operator'], $decision]);
        \App\Payments\PaymentService::handleCallback($p['operator'], [], json_encode(['reference' => $p['reference']]), '127.0.0.1');
        if (Request::bool('twice')) {
            \App\Payments\PaymentService::handleCallback($p['operator'], [], json_encode(['reference' => $p['reference']]), '127.0.0.1');
        }
        Response::redirect('/dev/payments');
    }

    /** Simule la décision RADIUS (sans FreeRADIUS) pour vérifier les messages du portail. */
    public function loginTest(): void
    {
        $t = Tickets::findByCode(Request::str('code'));
        $msg = $t === null ? 'Ce code n\'existe pas. Vérifiez-le ou contactez l\'agence.' : (function () use ($t) {
            $u = Tickets::usage($t);
            return match ($u['state']) {
                'exhausted' => 'Le temps de ce ticket est épuisé. Achetez un nouveau forfait.',
                'expired', 'suspended', 'refunded', 'archived' => \App\Domain\RadiusSync::refusalMessage($t + ['status' => $u['state'] === 'expired' ? 'expired' : $t['status']]),
                default => 'ACCEPTÉ (' . $u['label'] . ', reste ' . \App\Core\Fmt::duration($u['remaining_seconds']) . ')',
            };
        })();
        Session::flash('info', Codes::format(Request::str('code')) . ' → ' . $msg);
        Response::redirect('/dev/payments');
    }
}
