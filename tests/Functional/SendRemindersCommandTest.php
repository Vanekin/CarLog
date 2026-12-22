<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Command\SendRemindersCommand;
use App\Entity\Car;
use App\Entity\Reminder;
use App\Entity\User;
use App\Message\SendReminderEmail;
use App\Message\SendVerificationEmail;
use App\MessageHandler\ReminderFailureListener;
use App\MessageHandler\SendReminderEmailHandler;
use App\MessageHandler\VerificationFailureListener;
use App\Repository\ReminderRepository;
use App\Service\ReminderQueue;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;

final class SendRemindersCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $db;
    private Car $car;
    private CommandTester $command;
    private int $start;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        self::assertSame('test', $kernel->getEnvironment());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        // Новые сообщения параллельных процессов не должны попадать в проверяемую выборку.
        $this->db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        // LIKE не переносит внешние ключи. Каскад проверяем на настоящей таблице в ReminderTest.
        $this->db->executeStatement('CREATE TEMP TABLE reminder (LIKE public.reminder INCLUDING ALL) ON COMMIT DROP');
        $this->start = (int) $this->db->fetchOne('SELECT MAX(id) FROM messenger_messages');
        $this->car = $this->car();
        $this->command = new CommandTester((new Application($kernel))->find('app:reminders:send'));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    private function car(bool $verified = true, bool $blocked = false): Car
    {
        $user = new User(bin2hex(random_bytes(8)) . '@example.test', 'Тест', bin2hex(random_bytes(16)));
        if ($verified) {
            $user->verifyEmail();
        }
        $this->em->persist($user);
        $car = new Car($user, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable(), 0, 1000, 10000);
        $this->em->persist($car);
        $this->em->flush();
        if ($blocked) {
            $this->db->update('app_user', ['is_blocked' => 1], ['id' => $user->getId()]);
        }

        return $car;
    }

    private function add(?int $km = 1000, ?string $date = null, ?Car $car = null): int
    {
        $reminder = new Reminder($car ?? $this->car, '<ТО>', $date ? new DateTimeImmutable($date) : null, $km);
        $this->em->persist($reminder);
        $this->em->flush();

        return (int) $reminder->getId();
    }

    private function check(int $id, string $status, int $version = 0): void
    {
        self::assertSame(
            [$status, $version, $status === 'SENT'],
            $this->db->fetchNumeric('SELECT status, dispatch_version, sent_at IS NOT NULL FROM reminder WHERE id = ?', [$id]),
        );
    }

    /** @return list<SendReminderEmail> */
    private function messages(): array
    {
        $messages = [];
        $serializer = new PhpSerializer();
        foreach ($this->db->fetchFirstColumn(
            "SELECT body FROM messenger_messages WHERE queue_name = 'async' AND id > ? ORDER BY id",
            [$this->start],
        ) as $body) {
            $message = $serializer->decode(['body' => $body])->getMessage();
            if (!$message instanceof SendReminderEmail) {
                self::fail('Неожиданный тип сообщения в очереди напоминаний.');
            }
            $messages[] = $message;
        }

        return $messages;
    }

    public function testSelectionStatisticsAndSecondRun(): void
    {
        self::assertSame(0, $this->command->execute([]));
        self::assertStringContainsString('Подходящих напоминаний не найдено', $this->command->getDisplay());
        $due = [
            $this->add(null, '+3 days'), $this->add(1500), $this->add(1501, '+2 days'),
            $this->add(1000, '+4 days'), $this->add(1100, 'today'), $this->add(900), $this->add(null, 'yesterday'),
        ];
        $later = $this->add(1501, '+4 days');
        $unverified = $this->car(false);
        $inactive = $this->add(1501, null, $unverified);
        $denied = $this->add(car: $unverified);
        $blocked = $this->add(car: $this->car(true, true));
        self::assertSame(0, $this->command->execute([]));
        foreach (['напоминаний: 9', 'в очередь: 7', 'аккаунта: 2', 'ошибок: 0'] as $line) {
            self::assertStringContainsString($line, $this->command->getDisplay());
        }
        self::assertSame(0, $this->command->execute([]));
        self::assertStringContainsString('не найдено', $this->command->getDisplay());
        self::assertSame($due, array_column($this->messages(), 'reminderId'));
        foreach ($due as $id) {
            $this->check($id, 'QUEUED', 1);
        }
        $this->check($later, 'PENDING');
        $this->check($inactive, 'PENDING');
        $this->check($blocked, 'FAILED');
        $this->check($denied, 'FAILED');
    }

    public function testRollbackAfterTransportInsertAndContinuation(): void
    {
        $first = $this->add();
        $second = $this->add();
        $real = self::getContainer()->get(MessageBusInterface::class);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            function (SendReminderEmail $message) use ($real, $first): Envelope {
                $envelope = $real->dispatch($message);
                if ($message->reminderId === $first) {
                    throw new \RuntimeException('После INSERT');
                }

                return $envelope;
            },
        );
        $queue = new ReminderQueue($this->db, self::getContainer()->get(ReminderRepository::class), $bus, new NullLogger());
        $test = new CommandTester(new SendRemindersCommand($queue));
        self::assertSame(1, $test->execute([]));
        self::assertStringContainsString('ошибок: 1', $test->getDisplay());
        $this->check($first, 'PENDING');
        $this->check($second, 'QUEUED', 1);
        self::assertSame([$second], array_column($this->messages(), 'reminderId'));
        self::assertSame(0, $this->command->execute([]));
        $this->check($first, 'QUEUED', 1);
    }

    public function testHandlerChecksOwnerAndMissingReminder(): void
    {
        $id = $this->add();
        $other = $this->car();
        $second = $this->add(car: $other);
        $third = $this->add();
        $this->command->execute([]);
        $this->db->update('app_user', ['is_verified' => 0], ['id' => $this->car->getOwner()->getId()]);
        $this->db->update('app_user', ['is_blocked' => 1], ['id' => $other->getOwner()->getId()]);
        $this->db->delete('reminder', ['id' => $third]);
        $handler = self::getContainer()->get(SendReminderEmailHandler::class);
        foreach ($this->messages() as $message) {
            $handler($message);
        }
        $this->check($id, 'FAILED', 1);
        $this->check($second, 'FAILED', 1);
        self::assertEmailCount(0);
    }

    public function testRetriesStaleFailureAndSuccessfulDelivery(): void
    {
        $id = $this->add(1100, 'today');
        $this->command->execute([]);
        [$old] = $this->messages();
        $mailer = $this->createMock(MailerInterface::class);
        $marker = bin2hex(random_bytes(10));
        $mailer->expects(self::once())->method('send')->willThrowException(new TransportException($marker));
        $broken = new SendReminderEmailHandler(
            self::getContainer()->get(ReminderRepository::class),
            $this->em,
            $mailer,
            new NullLogger(),
        );
        try {
            $broken($old);
            self::fail('Ожидался отказ транспорта');
        } catch (TransportException $error) {
            self::assertFalse(str_contains(serialize(ErrorDetailsStamp::create($error)), $marker));
        }
        $listener = self::getContainer()->get(ReminderFailureListener::class);
        $error = new TransportException();
        $temporary = new WorkerMessageFailedEvent(new Envelope($old), 'async', $error);
        $temporary->setForRetry();
        $listener($temporary);
        $listener(new WorkerMessageFailedEvent(new Envelope(new SendVerificationEmail($id, '')), 'async', $error));
        $this->check($id, 'QUEUED', 1);
        $final = new WorkerMessageFailedEvent(new Envelope($old), 'async', $error);
        (new VerificationFailureListener(new NullLogger()))($final);
        $listener($final);
        $this->check($id, 'FAILED', 1);
        // Как и штатный worker, после завершения события сбрасываем кэш ORM.
        $this->em->clear();
        $item = $this->em->find(Reminder::class, $id);
        self::assertInstanceOf(Reminder::class, $item);
        $item->edit($item->getTitle(), $item->getDueDate(), $item->getDueMileage());
        $this->em->flush();
        $handler = self::getContainer()->get(SendReminderEmailHandler::class);
        $handler($old);
        $this->check($id, 'PENDING', 1);
        $this->command->execute([]);
        [, $new] = $this->messages();
        $handler($old);
        $listener($final);
        $this->check($id, 'QUEUED', 2);
        self::assertEmailCount(0);
        $handler($new);
        $handler($new);
        $listener(new WorkerMessageFailedEvent(new Envelope($new), 'async', $error));
        $this->check($id, 'SENT', 2);
        self::assertEmailCount(1);
        self::assertQueuedEmailCount(0);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('&lt;ТО&gt;', (string) $email->getHtmlBody());
        self::assertStringContainsString('Осталось 100 км', (string) $email->getTextBody());
        self::assertStringContainsString('https://localhost/cars/', (string) $email->getTextBody());
        $this->command->execute([]);
        self::assertCount(2, $this->messages());
    }

    /** @return iterable<array{int}> */
    public static function batchSizes(): iterable
    {
        foreach ([1, 99, 100, 101, 207] as $size) {
            yield [$size];
        }
    }

    #[DataProvider('batchSizes')]
    public function testNoGapsOrDuplicateMessagesAcrossBatches(int $size): void
    {
        $ids = $this->db->fetchFirstColumn(
            "INSERT INTO reminder (car_id, title, due_mileage, status, created_at)
             SELECT ?, 'ТО', 1500, 'PENDING', now() FROM generate_series(1, ?) RETURNING id",
            [$this->car->getId(), $size],
        );
        sort($ids);
        self::assertSame(0, $this->command->execute([]));
        self::assertStringContainsString("Поставлено в очередь: $size", $this->command->getDisplay());
        self::assertSame(0, $this->command->execute([]));
        self::assertStringContainsString('не найдено', $this->command->getDisplay());
        self::assertSame($ids, array_column($this->messages(), 'reminderId'));
        self::assertSame($size, $this->db->fetchOne(
            "SELECT count(*) FROM reminder WHERE status = 'QUEUED' AND dispatch_version = 1 AND sent_at IS NULL",
        ));
    }

    public function testSqlMatchesCalendarRulesAndMaximumMileage(): void
    {
        $repository = self::getContainer()->get(ReminderRepository::class);
        $now = new DateTimeImmutable('2028-02-26 23:59:59');
        $ids = [
            $this->add(null, '2028-02-29'),
            $this->add(1500, '2028-03-01'),
            $this->add(1501, '2028-02-29'),
        ];
        $this->add(1501, '2028-03-01');
        $this->add(null, '2028-03-01');
        self::assertSame($ids, $repository->candidates($now, 0));
        $this->db->update('car', ['current_mileage' => 2147483647], ['id' => $this->car->getId()]);
        $last = $this->add(2147483647);
        $queue = self::getContainer()->get(ReminderQueue::class);
        self::assertSame(['found' => 5, 'queued' => 5, 'rejected' => 0, 'errors' => 0], $queue->run($now));
        $this->check($last, 'QUEUED', 1);
    }

    public function testAddressIsReadAgainBeforeDelivery(): void
    {
        $first = $this->add();
        $second = $this->add();
        $this->command->execute([]);
        [$before, $after] = $this->messages();
        $owner = ['id' => $this->car->getOwner()->getId()];
        $address = bin2hex(random_bytes(8)) . '@example.test';
        $this->db->update('app_user', ['email' => $address, 'is_verified' => 0], $owner);
        $handler = self::getContainer()->get(SendReminderEmailHandler::class);
        $handler($before);
        $this->check($first, 'FAILED', 1);
        self::assertEmailCount(0);
        $this->db->update('app_user', ['is_verified' => 1], $owner);
        $handler($after);
        $this->check($second, 'SENT', 1);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertTrue($email->getTo()[0]->getAddress() === $address);
        self::assertStringNotContainsString('Дата события', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('Дата события', (string) $email->getTextBody());
        self::assertStringContainsString('<ТО>', (string) $email->getTextBody());
    }

    public function testFinalFailureAfterDatabaseRejectsSent(): void
    {
        $id = $this->add();
        $this->command->execute([]);
        [$message] = $this->messages();
        // Имитируем отказ записи после приёма письма только во временной таблице.
        $this->db->executeStatement("ALTER TABLE pg_temp.reminder ADD CHECK (status <> 'SENT')");
        $handler = self::getContainer()->get(SendReminderEmailHandler::class);
        try {
            $handler($message);
            self::fail('Ожидался отказ записи SENT');
        } catch (\RuntimeException $error) {
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('<ТО>', serialize(ErrorDetailsStamp::create($error)));
            self::assertFalse($this->em->isOpen());
            self::assertEmailCount(1);
            $this->check($id, 'QUEUED', 1);
            $listener = self::getContainer()->get(ReminderFailureListener::class);
            $listener(new WorkerMessageFailedEvent(new Envelope($message), 'async', $error));
            $this->check($id, 'FAILED', 1);
        }
    }
}
