<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Entity\Reminder;
use App\Entity\User;
use App\Message\SendReminderEmail;
use App\MessageHandler\SendReminderEmailHandler;
use App\Service\ReminderService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class ReminderTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $db;
    private User $owner;
    private Car $car;
    private string $url;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::assertSame('test', $this->client->getKernel()->getEnvironment());
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        self::assertSame('bortjournal_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->owner = $this->account();
        $this->car = new Car($this->owner, 'А', 'Б', 2020, 'Газ', new DateTimeImmutable(), 0, 0, 10000);
        $this->em->persist($this->car);
        $this->em->flush();
        $this->url = '/cars/' . $this->car->getId() . '/reminders';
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
        $user = new User(bin2hex(random_bytes(8)) . '@example.test', 'Тест', bin2hex(random_bytes(16)));
        $user->verifyEmail();
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function add(string $title = 'Событие'): int
    {
        $item = new Reminder($this->car, $title, null, 0);
        $this->em->persist($item);
        $this->em->flush();

        return (int) $item->getId();
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->fetchAllAssociativeIndexed(
            'SELECT * FROM reminder WHERE car_id = ? ORDER BY id',
            [$this->car->getId()],
        );
    }

    /** @return array<string, string> */
    private function fields(string $path): array
    {
        $page = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $page->filter('form[name=reminder]')->form()->getPhpValues()['reminder'];
    }

    private function token(int $id): string
    {
        $page = $this->client->request('GET', $this->url);

        return (string) $page->filter("#delete-$id input")->attr('value');
    }

    public function testGuestAndBasicHaveNoAccess(): void
    {
        $id = $this->add();
        $before = $this->rows();
        foreach ([$this->url, "$this->url/new", "/reminders/$id/edit", "/reminders/$id/delete"] as $path) {
            $this->client->request(str_ends_with($path, 'delete') ? 'POST' : 'GET', $path);
            self::assertResponseRedirects('/login');
        }
        $this->client->request('GET', $this->url, server: [
            'PHP_AUTH_USER' => 'root', 'PHP_AUTH_PW' => $_SERVER['TEST_ROOT_PASSWORD'],
        ]);
        self::assertResponseRedirects('/login');
        self::assertSame($before, $this->rows());
    }

    public function testAnotherOwner(): void
    {
        $id = $this->add();
        $other = $this->account();
        $this->client->loginUser($other);
        $this->client->request('GET', $this->url);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextNotContains('body', 'Событие');
        $this->denied($id);
        $this->db->update('app_user', ['is_verified' => 0], ['id' => $other->getId()]);
        $this->client->request('GET', $this->url);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextNotContains('body', 'Подтвердите электронную почту');
    }

    private function denied(int $id): void
    {
        $before = $this->rows();
        foreach (["$this->url/new", "/reminders/$id/edit"] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $this->client->request($method, $path);
                self::assertResponseStatusCodeSame(403);
                self::assertSelectorNotExists('form[name=reminder]');
            }
        }
        $this->client->request('POST', "/reminders/$id/delete");
        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->rows());
    }

    public function testVerificationChangesAndBlock(): void
    {
        $id = $this->add();
        $this->client->loginUser($this->owner);
        $token = $this->token($id);
        $fields = $this->fields("/reminders/$id/edit");
        $key = ['id' => $this->owner->getId()];
        $this->db->update('app_user', ['is_verified' => 0], $key);
        $this->client->request('GET', '/cars/' . $this->car->getId());
        self::assertSelectorExists("a[href='$this->url']");
        $this->client->request('GET', $this->url);
        self::assertSelectorTextContains('h1', 'Подтвердите электронную почту');
        self::assertSelectorNotExists('table');
        self::assertSelectorTextNotContains('body', 'Событие');
        $this->denied($id);
        $this->client->request('POST', "/reminders/$id/edit", ['reminder' => ['title' => 'Тест'] + $fields]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', "/reminders/$id/delete", ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Событие', $this->rows()[$id]['title']);
        $this->db->update('app_user', ['is_verified' => 1], $key);
        $this->client->request('GET', $this->url);
        self::assertSelectorTextContains('table', 'Событие');
        $this->db->update('app_user', ['is_blocked' => 1], $key);
        $this->client->request('GET', $this->url);
        self::assertResponseRedirects('/login');
    }

    public function testCreateEditDuplicatesAndEscaping(): void
    {
        $this->client->loginUser($this->owner);
        $this->client->request('GET', $this->url);
        self::assertSelectorTextContains('body', 'У этого автомобиля пока нет напоминаний');
        $date = date('Y-m-d');
        foreach ([[$date, ''], ['', '0'], [$date, '500'], [$date, '500']] as [$day, $km]) {
            $fields = $this->fields("$this->url/new");
            $this->client->request('POST', "$this->url/new", ['reminder' => [
                'title' => '  <b>Дата</b>  ', 'dueDate' => $day, 'dueMileage' => $km,
            ] + $fields]);
            self::assertResponseRedirects($this->url, 303);
            $row = array_values($this->rows());
            $last = end($row);
            self::assertNotFalse($last);
            self::assertSame($day ?: null, $last['due_date']);
            self::assertSame($km === '' ? null : (int) $km, $last['due_mileage']);
            self::assertSame('PENDING', $last['status']);
            self::assertNull($last['sent_at']);
        }
        self::assertCount(4, $this->rows());
        $this->client->followRedirect();
        self::assertSelectorNotExists('td b');
        self::assertSelectorTextContains('table', '<b>Дата</b>');
        self::assertSelectorTextContains('table', 'Пробег достигнут');
        $id = array_key_first($this->rows());
        $path = "/reminders/$id/edit";
        $fields = $this->fields($path);
        $this->client->request('POST', $path, ['reminder' => ['title' => 'Правка', 'dueMileage' => '10'] + $fields]);
        self::assertResponseRedirects($this->url, 303);
        self::assertSame('Правка', $this->rows()[$id]['title']);
        self::assertSame(10, $this->rows()[$id]['due_mileage']);
    }

    public function testValidationTamperingAndStaleMileage(): void
    {
        $this->client->loginUser($this->owner);
        $path = "$this->url/new";
        $data = ['title' => 'Тест', 'dueMileage' => '10'] + $this->fields($path);
        foreach ([
            ['title' => '  '], ['title' => str_repeat('я', 256)], ['dueDate' => '2030-02-30'],
            ['dueMileage' => ''], ['dueMileage' => '-1'], ['dueMileage' => '1.5'], ['dueMileage' => '2147483648'],
            ['dueDate' => (new DateTimeImmutable('yesterday'))->format('Y-m-d')],
            ['status' => 'SENT'], ['car' => '5'], ['owner' => '1'], ['id' => '1'],
            ['dispatch_version' => '1'], ['dispatchVersion' => '1'], ['createdAt' => '2025-01-01'],
            ['sentAt' => '2025-01-01'], ['_token' => ''], ['_token' => 'invalid'],
        ] as $invalid) {
            $this->client->request('POST', $path, ['reminder' => $invalid + $data]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame([], $this->rows());
        }
        $missing = $data;
        unset($missing['_token']);
        $this->client->request('POST', $path, ['reminder' => $missing]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->rows());
        $this->db->update('car', ['current_mileage' => 11], ['id' => $this->car->getId()]);
        $this->client->request('POST', $path, ['reminder' => $data]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Пробег события не может быть меньше текущего');
        self::assertSame([], $this->rows());
    }

    public function testStaleEditAndDeleteRules(): void
    {
        $ids = [$this->add(), $this->add(), $this->add(), $this->add()];
        [$queued, $sent, $failed, $pending] = $ids;
        $this->client->loginUser($this->owner);
        $token = $this->token($queued);
        $fields = $this->fields("/reminders/$queued/edit");
        $this->db->update('reminder', ['status' => 'QUEUED'], ['id' => $queued]);
        $this->db->update('reminder', ['status' => 'SENT', 'sent_at' => date('Y-m-d H:i:s')], ['id' => $sent]);
        $this->db->update('reminder', ['status' => 'FAILED'], ['id' => $failed]);
        $before = $this->rows();
        $this->client->request('GET', $this->url);
        self::assertSame(
            ['Ожидает', 'В очереди', 'Ошибка отправки', 'Отправлено'],
            $this->client->getCrawler()->filter('tbody .badge')->extract(['_text']),
        );
        self::assertSelectorNotExists("#delete-$queued");
        self::assertSelectorNotExists("a[href='/reminders/$sent/edit']");
        foreach ([$queued, $sent] as $id) {
            $this->client->request('GET', "/reminders/$id/edit");
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', "/reminders/$id/edit", ['reminder' => ['title' => 'Другое'] + $fields]);
            self::assertResponseStatusCodeSame(403);
        }
        $other = $this->token($pending);
        foreach ([[$queued, $token], [$sent, $other], [$pending, null], [$pending, 'x']] as [$id, $value]) {
            $this->client->request('POST', "/reminders/$id/delete", ['_token' => $value]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame($before, $this->rows());
        $path = "/reminders/$failed/edit";
        $this->client->request('POST', $path, ['reminder' => $this->fields($path)]);
        self::assertResponseRedirects($this->url, 303);
        self::assertSame('PENDING', $this->rows()[$failed]['status']);
        $this->db->update('reminder', ['status' => 'FAILED'], ['id' => $failed]);
        foreach ([$sent, $failed, $pending] as $id) {
            $this->client->request('POST', "/reminders/$id/delete", ['_token' => $this->token($id)]);
            self::assertResponseRedirects($this->url, 303);
            self::assertArrayNotHasKey($id, $this->rows());
        }
    }

    public function testPaginationAndRoutes(): void
    {
        for ($i = 1; $i <= 26; ++$i) {
            $this->add("Пункт $i");
        }
        $this->client->loginUser($this->owner);
        $this->client->request('GET', $this->url);
        self::assertSelectorCount(25, 'tbody tr');
        self::assertSelectorTextContains('tbody tr:first-child', 'Пункт 26');
        $this->client->clickLink('Далее');
        self::assertSelectorCount(1, 'tbody tr');
        self::assertSelectorTextContains('tbody', 'Пункт 1');
        foreach (['/cars/0/reminders', '/reminders/0/edit', '/reminders/9999999999/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('GET', '/reminders/1/delete');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $this->url);
        self::assertResponseStatusCodeSame(405);
    }

    public function testMaintenancePrefillAndIndependentReminder(): void
    {
        $this->client->loginUser($this->owner);
        $path = "$this->url/new?type=maintenance&dueMileage=123";
        $initial = $this->fields($path);
        self::assertSame('Техническое обслуживание', $initial['title']);
        self::assertSame('10000', $initial['dueMileage']);
        self::assertSame('', $initial['dueDate']);
        $car = $this->em->find(Car::class, $this->car->getId());
        self::assertInstanceOf(Car::class, $car);
        $car->setCurrentMileage(134000);
        $category = $this->em->getRepository(Category::class)->findOneBy(['slug' => 'maintenance']);
        self::assertInstanceOf(Category::class, $category);
        $this->em->persist(new Record($car, $category, new DateTimeImmutable(), 125000, '0.00'));
        $this->em->flush();
        $data = $this->fields($path);
        self::assertSame('135000', $data['dueMileage']);
        self::assertSame([], $this->rows());
        $this->client->request('POST', $path, ['reminder' => ['title' => 'Замена', 'dueMileage' => '1'] + $data]);
        self::assertResponseStatusCodeSame(422);
        self::assertInputValueSame('reminder[title]', 'Замена');
        self::assertInputValueSame('reminder[dueMileage]', '1');
        $this->client->request('POST', $path, ['reminder' => ['title' => 'Замена', 'dueMileage' => '135100'] + $data]);
        self::assertResponseRedirects($this->url, 303);
        foreach ([135000 => '135000', 135001 => ''] as $current => $expected) {
            $this->db->update('car', ['current_mileage' => $current], ['id' => $this->car->getId()]);
            self::assertSame($expected, $this->fields($path)['dueMileage']);
        }
        self::assertSame(135100, array_values($this->rows())[0]['due_mileage']);
    }

    public function testStaleEditAfterMileageChangeAndDeletion(): void
    {
        $id = $this->add();
        $this->client->loginUser($this->owner);
        $path = "/reminders/$id/edit";
        $fields = ['title' => 'Новое название'] + $this->fields($path);
        $before = $this->rows();
        $this->db->update('car', ['current_mileage' => 1], ['id' => $this->car->getId()]);
        $this->client->request('POST', $path, ['reminder' => $fields]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->rows());
        $this->db->delete('reminder', ['id' => $id]);
        $this->client->request('POST', $path, ['reminder' => $fields]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->rows());
    }

    public function testCarDeletedBetweenFormValidationAndSave(): void
    {
        $this->db->delete('car', ['id' => $this->car->getId()]);
        $this->expectException(AccessDeniedException::class);
        self::getContainer()->get(ReminderService::class)->save($this->car, 'ТО', null, 0);
    }

    public function testDeletingCarCancelsItsQueuedReminder(): void
    {
        $id = $this->add();
        $this->db->update('reminder', ['status' => 'QUEUED', 'dispatch_version' => 1], ['id' => $id]);
        $this->db->delete('car', ['id' => $this->car->getId()]);
        self::assertSame([], $this->rows());
        $handler = self::getContainer()->get(SendReminderEmailHandler::class);
        $handler(new SendReminderEmail($id, 1));
        self::assertEmailCount(0);
    }
}
