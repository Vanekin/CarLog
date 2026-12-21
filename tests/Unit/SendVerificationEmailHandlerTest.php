<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\User;
use App\Message\SendVerificationEmail;
use App\MessageHandler\SendVerificationEmailHandler;
use App\MessageHandler\VerificationFailureListener;
use App\Repository\UserRepository;
use App\Service\VerificationEmailQueue;
use App\Service\VerificationQueueException;
use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use SymfonyCasts\Bundle\VerifyEmail\Model\VerifyEmailSignatureComponents;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final class SendVerificationEmailHandlerTest extends TestCase
{
    private User $user;
    private TestHandler $log;
    private Logger $logger;
    private VerificationEmailQueue $queue;
    private SendVerificationEmail $message;

    protected function setUp(): void
    {
        $this->user = new User('owner@example.test', 'Владелец', bin2hex(random_bytes(16)));
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->user, 7);
        $this->log = new TestHandler();
        $this->logger = new Logger('app', [$this->log]);
        $this->queue = new VerificationEmailQueue(
            $this->createStub(MessageBusInterface::class),
            $this->logger,
            bin2hex(random_bytes(16)),
        );
        $this->message = new SendVerificationEmail(7, $this->queue->fingerprint($this->user));
    }

    private function handler(MailerInterface $mailer): SendVerificationEmailHandler
    {
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::once())->method('forVerification')->with(7)->willReturn($this->user);
        $helper = $this->createMock(VerifyEmailHelperInterface::class);
        $helper->expects(self::once())->method('generateSignature')
            ->with('app_verify_email', '7', $this->user->getEmail(), ['id' => 7])
            ->willReturn(new VerifyEmailSignatureComponents(
                new DateTimeImmutable('+1 day'),
                'https://localhost/verify/email',
                time(),
            ));

        return new SendVerificationEmailHandler($users, $this->queue, $helper, $mailer, $this->logger);
    }

    public function testSend(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(function (TemplatedEmail $email): void {
            self::assertSame('Подтверждение электронной почты — Бортжурнал', $email->getSubject());
            self::assertSame('noreply@bortjournal.local', $email->getFrom()[0]->getAddress());
            self::assertSame($this->user->getEmail(), $email->getTo()[0]->getAddress());
            self::assertSame('email/verification.html.twig', $email->getHtmlTemplate());
            self::assertSame($this->user->getName(), $email->getContext()['name']);
            self::assertSame('https://localhost/verify/email', $email->getContext()['url']);
        });
        ($this->handler($mailer))($this->message);
        self::assertCount(1, $this->log->getRecords());
        self::assertSame(['userId' => 7], $this->log->getRecords()[0]->context);
        self::assertSame(Level::Info, $this->log->getRecords()[0]->level);
    }

    public function testStale(): void
    {
        $verified = clone $this->user;
        $verified->verifyEmail();
        $changed = clone $this->user;
        $changed->updateAccount('Имя', 'new@example.test', null, false, false);
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::exactly(3))->method('forVerification')->with(7)->willReturn(null, $verified, $changed);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $helper = $this->createMock(VerifyEmailHelperInterface::class);
        $helper->expects(self::never())->method('generateSignature');
        $handler = new SendVerificationEmailHandler($users, $this->queue, $helper, $mailer, $this->logger);
        for ($i = 0; $i < 3; ++$i) {
            $handler($this->message);
            self::assertStringContainsString('пропущена', $this->log->getRecords()[$i]->message);
        }
    }

    public function testSmtpExceptionPropagates(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $marker = bin2hex(random_bytes(16));
        $failure = new TransportException('550 ' . $marker . '@example.test', 550);
        $failure->appendDebug($marker);
        $mailer->expects(self::once())->method('send')->willThrowException($failure);
        try {
            ($this->handler($mailer))($this->message);
            self::fail('Ожидалось исключение SMTP');
        } catch (TransportException $error) {
            self::assertCount(0, $this->log->getRecords());
            self::assertSame(550, $error->getCode());
            self::assertFalse(str_contains(serialize(ErrorDetailsStamp::create($error)), $marker));
            self::assertFalse(str_contains($error->getMessage(), $marker));
            self::assertSame('', $error->getDebug());
        }
    }

    public function testErrorsDoNotExposePrivateData(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $marker = bin2hex(random_bytes(16));
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException($marker));
        $queue = new VerificationEmailQueue($bus, $this->logger, bin2hex(random_bytes(16)));
        try {
            $queue->enqueue($this->user, 'root');
            self::fail('Ожидалась ошибка очереди');
        } catch (VerificationQueueException) {
            self::assertFalse($this->log->hasInfoRecords());
        }
        $listener = new VerificationFailureListener($this->logger);
        foreach ([0, 1, 2, 3] as $retry) {
            $envelope = new Envelope($this->message, [new RedeliveryStamp($retry)]);
            $event = new WorkerMessageFailedEvent($envelope, 'async', new TransportException($marker));
            if ($retry < 3) {
                $event->setForRetry();
            }
            $listener($event);
            self::assertSame($retry + 1, $this->log->getRecords()[$retry + 1]->context['attempt']);
        }
        self::assertSame(
            [Level::Error, Level::Warning, Level::Warning, Level::Warning, Level::Error],
            array_column($this->log->getRecords(), 'level'),
        );
        self::assertFalse(str_contains(serialize($this->log->getRecords()), $marker));
    }
}
