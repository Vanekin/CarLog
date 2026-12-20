<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Repository\RecordRepository;
use DateTimeImmutable;

final readonly class StatisticsService
{
    private const CATEGORIES = [
        'maintenance' => 'ТО',
        'repair' => 'Ремонт',
        'fuel' => 'Топливо',
        'insurance' => 'Страховка',
        'fine' => 'Штраф',
        'other' => 'Прочее',
    ];

    public function __construct(
        private RecordRepository $records,
        private CarService $cars,
        private FuelConsumptionCalculator $fuel,
        private MaintenancePredictor $predictor,
    ) {
    }

    /** @return list<array{month: string, label: string, amount: string}> */
    public function monthlyExpenses(Car $car, DateTimeImmutable $today): array
    {
        $names = ['Янв.', 'Февр.', 'Март', 'Апр.', 'Май', 'Июнь', 'Июль', 'Авг.', 'Сент.', 'Окт.', 'Нояб.', 'Дек.'];
        // Сначала переходим на первое число, чтобы 29–31-е не смещали границы.
        $end = $today->modify('first day of next month')->setTime(0, 0);
        $start = $end->modify('-12 months');
        $amounts = $this->records->monthlyExpenses($car, $start, $end);
        $months = [];
        for ($date = $start; $date < $end; $date = $date->modify('+1 month')) {
            $month = $date->format('Y-m');
            $months[] = [
                'month' => $month,
                'label' => $names[(int) $date->format('n') - 1] . ' ' . $date->format('Y'),
                'amount' => $amounts[$month] ?? '0.00',
            ];
        }

        return $months;
    }

    public function maintenance(Car $car, ?int $last): MaintenanceForecast
    {
        return $this->predictor->predict(
            $car->getInitialMileage(),
            $car->getCurrentMileage(),
            $car->getServiceIntervalKm(),
            $last,
        );
    }

    /**
     * @return array{total: string, distance: int, costPerKilometer: ?string,
     *     categories: array<string, array{name: string, amount: string, percentage: string}>,
     *     fuelExpenses: string, liters: string, refuelings: int, averagePrice: ?string,
     *     consumption: ?string, maintenance: MaintenanceForecast}
     */
    public function forCar(Car $car): array
    {
        $rows = $this->records->aggregates($car);
        $distance = $this->cars->ownershipMileage($car);
        $total = '0.00';
        foreach (self::CATEGORIES as $slug => $name) {
            $total = bcadd($total, $rows[$slug]['expenses'] ?? '0.00', 2);
        }

        // Для HALF_UP достаточно сохранить третью цифру частного до финального округления.
        $categories = [];
        foreach (self::CATEGORIES as $slug => $name) {
            $amount = $rows[$slug]['expenses'] ?? '0.00';
            $percentage = $total === '0.00' ? '0.00' : bcround(bcdiv(bcmul($amount, '100', 2), $total, 3), 2);
            $categories[$slug] = compact('name', 'amount', 'percentage');
        }

        $fuel = $rows['fuel'] ?? [];
        $liters = $fuel['liters'] ?? '0.00';

        return [
            'total' => $total,
            'distance' => $distance,
            'costPerKilometer' => $distance === 0 ? null : bcround(bcdiv($total, (string) $distance, 3), 2),
            'categories' => $categories,
            'fuelExpenses' => $categories['fuel']['amount'],
            'liters' => $liters,
            'refuelings' => $fuel['entries'] ?? 0,
            'averagePrice' => $this->fuel->averagePrice($fuel['paid_expenses'] ?? '0.00', $fuel['paid_liters'] ?? '0.00'),
            'consumption' => $this->fuel->consumption($liters, $distance),
            'maintenance' => $this->maintenance($car, $rows['maintenance']['last_service'] ?? null),
        ];
    }
}
