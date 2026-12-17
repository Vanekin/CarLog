<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Validator\Vin;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class VinValidatorTest extends TestCase
{
    public function testOptionalAndNormalizedVin(): void
    {
        $validator = Validation::createValidator();
        foreach ([null, '', '  ', ' abc12345678901234 ', '12345678901234567'] as $value) {
            self::assertCount(0, $validator->validate($value, new Vin()));
        }
    }

    public function testLengthAndAlphabet(): void
    {
        $validator = Validation::createValidator();
        foreach (['I', 'o', 'Q', 'А', '!', ' ', '', 'AB'] as $part) {
            $violations = $validator->validate('12345678' . $part . '12345678', new Vin());
            self::assertCount(1, $violations);
            self::assertSame((new Vin())->message, $violations[0]->getMessage());
        }
    }
}
