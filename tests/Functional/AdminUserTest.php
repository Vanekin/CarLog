<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\User;
use App\Message\SendVerificationEmail;
use App\Service\UserAdminService;
use App\Service\UserRegistrationService;
use App\Service\VerificationEmailQueue;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AdminUserTest extends WebTestCase
{
    private const INDEX = '/admin/users';

    private KernelBrowser $client;
    private Connection $db;
    private User $user;
    private string $password;
    private string $edit;

    protected function setUp(): void
    {
        $this->client = self::createClient([], ['HTTPS' => 'on']);
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->password = bin2hex(random_bytes(16));
        $this->user = $this->account();
        $this->edit = self::INDEX . '/' . $this->user->getId() . '/edit';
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

    private function account(): User
    {
        $user = self::getContainer()->get(UserRegistrationService::class)
            ->register('Тест', bin2hex(random_bytes(10)) . '@example.test', $this->password);
        self::assertNotNull($user);

        return $user;
    }

    private function reload(): User
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $user = $em->find(User::class, $this->user->getId());
        self::assertNotNull($user);

        return $user;
    }

    /** @param array<string, mixed> $data */
    private function root(string $url, string $method = 'GET', array $data = []): void
    {
        $this->client->request($method, $url, $data, [], [
            'PHP_AUTH_USER' => 'root',
            'PHP_AUTH_PW' => $_SERVER['TEST_ROOT_PASSWORD'],
        ]);
    }

    private function assertStatusCode(int $expected): void
    {
        self::assertSame($expected, $this->client->getResponse()->getStatusCode());
    }

    private function login(string $email, string $password, bool $valid = true): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Войти', compact('email', 'password'));
        $this->client->followRedirect();
        self::assertRouteSame($valid ? 'app_car_index' : 'app_login');
    }

    /** @param array<string, mixed> $fields */
    private function submit(array $fields, bool $valid = true): void
    {
        $this->root($this->edit);
        $this->assertStatusCode(200);
        self::assertSelectorTextContains('h1', 'Редактирование пользователя');
        self::assertSelectorNotExists('input[type=password][value]');
        $form = $this->client->getCrawler()->selectButton('Сохранить')->form();
        $values = $fields + $form->getPhpValues()['admin_user'];
        $count = $this->queued();
        $changed = $valid && User::normalizeEmail($values['email']) !== $form->getPhpValues()['admin_user']['email'];
        $this->root($this->edit, 'POST', ['admin_user' => array_filter($values, static fn ($v) => $v !== null)]);
        $this->assertStatusCode($valid ? 303 : 422);
        self::assertSame($count + (int) $changed, $this->queued());
        if ($valid) {
            self::assertResponseRedirects(self::INDEX, 303);
            $this->root(self::INDEX);
            self::assertSelectorTextContains('.alert-success', 'Пользователь успешно обновлён');
        }
    }

    private function queued(): int
    {
        return (int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'async'");
    }

    public function testProtectedResend(): void
    {
        $id = $this->user->getId();
        $url = self::INDEX . '/' . $id . '/send-verification';
        $other = $this->account();
        $count = $this->queued();
        $this->login($this->user->getEmail(), $this->password);
        $this->client->request('POST', $url);
        $this->assertStatusCode(401);
        $this->client->request('POST', $url, [], [], [
            'PHP_AUTH_USER' => 'root', 'PHP_AUTH_PW' => $this->password,
        ]);
        $this->assertStatusCode(401);
        $this->root($url);
        $this->assertStatusCode(405);
        $this->root(self::INDEX . '/2147483647/send-verification', 'POST');
        $this->assertStatusCode(404);
        $this->root($this->edit);
        $form = $this->client->getCrawler()->selectButton('Отправить письмо подтверждения')->form();
        $data = $form->getPhpValues();
        self::assertSame(['_token'], array_keys($data));
        $this->root(self::INDEX . '/' . $other->getId() . '/send-verification', 'POST', $data);
        $this->assertStatusCode(403);
        foreach ([[], ['_token' => 'invalid']] as $invalid) {
            $this->root($url, 'POST', $invalid);
            $this->assertStatusCode(403);
        }
        self::assertSame($count, $this->queued());
        $address = bin2hex(random_bytes(8)) . '@example.test';
        $this->db->update('app_user', ['email' => $address], ['id' => $id]);
        $this->root($url, 'POST', $data + ['admin_user' => ['name' => 'Правка', 'email' => $other->getEmail()]]);
        self::assertResponseRedirects($this->edit, 303);
        $this->root($this->edit);
        self::assertSelectorTextContains('.alert-success', 'Письмо подтверждения поставлено в очередь');
        $this->root($this->edit);
        self::assertSame($count + 1, $this->queued());
        $saved = $this->reload();
        self::assertSame('Тест', $saved->getName());
        self::assertSame($address, $saved->getEmail());
        $body = $this->db->fetchOne('SELECT body FROM messenger_messages WHERE id = lastval()');
        $message = (new PhpSerializer())->decode(['body' => $body])->getMessage();
        self::assertInstanceOf(SendVerificationEmail::class, $message);
        self::assertSame($id, $message->userId);
        $queue = self::getContainer()->get(VerificationEmailQueue::class);
        self::assertTrue(hash_equals($queue->fingerprint($saved), $message->emailFingerprint));
        $this->submit(['verified' => '1']);
        $this->root($this->edit);
        self::assertSelectorNotExists('form[action$="/send-verification"]');
        $this->root($url, 'POST', $data);
        self::assertResponseRedirects($this->edit, 303);
        self::assertSame($count + 1, $this->queued());
    }

    public function testQueueFailureAfterChange(): void
    {
        $count = $this->queued();
        $this->root($this->edit);
        $values = $this->client->getCrawler()->selectButton('Сохранить')->form()->getPhpValues();
        $email = bin2hex(random_bytes(10)) . '@example.test';
        $values['admin_user']['email'] = $email;
        self::getContainer()->get('event_dispatcher')->addListener(
            SendMessageToTransportsEvent::class,
            static fn () => throw new \RuntimeException('Транспорт недоступен'),
        );
        $this->root($this->edit, 'POST', $values);
        self::assertResponseRedirects(self::INDEX, 303);
        $this->root(self::INDEX);
        self::assertSelectorTextContains('.alert-warning', 'Изменения сохранены');
        self::assertSame($email, $this->reload()->getEmail());
        self::assertSame($count, $this->queued());
    }

    public function testSeparateFirewalls(): void
    {
        $this->client->request('GET', self::INDEX);
        $this->assertStatusCode(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Basic realm="CarLog"');
        $this->root(self::INDEX);
        $this->assertStatusCode(200);
        self::assertSelectorTextContains('h1', 'Управление пользователями');
        self::assertSelectorExists('html[data-bs-theme="dark"]');
        self::assertSelectorNotExists('form[action="/logout"]');
        $this->root('/cars');
        self::assertResponseRedirects('/login');
        $this->login($this->user->getEmail(), $this->password);
        $this->client->request('GET', self::INDEX);
        $this->assertStatusCode(401);
        $this->root($this->edit);
        $this->assertStatusCode(200);
        $this->client->request('GET', '/cars');
        $this->assertStatusCode(200);
        self::assertSelectorTextContains('.account-name', 'Тест');
        $this->client->request('GET', self::INDEX);
        $this->assertStatusCode(401);
        $this->client->request('GET', '/cars');
        self::assertSelectorNotExists('a[href^="/admin"]');
        $this->client->submitForm('Выйти');
        self::assertResponseRedirects('/');
        $this->root(self::INDEX);
        $this->assertStatusCode(200);
        $this->client->request('GET', '/administrator');
        $this->assertStatusCode(404);
    }

    public function testHttpsAndPerAccountCsrf(): void
    {
        $this->client->request('GET', 'http://localhost/admin/users');
        self::assertFalse($this->client->getRequest()->isSecure());
        self::assertResponseRedirects('https://localhost/admin/users', 301);
        self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'));
        $this->client->request('GET', 'https://localhost' . $this->edit);
        $this->assertStatusCode(401);
        $this->client->request('POST', $this->edit, ['admin_user' => ['blocked' => '1']]);
        $this->assertStatusCode(401);

        $other = $this->account();
        $this->root(self::INDEX . '/' . $other->getId() . '/edit');
        $token = $this->client->getCrawler()->filter('input[name="admin_user[_token]"]')->attr('value');
        self::assertNotEmpty($token);
        $this->submit(['_token' => $token, 'blocked' => '1', 'name' => 'Правка'], false);
        self::assertSelectorTextContains('main', 'Обновите страницу');
        $saved = $this->reload();
        self::assertFalse($saved->isBlocked());
        self::assertSame('Тест', $saved->getName());
    }

    public function testEscapingAndIdenticalEditPreserveSessionAndAccount(): void
    {
        $this->login($this->user->getEmail(), $this->password);
        $name = '"><b id="marker">Тест</b>';
        $this->submit(['name' => $name, 'verified' => '1']);
        self::assertSelectorNotExists('#marker');
        self::assertSelectorTextContains('tbody tr:first-child', $name);
        self::assertSelectorTextContains('tbody tr:first-child .text-bg-success', 'Подтверждён');
        $this->root($this->edit);
        self::assertSelectorNotExists('#marker');
        self::assertInputValueSame('admin_user[name]', $name);
        self::assertSelectorTextContains('main a[href="/admin/users"]', 'Отмена');

        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $holder->reset();
        $this->submit(['email' => strtoupper($this->user->getEmail())]);
        foreach ($holder->getData()['default'] as $query) {
            self::assertDoesNotMatchRegularExpression('/\b(UPDATE|DELETE|INSERT)\b/i', $query['sql']);
        }
        $saved = $this->reload();
        self::assertTrue($saved->isVerified());
        self::assertSame($this->user->getId(), $saved->getId());
        self::assertSame($this->user->getCreatedAt()->getTimestamp(), $saved->getCreatedAt()->getTimestamp());
        self::assertSame(['ROLE_USER'], $saved->getRoles());
        $this->client->request('GET', '/cars');
        $this->assertStatusCode(200);
        self::assertSelectorTextContains('.account-name', $name);
        self::assertSelectorNotExists('#marker');
    }

    public function testPasswordFieldNeverAcceptsAHashAsStoredValue(): void
    {
        $input = $this->account()->getPassword();
        $this->submit(['password' => $input]);
        $saved = $this->reload();
        self::assertFalse(hash_equals($input, $saved->getPassword()));
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($saved, $input));
    }

    public function testConcurrentVerificationCannotTransferToAnotherEmail(): void
    {
        $email = bin2hex(random_bytes(10)) . '@example.test';
        // Между чтением аккаунта и сохранением другой запрос подтвердил старый адрес.
        $this->db->update('app_user', ['is_verified' => 1], ['id' => $this->user->getId()]);
        $oldEmail = $this->user->getEmail();
        $errors = self::getContainer()->get(UserAdminService::class)
            ->update($this->user, 'Правка', $email, null, false, false);
        self::assertArrayHasKey('', $errors);
        $saved = $this->reload();
        self::assertSame($oldEmail, $saved->getEmail());
        self::assertSame('Тест', $saved->getName());
        self::assertTrue($saved->isVerified());
    }

    public function testAnotherAccountTakesEmailBeforeFlush(): void
    {
        $other = $this->account();
        $email = bin2hex(random_bytes(10)) . '@example.test';
        // В том же тестовом соединении занимаем адрес после проверки, перед реальным UPDATE Doctrine.
        $listener = new class ($this->db, $other, $email) {
            public bool $taken = false;

            public function __construct(private Connection $db, private User $other, private string $email)
            {
            }

            public function preFlush(): void
            {
                $this->taken = 1 === $this->db->update(
                    'app_user',
                    ['email' => $this->email],
                    ['id' => $this->other->getId()],
                );
            }
        };
        $events = self::getContainer()->get(EntityManagerInterface::class)->getEventManager();
        $events->addEventListener([Events::preFlush], $listener);
        try {
            $this->submit(['name' => 'Правка', 'blocked' => '1', 'email' => $email], false);
            self::assertSelectorTextContains('main', 'Этот адрес уже зарегистрирован.');
        } finally {
            $events->removeEventListener([Events::preFlush], $listener);
        }
        self::assertTrue($listener->taken);
        // Запись тестового обработчика участвовала в той же транзакции и тоже откатилась.
        self::assertFalse($this->db->fetchOne('SELECT id FROM app_user WHERE email = ?', [$email]));
        $row = $this->db->fetchAssociative(
            'SELECT name, email, is_blocked FROM app_user WHERE id = ?',
            [$this->user->getId()],
        );
        self::assertSame(['name' => 'Тест', 'email' => $this->user->getEmail(), 'is_blocked' => false], $row);
    }

    public function testInvalidBasicAndFileLog(): void
    {
        self::assertInstanceOf(Logger::class, self::getContainer()->get(LoggerInterface::class));
        $file = self::getContainer()->getParameter('kernel.logs_dir') . '/test.log';
        clearstatcache();
        $start = filesize($file);
        self::assertIsInt($start);
        $other = $this->account();
        $this->client->request('GET', self::INDEX);
        $this->assertStatusCode(401);
        $email = $this->user->getEmail();
        foreach ([
            ['root', ''], ['root', $this->password], [$email, $_SERVER['TEST_ROOT_PASSWORD']], [$email, $this->password],
        ] as [$login, $password]) {
            $this->client->request('GET', self::INDEX, [], [], ['PHP_AUTH_USER' => $login, 'PHP_AUTH_PW' => $password]);
            $this->assertStatusCode(401);
        }
        $this->login($email, bin2hex(random_bytes(16)), false);
        $this->login($email, $this->password);
        foreach ([self::INDEX, $this->edit] as $path) {
            $this->root($path);
            $html = (string) $this->client->getResponse()->getContent();
            foreach ([$this->user->getPassword(), $_SERVER['TEST_ROOT_HASH'], $_SERVER['TEST_ROOT_PASSWORD']] as $value) {
                self::assertFalse(str_contains($html, $value));
            }
        }
        $token = $this->client->getCrawler()->filter('input[name="admin_user[_token]"]')->attr('value');
        self::assertNotEmpty($token);
        $this->submit(['blocked' => '1']);
        $this->login($email, $this->password, false);
        $this->client->request('GET', '/missing?marker=' . $other->getEmail());
        $this->assertStatusCode(404);
        $log = file_get_contents($file, offset: $start);
        self::assertIsString($log);
        self::assertSame(4, substr_count($log, 'app.WARNING: Неудачная попытка входа Root'));
        self::assertSame(1, substr_count($log, 'app.INFO: Пользователь зарегистрирован {"userId":' . $other->getId()));
        self::assertSame(1, substr_count($log, 'app.INFO: Пользователь вошёл в систему'));
        self::assertSame(1, substr_count($log, 'app.WARNING: Неудачная попытка входа пользователя'));
        self::assertSame(1, substr_count($log, 'app.WARNING: Вход заблокированного пользователя отклонён'));
        self::assertSame(1, substr_count($log, 'app.WARNING: Доступ по прежней сессии отклонён'));
        self::assertSame(1, substr_count($log, 'app.INFO: Пользователь заблокирован администратором'));
        foreach ([
            $email, $other->getEmail(), $token, $this->password, $this->user->getPassword(),
            $_SERVER['TEST_ROOT_HASH'], $_SERVER['TEST_ROOT_PASSWORD'], 'Authorization', 'MOCKSESSID',
            base64_encode('root:' . $_SERVER['TEST_ROOT_PASSWORD']),
        ] as $secret) {
            self::assertFalse(str_contains($log, $secret));
        }
    }

    public function testDotenvPreservesHashAndMissingSettingDeniesAccess(): void
    {
        $hash = $_SERVER['TEST_ROOT_HASH'];
        $values = (new Dotenv())->parse("ROOT_PASSWORD_HASH='$hash'");
        self::assertTrue(hash_equals($hash, $values['ROOT_PASSWORD_HASH']));
        $local = $_ENV['TEST_ROOT_HASH'] ?? null;
        unset($_SERVER['TEST_ROOT_HASH'], $_ENV['TEST_ROOT_HASH']);
        try {
            $this->root(self::INDEX);
            $this->assertStatusCode(401);
            $this->client->request('GET', self::INDEX, [], [], ['PHP_AUTH_USER' => 'root', 'PHP_AUTH_PW' => '']);
            $this->assertStatusCode(401);
            $this->login($this->user->getEmail(), $this->password);
        } finally {
            $_SERVER['TEST_ROOT_HASH'] = $hash;
            if ($local !== null) {
                $_ENV['TEST_ROOT_HASH'] = $local;
            }
        }
    }

    public function testEditAndVerify(): void
    {
        $email = $this->user->getEmail();
        $this->submit(['name' => ' Новое имя ', 'email' => strtoupper($email), 'verified' => '1']);
        $saved = $this->reload();
        self::assertSame('Новое имя', $saved->getName());
        self::assertTrue($saved->isVerified());
        self::assertTrue(hash_equals($this->user->getPassword(), $saved->getPassword()));
        $this->login($email, $this->password);
        $newEmail = bin2hex(random_bytes(8)) . '@example.test';
        $this->submit(['email' => ' ' . strtoupper($newEmail) . ' ', 'verified' => '1']);
        self::assertSame($newEmail, $this->reload()->getEmail());
        self::assertFalse($this->reload()->isVerified());
        $this->client->request('GET', '/cars');
        self::assertResponseRedirects('/login');
        $this->login($newEmail, $this->password);
        $this->submit(['verified' => '1']);
        self::assertTrue($this->reload()->isVerified());
        $this->submit(['verified' => null]);
        self::assertFalse($this->reload()->isVerified());
    }

    public function testPasswordRevokesSession(): void
    {
        $email = $this->user->getEmail();
        $this->login($email, $this->password);
        $new = bin2hex(random_bytes(16));
        $this->submit(['password' => $new]);
        $saved = $this->reload();
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($saved, $new));
        self::assertFalse($hasher->isPasswordValid($saved, $this->password));
        $this->client->request('GET', '/cars');
        self::assertResponseRedirects('/login');
        $this->login($email, $this->password, false);
        $this->login($email, $new);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidFields(): iterable
    {
        yield 'имя' => [['name' => '   '], 'Введите имя'];
        yield 'длина' => [['name' => str_repeat('а', 256)], '255 символов'];
        yield 'адрес' => [['email' => 'invalid'], 'корректный адрес'];
        yield 'пустой адрес' => [['email' => ''], 'Введите адрес'];
        yield 'короткий пароль' => [['password' => '123'], 'не менее 8'];
        yield 'нет CSRF' => [['_token' => null], 'Обновите страницу'];
        yield 'чужой CSRF' => [['_token' => 'invalid'], 'Обновите страницу'];
        yield 'роли' => [['roles' => ['ROLE_ADMIN']], 'недопустимые поля'];
        yield 'ID и дата' => [['id' => 12, 'createdAt' => '2020-01-01'], 'недопустимые поля'];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidFields')]
    public function testInvalidFields(array $fields, string $message): void
    {
        $password = bin2hex(random_bytes(16));
        $this->submit($fields + ['name' => 'Правка', 'blocked' => '1', 'password' => $password], false);
        self::assertSelectorTextContains('main', $message);
        self::assertSelectorNotExists('input[type=password][value]');
        self::assertFalse(str_contains((string) $this->client->getResponse()->getContent(), $password));
        $saved = $this->reload();
        self::assertSame(['ROLE_USER'], $saved->getRoles());
        self::assertSame('Тест', $saved->getName());
        self::assertSame($this->user->getEmail(), $saved->getEmail());
        self::assertTrue(hash_equals($this->user->getPassword(), $saved->getPassword()));
        self::assertFalse($saved->isBlocked());
    }

    public function testDuplicateAndMethods(): void
    {
        $this->submit(['name' => 'Правка', 'email' => strtoupper($this->account()->getEmail())], false);
        self::assertSelectorTextContains('main', 'Этот адрес уже зарегистрирован.');
        self::assertInputValueSame('admin_user[name]', 'Правка');
        self::assertSame('Тест', $this->reload()->getName());
        self::assertSame($this->user->getEmail(), $this->reload()->getEmail());
        $this->root(self::INDEX . '/0/edit');
        $this->assertStatusCode(404);
        $this->root(self::INDEX, 'POST');
        $this->assertStatusCode(405);
        $this->root($this->edit, 'DELETE');
        $this->assertStatusCode(405);
    }

    public function testPaginationAndQueries(): void
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        for ($i = 0; $i < 25; ++$i) {
            $this->account();
        }
        foreach ([1, 2, 1000000] as $page) {
            $holder->reset();
            $this->root(self::INDEX . '?page=' . $page);
            $this->assertStatusCode(200);
            $queries = $holder->getData()['default'];
            self::assertCount(1, $queries);
            self::assertStringNotContainsString('password', $queries[0]['sql']);
            self::assertStringNotContainsString('JOIN', $queries[0]['sql']);
            if ($page === 1) {
                self::assertSelectorCount(25, 'tbody tr');
                self::assertSelectorNotExists('a[href="' . $this->edit . '"]');
                self::assertSelectorTextContains('main nav', 'Далее');
            } elseif ($page === 2) {
                self::assertSelectorExists('tbody tr:first-child a[href="' . $this->edit . '"]');
            } else {
                self::assertSelectorTextContains('main', 'нет пользователей');
            }
        }
        $html = self::getContainer()->get('twig')->render('admin/user/index.html.twig', [
            'users' => [], 'page' => 1, 'hasNext' => false,
        ]);
        self::assertTrue(str_contains($html, 'Пользователей пока нет.'));
    }

    public function testBlockPreventsAjaxDeletionWithPreviouslyValidToken(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $today = new DateTimeImmutable('today');
        $car = new Car($this->user, 'А', 'Б', 2020, 'Газ', $today, 0, 100, 10000);
        $category = $em->getRepository(Category::class)->findOneBy(['slug' => 'fine']);
        self::assertNotNull($category);
        $record = new Record($car, $category, $today, 100, '10.00');
        $em->persist($car);
        $em->persist($record);
        $em->flush();
        $this->login($this->user->getEmail(), $this->password);
        $page = $this->client->request('GET', '/cars/' . $car->getId());
        $url = '/api/records/' . $record->getId();
        $token = $page->filter("button[data-api-url='$url']")->attr('data-token');
        self::assertNotEmpty($token);
        $this->submit(['blocked' => '1']);
        $this->client->request('DELETE', $url, [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        $this->assertStatusCode(401);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $this->submit(['blocked' => null]);
        $this->client->request('GET', '/cars');
        self::assertResponseRedirects('/login');
        $this->reload();
        self::assertSame(100, $em->find(Car::class, $car->getId())?->getCurrentMileage());
        self::assertSame($car->getId(), $em->find(Record::class, $record->getId())?->getCar()->getId());
    }

    public function testBlockRevokesWebAndApiSessions(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $car = new Car($this->user, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable('today'), 0, 0, 10000);
        $em->persist($car);
        $em->flush();
        $api = '/api/cars/' . $car->getId() . '/stats';
        $email = $this->user->getEmail();
        foreach (['/cars', $api] as $url) {
            $this->login($email, $this->password);
            $this->client->request('GET', $url);
            $this->assertStatusCode(200);
            $this->submit(['blocked' => '1']);
            self::assertTrue($this->reload()->isBlocked());
            $this->client->request('GET', $url);
            if ($url === $api) {
                $this->assertStatusCode(401);
                self::assertResponseHeaderSame('Content-Type', 'application/json');
            } else {
                self::assertResponseRedirects('/login');
            }
            $this->submit(['blocked' => null]);
            self::assertFalse($this->reload()->isBlocked());
            $this->client->request('GET', '/cars');
            self::assertResponseRedirects('/login');
        }
        $this->login($email, $this->password);
    }
}
