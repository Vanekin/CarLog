<?php

declare(strict_types=1);

namespace App\Message;

final readonly class SendReminderEmail
{
    public function __construct(public int $reminderId, public int $version)
    {
    }
}
