<?php

declare(strict_types=1);

namespace App\Service;

final class FuelConsumptionCalculator
{
    public function consumption(string $liters, int $distance): ?string
    {
        if ($distance <= 0 || bccomp($liters, '0', 2) <= 0) {
            return null;
        }

        return bcround(bcdiv(bcmul($liters, '100', 2), (string) $distance, 3), 2);
    }

    public function averagePrice(string $paidExpenses, string $paidLiters): ?string
    {
        if (bccomp($paidLiters, '0', 2) <= 0) {
            return null;
        }

        return bcround(bcdiv($paidExpenses, $paidLiters, 3), 2);
    }
}
