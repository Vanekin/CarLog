<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Car;
use App\Entity\Record;
use App\Form\RecordFilterType;
use App\Repository\RecordRepository;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class RecordHistory
{
    public function __construct(
        private FormFactoryInterface $forms,
        private UrlGeneratorInterface $urls,
        private RecordRepository $records,
    ) {
    }

    public function filters(Request $request, Car $car): FormInterface
    {
        $filters = $this->forms->createNamed('', RecordFilterType::class, null, [
            'action' => $this->urls->generate('app_car_show', ['id' => $car->getId()]),
        ]);
        $filters->submit(array_intersect_key($request->query->all(), $filters->all()));

        return $filters;
    }

    /** @return array{items: list<Record>, total: int, expenses: string, page: int, pages: int} */
    public function page(Request $request, Car $car, FormInterface $filters): array
    {
        $page = filter_var($request->query->all()['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;

        return $this->records->history($car, $page, ...$filters->getData());
    }
}
