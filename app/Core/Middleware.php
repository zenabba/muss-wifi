<?php
declare(strict_types=1);

namespace App\Core;

final class Middleware
{
    public static function run(string $name): void
    {
        [$name, $arg] = array_pad(explode(':', $name, 2), 2, null);
        match ($name) {
            'auth' => self::auth(),
            'super' => self::super(),
            'csrf' => self::csrf(),
            'perm' => self::perm((string) $arg),
            default => throw new \LogicException("Middleware inconnu : $name"),
        };
    }

    private static function auth(): void
    {
        if (Auth::user() === null) {
            if (Request::wantsJson()) {
                Response::json(['error' => 'Session expirée'], 401);
            }
            Response::redirect('/login');
        }
    }

    private static function super(): void
    {
        self::auth();
        if (!Auth::isSuper()) {
            Response::abort(403, 'Réservé au SuperAdmin.');
        }
    }

    private static function csrf(): void
    {
        if (Request::method() === 'GET') {
            return;
        }
        $token = Request::input('_csrf') ?? Request::header('X-CSRF-Token');
        if (!Session::checkCsrf(is_string($token) ? $token : null)) {
            Response::abort(419, 'Formulaire expiré, rechargez la page.');
        }
    }

    private static function perm(string $permission): void
    {
        self::auth();
        if (!Auth::can($permission)) {
            Response::abort(403, 'Ce droit ne vous a pas été donné par le SuperAdmin.');
        }
    }
}
