<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserRegistrationService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class UserRegistrationServiceTest extends TestCase
{
    public function testCreatesUserWithHashedPasswordAndDefaultPermissions(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->willReturn(null);
        $users->expects(self::once())->method('save')->with(self::isInstanceOf(User::class));
        $hashers = new PasswordHasherFactory([User::class => ['algorithm' => 'auto', 'cost' => 4]]);
        $password = bin2hex(random_bytes(16));

        $service = new UserRegistrationService($users, $hashers, new NullLogger());
        $user = $service->register(' Тест ', ' TEST@Example.test ', $password);

        self::assertNotNull($user);
        self::assertSame('Тест', $user->getName());
        self::assertSame('test@example.test', $user->getUserIdentifier());
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertFalse($user->isVerified());
        self::assertFalse($user->isBlocked());
        self::assertTrue($user->getPassword() !== $password);
        self::assertTrue($hashers->getPasswordHasher($user)->verify($user->getPassword(), $password));
    }

    public function testDuplicateDoesNotHashOrSave(): void
    {
        $existing = new User('owner@example.test', 'Тест', bin2hex(random_bytes(32)));
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->willReturn($existing);
        $users->expects(self::never())->method('save');
        $hashers = $this->createMock(PasswordHasherFactoryInterface::class);
        $hashers->expects(self::never())->method('getPasswordHasher');

        $service = new UserRegistrationService($users, $hashers, new NullLogger());
        self::assertNull($service->register('Тест', $existing->getEmail(), bin2hex(random_bytes(16))));
    }
}
