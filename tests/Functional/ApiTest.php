<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\User;
use App\Service\UserRegistrationService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

final class ApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private User $owner;
    private int $id;
    private string $url;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->owner = $this->account();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $car = new Car($this->owner, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable('today'), 120000, 120000, 10000);
        $em->persist($car);
        $em->flush();
        self::assertNotNull($car->getId());
        $this->id = $car->getId();
        $this->url = "/cars/$this->id";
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
        $user = self::getContainer()->get(UserRegistrationService::class)->register(
            'Тест', bin2hex(random_bytes(10)) . '@example.test', bin2hex(random_bytes(16)),
        );
        self::assertNotNull($user);

        return $user;
    }

    private function current(): int
    {
        return $this->db->fetchOne('SELECT current_mileage FROM car WHERE id = ?', [$this->id]);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->fetchAllAssociativeIndexed(
            'SELECT r.id, r.car_id, r.created_at, r.description, r.date, r.amount, r.liters, r.mileage, k.slug
             FROM record r JOIN category k ON k.id = r.category_id WHERE car_id = ? ORDER BY r.id',
            [$this->id],
        );
    }

    private function add(string $slug, int $km, string $amount, ?string $liters = null, ?string $date = null): int
    {
        return $this->db->fetchOne(
            "INSERT INTO record (car_id,category_id,created_at,date,mileage,amount,liters)
             SELECT ?,id,now(),?,?,?,? FROM category WHERE slug = ? RETURNING id",
            [$this->id, $date ?? date('Y-m-d'), $km, $amount, $liters, $slug],
        );
    }

    private function mileage(int $km): void
    {
        $this->db->update('car', ['current_mileage' => $km], ['id' => $this->id]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function token(int $id, string $query = ''): string
    {
        $page = $this->client->request('GET', $this->url . $query);
        $token = $page->filter("button[data-api-url='/api/records/$id']")->attr('data-token');
        self::assertIsString($token);

        return $token;
    }

    /** @return array<string, mixed> */
    private function api(
        string $method,
        string $url,
        int $status = 200,
        ?string $token = null,
        string $body = '',
    ): array {
        $before = [$this->current(), $this->rows()];
        $headers = $token === null ? [] : ['HTTP_X_CSRF_TOKEN' => $token];
        $this->client->request($method, $url, [], [], $headers, $body);
        self::assertSame($status, $this->client->getResponse()->getStatusCode());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if ($method !== 'DELETE' || $status !== 200) {
            self::assertSame($before, [$this->current(), $this->rows()]);
        }
        if ($status !== 200) {
            self::assertSame(['error'], array_keys($result));
            self::assertSame(['code', 'message'], array_keys($result['error']));
            self::assertSame([
                400 => 'bad_request', 401 => 'unauthorized', 403 => 'access_denied', 404 => 'not_found',
                405 => 'method_not_allowed', 409 => 'conflict', 422 => 'invalid_filters', 500 => 'server_error',
            ][$status], $result['error']['code']);
            self::assertMatchesRegularExpression('/^[А-Яа-яёЁ .]+$/u', $result['error']['message']);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function stats(string $query = ''): array
    {
        return $this->api('GET', "/api$this->url/stats$query");
    }

    /** @return array<string, mixed> */
    private function remove(int $id, string $query = '', ?string $token = null): array
    {
        $data = $this->api('DELETE', "/api/records/$id$query", 200, $token ?? $this->token($id, $query));
        self::assertSame(['deletedId', 'history'], array_keys($data));
        self::assertSame($id, $data['deletedId']);
        self::assertArrayNotHasKey($id, $this->rows());

        return $data['history'];
    }

    public function testEmptyMileageAndZeroCost(): void
    {
        $this->client->loginUser($this->owner);
        foreach (['empty', 'mileage', 'repair'] as $slug) {
            if ($slug !== 'empty') {
                $this->add($slug, 120000, $slug === 'mileage' ? '1.00' : '0.00');
            }
            $data = $this->stats();
            self::assertSame([
                'total', 'distance', 'costPerKilometer', 'categories', 'fuelExpenses', 'liters', 'refuelings',
                'averagePrice', 'consumption', 'maintenance', 'car', 'monthlyExpenses',
            ], array_keys($data));
            self::assertSame([
                'id' => $this->id, 'initialMileage' => 120000,
                'currentMileage' => 120000, 'hasMileageConflict' => false,
            ], $data['car']);
            self::assertSame(0, $data['distance']);
            self::assertSame('0.00', $data['total']);
            self::assertNull($data['averagePrice']);
            self::assertNull($data['costPerKilometer']);
            self::assertNull($data['consumption']);
            self::assertNull($data['maintenance']['last']);
            self::assertTrue($data['maintenance']['fromPurchase']);
            self::assertSame(130000, $data['maintenance']['next']);
            self::assertSame(array_fill(0, 12, '0.00'), array_column($data['monthlyExpenses'], 'amount'));
            self::assertSame(array_fill(0, 6, '0.00'), array_column($data['categories'], 'percentage'));
        }
    }

    public function testCalendarBoundariesAndIsolation(): void
    {
        $this->client->loginUser($this->owner);
        $start = (new DateTimeImmutable('first day of this month'))->modify('-11 months');
        $old = $this->add('fine', 120000, '99.00', date: $start->modify('-1 day')->format('Y-m-d'));
        self::assertSame(array_fill(0, 12, '0.00'), array_column($this->stats()['monthlyExpenses'], 'amount'));
        $slugs = ['maintenance', 'repair', 'fuel', 'insurance', 'fine', 'other'];
        $expected = [];
        for ($i = 0; $i < 12; ++$i) {
            $day = $start->modify("+$i months");
            $slug = $slugs[$i % 6];
            $this->add($slug, 120000, "$i.01", $slug === 'fuel' ? '1.00' : null, $day->format('Y-m-d'));
            $expected[$day->format('Y-m')] = "$i.01";
        }
        foreach ([$this->owner, $this->account()] as $user) {
            $this->db->executeStatement(
                'INSERT INTO car (owner_id,brand,model,year,fuel_type,ownership_start_date,initial_mileage,
                 current_mileage,service_interval_km,created_at)
                 SELECT ?,brand,model,year,fuel_type,ownership_start_date,initial_mileage,current_mileage,
                 service_interval_km,created_at FROM car WHERE id = ?',
                [$user->getId(), $this->id],
            );
            $this->db->executeStatement(
                "INSERT INTO record (car_id,category_id,created_at,date,mileage,amount)
                 SELECT c.id,k.id,now(),?,120000,555 FROM car c, category k
                 WHERE c.owner_id = ? AND c.id <> ? AND k.slug = 'fine'",
                [date('Y-m-d'), $user->getId(), $this->id],
            );
        }
        $stats = $this->stats();
        self::assertSame($stats, $this->stats('?category=mileage&from=2000-01-01&page=9'));
        self::assertSame($expected, array_column($stats['monthlyExpenses'], 'amount', 'month'));
        self::assertSame('165.12', $stats['total']);
        self::assertSame($slugs, array_keys($stats['categories']));
        self::assertSame(
            ['6.02', '8.02', '10.02', '12.02', '113.02', '16.02'],
            array_column($stats['categories'], 'amount'),
        );
        $this->remove($old);
        self::assertSame('66.12', $this->stats()['total']);
    }

    public function testFuelServiceAndMileageAfterDeletion(): void
    {
        $this->client->loginUser($this->owner);
        $this->mileage(132000);
        $manual = $this->add('mileage', 132000, '0.00');
        $service = $this->add('maintenance', 125000, '100.00');
        $paid = $this->add('fuel', 130000, '600.00', '10.00');
        $free = $this->add('fuel', 130000, '0.00', '2.00');
        $conflict = $this->add('maintenance', 150000, '0.00');
        $data = $this->stats();
        self::assertSame('700.00', $data['total']);
        self::assertSame('0.06', $data['costPerKilometer']);
        self::assertSame('0.10', $data['consumption']);
        self::assertSame('60.00', $data['averagePrice']);
        self::assertSame('12.00', $data['liters']);
        self::assertSame(2, $data['refuelings']);
        self::assertSame('600.00', $data['fuelExpenses']);
        self::assertSame(
            ['name' => 'Топливо', 'amount' => '600.00', 'percentage' => '85.71'],
            $data['categories']['fuel'],
        );
        self::assertSame('700.00', $data['monthlyExpenses'][11]['amount']);
        self::assertTrue($data['car']['hasMileageConflict']);
        self::assertSame(125000, $data['maintenance']['last']);
        self::assertSame('normal', $data['maintenance']['state']);
        $this->remove($service);
        self::assertSame(132000, $this->current());
        $forecast = $this->stats()['maintenance'];
        self::assertSame('overdue', $forecast['state']);
        self::assertSame(2000, $forecast['overdue']);
        self::assertSame(-2000, $forecast['remaining']);
        $this->remove($manual);
        self::assertSame(130000, $this->current());
        self::assertSame('0.12', $this->stats()['consumption']);
        $this->remove($conflict);
        self::assertFalse($this->stats()['car']['hasMileageConflict']);
        $history = $this->remove($paid);
        self::assertSame(130000, $this->current());
        self::assertSame([$free], array_keys($this->rows()));
        $data = $this->stats();
        self::assertNull($data['averagePrice']);
        self::assertSame('0.00', $data['costPerKilometer']);
        self::assertSame('0.00', $data['categories']['fuel']['amount']);
        self::assertSame('0.00', $data['monthlyExpenses'][11]['amount']);
        $last = $this->remove($free, token: $history['items'][0]['token']);
        self::assertSame(['items' => [], 'total' => 0, 'expenses' => '0.00', 'page' => 1, 'pages' => 1], $last);
        self::assertSame(120000, $this->current());
        self::assertSame([], $this->rows());
    }

    public function testPostAndDeleteRespectTheSameManualCorrection(): void
    {
        $this->client->loginUser($this->owner);
        $this->add('mileage', 180000, '0.00');
        $this->add('maintenance', 125000, '100.00');
        $this->add('fuel', 128000, '600.00', '10.00');
        $remaining = $this->rows();

        // Возвращаем одну и ту же ручную корректировку перед проверкой каждого маршрута.
        $this->mileage(130000);
        $id = $this->add('mileage', 130000, '0.00');
        $this->remove($id);
        self::assertSame($remaining, $this->rows());
        self::assertSame(128000, $this->current());
        $afterDelete = $this->stats();
        self::assertTrue($afterDelete['car']['hasMileageConflict']);
        self::assertSame('0.09', $afterDelete['costPerKilometer']);
        self::assertSame('0.13', $afterDelete['consumption']);

        $this->mileage(130000);
        $id = $this->add('mileage', 130000, '0.00');
        $this->client->request('POST', "/records/$id/delete", ['_token' => $this->token($id)]);
        self::assertResponseRedirects($this->url, 303);
        self::assertSame($remaining, $this->rows());
        self::assertSame($afterDelete, $this->stats());
        $this->client->request('GET', $this->url);
        self::assertSelectorTextSame('[data-stat=currentMileage]', '128 000 км');
        self::assertSelectorTextSame('[data-stat=consumption]', '0,13 л/100 км');
        self::assertSelectorTextSame('[data-maintenance=normal]', 'До ТО 7 000 км');
        self::assertSelectorExists('#mileage-conflict.alert-warning');
    }

    public function testFilteredPageIsRefilledAndClamped(): void
    {
        $this->client->loginUser($this->owner);
        $query = '?category=fine&from=2024-02-29&to=2024-02-29';
        $excluded = $this->add('repair', 120000, '11.00', date: '2024-02-29');
        $this->add('fine', 120000, '20.00', date: '2024-02-28');
        $ids = [];
        for ($i = 0; $i < 27; ++$i) {
            $ids[] = $this->add('fine', 120000, '0.03', date: '2024-02-29');
        }
        $first = $this->remove($ids[26], $query . '&page=1');
        self::assertSame(26, $first['total']);
        self::assertSame('0.78', $first['expenses']);
        self::assertSame(2, $first['pages']);
        self::assertSame(array_reverse(array_slice($ids, 1, 25)), array_column($first['items'], 'id'));
        $row = $first['items'][24];
        self::assertSame("/records/$ids[1]/edit", $row['editUrl']);
        self::assertSame("/records/$ids[1]/delete", $row['deleteUrl']);
        self::assertSame("/api/records/$ids[1]", $row['apiUrl']);
        self::assertSame('2024-02-29', $row['date']);
        self::assertSame('0.03', $row['amount']);
        self::assertNull($row['liters']);
        $last = $this->remove($ids[0], $query . '&page=2');
        self::assertSame(25, $last['total']);
        self::assertCount(25, $last['items']);
        self::assertSame(1, $last['page']);
        self::assertSame(1, $last['pages']);
        self::assertSame('0.75', $last['expenses']);
        self::assertSame('31.75', $this->stats()['total']);
        $empty = $this->remove($excluded, '?category=repair');
        self::assertSame([], $empty['items']);
        self::assertSame('0.00', $empty['expenses']);
        self::assertCount(26, $this->rows());
    }

    public function testMethodsIdsGuestAndInvalidInput(): void
    {
        $id = $this->add('other', 120000, '10.99');
        $url = "/api/records/$id";
        $stats = "/api$this->url/stats";
        $this->api('GET', $stats, 401);
        $this->api('DELETE', $url, 401);
        $this->client->loginUser($this->owner);
        $token = $this->token($id);
        foreach (['bad', '0', '9999999999', '-1'] as $invalid) {
            $this->api('GET', "/api/cars/$invalid/stats", 404);
            $this->api('DELETE', "/api/records/$invalid", 404, $token);
        }
        $this->api('GET', $url, 405, $token);
        $this->api('POST', $url, 405, $token);
        $this->api('DELETE', $stats, 405, $token);
        $this->api('POST', $stats, 405);
        $this->api('DELETE', $url, 400, $token, '{');
        $this->api('DELETE', "$url?category=bad", 422, $token);
        $this->api('DELETE', "$url?from=2025-03-01&to=2025-02-01", 422, $token);
        $this->api('DELETE', $url, 403);
        $this->api('DELETE', $url, 403, 'invalid');
        $other = $this->add('fine', 120000, '0.00');
        $this->api('DELETE', $url, 403, $this->token($other));
        $this->db->update('record', ['mileage' => 120001], ['id' => $id]);
        $this->api('DELETE', $url, 403, $token);
        $this->remove($id, '?car=0');
        $this->api('DELETE', $url, 404, $token);
    }

    public function testForeignOwnerWithValidSessionToken(): void
    {
        $id = $this->add('fuel', 120000, '555.00', '10.00');
        $this->client->loginUser($this->account());
        $this->client->request('GET', '/cars');
        $stack = new RequestStack();
        $stack->push($this->client->getRequest());
        $csrf = new CsrfTokenManager(storage: new SessionTokenStorage($stack));
        $token = $csrf->getToken("delete_record_{$id}_120000")->getValue();
        $stack->getSession()->save();
        $file = self::getContainer()->getParameter('kernel.logs_dir') . '/test.log';
        clearstatcache();
        $start = filesize($file);
        self::assertIsInt($start);
        $this->api('GET', "/api$this->url/stats", 403);
        $this->api('DELETE', "/api/records/$id", 403, $token);
        $log = file_get_contents($file, offset: $start);
        self::assertIsString($log);
        self::assertSame(2, substr_count($log, 'app.WARNING: Отказ в доступе к чужому автомобилю'));
        self::assertFalse(str_contains($log, $token));
        self::assertFalse(str_contains($log, 'Запись удалена'));
    }

    public function testBlockedSession(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->add('fine', 120000, '1.00');
        $token = $this->token($id);
        $this->db->update('app_user', ['is_blocked' => 1], ['id' => $this->owner->getId()]);
        $this->api('DELETE', "/api/records/$id", 401, $token);
        $this->api('GET', "/api$this->url/stats", 401);
    }

    public function testMileageChangeBetweenReadAndLock(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->add('repair', 120000, '10.00');
        $token = $this->token($id);
        // Имитируем правку после загрузки сущности, до блокировки в RecordService.
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $dispatcher->addListener('kernel.controller_arguments', function () use ($id): void {
            $this->db->update('record', ['mileage' => 119999], ['id' => $id]);
        });
        $this->client->request('DELETE', "/api/records/$id", [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $result = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('conflict', $result['error']['code']);
        self::assertSame(119999, $this->rows()[$id]['mileage']);
        self::assertSame(120000, $this->current());
    }

    public function testInternalErrorIsSanitized(): void
    {
        $logger = self::getContainer()->get(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);
        $log = new TestHandler();
        $logger->pushHandler($log);
        $this->client->loginUser($this->owner);
        self::getContainer()->get('event_dispatcher')->addListener('kernel.controller', static function (): void {
            throw new \RuntimeException('Internal details');
        });
        $result = $this->api('GET', "/api$this->url/stats", 500);
        self::assertSame('Внутренняя ошибка сервера.', $result['error']['message']);
        self::assertCount(1, $log->getRecords());
        $error = $log->getRecords()[0];
        self::assertSame(Level::Error, $error->level);
        self::assertSame('api_car_stats', $error->context['route']);
        self::assertSame(\RuntimeException::class, $error->context['type']);
        self::assertFalse(str_contains(serialize($error), 'Internal details'));
    }

    public function testQueryCounts(): void
    {
        $this->client->loginUser($this->owner);
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        $counts = [];
        foreach ([1, 25, 60] as $size) {
            for ($i = count($this->rows()); $i < $size - 1; ++$i) {
                $this->add('fine', 120000, '0.01');
            }
            $id = $this->add('repair', 120000, '1.00');
            $token = $this->token($id);
            foreach (['/cars', $this->url, "/api$this->url/stats", "/api/records/$id"] as $index => $url) {
                self::getContainer()->get(EntityManagerInterface::class)->clear();
                $holder->reset();
                $this->client->request($index === 3 ? 'DELETE' : 'GET', $url, [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
                self::assertSame(200, $this->client->getResponse()->getStatusCode());
                $count = count($holder->getData()['default']);
                $counts[$index] ??= $count;
                self::assertSame($counts[$index], $count);
            }
            $this->mileage(130000);
            $id = $this->add('repair', 130000, '1.00');
            $token = $this->token($id);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $holder->reset();
            $this->client->request('DELETE', "/api/records/$id", [], [], ['HTTP_X_CSRF_TOKEN' => $token]);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            $queries = $holder->getData()['default'];
            $counts[4] ??= count($queries);
            self::assertSame($counts[4], count($queries));
            self::assertSame(120000, $this->current());
        }
        // В тестовой транзакции DELETE включает две пары SAVEPOINT и RELEASE.
        self::assertSame([3, 7, 5, 14, 17], $counts);
    }
}
