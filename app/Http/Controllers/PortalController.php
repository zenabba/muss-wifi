<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Config;
use App\Core\Fmt;
use App\Core\Request;
use App\Core\Session;
use App\Core\View;
use App\Domain\Plans;
use App\Domain\Settings;
use App\Domain\Sites;
use App\Payments\PaymentGateway;

/**
 * Portail client (onglets Acheter / J'ai un code).
 * pfSense affiche sa page portal.html, qui ouvre cette page avec :
 *   ?site=<NAS-Identifier>&portal=<$PORTAL_ACTION$>&zone=<$PORTAL_ZONE$>&redirurl=<$PORTAL_REDIRURL$>
 * Le formulaire « J'ai un code » est envoyé directement à pfSense (portal), jamais à la plateforme.
 */
final class PortalController
{
    public function index(): void
    {
        $site = Sites::forPortal(Request::str('site') ?: Session::get('portal_site'));
        if (!$site) {
            \App\Core\Response::abort(503, 'Aucun site configuré.');
        }
        Session::set('portal_site', $site['nas_identifier']);

        $portal = self::safePortalAction(Request::str('portal')) ?? Session::get('portal_action');
        if ($portal) {
            Session::set('portal_action', $portal);
        }
        foreach (['zone', 'redirurl'] as $k) {
            if (Request::str($k) !== '') {
                Session::set('portal_' . $k, mb_substr(Request::str($k), 0, 500));
            }
        }

        $siteId = (int) $site['id'];
        $plans = array_map(static fn($p) => [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'price' => (int) $p['price'],
            'price_label' => Fmt::money($p['price']),
            'mode' => $p['count_mode'],
            'duration' => Fmt::planDuration((int) $p['duration_minutes']),
            'devices' => (int) $p['devices'],
        ], Plans::forSite($siteId, true));

        $operators = [];
        foreach (PaymentGateway::OPERATORS as $op => $label) {
            if (Settings::get('sell_' . $op, $siteId) && PaymentGateway::available($op)) {
                $operators[] = ['id' => $op, 'label' => $label, 'simulated' => PaymentGateway::isSimulated($op)];
            }
        }

        $localHour = Fmt::nowLocal('H:i');
        View::render('portal/index', [
            'site' => $site,
            'title' => Settings::get('portal_title', $siteId),
            'whatsapp' => Settings::get('whatsapp_numbers', $siteId),
            'config' => [
                'plans' => $plans,
                'operators' => $operators,
                'waitSeconds' => 60 * (int) Settings::get('payment_wait_minutes', $siteId),
                'pollMs' => 3000,
                'lateWarning' => $localHour >= Settings::get('late_purchase_hour', $siteId)
                    ? 'Le Wi-Fi ferme à ' . Settings::get('opening_end', $siteId) . '. Pour un forfait à durée fixe, la durée continue de courir pendant la fermeture.'
                    : null,
                'closed' => Settings::get('open_24h', $siteId) ? null : [Settings::get('opening_start', $siteId), Settings::get('opening_end', $siteId)],
                'portal' => $portal,
                'zone' => Session::get('portal_zone'),
                'redirurl' => Session::get('portal_redirurl'),
                'csrf' => Session::csrfToken(),
                'base' => View::base(),
                'tab' => Request::str('tab') === 'code' ? 'code' : 'buy',
                'error' => mb_substr(Request::str('error'), 0, 200) ?: null,
                'prefill' => preg_replace('/[^A-Za-z0-9-]/', '', Request::str('code')),
                'simulated' => Config::get('APP_ENV') === 'local',
            ],
        ]);
    }

    /** N'accepte que l'adresse du portail pfSense (IP privée, ou hôte listé dans PORTAL_ALLOWED_HOSTS). */
    public static function safePortalAction(string $url): ?string
    {
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = array_filter(array_map('trim', explode(',', (string) Config::get('PORTAL_ALLOWED_HOSTS', ''))));
        $isPrivate = filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        return ($isPrivate || in_array($host, $allowed, true)) ? $url : null;
    }
}
