<?php
declare(strict_types=1);

namespace App\RouterControl;

use App\Core\Config;

final class Router
{
    public static function control(): RouterControl
    {
        return match (Config::get('ROUTER_DRIVER', 'null')) {
            'pfsense_ssh' => new PfSenseSshControl(),
            default => new NullRouterControl(),
        };
    }
}
