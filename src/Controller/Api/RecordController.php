<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Record;
use App\Security\CarVoter;
use App\Security\RecordDeleteToken;
use App\Service\RecordHistory;
use App\Service\RecordService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class RecordController extends AbstractController
{
    public function __construct(
        private readonly RecordService $service,
        private readonly RecordHistory $history,
        private readonly CsrfTokenManagerInterface $tokens,
    ) {
    }

    #[Route('/api/records/{id}', name: 'api_record_delete', requirements: ['id' => '\d{1,10}'], methods: ['DELETE'])]
    public function delete(Request $request, Record $record): JsonResponse
    {
        $car = $record->getCar();
        $this->denyAccessUnlessGranted(CarVoter::ACCESS, $car);
        if (!$this->isCsrfTokenValid(RecordDeleteToken::id($record), $request->headers->get('X-CSRF-TOKEN'))) {
            throw $this->createAccessDeniedException();
        }
        if ($request->getContent() !== '') {
            throw new BadRequestHttpException();
        }

        $filters = $this->history->filters($request, $car);
        if (!$filters->isValid()) {
            throw new UnprocessableEntityHttpException();
        }

        $id = $record->getId();
        if (!$this->service->delete($record)) {
            throw new ConflictHttpException();
        }

        // Транзакция завершилась. Читаем страницу заново с учётом сдвига строк.
        $page = $this->history->page($request, $car, $filters);
        $page['items'] = array_map($this->row(...), $page['items']);

        return new JsonResponse(['deletedId' => $id, 'history' => $page], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, int|string|null> */
    private function row(Record $record): array
    {
        $params = ['id' => $record->getId()];

        return $params + [
            'date' => $record->getDate()->format('Y-m-d'),
            'category' => $record->getCategory()->getName(),
            'slug' => $record->getCategory()->getSlug(),
            'mileage' => $record->getMileage(),
            'amount' => $record->getAmount(),
            'liters' => $record->getLiters(),
            'description' => $record->getDescription(),
            'editUrl' => $this->generateUrl('app_record_edit', $params),
            'deleteUrl' => $this->generateUrl('app_record_delete', $params),
            'apiUrl' => $this->generateUrl('api_record_delete', $params),
            'token' => $this->tokens->getToken(RecordDeleteToken::id($record))->getValue(),
        ];
    }
}
