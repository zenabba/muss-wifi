<?php
declare(strict_types=1);

namespace App\Payments;

final class Exchange
{
    public function __construct(
        public readonly string $kind,
        public readonly ?int $httpStatus,
        public readonly string $request,
        public readonly string $response,
    ) {
    }
}
