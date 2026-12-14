<?php
declare(strict_types=1);

namespace App\Payments;

final class StatusResult extends ProviderResult
{
    public const PAID = 'paid';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const UNKNOWN = 'unknown';

    private function __construct(
        public readonly string $status,
        public readonly ?int $amount,
        public readonly ?string $operatorReference,
        public readonly ?string $failureReason,
        public readonly ?string $message,
    ) {
    }

    public static function paid(int $confirmedAmount, ?string $operatorReference): self
    {
        return new self(self::PAID, $confirmedAmount, $operatorReference, null, null);
    }

    public static function pending(): self
    {
        return new self(self::PENDING, null, null, null, null);
    }

    public static function failed(string $reason, ?string $message = null): self
    {
        return new self(self::FAILED, null, null, $reason, $message);
    }

    public static function unknown(string $message): self
    {
        return new self(self::UNKNOWN, null, null, null, $message);
    }
}
