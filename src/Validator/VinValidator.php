<?php

declare(strict_types=1);

namespace App\Validator;

use App\Entity\Car;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class VinValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Vin) {
            throw new UnexpectedTypeException($constraint, Vin::class);
        }
        if ($value !== null && !is_string($value)) {
            throw new UnexpectedValueException($value, 'string');
        }

        $vin = Car::normalizeVin($value);
        if ($vin !== null && !preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D', $vin)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
