<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Car;
use App\Entity\User;
use App\Security\CarVoter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

final class CarVoterTest extends TestCase
{
    public function testOnlyAuthenticatedOwnerCanAccessCar(): void
    {
        $voter = new CarVoter(new NullLogger());
        $car = $this->createStub(Car::class);
        $owner = $this->createStub(User::class);
        $owner->method('getId')->willReturn(1);
        $car->method('getOwner')->willReturn($owner);
        $guest = $this->createStub(TokenInterface::class);
        self::assertSame(CarVoter::ACCESS_DENIED, $voter->vote($guest, $car, [CarVoter::ACCESS]));
        self::assertSame(CarVoter::ACCESS_ABSTAIN, $voter->vote($guest, null, [CarVoter::ACCESS]));
        self::assertSame(CarVoter::ACCESS_ABSTAIN, $voter->vote($guest, $car, ['OTHER']));

        foreach ([[1, false, 1], [1, true, -1], [2, false, -1], [null, false, -1]] as [$id, $blocked, $expected]) {
            $user = $this->createStub(User::class);
            $user->method('getId')->willReturn($id);
            $user->method('isBlocked')->willReturn($blocked);
            $token = $this->createStub(TokenInterface::class);
            $token->method('getUser')->willReturn($user);
            self::assertSame($expected, $voter->vote($token, $car, [CarVoter::ACCESS]));
        }
    }
}
