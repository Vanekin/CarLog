<?php

declare(strict_types=1);

namespace App\Validator;

use Attribute;
use Symfony\Component\Validator\Constraint;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD)]
final class Vin extends Constraint
{
    public string $message = 'Введите 17 цифр или латинских букв без I, O и Q.';
}
