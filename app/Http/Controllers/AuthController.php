<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Totp;
use App\Core\View;

final class AuthController
{
    public function loginForm(): void
    {
        if (Auth::user()) {
            Response::redirect(Auth::isSuper() ? '/super' : '/admin');
        }
        View::render('auth/login', ['error' => Session::takeFlashes()], 'layouts/bare');
    }

    public function login(): void
    {
        $r = Auth::attemptPassword(Request::str('email'), (string) Request::input('password', ''));
        if (!$r['ok']) {
            Session::flash('error', $r['error']);
            Response::redirect('/login');
        }
        if (!self::twoFactorRequired()) {
            $admin = Auth::pendingAdmin();
            Auth::completeSecondFactor($admin);
            Response::redirect($admin['role'] === 'superadmin' ? '/super' : '/admin');
        }
        Response::redirect('/login/2fa');
    }

    /** REQUIRE_2FA=0 dans le .env désactive la double authentification (cahier des charges : obligatoire en exploitation). */
    public static function twoFactorRequired(): bool
    {
        return Config::get('REQUIRE_2FA', '1') !== '0';
    }

    /** Double authentification obligatoire : configuration au 1er passage, puis code à chaque connexion. */
    public function twoFactorForm(): void
    {
        $admin = Auth::pendingAdmin();
        if (!$admin) {
            Response::redirect('/login');
        }
        $setup = !$admin['totp_enabled'];
        $secret = null;
        if ($setup) {
            $secret = Session::get('totp_setup_secret') ?: Totp::generateSecret();
            Session::set('totp_setup_secret', $secret);
        }
        View::render('auth/2fa', [
            'setup' => $setup,
            'secret' => $secret,
            'uri' => $secret ? Totp::uri($secret, $admin['email']) : null,
            'errors' => Session::takeFlashes(),
        ], 'layouts/bare');
    }

    public function twoFactor(): void
    {
        $admin = Auth::pendingAdmin();
        if (!$admin) {
            Response::redirect('/login');
        }
        $bucket = '2fa:' . $admin['id'];
        if (!RateLimiter::attempt($bucket, 6, 600)) {
            Session::flash('error', 'Trop d\'essais. Réessayez dans 10 minutes.');
            Response::redirect('/login/2fa');
        }
        $code = Request::str('code');
        if (!$admin['totp_enabled']) {
            $secret = (string) Session::get('totp_setup_secret');
            if (!Totp::verify($secret, $code)) {
                Session::flash('error', 'Code incorrect. Vérifiez l\'heure de votre téléphone.');
                Response::redirect('/login/2fa');
            }
            Db::run('UPDATE admins SET totp_secret = ?, totp_enabled = 1 WHERE id = ?', [Crypto::encrypt($secret), $admin['id']]);
            Session::forget('totp_setup_secret');
        } elseif (!Totp::verify((string) Crypto::decrypt($admin['totp_secret']), $code)) {
            Session::flash('error', 'Code incorrect.');
            Response::redirect('/login/2fa');
        }
        RateLimiter::clear($bucket);
        Auth::completeSecondFactor($admin);
        Response::redirect($admin['role'] === 'superadmin' ? '/super' : '/admin');
    }

    public function logout(): void
    {
        Auth::logout();
        Response::redirect('/login');
    }
}
