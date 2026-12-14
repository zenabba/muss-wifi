<?php
declare(strict_types=1);

namespace App\Payments;

final class InitiateResult extends ProviderResult
{
    private function __construct(
        public readonly bool $accepted,
        public readonly ?string $operatorReference,
        public readonly ?string $failureReason,
        public readonly ?string $message,
    ) {
    }

    public static function accepted(?string $operatorReference): self
    {
        return new self(true, $operatorReference, null, null);
    }

    public static function refused(string $reason, ?string $message = null): self
    {
        return new self(false, null, $reason, $message);
    }

    public static function error(string $message): self
    {
        return new self(false, null, FailureReason::TECHNICAL, $message);
    }
}
