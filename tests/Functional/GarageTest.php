<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\User;
use App\Repository\CarRepository;
use App\Service\CarService;
use App\Service\UserRegistrationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

final class GarageTest extends WebTestCase
{
    private const WARNING = 'Обнаружены несоответствия пробега';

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
            'Владелец',
            bin2hex(random_bytes(8)) . '@example.test',
            bin2hex(random_bytes(16)),
        );
        self::assertNotNull($user);

        return $user;
    }

    /** @param array<string, mixed> $values */
    private function submitCar(array $values = [], ?int $id = null): void
    {
        $uri = $id === null ? '/cars/new' : "/cars/$id/edit";
        $page = $this->client->request('GET', $uri);
        self::assertResponseIsSuccessful();
        $fields = $page->filter('form[name="car"]')->form()->getPhpValues()['car'];
        if ($id === null) {
            $values += [
                'brand' => 'Марка',
                'model' => 'Модель',
                'year' => '2020',
                'fuelType' => 'Бензин',
                'ownershipStartDate' => '2022-01-01',
                'initialMileage' => '120000',
                'currentMileage' => '130000',
                'serviceIntervalKm' => '7500',
                'vin' => '',
            ];
        }
        $this->client->request('POST', $uri, ['car' => $values + $fields]);
    }

    /** @param array<string, string> $fields */
    private function createCar(array $fields = []): int
    {
        $this->submitCar($fields);
        self::assertResponseRedirects('/cars', 303);

        return (int) $this->db->fetchOne('SELECT max(id) FROM car WHERE owner_id = ?', [$this->owner->getId()]);
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM car WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @param array<string, mixed> $values */
    private function quick(int $id, array $values, string $from = '/cars'): void
    {
        $name = "mileage_$id";
        $page = $this->client->request('GET', $from);
        $fields = $page->filter("form[name=$name]")->form()->getPhpValues()[$name];
        $this->client->request('POST', "/cars/$id/mileage", [$name => $values + $fields]);
    }

    private function record(int $id, int $mileage): void
    {
        $this->db->insert('record', [
            'car_id' => $id,
            'category_id' => $this->db->fetchOne("SELECT id FROM category WHERE slug = 'fuel'"),
            'date' => '2022-02-01',
            'created_at' => '2022-02-01 10:00:00',
            'mileage' => $mileage,
            'amount' => '100.50',
            'liters' => '2.10',
            'description' => 'Заправка',
        ]);
    }

    private function checkWarning(int $id, bool $visible): void
    {
        $page = $this->client->request('GET', "/cars/$id");
        self::assertResponseIsSuccessful();
        self::assertCount($visible ? 1 : 0, $page->filter('.alert-warning'));
        if ($visible) {
            self::assertSelectorTextContains('.alert-warning', self::WARNING);
            self::assertSelectorTextContains('.alert-warning', 'Проверьте введённые данные.');
        }
    }

    public function testMileageConflictsAndUnchangedHistory(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $this->checkWarning($id, false);
        foreach ([120000, 130000, 125000, 124000] as $reading) {
            $this->record($id, $reading);
            $this->checkWarning($id, false);
        }
        $history = 'SELECT * FROM record WHERE car_id = ? ORDER BY id LIMIT 5';
        $original = $this->db->fetchAllAssociative($history, [$id]);

        // Выход за верхнюю, нижнюю, обе границы и несколько конфликтов с одной стороны.
        foreach ([[120000, 129999], [120001, 130000], [120001, 129999], [120000, 120000]] as [$start, $end]) {
            $this->submitCar(['initialMileage' => (string) $start, 'currentMileage' => (string) $end], $id);
            self::assertResponseRedirects("/cars/$id", 303);
            self::assertSame($start, $this->row($id)['initial_mileage']);
            self::assertSame($end, $this->row($id)['current_mileage']);
            $this->checkWarning($id, true);
            $this->checkWarning($id, true);
            self::assertSame($original, $this->db->fetchAllAssociative($history, [$id]));
        }

        $this->checkWarning($this->createCar(), false);
        $this->client->request('GET', '/cars');
        self::assertCount(1, $this->client->getCrawler()->filter('.alert-warning'));
        self::assertSelectorTextContains('.alert-warning', 'Электронная почта не подтверждена');
        self::assertStringNotContainsString(self::WARNING, $this->client->getCrawler()->filter('main')->text());

        $this->submitCar(['initialMileage' => '120000', 'currentMileage' => '130000'], $id);
        self::assertResponseRedirects("/cars/$id", 303);
        $this->checkWarning($id, false);
        self::assertSame($original, $this->db->fetchAllAssociative($history, [$id]));
    }

    public function testPurchaseDateReclassifiesHistory(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $this->record($id, 135000);
        $sql = 'SELECT * FROM record WHERE car_id = ? ORDER BY id';
        $original = $this->db->fetchAllAssociative($sql, [$id]);
        $this->submitCar(['ownershipStartDate' => '2022-02-02'], $id);
        self::assertResponseRedirects("/cars/$id", 303);
        self::assertSame('2022-02-02', $this->row($id)['ownership_start_date']);
        self::assertSame($original, $this->db->fetchAllAssociative($sql, [$id]));
        $this->checkWarning($id, true);
        self::assertSelectorTextNotContains('#history', 'До покупки');
        $this->submitCar(['ownershipStartDate' => '2022-02-01'], $id);
        self::assertResponseRedirects("/cars/$id", 303);
        $this->checkWarning($id, true);
        $this->quick($id, ['currentMileage' => '135000'], "/cars/$id");
        self::assertResponseRedirects("/cars/$id", 303);
        $this->checkWarning($id, false);
    }

    public function testGuestAndEmptyGarage(): void
    {
        foreach (['/cars', '/cars/new', '/cars/1', '/cars/1/edit'] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertRouteSame('app_login');
        }
        $this->client->getRequest()->getSession()->invalidate();
        $this->client->loginUser($this->owner);
        $this->client->request('GET', '/cars');
        self::assertSelectorTextContains('main', 'В вашем гараже пока нет автомобилей');
        self::assertSelectorTextContains('a[href="/cars/new"]', 'Добавить автомобиль');
        self::assertSelectorTextContains('nav a[href="/cars"]', 'Мой гараж');
        self::assertSelectorNotExists('article');
    }

    public function testGarageAndEditAllFields(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request('GET', '/cars/new');
        self::assertSelectorExists('input[name="car[serviceIntervalKm]"][value="10000"]');
        self::assertSelectorNotExists('#car_lastServiceMileageAtPurchase');
        $new = $this->createCar(['initialMileage' => '0', 'currentMileage' => '0', 'vin' => '  ']);
        $used = $this->createCar(['currentMileage' => '128500']);
        self::assertNull($this->row($new)['vin']);
        self::assertNull($this->row($used)['vin']);
        $page = $this->client->followRedirect();
        self::assertSelectorExists('.alert-success');
        self::assertCount(2, $page->filter('article'));
        self::assertSelectorTextContains('main', '128 500 км');
        self::assertSelectorTextContains('main', '8 500 км');
        self::assertSelectorTextContains('main', '0 км');

        $this->submitCar([
            'brand' => 'Другая',
            'model' => 'Серия',
            'year' => '2019',
            'fuelType' => 'Дизель',
            'ownershipStartDate' => '2021-12-30',
            'initialMileage' => '80000',
            'currentMileage' => '100000',
            'serviceIntervalKm' => '9000',
            'vin' => ' abc12345678901234 ',
        ], $used);
        self::assertResponseRedirects("/cars/$used", 303);
        $this->client->followRedirect();
        foreach (['Другая Серия', '2019', 'Дизель', '30.12.2021', '80 000 км', '100 000 км', '20 000 км',
            '9 000 км', 'ABC12345678901234'] as $text) {
            self::assertSelectorTextContains('main', $text);
        }
        $this->client->request('GET', '/cars');
        self::assertSelectorTextNotContains('main', 'ABC12345678901234');
        $this->client->request('GET', "/cars/$used/edit");
        self::assertSelectorNotExists('#car_lastServiceMileageAtPurchase');
        $this->submitCar([], $used);
        self::assertResponseRedirects("/cars/$used", 303);
        $this->submitCar(['vin' => 'abc12345678901234'], $new);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'уже есть автомобиль');
        self::assertNull($this->row($new)['vin']);
        $this->submitCar(['vin' => 'ABC12345678901234']);
        self::assertResponseStatusCodeSame(422);
        $this->submitCar(['vin' => ''], $used);
        self::assertResponseRedirects("/cars/$used", 303);
        self::assertNull($this->row($used)['vin']);
    }

    public function testSecondOwnerCannotReadOrChangeCarEvenWithValidCsrf(): void
    {
        $this->client->loginUser($this->owner);
        $vin = 'A' . strtoupper(bin2hex(random_bytes(8)));
        $model = 'Закрытая модель ' . bin2hex(random_bytes(6));
        $id = $this->createCar(['vin' => $vin, 'model' => $model]);
        $this->record($id, 1);
        $original = $this->row($id);
        $page = $this->client->request('GET', "/cars/$id/edit");
        $edit = $page->filter('form[name="car"]')->form()->getPhpValues()['car'];
        $this->client->getRequest()->getSession()->invalidate();

        $this->owner = $this->account();
        $this->client->loginUser($this->owner);
        $this->client->request('GET', '/cars');
        self::assertSelectorNotExists('article');
        self::assertSelectorTextNotContains('main', $model);

        // Создаём действительные токены для сессии B. Отказать должен именно CarVoter.
        $stack = new RequestStack();
        $stack->push($this->client->getRequest());
        $csrf = new CsrfTokenManager(storage: new SessionTokenStorage($stack));
        $edit['_token'] = $csrf->getToken("car_{$id}_130000")->getValue();
        $edit['brand'] = 'Подмена';
        $edit['model'] = 'Другая';
        $edit['vin'] = '';
        $quick = ['_token' => $csrf->getToken("mileage_$id")->getValue(), 'currentMileage' => '150000'];
        $delete = ['_token' => $csrf->getToken("delete_$id")->getValue()];
        $stack->getSession()->save();
        foreach ([
            ['GET', '', []],
            ['GET', '/edit', []],
            ['POST', '/edit', ['car' => $edit]],
            ['POST', '/mileage', ["mileage_$id" => $quick]],
            ['POST', '/delete', $delete],
        ] as [$method, $suffix, $body]) {
            $this->client->request($method, "/cars/$id$suffix", $body);
            self::assertResponseStatusCodeSame(403);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertFalse(str_contains($html, $model));
            self::assertFalse(str_contains($html, $vin));
            self::assertFalse(str_contains($html, self::WARNING));
            self::assertSame($original, $this->row($id));
            self::assertSame(2, $this->db->fetchOne('SELECT count(*) FROM record WHERE car_id = ?', [$id]));
        }

        $other = $this->createCar(['vin' => $vin]);
        self::assertNotSame($id, $other);
        $this->checkWarning($other, false);
    }

    public function testBlockRevokesGarageAccess(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $page = $this->client->request('GET', "/cars/$id");
        $form = $page->filter("form[name=mileage_$id]")->form();
        $this->db->update('app_user', ['is_blocked' => 1], ['id' => $this->owner->getId()]);
        $this->client->submit($form, ["mileage_{$id}[currentMileage]" => '140000']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertRouteSame('app_login');
        self::assertSame(130000, $this->row($id)['current_mileage']);
        $this->client->request('GET', '/cars');
        self::assertResponseRedirects();
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidFields(): iterable
    {
        yield 'ранний год' => ['year', '1899'];
        yield 'будущий год' => ['year', (string) ((int) date('Y') + 1)];
        yield 'топливо' => ['fuelType', 'Неизвестно'];
        yield 'будущая дата' => ['ownershipStartDate', '2999-12-31'];
        yield 'марка' => ['brand', '  '];
        yield 'модель' => ['model', '  '];
        yield 'слишком длинная модель' => ['model', str_repeat('а', 256)];
        yield 'вложенное поле' => ['brand', ['Марка']];
        yield 'VIN' => ['vin', 'IOQ'];
        yield 'дата' => ['ownershipStartDate', '2022-02-31'];
        yield 'приписка к дате' => ['ownershipStartDate', '2022-01-01junk'];
        yield 'пустое топливо' => ['fuelType', ''];
        yield 'нет даты' => ['ownershipStartDate', ''];
        yield 'начальный' => ['initialMileage', '-1'];
        yield 'дробный' => ['currentMileage', '130000.1'];
        yield 'с запятой' => ['initialMileage', '1,5'];
        yield 'экспонента' => ['initialMileage', '1e3'];
        yield 'пустой' => ['initialMileage', ''];
        yield 'массив' => ['currentMileage', ['130000']];
        yield 'ниже начального' => ['currentMileage', '119999'];
        yield 'переполнение' => ['currentMileage', '2147483648'];
        yield 'нулевой интервал' => ['serviceIntervalKm', '0'];
        yield 'дробный интервал' => ['serviceIntervalKm', '1.1'];
        yield 'нет интервала' => ['serviceIntervalKm', ''];
        yield 'владелец' => ['owner', '1'];
        yield 'идентификатор' => ['id', '1'];
        yield 'дата создания' => ['createdAt', '2020-01-01'];
        yield 'CSRF' => ['_token', ''];
    }

    #[DataProvider('invalidFields')]
    public function testInvalidCarIsNotCreated(string $field, mixed $value): void
    {
        $this->client->loginUser($this->owner);
        $this->submitCar([$field => $value]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form[name="car"] .invalid-feedback, form[name="car"] .alert-danger');
        $year = $field === 'year' ? $value : '2020';
        self::assertSelectorExists('input[name="car[year]"][value="' . $year . '"]');
        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM car WHERE owner_id = ?', [$this->owner->getId()]));
    }

    public function testMileageHistoryAndStaleFullForm(): void
    {
        $this->client->loginUser($this->owner);
        $sql = 'SELECT r.*, k.slug FROM record r JOIN category k ON k.id = r.category_id WHERE car_id = ? ORDER BY r.id';
        foreach ([[0, 0], [120000, 120000], [0, 15000], [120000, 150000]] as [$initial, $current]) {
            $id = $this->createCar(['initialMileage' => (string) $initial, 'currentMileage' => (string) $current]);
            $this->client->request('GET', "/cars/$id");
            self::assertSelectorTextContains('#metrics', 'Общие расходы 0,00 ₽');
            self::assertSelectorTextContains('#statistics', 'Количество заправок 0');
            self::assertSelectorTextContains('#statistics', 'Нет данных');
            $rows = $this->db->fetchAllAssociative($sql, [$id]);
            self::assertCount($initial === $current ? 0 : 1, $rows);
            if ($initial !== $current) {
                self::assertSame('При добавлении автомобиля', $rows[0]['description']);
                self::assertSame('mileage', $rows[0]['slug']);
                self::assertSame($current, $rows[0]['mileage']);
                self::assertSame('0.00', $rows[0]['amount']);
                self::assertNull($rows[0]['liters']);
            }
        }
        $id = $this->createCar(['currentMileage' => '135000']);
        $edit = $this->client->request('GET', "/cars/$id/edit")->filter('form[name=car]')->form();
        $this->quick($id, ['currentMileage' => '135000']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->db->fetchAllAssociative($sql, [$id]));
        $this->quick($id, ['currentMileage' => '140000']);
        self::assertResponseRedirects("/cars/$id", 303);
        $this->client->submit($edit);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(140000, $this->row($id)['current_mileage']);
        $rows = $this->db->fetchAllAssociative($sql, [$id]);
        self::assertCount(2, $rows);
        self::assertSame(140000, $rows[1]['mileage']);
        self::assertSame('mileage', $rows[1]['slug']);
        self::assertSame(date('Y-m-d'), $rows[1]['date']);
        self::assertNull($rows[1]['description']);
    }

    public function testQuickUpdateAndInvalidSubmissions(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $this->createCar(['model' => 'Другая']);
        $original = $this->row($id);
        foreach (['130000', '129999', '-1', '130000.9', '9999999999', '', ['123']] as $value) {
            $this->quick($id, ['currentMileage' => $value]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('h1', 'Марка Модель');
            self::assertSelectorExists("#update-{$id}[data-show-errors] form[name=mileage_$id] .invalid-feedback");
            self::assertSame($original, $this->row($id));
        }
        foreach (['brand' => 'Подмена', 'owner' => '1', '_token' => ''] as $key => $value) {
            $this->quick($id, ['currentMileage' => '150000', $key => $value]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($original, $this->row($id));
        }
        $this->quick($id, ['currentMileage' => '130001']);
        self::assertResponseRedirects("/cars/$id", 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', '130 001 км');
        self::assertSelectorTextContains('main', '10 001 км');
        $this->quick($id, ['currentMileage' => '2147483647'], "/cars/$id");
        self::assertResponseRedirects("/cars/$id", 303);
        self::assertSame(2147483647, $this->row($id)['current_mileage']);
    }

    public function testQuickUpdateCannotOverwriteNewerDatabaseReading(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $car = self::getContainer()->get(CarRepository::class)->find($id);
        self::assertInstanceOf(Car::class, $car);
        $this->db->update('car', ['current_mileage' => 155000], ['id' => $id]);
        self::assertSame(130000, $car->getCurrentMileage());
        $service = self::getContainer()->get(CarService::class);
        self::assertFalse($service->increaseMileage($car, 150000));
        self::assertSame(155000, $this->row($id)['current_mileage']);
        self::assertSame(155000, $car->getCurrentMileage());
    }

    public function testQuickUpdateAfterConcurrentMileageCorrection(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $car = self::getContainer()->get(CarRepository::class)->find($id);
        self::assertInstanceOf(Car::class, $car);
        // Полная правка в другом запросе уже снизила показание со 130 000 до 125 000.
        $this->db->update('car', ['current_mileage' => 125000], ['id' => $id]);
        self::assertSame(130000, $car->getCurrentMileage());
        $service = self::getContainer()->get(CarService::class);
        self::assertTrue($service->increaseMileage($car, 126000));
        self::assertSame(126000, $this->row($id)['current_mileage']);
        self::assertSame(6000, $service->ownershipMileage($car));
    }

    public function testEachCardTargetsOnlyItsOwnModals(): void
    {
        $this->client->loginUser($this->owner);
        $first = $this->createCar(['model' => 'Первая']);
        $second = $this->createCar(['model' => 'Вторая']);
        $page = $this->client->followRedirect();
        self::assertCount(4, $page->filter('.modal'));
        foreach ([$first => 'Первая', $second => 'Вторая'] as $id => $model) {
            $card = $page->filter('article')->reduce(
                static fn (Crawler $node): bool => $node->filter("a[href='/cars/$id']")->count() === 1,
            );
            self::assertCount(1, $card);
            foreach (['update' => 'mileage', 'delete' => 'delete'] as $prefix => $action) {
                $target = "#$prefix-$id";
                self::assertCount(1, $card->filter("button[data-bs-target='$target']"));
                self::assertCount(1, $page->filter($target));
                self::assertStringContainsString($model, $card->filter("$target .modal-title")->text());
                self::assertCount(1, $card->filter("$target form[method=post][action='/cars/$id/$action']"));
            }
        }

        $original = $this->row($second);
        $delete = $page->filter("#delete-$first form")->form()->getPhpValues();
        $this->client->request('POST', "/cars/$second/delete", $delete);
        self::assertResponseStatusCodeSame(403);
        $mileage = $page->filter("#update-$first form")->form()->getPhpValues()["mileage_$first"];
        $this->quick($second, ['currentMileage' => '140000', '_token' => $mileage['_token']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($original, $this->row($second));
    }

    public function testMissingFormAndInvalidId(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request('POST', '/cars/new');
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/cars/9999999999');
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeleteAndRequestProtection(): void
    {
        $this->client->loginUser($this->owner);
        $id = $this->createCar();
        $this->record($id, 123000);
        $this->db->insert('reminder', [
            'car_id' => $id,
            'title' => 'ТО',
            'status' => 'PENDING',
            'due_mileage' => 140000,
            'created_at' => '2022-01-01',
        ]);
        $original = $this->row($id);
        foreach (['_token' => '', 'owner' => (string) $this->account()->getId()] as $key => $value) {
            $this->submitCar(['model' => 'Подмена', $key => $value], $id);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($original, $this->row($id));
        }
        foreach (['delete', 'mileage'] as $action) {
            $this->client->request('GET', "/cars/$id/$action");
            self::assertResponseStatusCodeSame(405);
        }
        $this->client->request('POST', "/cars/$id/delete");
        self::assertResponseStatusCodeSame(403);
        self::assertSame($original, $this->row($id));
        $page = $this->client->request('GET', "/cars/$id");
        $selector = "form[action='/cars/$id/delete']";
        self::assertSelectorTextContains($selector, 'Марка Модель');
        self::assertSelectorTextContains($selector, 'Это действие нельзя отменить.');
        self::assertSelectorTextContains("$selector button[type=button]", 'Отмена');
        $form = $page->filter($selector)->form();
        // Уход без отправки формы не удаляет автомобиль.
        $this->client->request('GET', '/cars');
        self::assertSame($original, $this->row($id));
        $this->client->submit($form);
        self::assertResponseRedirects('/cars', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Автомобиль удалён');
        self::assertFalse($this->db->fetchOne('SELECT id FROM car WHERE id = ?', [$id]));
        self::assertFalse($this->db->fetchOne('SELECT id FROM record WHERE car_id = ?', [$id]));
        self::assertFalse($this->db->fetchOne('SELECT id FROM reminder WHERE car_id = ?', [$id]));
        foreach (["/cars/$id", '/cars/abc'] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseStatusCodeSame(404);
        }
    }
}
