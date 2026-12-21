<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\User;
use App\Message\SendVerificationEmail;
use App\Repository\UserRepository;
use App\Service\UserRegistrationService;
use App\Service\VerificationEmailQueue;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class UserRegistrationServiceTest extends TestCase
{
    public function testCreatesUserWithHashedPasswordAndDefaultPermissions(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->willReturn(null);
        $users->expects(self::once())->method('save')->with(self::isInstanceOf(User::class))
            ->willReturnCallback(static function (User $user): void {
                (new \ReflectionProperty(User::class, 'id'))->setValue($user, 42);
            });
        $hashers = new PasswordHasherFactory([User::class => ['algorithm' => 'auto', 'cost' => 4]]);
        $password = bin2hex(random_bytes(16));
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (SendVerificationEmail $message) use ($password): Envelope {
                self::assertSame(42, $message->userId);
                self::assertSame(['userId', 'emailFingerprint'], array_keys((array) $message));
                self::assertTrue(ctype_xdigit($message->emailFingerprint));
                self::assertFalse(str_contains(serialize($message), $password));

                return new Envelope($message);
            },
        );

        $queue = new VerificationEmailQueue($bus, new NullLogger(), bin2hex(random_bytes(16)));
        $service = new UserRegistrationService($users, $hashers, new NullLogger(), $queue);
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
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $existing = new User('owner@example.test', 'Тест', bin2hex(random_bytes(32)));
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->willReturn($existing);
        $users->expects(self::never())->method('save');
        $hashers = $this->createMock(PasswordHasherFactoryInterface::class);
        $hashers->expects(self::never())->method('getPasswordHasher');

        $queue = new VerificationEmailQueue($bus, new NullLogger(), bin2hex(random_bytes(16)));
        $service = new UserRegistrationService($users, $hashers, new NullLogger(), $queue);
        self::assertNull($service->register('Тест', $existing->getEmail(), bin2hex(random_bytes(16))));
    }
}
