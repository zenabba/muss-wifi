<?php
declare(strict_types=1);

namespace App\Sms;

final class SmsResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?string $providerId,
        public readonly string $raw,
    ) {
    }

    public static function sent(?string $providerId, string $raw = ''): self
    {
        return new self(true, $providerId, $raw);
    }

    public static function failed(string $raw): self
    {
        return new self(false, null, $raw);
    }
}
