<?php
declare(strict_types=1);

namespace App\Sms\Providers;

use App\Sms\SmsProvider;
use App\Sms\SmsResult;

/** N'envoie rien : écrit les SMS dans storage/logs/sms.log (tests, avant le choix du fournisseur). */
final class LogSmsProvider implements SmsProvider
{
    public function send(string $phone, string $text, string $sender): SmsResult
    {
        $line = sprintf("[%s] %s → +%s : %s\n", gmdate('Y-m-d H:i:s'), $sender, $phone, $text);
        file_put_contents(BASE_PATH . '/storage/logs/sms.log', $line, FILE_APPEND | LOCK_EX);
        return SmsResult::sent('LOG-' . bin2hex(random_bytes(4)), 'écrit dans sms.log');
    }

    public function balance(): ?int
    {
        return null;
    }
}
