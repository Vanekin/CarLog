<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\User;
use App\Service\UserRegistrationService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StatisticsTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->db = self::getContainer()->get(Connection::class);
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->owner = $this->account();
        $this->client->loginUser($this->owner);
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

    private function car(User $user, int $current, int $interval): int
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = $em->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $owner);
        $car = new Car(
            $owner, 'Марка', 'Модель', 2020, 'Газ', new DateTimeImmutable('2022-01-01'), 100, $current, $interval,
        );
        $em->persist($car);
        $em->flush();
        self::assertNotNull($car->getId());

        return $car->getId();
    }

    private function record(int $id, string $slug, int $km, string $amount, ?string $liters = null): void
    {
        $this->db->executeStatement(
            "INSERT INTO record (car_id, category_id, created_at, date, mileage, amount, liters)
             SELECT ?, id, now(), '2021-12-01', ?, ?, ? FROM category WHERE slug = ?",
            [$id, $km, $amount, $liters, $slug],
        );
    }

    public function testIsolationAndGarageStates(): void
    {
        $first = $this->car($this->owner, 1000, 10000);
        $second = $this->car($this->owner, 7000, 7500);
        $due = $this->car($this->owner, 5100, 5000);
        $late = $this->car($this->owner, 11600, 10000);
        $foreign = $this->car($this->account(), 18000, 20000);
        $this->record($first, 'maintenance', 0, '0.00');
        $this->record($first, 'fuel', 1000, '500.00', '10.00');
        $this->record($first, 'fuel', 1000, '3500.00', '50.00');
        $this->record($second, 'maintenance', 250, '123.00');
        $this->record($foreign, 'maintenance', 15000, '32000.00');
        $this->record($foreign, 'fuel', 18000, '8888.00', '155.00');

        $garage = $this->client->request('GET', '/cars');
        self::assertSelectorCount(4, 'article');
        self::assertSelectorNotExists("a[href='/cars/$foreign']");
        self::assertSelectorTextNotContains('main', '₽');
        self::assertSelectorTextNotContains('main', 'л/100 км');
        foreach ([
            $first => ['normal', 'До ТО 9 000 км'],
            $second => ['soon', 'До ТО 750 км'],
            $due => ['due', 'Пора пройти ТО'],
            $late => ['overdue', 'ТО просрочено на 1 500 км'],
        ] as $id => [$state, $message]) {
            $card = $garage->filter("a[href='/cars/$id']")->ancestors()->filter('article');
            self::assertSame($message, $card->filter("[data-maintenance=$state]")->text());
            $this->client->request('GET', "/cars/$id");
            self::assertSelectorTextSame("#statistics [data-maintenance=$state]", $message);
        }
        $this->client->request('GET', "/cars/$first?category=fuel");
        self::assertSelectorTextContains('#statistics', 'Последнее ТО 0 км');
        self::assertSelectorTextContains('#statistics', '66,67 ₽/л');
        self::assertSelectorTextContains('#statistics', '60,00 л');
        self::assertSelectorTextContains('#metrics', '4 000,00 ₽');
        self::assertSelectorTextContains('#filtered-expenses', '4 000,00 ₽');
        $this->client->request('GET', "/cars/$second");
        self::assertSelectorTextContains('#metrics', '123,00 ₽');
        self::assertSelectorTextContains('#statistics', 'Всего заправлено 0,00 л');
        $this->client->request('GET', "/cars/$foreign?category=fuel");
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorNotExists('#metrics, #statistics, #filtered-expenses');
        self::assertSelectorTextNotContains('body', '8 888,00');
    }

    public function testLargeTotalsAndReadOnlyPage(): void
    {
        $id = $this->car($this->owner, 101, 10000);
        $this->record($id, 'repair', 101, '99999999.99');
        $this->record($id, 'insurance', 101, '99999999.99');
        $this->record($id, 'mileage', 101, '1.00');
        $sql = 'SELECT c.current_mileage, r.id, r.amount, r.mileage, r.liters, r.category_id
                FROM car c JOIN record r ON r.car_id = c.id WHERE c.id = ? ORDER BY r.id';
        $before = $this->db->fetchAllNumeric($sql, [$id]);
        $this->client->request('GET', "/cars/$id");
        self::assertSelectorTextContains('#metrics', '199 999 999,98 ₽/км');
        self::assertSelectorTextContains('#filtered-expenses', '199 999 999,98 ₽');
        self::assertSelectorTextContains('[data-category=repair]', '50,00%');
        self::assertSame($before, $this->db->fetchAllNumeric($sql, [$id]));
        $this->client->request('GET', "/cars/$id?category=mileage");
        self::assertSelectorTextContains('#filtered-expenses', '0,00 ₽');
        self::assertSelectorCount(1, '#history tbody tr');
    }

    private function queryCount(string $url): int
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        self::assertInstanceOf(DebugDataHolder::class, $holder);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $holder->reset();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $queries = $holder->getData()['default'];
        self::assertNotEmpty($queries);

        return count($queries);
    }

    public function testQueryCountDoesNotGrowWithCarsOrRecords(): void
    {
        $first = $this->car($this->owner, 101, 5000);
        $this->record($first, 'maintenance', 100, '0.00');
        $garage = $this->queryCount('/cars');
        $details = $this->queryCount("/cars/$first");
        for ($i = 2; $i <= 60; ++$i) {
            if ($i <= 20) {
                $id = $this->car($this->owner, 100 + $i, 5000 + $i);
                $this->record($id, 'maintenance', 100, '0.00');
            }
            $this->record($first, 'fuel', 101, '100.00', '2.00');
            if ($i === 5 || $i === 20) {
                self::assertSame($garage, $this->queryCount('/cars'));
                self::assertSelectorCount($i, 'article');
            }
            if ($i === 25 || $i === 60) {
                self::assertSame($details, $this->queryCount("/cars/$first"));
                self::assertSelectorTextContains('#history', "Найдено записей: $i");
            }
        }
    }
}
