<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Message\SendVerificationEmail;
use App\MessageHandler\SendVerificationEmailHandler;
use App\Repository\UserRepository;
use App\Service\UserAdminService;
use App\Service\UserRegistrationService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Mime\Email;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

final class EmailVerificationTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private User $owner;
    private string $password;
    private string $url;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->password = bin2hex(random_bytes(16));
        $this->owner = $this->account('Владелец');
        $this->url = $this->link();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        if (isset($this->client) && $this->client->getCookieJar()->all() !== []) {
            $this->client->getRequest()->getSession()->invalidate();
        }
        parent::tearDown();
    }

    private function account(string $name): User
    {
        $user = self::getContainer()->get(UserRegistrationService::class)
            ->register($name, bin2hex(random_bytes(10)) . '@example.test', $this->password);
        self::assertNotNull($user);

        return $user;
    }

    private function link(bool $expired = false): string
    {
        $helper = clone self::getContainer()->get(VerifyEmailHelperInterface::class);
        if ($expired) {
            // Реальный подписант с уже прошедшим сроком, валидатор остаётся штатным.
            (new \ReflectionProperty($helper, 'lifetime'))->setValue($helper, -1);
        }
        $id = $this->owner->getId();
        $start = time();
        $signature = $helper->generateSignature('app_verify_email', (string) $id, $this->owner->getEmail(), ['id' => $id]);
        if (!$expired) {
            $expires = $signature->getExpiresAt()->getTimestamp();
            self::assertGreaterThanOrEqual($start + 86400, $expires);
            self::assertLessThanOrEqual(time() + 86400, $expires);
        }

        return $signature->getSignedUrl();
    }

    private function verified(User $user): bool
    {
        return $this->db->fetchOne('SELECT is_verified FROM app_user WHERE id = ?', [$user->getId()]);
    }

    private function login(User $user): void
    {
        $this->client->request('GET', $_ENV['APP_BASE_URL'] . '/login');
        $this->client->submitForm('Войти', ['email' => $user->getEmail(), 'password' => $this->password]);
        $this->client->followRedirect();
        self::assertRouteSame('app_car_index');
        self::assertSelectorTextContains('.alert-warning', 'Электронная почта не подтверждена');
    }

    private function open(string $url, string $redirect = '/login'): void
    {
        $this->client->request('GET', $url);
        self::assertResponseRedirects($redirect);
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testWorkerRendersAndSendsDirectly(): void
    {
        $account = $this->account('<b>Имя</b>');
        $body = $this->db->fetchOne("SELECT body FROM messenger_messages WHERE queue_name = 'async' AND id = lastval()");
        $message = (new PhpSerializer())->decode(['body' => $body])->getMessage();
        self::assertInstanceOf(SendVerificationEmail::class, $message);
        $handler = self::getContainer()->get(SendVerificationEmailHandler::class);
        $handler($message);
        self::assertEmailCount(1);
        self::assertQueuedEmailCount(0);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame($account->getEmail(), $email->getTo()[0]->getAddress());
        $html = (string) $email->getHtmlBody();
        self::assertTrue(str_contains($html, '&lt;b&gt;Имя&lt;/b&gt;'));
        self::assertTrue(str_contains($html, '24 часов'));
        self::assertSame(1, preg_match('/href="([^"]+)"/', $html, $matches));
        $url = html_entity_decode($matches[1]);
        self::assertTrue(str_starts_with($url, $_ENV['APP_BASE_URL'] . '/verify/email?'));
        self::assertTrue(str_contains((string) $email->getTextBody(), $url));
        $this->open($url);
        self::assertTrue($this->verified($account));
        self::assertFalse($this->verified($this->owner));
    }

    public function testAnonymousAndRepeat(): void
    {
        self::assertTrue(str_starts_with($this->url, $_ENV['APP_BASE_URL'] . '/verify/email?'));
        self::assertFalse(str_contains($this->url, '@'));
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-success', 'Электронная почта успешно подтверждена');
        self::assertTrue($this->verified($this->owner));
        self::assertSelectorNotExists('.account-name');
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-success', 'уже подтверждена');
        $this->open($this->url . '&extra=1');
        self::assertSelectorTextContains('.alert-warning', 'недействительна');
        $this->client->request('GET', '/cars');
        self::assertResponseRedirects('/login');
    }

    public function testOwnerStaysLoggedIn(): void
    {
        $this->login($this->owner);
        $this->open($this->url, '/cars');
        self::assertSelectorNotExists('.alert-warning');
        self::assertSelectorTextContains('.account-name', 'Владелец');
        self::assertTrue($this->verified($this->owner));
    }

    public function testDifferentSession(): void
    {
        $other = $this->account('Другой');
        $this->login($other);
        $this->open($this->url, '/cars');
        self::assertSelectorTextContains('.alert-info', 'Ваш аккаунт не изменён');
        self::assertSelectorTextContains('.account-name', 'Другой');
        self::assertTrue($this->verified($this->owner));
        self::assertFalse($this->verified($other));
    }

    public function testInvalidLinksAndExpiry(): void
    {
        $other = $this->account('Другой');
        $path = $_ENV['APP_BASE_URL'] . '/verify/email';
        $id = $this->owner->getId();
        $expired = $this->link(true);
        foreach ([
            $path, $path . '?id=' . $id, $path . '?id[]=1', $this->url . '&redirect=/cars',
            str_replace('signature=', 'signature=x', $this->url),
            str_replace('token=', 'token=x', $this->url),
            str_replace('id=' . $id, 'id=' . $other->getId(), $this->url),
            str_replace('id=' . $id, 'id=2147483648', $this->url),
        ] as $invalid) {
            $this->open($invalid);
            self::assertSelectorTextContains('.alert-warning', 'недействительна');
        }
        $this->open($expired);
        self::assertSelectorTextContains('.alert-warning', 'Срок действия ссылки истёк');
        self::assertFalse($this->verified($other));
        self::assertFalse($this->verified($this->owner));
        $this->db->delete('app_user', ['id' => $id]);
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-warning', 'недействительна');
    }

    public function testBlockedAccountStaysBlocked(): void
    {
        $id = $this->owner->getId();
        $this->db->update('app_user', ['is_blocked' => 1], ['id' => $id]);
        $this->open($this->url);
        self::assertTrue($this->verified($this->owner));
        self::assertTrue($this->db->fetchOne('SELECT is_blocked FROM app_user WHERE id = ?', [$id]));
        $this->client->submitForm('Войти', ['email' => $this->owner->getEmail(), 'password' => $this->password]);
        self::assertResponseRedirects('/login');
    }

    public function testConcurrentChangeAfterLoadingOwner(): void
    {
        $this->db->update('app_user', ['email' => bin2hex(random_bytes(10)) . '@example.test'], [
            'id' => $this->owner->getId(),
        ]);
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-warning', 'недействительна');
        self::assertFalse($this->verified($this->owner));
    }

    private function currentOwner(): User
    {
        $owner = self::getContainer()->get(UserRepository::class)->find($this->owner->getId());
        self::assertNotNull($owner);

        return $owner;
    }

    public function testEarlierLinkAfterRootActions(): void
    {
        $admin = self::getContainer()->get(UserAdminService::class);
        $email = $this->owner->getEmail();
        self::assertTrue($admin->resendVerification($this->owner));
        self::assertSame([], $admin->update($this->currentOwner(), 'Тест', $email, null, true, false));
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-success', 'уже подтверждена');
        self::assertSame([], $admin->update($this->currentOwner(), 'Тест', $email, null, false, false));
        $this->open($this->url);
        self::assertTrue($this->verified($this->owner));
        $newEmail = bin2hex(random_bytes(10)) . '@example.test';
        self::assertSame([], $admin->update($this->currentOwner(), 'Тест', $newEmail, null, true, false));
        $this->open($this->url);
        self::assertSelectorTextContains('.alert-warning', 'недействительна');
        self::assertFalse($this->verified($this->owner));
        self::assertSame([], $admin->update($this->currentOwner(), 'Тест', $email, null, false, false));
        $this->open($this->url);
        self::assertTrue($this->verified($this->owner));
    }
}
