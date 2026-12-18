<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\User;
use App\Repository\CarRepository;
use App\Repository\CategoryRepository;
use App\Service\CarService;
use App\Service\RecordService;
use App\Service\UserRegistrationService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

final class RecordTest extends WebTestCase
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
        $car = new Car($this->owner, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable('2022-01-01'), 120000, 120000, 10000);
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

    /** @param array<string, mixed> $values */
    private function submit(array $values, ?int $id = null, int $status = 303): void
    {
        $url = $id === null ? "$this->url/records/new" : "/records/$id/edit";
        $page = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $fields = $page->filter('form[name=record]')->form()->getPhpValues()['record'];
        $this->client->request('POST', $url, ['record' => $values + $fields]);
        if ($status === 303) {
            self::assertResponseRedirects($this->url, 303);
        } else {
            self::assertResponseStatusCodeSame($status);
        }
    }

    /** @param array<string, string> $fields */
    private function add(int $mileage, array $fields = []): int
    {
        $this->submit($fields + [
            'category' => 'repair', 'date' => '2022-02-01', 'mileage' => (string) $mileage, 'amount' => '0',
        ]);

        return (int) array_key_last($this->rows());
    }

    private function remove(int $id, int $expected): void
    {
        $page = $this->client->request('GET', $this->url);
        $url = "/records/$id/delete";
        $button = $page->filter("button[data-action='$url']");
        self::assertCount(1, $button);
        self::assertSelectorTextContains('#delete-record', 'Это действие нельзя отменить.');
        $this->client->request('POST', $url, ['_token' => $button->attr('data-token')]);
        self::assertResponseRedirects($this->url, 303);
        self::assertArrayNotHasKey($id, $this->rows());
        self::assertSame($expected, $this->current());
    }

    private function checkMetrics(string $total, string $distance, string $cost, string $consumption): void
    {
        $page = $this->client->request('GET', $this->url);
        self::assertResponseIsSuccessful();
        self::assertSame(
            [$total, $distance, $cost, $consumption],
            $page->filter('#metrics dd')->each(static fn (Crawler $dd): string => $dd->text()),
        );
    }

    /** @param array<string, string> $fields */
    private function editCar(array $fields): void
    {
        $form = $this->client->request('GET', "$this->url/edit")->filter('form[name=car]')->form();
        $this->client->request('POST', "$this->url/edit", ['car' => $fields + $form->getPhpValues()['car']]);
        self::assertResponseRedirects($this->url, 303);
    }

    public function testEmptyAndManualMileageStatistics(): void
    {
        $this->client->loginUser($this->owner);
        $missing = 'Недостаточно данных';
        $this->checkMetrics('0,00 ₽', '0 км', $missing, $missing);
        self::assertSelectorExists('#statistics.collapse:not(.show)');
        self::assertSelectorExists('[aria-controls=statistics][aria-expanded=false]');
        self::assertSelectorTextContains('#statistics', 'Нет данных');
        self::assertSelectorTextContains('#statistics', '130 000 км');
        self::assertSelectorTextContains('#statistics', '0,00 л');
        self::assertSelectorCount(6, '#statistics tbody tr');
        self::assertSelectorNotExists('[data-category=mileage]');
        $form = $this->client->getCrawler()->filter("form[name=mileage_$this->id]")->form();
        $this->client->submit($form, ["mileage_{$this->id}[currentMileage]" => '125000']);
        self::assertResponseRedirects($this->url, 303);
        $this->checkMetrics('0,00 ₽', '5 000 км', '0,00 ₽/км', $missing);
        self::assertSelectorTextContains('[data-maintenance=normal]', 'До ТО 5 000 км');
        self::assertSelectorTextContains('#statistics', 'Количество заправок 0');
        self::assertSelectorTextContains('#history', 'Найдено записей: 1');
    }

    public function testRecalculateAfterRecordChangesAndD03(): void
    {
        $this->client->loginUser($this->owner);
        $missing = 'Недостаточно данных';
        $repair = $this->add(120000, ['amount' => '150']);
        $this->checkMetrics('150,00 ₽', '0 км', $missing, $missing);
        $fuel = $this->add(120000, ['category' => 'fuel', 'liters' => '10', 'amount' => '500']);
        $this->checkMetrics('650,00 ₽', '0 км', $missing, $missing);
        self::assertSelectorTextContains('#statistics', '50,00 ₽/л');
        $this->submit(['mileage' => '121000', 'amount' => '900', 'liters' => '15'], $fuel);
        $this->checkMetrics('1 050,00 ₽', '1 000 км', '1,05 ₽/км', '1,50 л/100 км');
        self::assertSelectorTextContains('#statistics', '60,00 ₽/л');
        $this->submit(['category' => 'other'], $fuel);
        $this->checkMetrics('1 050,00 ₽', '1 000 км', '1,05 ₽/км', $missing);
        self::assertSelectorTextContains('[data-category=other]', '900,00 ₽');
        $this->submit(['category' => 'fuel', 'liters' => '20'], $fuel);
        $this->remove($repair, 121000);
        $this->checkMetrics('900,00 ₽', '1 000 км', '0,90 ₽/км', '2,00 л/100 км');
        $this->editCar(['initialMileage' => '119000']);
        $this->checkMetrics('900,00 ₽', '2 000 км', '0,45 ₽/км', '1,00 л/100 км');
        $this->remove($fuel, 119000);
        $this->checkMetrics('0,00 ₽', '0 км', $missing, $missing);
    }

    public function testFreeMixedAndConflictingFuelAcrossPurchaseDate(): void
    {
        $this->client->loginUser($this->owner);
        $fields = ['category' => 'fuel', 'liters' => '50', 'date' => '2021-12-01'];
        $this->add(121000, $fields);
        $this->checkMetrics('0,00 ₽', '1 000 км', '0,00 ₽/км', '5,00 л/100 км');
        self::assertSelectorTextContains('#statistics', 'Средняя цена топлива Недостаточно данных');
        $this->add(119000, $fields + ['amount' => '3000']);
        $this->add(125000, $fields + ['amount' => '3000']);
        $this->editCar(['currentMileage' => '121000']);
        $this->checkMetrics('6 000,00 ₽', '1 000 км', '6,00 ₽/км', '15,00 л/100 км');
        self::assertSelectorCount(1, '.alert-warning');
        self::assertSelectorTextContains('#statistics', '150,00 л');
        self::assertSelectorTextContains('#statistics', 'Количество заправок 3');
        self::assertSelectorTextContains('#statistics', '60,00 ₽/л');
        self::assertSelectorTextContains('[data-category=fuel]', '100,00%');
        self::assertSelectorTextNotContains('#history', 'До покупки');
        $before = $this->client->getCrawler()->filter('#statistics')->text();
        $this->editCar(['ownershipStartDate' => '2021-11-30']);
        $this->checkMetrics('6 000,00 ₽', '1 000 км', '6,00 ₽/км', '15,00 л/100 км');
        self::assertSame($before, $this->client->getCrawler()->filter('#statistics')->text());
        self::assertSelectorCount(1, '.alert-warning');
    }

    public function testMaintenanceUpdatesAndConflicts(): void
    {
        $this->client->loginUser($this->owner);
        $old = $this->add(115000, ['category' => 'maintenance', 'date' => '2020-01-01']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-maintenance=normal]', 'До ТО 5 000 км');
        $last = $this->add(125000, ['category' => 'maintenance', 'date' => '2022-01-01']);
        $this->add(123000, ['category' => 'maintenance', 'date' => '2022-02-01']);
        $this->add(145000, ['category' => 'maintenance', 'amount' => '350']);
        $this->add(150000, ['category' => 'maintenance', 'amount' => '150']);
        $this->editCar(['currentMileage' => '130000']);
        $this->checkMetrics('500,00 ₽', '10 000 км', '0,05 ₽/км', 'Недостаточно данных');
        self::assertSelectorTextContains('#statistics', 'Последнее ТО 125 000 км');
        self::assertSelectorCount(1, '.alert-warning');
        $this->submit(['mileage' => '126000'], $last);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-maintenance=normal]', 'До ТО 6 000 км');
        $this->remove($last, 130000);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-maintenance=normal]', 'До ТО 3 000 км');
        $this->editCar(['serviceIntervalKm' => '7500']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-maintenance=soon]', 'До ТО 500 км');
        $this->editCar(['currentMileage' => '120000']);
        $this->remove($old, 120000);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#statistics', 'Нет данных');
        self::assertSelectorTextContains('#statistics', 'Расчёт выполнен от пробега при покупке');
        self::assertSelectorTextContains('[data-maintenance=normal]', 'До ТО 7 500 км');
    }

    public function testPurchaseDateChangesOnlyConflict(): void
    {
        $this->client->loginUser($this->owner);
        $this->add(115000, ['category' => 'maintenance', 'date' => '2021-12-30', 'amount' => '200']);
        $this->add(125000, ['category' => 'fuel', 'liters' => '50', 'date' => '2021-12-31', 'amount' => '3000']);
        $this->checkMetrics('3 200,00 ₽', '5 000 км', '0,64 ₽/км', '1,00 л/100 км');
        self::assertSelectorNotExists('.alert-warning');
        self::assertSelectorTextSame('[data-maintenance=due]', 'Пора пройти ТО');
        $details = $this->client->getCrawler()->filter('#statistics')->text();
        $this->editCar(['ownershipStartDate' => '2021-12-30']);
        $this->checkMetrics('3 200,00 ₽', '5 000 км', '0,64 ₽/км', '1,00 л/100 км');
        self::assertSelectorCount(1, '.alert-warning');
        self::assertSame($details, $this->client->getCrawler()->filter('#statistics')->text());
    }

    public function testFilterTotalsAcrossPages(): void
    {
        $this->client->loginUser($this->owner);
        $this->add(120000, ['category' => 'maintenance', 'date' => '2021-12-31', 'amount' => '10']);
        $this->add(119000, ['category' => 'other', 'date' => '2022-01-01', 'amount' => '20']);
        $this->add(121000, ['category' => 'mileage']);
        $this->add(121000, ['category' => 'fine', 'date' => '2022-01-01']);
        $this->db->executeStatement(
            "INSERT INTO record (car_id,category_id,created_at,date,amount,mileage)
             SELECT ?, id, now(), '2022-01-02', 1.01, 120000 FROM category, generate_series(1,26) WHERE slug = 'fine'",
            [$this->id],
        );
        $original = $this->rows();
        foreach ([
            '' => '56,26',
            'category=other' => '20,00',
            'from=2022-01-01' => '46,26',
            'to=2021-12-31' => '10,00',
            'from=2021-12-31&to=2022-01-01' => '30,00',
            'category=fine&from=2022-01-01&to=2022-01-02' => '26,26',
            'category=fine&from=2022-01-01&to=2022-01-02&page=2' => '26,26',
            'category=mileage' => '0,00',
            'category=fuel' => '0,00',
        ] as $query => $expected) {
            $this->client->request('GET', "$this->url?$query");
            self::assertSelectorTextSame('#filtered-expenses', "Сумма расходов по фильтру: $expected ₽");
            self::assertSelectorTextContains('#metrics', '56,26 ₽');
            self::assertSelectorTextContains('#statistics', 'Последнее ТО 120 000 км');
            self::assertSelectorCount(1, '.alert-warning');
        }
        self::assertSelectorTextContains('#history', 'Найдено записей: 0');
        $this->client->request('GET', "$this->url?from=2022-02-01&to=2022-01-01");
        self::assertSelectorExists('#history .invalid-feedback');
        self::assertSelectorNotExists('#filtered-expenses');
        self::assertSame($original, $this->rows());
        self::assertSame(121000, $this->current());
    }

    public function testEmptyJournalAndDefaults(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request('GET', $this->url);
        self::assertSelectorTextContains('main', 'В бортжурнале пока нет записей');
        $this->client->request('GET', "$this->url/records/new");
        self::assertSelectorNotExists('#before-purchase');
        self::assertSelectorExists('#record_date[value="' . date('Y-m-d') . '"]');
        self::assertSelectorExists('#record_mileage[value="120000"]');
        self::assertSelectorNotExists('[name*="fullTank"]');
        self::assertFalse(property_exists(\App\Entity\Record::class, 'fullTank'));
        self::assertFalse($this->db->fetchOne(
            "SELECT 1 FROM information_schema.columns WHERE table_name='record' AND column_name='full_tank'",
        ));
    }

    public function testEveryCategoryAndFilter(): void
    {
        $this->client->loginUser($this->owner);
        $slugs = ['maintenance', 'repair', 'fuel', 'insurance', 'fine', 'other', 'mileage'];
        foreach ($slugs as $slug) {
            $id = $this->add(130000, ['category' => $slug, 'liters' => '55,25', 'amount' => '3500.01']);
            $row = $this->rows()[$id];
            self::assertSame($slug, $row['slug']);
            self::assertSame($slug === 'fuel' ? '55.25' : null, $row['liters']);
            self::assertSame($slug === 'mileage' ? '0.00' : '3500.01', $row['amount']);
            self::assertNull($row['description']);
        }
        self::assertCount(7, $this->rows());
        self::assertSame(130000, $this->current());
        $this->client->followRedirect();
        self::assertSelectorExists('.alert-success');
        self::assertCount(7, $this->client->getCrawler()->filter('#history tbody tr'));
        foreach ($slugs as $slug) {
            $page = $this->client->request('GET', "$this->url?category=$slug");
            self::assertResponseIsSuccessful();
            self::assertCount(1, $page->filter('#history tbody tr'));
            self::assertSelectorExists("option[value='$slug'][selected]");
            self::assertSelectorTextContains('#history tbody td:nth-child(4)', $slug === 'mileage' ? '—' : '3 500,01 ₽');
            self::assertSelectorTextContains('#history tbody td:nth-child(5)', $slug === 'fuel' ? '55,25 л' : '—');
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        foreach ([
            'category' => ['', 'unknown', ['fuel']],
            'amount' => ['', '-1', '1.001', '100000000', 'NaN', '1e3', ['1']],
            'mileage' => ['', '-1', '12.5', '2147483648', ['1']],
            'date' => ['', '2022-02-29', '2022-01-01x', '2999-01-01', '0000-01-01', ['2022-01-01']],
            'description' => [['a'], "a\0b"],
            'liters' => ['', '0', '0,00', '-1', '1.001', '10000', ['1']],
            'owner' => ['1'], 'car' => ['1'], 'id' => ['1'], 'createdAt' => ['2022-01-01'],
            '_token' => [''], 'fullTank' => ['1'],
        ] as $field => $cases) {
            foreach ($cases as $index => $value) {
                yield "$field-$index" => [[$field => $value]];
            }
        }
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalid')]
    public function testInvalidInput(array $changes): void
    {
        $this->client->loginUser($this->owner);
        $this->submit($changes + [
            'category' => 'fuel', 'amount' => '12,30', 'date' => '2021-12-31',
            'liters' => '0.01', 'mileage' => '180000', 'description' => 'Пример',
        ], status: 422);
        self::assertSelectorExists('form[name=record] .invalid-feedback, form[name=record] .alert-danger');
        if (!isset($changes['date'])) {
            self::assertSelectorNotExists('#before-purchase');
        }
        if (!isset($changes['description'])) {
            self::assertSelectorTextContains('#record_description', 'Пример');
        }
        self::assertSame([], $this->rows());
        self::assertSame(120000, $this->current());
    }

    public function testFuelConversionAndEscaping(): void
    {
        $this->client->loginUser($this->owner);
        $description = '<script>danger()</script>' . str_repeat('а', 2000);
        $id = $this->add(0, [
            'category' => 'fuel', 'amount' => '0', 'liters' => '1.23', 'description' => $description,
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#history tbody', '0,00 ₽');
        self::assertSelectorTextContains('#history tbody', $description);
        self::assertSelectorNotExists('#history tbody script');
        self::assertSame('1.23', $this->rows()[$id]['liters']);
        $this->submit(['category' => 'repair', 'amount' => '99999999,99'], $id);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#history tbody', '99 999 999,99 ₽');
        $original = $this->rows();
        self::assertNull($original[$id]['liters']);
        self::assertSame('99999999.99', $original[$id]['amount']);
        foreach ([['category' => 'fuel'], ['_token' => ''], ['car' => '1']] as $fields) {
            $this->submit($fields + ['mileage' => '200000'], $id, 422);
            self::assertSame($original, $this->rows());
            self::assertSame(120000, $this->current());
        }
        $this->submit(['category' => 'fuel', 'liters' => '9999.99'], $id);
        self::assertSame('9999.99', $this->rows()[$id]['liters']);
    }

    public function testDisabledFieldsAndAutomaticRecordEdit(): void
    {
        $this->client->loginUser($this->owner);
        $url = "$this->url/records/new";
        $page = $this->client->request('GET', $url);
        $data = $page->filter('form[name=record]')->form()->getPhpValues()['record'];
        unset($data['liters'], $data['amount']);
        $data['category'] = 'mileage';
        $this->client->request('POST', $url, ['record' => $data]);
        self::assertResponseRedirects($this->url, 303);
        $page = $this->client->followRedirect();
        $form = $page->filter("form[name=mileage_$this->id]")->form();
        $this->client->submit($form, ["mileage_{$this->id}[currentMileage]" => '135000']);
        self::assertResponseRedirects($this->url, 303);
        $rows = $this->rows();
        self::assertCount(2, $rows);
        $id = array_key_last($rows);
        self::assertNotNull($id);
        $this->submit(['mileage' => '125000', 'description' => 'Исправлено'], $id);
        self::assertSame(125000, $this->current());
        self::assertSame($rows[$id]['created_at'], $this->rows()[$id]['created_at']);
        $this->remove($id, 120000);
    }

    public function testMileageSequence(): void
    {
        $this->client->loginUser($this->owner);
        $maintenance = $this->add(125000, ['category' => 'maintenance']);
        $manual = $this->add(130000, ['category' => 'mileage']);
        $fuel = $this->add(132000, ['category' => 'fuel', 'liters' => '1']);
        $repair = $this->add(135000);
        $last = $this->add(140000, ['category' => 'mileage']);
        $same = $this->add(140000);
        self::assertCount(6, $this->rows());
        $this->remove($same, 140000);
        $this->remove($last, 135000);
        $this->remove($repair, 132000);
        $this->remove($fuel, 130000);
        $this->remove($maintenance, 130000);
        $this->remove($manual, 120000);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Запись удалена');
    }

    public function testNewFormAfterCorrection(): void
    {
        $this->client->loginUser($this->owner);
        $this->add(180000);
        $new = $this->client->request('GET', "$this->url/records/new")->filter('form[name=record]')->form();
        $edit = $this->client->request('GET', "$this->url/edit")->filter('form[name=car]')->form();
        $this->client->submit($edit, ['car[currentMileage]' => '130000']);
        self::assertResponseRedirects($this->url, 303);
        $history = $this->rows();

        // Показание в оставленной открытой вкладке пользователь не менял.
        $this->client->submit($new, ['record[category]' => 'repair', 'record[amount]' => '0']);
        self::assertSame(130000, $this->current());
        self::assertSame($history, $this->rows());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name=record]', 'Пробег автомобиля уменьшился');

        $this->client->submit($new, [
            'record[category]' => 'repair', 'record[amount]' => '0', 'record[mileage]' => '135000',
        ]);
        self::assertResponseRedirects($this->url, 303);
        self::assertSame(135000, $this->current());
        self::assertCount(count($history) + 1, $this->rows());
    }

    public function testCorrectionAndConflictingReadings(): void
    {
        $this->client->loginUser($this->owner);
        $early = $this->add(128000);
        $top = $this->add(180000);
        $stale = $this->client->request('GET', "/records/$top/edit")->filter('form[name=record]')->form();
        $this->submit(['mileage' => '130000'], $top);
        self::assertSame(130000, $this->current());
        $this->client->submit($stale);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(130000, $this->current());
        $bad = $this->add(180000);
        $form = $this->client->request('GET', "$this->url/edit")->filter('form[name=car]')->form();
        $this->client->submit($form, ['car[currentMileage]' => '129000']);
        self::assertResponseRedirects($this->url, 303);
        $rows = $this->rows();
        $manual = array_key_last($rows);
        self::assertNotNull($manual);
        self::assertSame('Корректировка пробега', $rows[$manual]['description']);
        $this->submit(['description' => 'Исправлено'], $bad);
        self::assertSame(129000, $this->current());
        $this->submit(['mileage' => '160000'], $bad);
        self::assertSame(129000, $this->current());
        $this->remove($top, 129000);
        $this->remove($manual, 128000);
        $this->remove($bad, 128000);
        $this->add(100, ['date' => '2020-01-01']);
        $this->remove($early, 120000);
    }

    public function testPurchaseDateAndWarningRegardlessOfFilter(): void
    {
        $this->client->loginUser($this->owner);
        $old = $this->add(0, ['date' => '2021-12-31']);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-warning');
        self::assertSelectorTextNotContains('#history', 'До покупки');
        $this->client->request('GET', "/records/$old/edit");
        self::assertSelectorNotExists('#before-purchase');
        $first = $this->add(1, ['date' => '2022-01-01']);
        $second = $this->add(2);
        $page = $this->client->request('GET', "$this->url?category=insurance");
        self::assertCount(1, $page->filter('.alert-warning'));
        self::assertSelectorTextContains('main', 'По выбранным фильтрам записи не найдены');
        $this->submit(['date' => '2020-01-01'], $second);
        $this->client->followRedirect();
        self::assertSelectorExists('.alert-warning');
        $this->submit(['mileage' => '120000'], $first);
        $page = $this->client->followRedirect();
        self::assertSelectorNotExists('.alert-warning');
        self::assertCount(0, $page->filter('#history tbody .badge'));
    }

    public function testOrderingAndInclusiveFilters(): void
    {
        $this->client->loginUser($this->owner);
        $this->add(130000, ['description' => 'Один']);
        $this->add(130000, ['description' => 'Два']);
        $this->add(125000, ['date' => '2022-02-02', 'description' => 'Три']);
        self::assertSame(130000, $this->current());
        $this->add(135000, ['category' => 'other', 'description' => 'Четыре']);
        self::assertSame(135000, $this->current());
        $this->add(125000, ['date' => '2022-01-30', 'description' => 'Пять']);
        foreach ([
            '' => ['Три', 'Четыре', 'Два', 'Один', 'Пять'],
            'from=2022-02-02' => ['Три'],
            'to=2022-01-30' => ['Пять'],
            'category=repair&from=2022-02-01&to=2022-02-01' => ['Два', 'Один'],
        ] as $query => $expected) {
            $page = $this->client->request('GET', "$this->url?$query");
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('.alert-warning');
            self::assertSame($expected, $page->filter('.record-description')->each(
                static fn (Crawler $node): string => $node->text(),
            ));
            self::assertSame(135000, $this->current());
        }
        self::assertSelectorExists('#from[value="2022-02-01"]');
        self::assertSame($this->url, $page->selectLink('Сбросить')->attr('href'));
        foreach (['from=2022-02-02&to=2022-02-01', 'to=2022-02-31', 'from=2022-01-02x', 'category=bad'] as $query) {
            $this->client->request('GET', "$this->url?$query");
            self::assertSelectorExists('#history .invalid-feedback');
            self::assertSelectorNotExists('#history tbody');
        }
    }

    public function testPagination(): void
    {
        $this->client->loginUser($this->owner);
        $this->db->executeStatement(
            "INSERT INTO record (car_id,category_id,created_at,date,amount,mileage)
             SELECT ?, id, now(), CURRENT_DATE, 0, 120000 FROM category, generate_series(1,26) WHERE slug = 'fine'",
            [$this->id],
        );
        $page = $this->client->request('GET', "$this->url?category=fine");
        self::assertCount(25, $page->filter('#history tbody tr'));
        self::assertSelectorTextContains('#history', 'Найдено записей: 26');
        $next = $page->selectLink('Далее')->link();
        self::assertStringContainsString('category=fine', $next->getUri());
        $page = $this->client->click($next);
        self::assertCount(1, $page->filter('#history tbody tr'));
    }

    public function testGuestAndInvalidRoutes(): void
    {
        foreach (["$this->url/records/new", '/records/0/edit', '/records/0/delete'] as $url) {
            $this->client->request(str_ends_with($url, 'delete') ? 'POST' : 'GET', $url);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertRouteSame('app_login');
        }
        $this->client->getRequest()->getSession()->invalidate();
        $this->client->loginUser($this->owner);
        foreach (['0', 'abc', '9999999999', '999999999999'] as $missing) {
            $this->client->request('GET', "/records/$missing/edit");
            self::assertResponseStatusCodeSame(404);
        }
        $id = $this->add(130000);
        $url = "/records/$id/delete";
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $url);
        self::assertResponseStatusCodeSame(403);
        $this->db->update('app_user', ['is_blocked' => 1], ['id' => $this->owner->getId()]);
        $this->client->request('GET', "/records/$id/edit");
        self::assertResponseRedirects();
        self::assertCount(1, $this->rows());
        self::assertSame(130000, $this->current());
    }

    public function testOtherOwnerEvenWithValidTokens(): void
    {
        $this->client->loginUser($this->owner);
        $description = bin2hex(random_bytes(12));
        $id = $this->add(130000, ['description' => $description, 'amount' => '98123.45']);
        $original = $this->rows();
        $this->client->getRequest()->getSession()->invalidate();
        $second = $this->account();
        $this->client->loginUser($second);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $other = new Car($second, 'В', 'Г', 2021, 'Газ', new DateTimeImmutable('2022-01-01'), 0, 0, 10000);
        $em->persist($other);
        $em->flush();
        $this->client->request('GET', '/cars/' . $other->getId() . '?category=repair');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#history tbody');
        self::assertSelectorNotExists('.alert-warning');
        self::assertSelectorTextNotContains('main', $description);
        $stack = new RequestStack();
        $stack->push($this->client->getRequest());
        $csrf = new CsrfTokenManager(storage: new SessionTokenStorage($stack));
        $fields = ['category' => 'other', 'date' => '2022-01-02', 'amount' => '1', 'mileage' => '180000'];
        $create = ['_token' => $csrf->getToken("record_new_$this->id")->getValue(), 'prefilledMileage' => '130000']
            + $fields;
        $edit = ['_token' => $csrf->getToken("record_{$id}_130000")->getValue()] + $fields;
        $delete = ['_token' => $csrf->getToken("delete_record_{$id}_130000")->getValue()];
        $stack->getSession()->save();
        foreach ([
            ['GET', "$this->url?category=repair", []],
            ['GET', "$this->url/records/new", []],
            ['POST', "$this->url/records/new", ['record' => $create]],
            ['GET', "/records/$id/edit", []],
            ['POST', "/records/$id/edit", ['record' => $edit]],
            ['POST', "/records/$id/delete", $delete],
        ] as [$method, $url, $body]) {
            $this->client->request($method, $url, $body);
            self::assertResponseStatusCodeSame(403);
            $html = (string) $this->client->getResponse()->getContent();
            foreach ([$description, '98123.45', '98 123,45'] as $private) {
                self::assertFalse(str_contains($html, $private));
            }
            self::assertSame($original, $this->rows());
            self::assertSame(130000, $this->current());
        }
    }

    public function testStaleCarIsRefreshedUnderLock(): void
    {
        $car = self::getContainer()->get(CarRepository::class)->find($this->id);
        self::assertNotNull($car);
        $this->db->update('car', ['current_mileage' => 170000], ['id' => $this->id]);
        self::assertSame(120000, $car->getCurrentMileage());
        $errors = self::getContainer()->get(RecordService::class)->save($car, [
            'category' => self::getContainer()->get(CategoryRepository::class)->mileage(),
            'date' => new DateTimeImmutable('today'), 'mileage' => 150000, 'amount' => null,
            'description' => null, 'liters' => null,
        ]);
        self::assertSame([], $errors);
        self::assertSame(170000, $this->current());
        self::assertSame(170000, $car->getCurrentMileage());
    }

    /** @return iterable<array{bool}> */
    public static function failures(): iterable
    {
        yield 'запись после быстрого UPDATE' => [true];
        yield 'изменение машины после INSERT' => [false];
    }

    #[DataProvider('failures')]
    public function testRollbackOnSecondWrite(bool $quick): void
    {
        $car = self::getContainer()->get(CarRepository::class)->find($this->id);
        self::assertNotNull($car);
        // Локально имитируем отказ второй операции после успешной первой.
        $events = self::getContainer()->get(EntityManagerInterface::class)->getEventManager();
        $event = $quick ? 'prePersist' : 'preUpdate';
        $fault = new class {
            public function prePersist(): void
            {
                throw new \RuntimeException('Ошибка записи');
            }

            public function preUpdate(): void
            {
                throw new \RuntimeException('Ошибка автомобиля');
            }
        };
        $events->addEventListener([$event], $fault);
        try {
            if ($quick) {
                self::getContainer()->get(CarService::class)->increaseMileage($car, 145000);
            } else {
                self::getContainer()->get(RecordService::class)->save($car, [
                    'category' => self::getContainer()->get(CategoryRepository::class)->mileage(),
                    'date' => new DateTimeImmutable('today'), 'mileage' => 145000, 'amount' => null,
                    'description' => null, 'liters' => null,
                ]);
            }
            self::fail('Ожидался сбой сохранения');
        } catch (\RuntimeException $error) {
            self::assertSame($quick ? 'Ошибка записи' : 'Ошибка автомобиля', $error->getMessage());
        } finally {
            $events->removeEventListener([$event], $fault);
        }
        self::assertSame(120000, $this->current());
        self::assertSame([], $this->rows());
    }
}
