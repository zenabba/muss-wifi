<?php
declare(strict_types=1);

namespace App\Payments;

abstract class ProviderResult
{
    /** @var Exchange[] */
    public array $exchanges = [];

    public function withExchanges(array $exchanges): static
    {
        $this->exchanges = $exchanges;
        return $this;
    }
}
