<?php

declare(strict_types=1);

namespace App\Security;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Throwable;

// Стандартные сообщения могут содержать адрес запроса, SQL и параметры формы.
#[AsMonologProcessor(handler: 'framework')]
final class FrameworkLogProcessor
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $error = $record->context['exception'] ?? null;

        return $record->with(
            message: 'Диагностика Symfony',
            context: $error instanceof Throwable ? [
                'type' => $error::class,
                'file' => basename($error->getFile()),
                'line' => $error->getLine(),
            ] : [],
            extra: [],
        );
    }
}
