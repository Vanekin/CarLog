<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

final class VerificationQueueException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Не удалось поставить письмо подтверждения в очередь.');
    }
}
