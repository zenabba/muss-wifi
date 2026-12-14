<?php
declare(strict_types=1);

use App\Core\Config;

define('BASE_PATH', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Toutes les dates sont stockées en UTC ; l'affichage se fait en heure du Cameroun.
date_default_timezone_set('UTC');

Config::load(getenv('MUSS_ENV_FILE') ?: BASE_PATH . '/.env');

if (Config::get('APP_ENV') === 'local') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}
ini_set('log_errors', '1');
ini_set('error_log', BASE_PATH . '/storage/logs/php-error.log');
