<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\User;
use App\Message\SendVerificationEmail;
use App\Repository\UserRepository;
use App\Service\UserRegistrationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AuthenticationTest extends WebTestCase
{
    private KernelBrowser $client;
    private ?KernelBrowser $secondClient = null;
    private Connection $db;
    private string $email;
    private string $password;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Запросы одного теста используют одно соединение и общую транзакцию.
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->email = bin2hex(random_bytes(8)) . '@example.test';
        $this->password = bin2hex(random_bytes(16));
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }

        if (isset($this->client)) {
            foreach ([$this->client, $this->secondClient] as $browser) {
                if ($browser !== null && $browser->getCookieJar()->all() !== []) {
                    $browser->getRequest()->getSession()->invalidate();
                }
            }
        }

        parent::tearDown();
    }

    public function testPublicPages(): void
    {
        foreach (['/' => 'История автомобиля', '/register' => 'Регистрация', '/login' => 'Вход'] as $path => $heading) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $heading);
            self::assertSelectorExists('html[lang="ru"][data-bs-theme="dark"]');
            self::assertSelectorNotExists('[src^="http"], link[href^="http"], [src^="//"], link[href^="//"]');
        }
    }

    public function testRegistrationAndLogin(): void
    {
        $before = $this->queueSize();
        $this->password = substr($this->password, 0, 8);
        $this->register(['email' => ' ' . strtoupper($this->email) . ' ', 'name' => '<b>Тест</b>']);
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(0);
        self::assertSame($before + 1, $this->queueSize());
        $body = $this->db->fetchOne("SELECT body FROM messenger_messages WHERE queue_name = 'async' AND id = lastval()");
        self::assertIsString($body);
        self::assertFalse(str_contains($body, $this->email));
        $message = (new PhpSerializer())->decode(['body' => $body])->getMessage();
        self::assertInstanceOf(SendVerificationEmail::class, $message);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Регистрация прошла успешно');
        self::assertSelectorNotExists('form[action="/logout"]');

        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $this->email]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame($user->getId(), $message->userId);
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertFalse($user->isBlocked());
        self::assertFalse($user->isVerified());
        self::assertTrue($user->getPassword() !== $this->password);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, $this->password));

        $this->login(['email' => ' ' . strtoupper($this->email) . ' ']);
        $this->followPage('app_car_index');
        self::assertSelectorTextContains('.account-name', '<b>Тест</b>');
        self::assertSelectorTextContains('.alert-warning', 'Электронная почта не подтверждена');
        self::assertSelectorNotExists('.account-name b');
        self::assertSelectorNotExists('.alert-success');
        foreach (['/login', '/register'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, $path);
                self::assertResponseRedirects('/');
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidRegistration(): iterable
    {
        yield 'имя' => ['name', 'Введите имя'];
        yield 'нет адреса' => ['emptyEmail', 'Введите адрес электронной почты'];
        yield 'адрес' => ['email', 'Укажите корректный адрес'];
        yield 'дубликат' => ['duplicate', 'Этот адрес уже зарегистрирован'];
        yield 'другой регистр' => ['case', 'Этот адрес уже зарегистрирован'];
        yield 'длина пароля' => ['short', 'не менее 8 символов'];
        yield 'повтор пароля' => ['repeat', 'Пароли не совпадают'];
        yield 'тип пароля' => ['passwordArray', 'Введите пароль текстом'];
        yield 'пустой пароль' => ['blank', 'Введите пароль'];
        yield 'роли и флаги' => ['roles', 'недопустимые поля'];
        yield 'тип поля' => ['array', 'Введите имя текстом'];
        yield 'CSRF' => ['csrf', 'Обновите страницу'];
    }

    #[DataProvider('invalidRegistration')]
    public function testInvalidRegistration(string $case, string $message): void
    {
        $duplicate = in_array($case, ['duplicate', 'case'], true);
        if ($duplicate) {
            $this->createAccount();
        }

        $before = $this->queueSize();
        $short = substr($this->password, 0, 7);
        $this->register(match ($case) {
            'name' => ['name' => '   '],
            'emptyEmail' => ['email' => ''],
            'email' => ['email' => 'некорректный адрес'],
            'duplicate' => [],
            'case' => ['email' => strtoupper($this->email)],
            'short' => ['password' => ['first' => $short, 'second' => $short]],
            'repeat' => ['password' => ['first' => $this->password, 'second' => $short]],
            'passwordArray' => ['password' => ['first' => ['Тест'], 'second' => ['Тест']]],
            'blank' => ['password' => ['first' => '', 'second' => '']],
            'roles' => ['roles' => ['ROLE_ADMIN'], 'isVerified' => '1', 'isBlocked' => '1'],
            'array' => ['name' => ['Тест']],
            'csrf' => ['_token' => ''],
            default => self::fail('Неизвестный сценарий регистрации.'),
        });

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', $message);
        self::assertSelectorNotExists('input[type="password"][value]');
        self::assertFalse(str_contains((string) $this->client->getResponse()->getContent(), $this->password));
        self::assertSame($before, $this->queueSize());
        self::assertSame($duplicate ? 1 : 0, $this->countAccounts());
    }

    /** @return iterable<string, array{string}> */
    public static function failedLogins(): iterable
    {
        yield 'пароль' => ['password'];
        yield 'нет пользователя' => ['unknown'];
        yield 'заблокирован' => ['blocked'];
        yield 'CSRF' => ['csrf'];
        yield 'некорректный адрес' => ['malformed'];
        yield 'недопустимый символ' => ['nullByte'];
        yield 'подмена адреса перенаправления' => ['redirect'];
    }

    #[DataProvider('failedLogins')]
    public function testLoginFailure(string $case): void
    {
        if ($case !== 'unknown') {
            $this->createAccount();
        }
        if ($case === 'blocked') {
            $this->blockAccount();
        }

        if ($case === 'malformed') {
            $this->client->request('POST', '/login', ['email' => ['Тест']]);
        } elseif ($case === 'redirect') {
            $this->client->request('POST', '/login', ['email' => $this->email, '_failure_path' => '/register']);
        } else {
            $this->login(match ($case) {
                'password' => ['password' => bin2hex(random_bytes(16))],
                'nullByte' => ['email' => $this->email . "\0extra"],
                'csrf' => ['_csrf_token' => ''],
                default => [],
            });
        }

        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertRouteSame('app_login');
        self::assertSelectorTextSame('.alert-danger', 'Неверный адрес электронной почты или пароль.');
        self::assertSelectorNotExists('form[action="/logout"]');
    }

    /** @return iterable<string, array{string}> */
    public static function accountChanges(): iterable
    {
        yield 'email' => ['email'];
        yield 'пароль' => ['password'];
        yield 'роли' => ['roles'];
    }

    #[DataProvider('accountChanges')]
    public function testAccountChangeRevokesSession(string $field): void
    {
        $this->createAccount();
        $this->login();
        $this->followPage('app_car_index');
        self::assertSelectorExists('.account-name');

        $value = match ($field) {
            'email' => bin2hex(random_bytes(8)) . '@example.test',
            'password' => self::getContainer()->get(PasswordHasherFactoryInterface::class)
                ->getPasswordHasher(User::class)->hash(bin2hex(random_bytes(16))),
            'roles' => '[]',
            default => self::fail('Неизвестное поле пользователя.'),
        };
        self::assertSame(1, $this->db->update('app_user', [$field => $value], ['email' => $this->email]));

        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.account-name');
        self::assertSelectorExists('nav a[href="/login"]');
    }

    public function testLoginPostRefreshesBlockedSessionBeforeRedirect(): void
    {
        $this->createAccount();
        $form = $this->client->request('GET', '/login')->selectButton('Войти')->form();
        $fields = ['email' => $this->email, 'password' => $this->password];
        $this->client->submit($form, $fields);
        $this->followPage('app_car_index');
        self::assertSelectorExists('.account-name');

        $this->blockAccount();
        // Повторная отправка из другой вкладки — первый запрос после блокировки.
        $this->client->submit($form, $fields);
        self::assertResponseRedirects();
        self::assertSame(1, $this->db->update('app_user', ['is_blocked' => 0], ['email' => $this->email]));
        $this->client->followRedirect();
        self::assertRouteSame('app_login');
        self::assertSelectorExists('.alert-danger');
        self::assertSelectorNotExists('.account-name');
    }

    public function testBlockRevokesExistingSessions(): void
    {
        $this->createAccount();
        $this->secondClient = new KernelBrowser($this->client->getKernel());
        $this->secondClient->disableReboot();
        foreach ([$this->client, $this->secondClient] as $browser) {
            $this->login(browser: $browser);
            $page = $browser->followRedirect();
            self::assertCount(1, $page->filter('.account-name'));
        }

        $this->blockAccount();
        foreach ([$this->client, $this->secondClient] as $browser) {
            $page = $browser->request('GET', '/');
            self::assertCount(0, $page->filter('.account-name'));
            self::assertCount(1, $page->filter('nav a[href="/register"]'));
        }
    }

    public function testLogoutRequiresPostAndCsrf(): void
    {
        $this->createAccount();
        $this->login();
        $this->followPage('app_car_index');
        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/');
        self::assertSelectorExists('.account-name');
        $session = $this->client->getRequest()->getSession()->getId();
        $this->client->submitForm('Выйти');
        self::assertTrue($session !== $this->client->getRequest()->getSession()->getId());
        $this->followPage('app_home');
        self::assertSelectorNotExists('.account-name');
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
    }

    public function testLoginReturnsOnlyToAllowedPageFromSession(): void
    {
        $this->createAccount();
        $this->client->request('GET', '/cars/new');
        self::assertResponseRedirects();
        $this->login(['_target_path' => '/register']);
        $this->followPage('app_car_new');
        $this->client->submitForm('Выйти');
        $this->followPage('app_home');
        $this->login(['_target_path' => '/register']);
        $this->followPage('app_car_index');
    }

    public function testLoginChecksOwnerOfRequestedCar(): void
    {
        $this->createAccount();
        $ownerId = $this->db->fetchOne('SELECT id FROM app_user WHERE email = ?', [$this->email]);
        $this->db->insert('car', [
            'owner_id' => $ownerId,
            'brand' => 'Марка',
            'model' => 'Модель',
            'year' => 2020,
            'fuel_type' => 'Бензин',
            'initial_mileage' => 0,
            'current_mileage' => 0,
            'service_interval_km' => 10000,
            'ownership_start_date' => '2020-01-01',
            'created_at' => '2020-01-01',
        ]);
        $id = $this->db->fetchOne('SELECT id FROM car WHERE owner_id = ?', [$ownerId]);
        $this->client->request('GET', "/cars/$id/edit");
        self::assertResponseRedirects();
        $this->login();
        $this->followPage('app_car_edit');
        $this->client->submitForm('Выйти');
        $this->followPage('app_home');

        $this->email = bin2hex(random_bytes(8)) . '@example.test';
        $this->createAccount();
        $this->client->request('GET', "/cars/$id");
        self::assertResponseRedirects();
        $this->login();
        $this->followPage('app_car_index');
        self::assertSelectorNotExists('article');
    }

    private function queueSize(): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM messenger_messages');
    }

    public function testQueueFailureKeepsAccount(): void
    {
        $before = $this->queueSize();
        self::getContainer()->get('event_dispatcher')->addListener(
            SendMessageToTransportsEvent::class,
            static fn () => throw new \RuntimeException('Транспорт недоступен'),
        );
        $this->register([]);
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(0);
        self::assertSame($before, $this->queueSize());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-warning', 'Аккаунт создан');
        self::assertSelectorNotExists('.alert-success');
        $this->login();
        $this->followPage('app_car_index');
    }

    private function createAccount(): void
    {
        $service = self::getContainer()->get(UserRegistrationService::class);
        self::assertNotNull($service->register('Тест', $this->email, $this->password));
    }

    private function blockAccount(): void
    {
        self::assertSame(1, $this->db->update('app_user', ['is_blocked' => 1], ['email' => $this->email]));
    }

    private function countAccounts(): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM app_user WHERE email = ?', [$this->email]);
    }

    /** @param array<string, mixed> $changes */
    private function register(array $changes): void
    {
        $form = $this->client->request('GET', '/register')->selectButton('Зарегистрироваться')->form();
        $fields = $changes + [
            'name' => 'Тест',
            'email' => $this->email,
            'password' => ['first' => $this->password, 'second' => $this->password],
            '_token' => $form['registration[_token]']->getValue(),
        ];
        $this->client->request('POST', '/register', ['registration' => $fields]);
    }

    /** @param array<string, string> $changes */
    private function login(array $changes = [], ?KernelBrowser $browser = null): void
    {
        $browser ??= $this->client;
        $form = $browser->request('GET', '/login')->selectButton('Войти')->form();
        $browser->request('POST', '/login', $changes + [
            'email' => $this->email,
            'password' => $this->password,
            '_csrf_token' => $form['_csrf_token']->getValue(),
        ]);
    }

    private function followPage(string $route): void
    {
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertRouteSame($route);
    }
}
