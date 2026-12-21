<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\UserRepository;
use App\Service\EmailVerificationService;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final class EmailVerificationServiceTest extends TestCase
{
    public function testMalformedParametersDoNotLockAccountsOrEnterLogs(): void
    {
        $log = new TestHandler();
        $users = $this->createMock(UserRepository::class);
        $users->expects(self::never())->method('forVerification');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('wrapInTransaction');
        $service = new EmailVerificationService(
            $users,
            $em,
            $this->createStub(VerifyEmailHelperInterface::class),
            new Logger('app', [$log]),
        );
        $marker = bin2hex(random_bytes(16));
        $params = ['id' => '1', 'signature' => $marker, 'token' => $marker, 'expires' => (string) time()];
        foreach ([['id' => '0'], ['id' => '2147483648'], ['signature' => []], ['token' => '']] as $invalid) {
            $request = Request::create('/verify/email', 'GET', $invalid + $params);
            self::assertSame(EmailVerificationService::INVALID, $service->verify($request));
        }
        self::assertCount(4, $log->getRecords());
        foreach ($log->getRecords() as $record) {
            self::assertSame(Level::Warning, $record->level);
            self::assertSame(EmailVerificationService::INVALID, $record->message);
            self::assertSame([], $record->context);
        }
    }
}
