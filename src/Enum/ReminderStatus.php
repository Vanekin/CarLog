<?php

declare(strict_types=1);

namespace App\Enum;

enum ReminderStatus: string
{
    case Pending = 'PENDING';
    case Queued = 'QUEUED';
    case Sent = 'SENT';
    case Failed = 'FAILED';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Ожидает',
            self::Queued => 'В очереди',
            self::Sent => 'Отправлено',
            self::Failed => 'Ошибка отправки',
        };
    }

    public function editable(): bool
    {
        return $this === self::Pending || $this === self::Failed;
    }

    public function deletable(): bool
    {
        return $this !== self::Queued;
    }
}
