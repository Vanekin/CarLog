<?php

declare(strict_types=1);

namespace App\Service;

final class MaintenancePredictor
{
    public function predict(int $initial, int $current, int $interval, ?int $last): MaintenanceForecast
    {
        $next = ($last ?? $initial) + $interval;
        $remaining = $next - $current;
        // Переносим множитель 10 в левую часть, чтобы не округлять порог.
        $state = match (true) {
            $remaining < 0 => 'overdue',
            $remaining === 0 => 'due',
            $remaining * 10 <= $interval => 'soon',
            default => 'normal',
        };

        return new MaintenanceForecast($last, $interval, $next, $remaining, $state);
    }
}
