<?php
declare(strict_types=1);

/** php bin/cron.php <payments|sms|expire|sessions|router|stats|all> */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Domain\Cron;

$task = $argv[1] ?? '';
$tasks = $task === 'all' ? array_keys(Cron::TASKS) : [$task];
$code = 0;
foreach ($tasks as $t) {
    try {
        Cron::run($t);
    } catch (\Throwable $e) {
        fwrite(STDERR, '[' . gmdate('c') . "] $t : " . $e->getMessage() . PHP_EOL);
        error_log("cron $t : " . $e);
        $code = 1;
    }
}
exit($code);
