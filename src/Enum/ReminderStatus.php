<?php

declare(strict_types=1);

namespace App\Enum;

enum ReminderStatus: string
{
    case Pending = 'PENDING';
    case Queued = 'QUEUED';
    case Sent = 'SENT';
    case Failed = 'FAILED';
}
