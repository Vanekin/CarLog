<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Record;

final class RecordDeleteToken
{
    public static function id(Record $record): string
    {
        return 'delete_record_' . $record->getId() . '_' . $record->getMileage();
    }
}
