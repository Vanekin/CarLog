<?php

declare(strict_types=1);

namespace App\Message;

final readonly class SendVerificationEmail
{
    public function __construct(public int $userId, public string $emailFingerprint)
    {
    }
}
