<?php
declare(strict_types=1);

namespace App\RouterControl;

final class CommandResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $message = '',
        public readonly string $output = '',
    ) {
    }
}
