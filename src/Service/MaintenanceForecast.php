<?php

declare(strict_types=1);

namespace App\Service;

final readonly class MaintenanceForecast
{
    public bool $fromPurchase;
    public int $overdue;

    public function __construct(
        public ?int $last,
        public int $interval,
        public int $next,
        public int $remaining,
        public string $state,
    ) {
        $this->fromPurchase = $last === null;
        $this->overdue = max(0, -$remaining);
    }
}
