<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\UserAdminService;
use App\Service\VerificationEmailQueue;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasher;

final class UserAdminServiceTest extends TestCase
{
    private User $user;
    private TestHandler $log;
    private UserPasswordHasher $hasher;

    protected function setUp(): void
    {
        $this->user = new User('owner@example.test', 'Имя', bin2hex(random_bytes(16)));
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->user, 17);
        $this->log = new TestHandler();
        $this->hasher = new UserPasswordHasher(new PasswordHasherFactory([
            User::class => ['algorithm' => 'auto', 'cost' => 4],
        ]));
    }

    private function service(UserRepository $users, EntityManagerInterface $em, int $sent = 0): UserAdminService
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly($sent))->method('dispatch')
            ->willReturnCallback(static fn (object $message) => new Envelope($message));
        $queue = new VerificationEmailQueue($bus, new NullLogger(), bin2hex(random_bytes(16)));

        return new UserAdminService($users, $this->hasher, new Logger('app', [$this->log]), $em, $queue);
    }

    public function testChangesAndEvents(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->with('new@example.test')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(4))->method('wrapInTransaction')
            ->willReturnCallback(static fn (callable $work): bool => $work());
        $service = $this->service($users, $em, 1);
        $user = $this->user;
        $before = clone $user;
        $email = ' OWNER@example.test ';
        self::assertSame([], $service->update($user, ' Правка ', $email, '', true, true));
        self::assertSame('Правка', $user->getName());
        self::assertSame($before->getEmail(), $user->getEmail());
        self::assertTrue(hash_equals($before->getPassword(), $user->getPassword()));
        self::assertTrue($user->isVerified());
        self::assertTrue($user->isBlocked());
        self::assertSame([], $service->update($user, 'Правка', $email, null, true, true));
        $password = bin2hex(random_bytes(12));
        self::assertSame([], $service->update($user, 'Правка', ' NEW@example.test ', $password, true, false));
        self::assertSame('new@example.test', $user->getEmail());
        self::assertFalse($user->isVerified());
        self::assertFalse($user->isBlocked());
        self::assertTrue($this->hasher->isPasswordValid($user, $password));
        self::assertSame([], $service->update($user, 'Правка', $user->getEmail(), null, true, false));
        self::assertSame([], $service->update($user, 'Правка', $user->getEmail(), null, false, false));
        self::assertFalse($user->isVerified());
        self::assertSame($before->getId(), $user->getId());
        self::assertSame($before->getCreatedAt(), $user->getCreatedAt());
        self::assertSame($before->getRoles(), $user->getRoles());

        $messages = [];
        foreach ($this->log->getRecords() as $record) {
            self::assertSame(Level::Info, $record->level);
            self::assertSame(['targetUserId' => $user->getId(), 'actor' => 'root'], $record->context);
            $messages[] = $record->message;
        }
        self::assertSame([
            'Данные пользователя изменены администратором',
            'Пользователь заблокирован администратором',
            'Email подтверждён администратором',
            'Данные пользователя изменены администратором',
            'Пароль пользователя изменён администратором',
            'Пользователь разблокирован администратором',
            'Подтверждение email снято администратором',
            'Email подтверждён администратором',
            'Подтверждение email снято администратором',
        ], $messages);
    }

    public function testConcurrentDuplicateDoesNotLogSuccess(): void
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('loadUserByIdentifier')->willReturn(null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('wrapInTransaction')->willThrowException(
            $this->createStub(UniqueConstraintViolationException::class),
        );

        $errors = $this->service($users, $em)->update($this->user, 'Имя', 'new@example.test', null, true, true);
        self::assertArrayHasKey('email', $errors);
        self::assertCount(0, $this->log->getRecords());
    }
}
