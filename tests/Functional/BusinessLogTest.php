<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Car;
use App\Entity\Category;
use App\Entity\Record;
use App\Service\CarService;
use App\Service\RecordService;
use App\Service\UserRegistrationService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class BusinessLogTest extends KernelTestCase
{
    public function testFrameworkErrorsKeepSeverityButDiscardPrivateData(): void
    {
        self::bootKernel();
        self::assertSame('test', self::$kernel->getEnvironment());
        $container = self::getContainer();
        $file = $container->getParameter('kernel.logs_dir') . '/test.log';
        clearstatcache();
        $start = is_file($file) ? filesize($file) : 0;
        self::assertIsInt($start);
        $marker = bin2hex(random_bytes(16));
        $context = [
            'exception' => new \RuntimeException($marker),
            'parameters' => ['sql' => $marker, 'cookie' => $marker, 'authorization' => $marker],
        ];
        $container->get('monolog.logger.security')->critical($marker, $context);
        $container->get('monolog.logger.doctrine')->error($marker, $context);
        $container->get('monolog.logger.request')->warning($marker, ['exception' => $marker]);
        $private = [
            'password' => $_SERVER['TEST_ROOT_PASSWORD'],
            'passwordHash' => password_hash($marker, PASSWORD_BCRYPT, ['cost' => 4]),
            'rootHash' => $_ENV['TEST_ROOT_HASH'],
            'secret' => $_ENV['APP_SECRET'],
            'url' => 'https://localhost/verify/email?signature=' . $marker . '&token=' . $marker,
            'csrf' => $marker, 'cookie' => $marker, 'session' => $marker,
            'recipient' => $marker . '@example.test', 'body' => 'Письмо ' . $marker,
            'smtp' => 'AUTH ' . $marker, 'sql' => 'SELECT ' . $marker,
        ];
        $container->get('monolog.logger.messenger')->warning($marker, $private);
        $container->get('monolog.logger.mailer')->error($marker, $private);
        $log = file_get_contents($file, offset: $start);
        self::assertIsString($log);
        self::assertFalse(str_contains($log, $marker));
        foreach ($private as $value) {
            self::assertFalse(str_contains($log, $value));
        }
        self::assertSame(1, substr_count($log, 'security.CRITICAL: Диагностика Symfony'));
        self::assertSame(1, substr_count($log, 'doctrine.ERROR: Диагностика Symfony'));
        self::assertSame(1, substr_count($log, 'request.WARNING: Диагностика Symfony'));
        self::assertSame(1, substr_count($log, 'messenger.WARNING: Диагностика Symfony'));
        self::assertSame(1, substr_count($log, 'mailer.ERROR: Диагностика Symfony'));
        self::assertSame(2, substr_count($log, '"type":"RuntimeException"'));
        self::assertSame(2, substr_count($log, '"file":"BusinessLogTest.php"'));
    }

    public function testChangesAreLoggedOnceAfterSuccess(): void
    {
        self::bootKernel();
        self::assertSame('test', self::$kernel->getEnvironment());
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        self::assertSame('bortjournal_test', $db->fetchOne('SELECT current_database()'));
        $db->beginTransaction();

        try {
            $logger = $container->get(LoggerInterface::class);
            self::assertInstanceOf(Logger::class, $logger);
            $log = new TestHandler();
            $logger->pushHandler($log);
            $cars = $container->get(CarService::class);
            $records = $container->get(RecordService::class);
            $user = $container->get(UserRegistrationService::class)->register(
                'Тест', bin2hex(random_bytes(8)) . '@example.test', bin2hex(random_bytes(12)),
            );
            self::assertNotNull($user);
            $today = new DateTimeImmutable('today');
            $details = [
                'brand' => 'Марка', 'model' => '01', 'year' => 2020, 'fuelType' => 'Газ',
                'ownershipStartDate' => $today, 'initialMileage' => 10, 'currentMileage' => 20,
                'serviceIntervalKm' => 10000, 'vin' => 'ABC12345678901234',
            ];
            self::assertSame([], $cars->save($user, $details));
            $car = $em->getRepository(Car::class)->findOneBy(['owner' => $user]);
            self::assertNotNull($car);
            $context = ['userId' => $user->getId(), 'carId' => $car->getId()];
            self::assertSame([], $cars->save($user, $details, $car));
            self::assertArrayHasKey('vin', $cars->save($user, $details));
            $details['model'] = '1';
            self::assertSame([], $cars->save($user, $details, $car));
            self::assertSame('1', $db->fetchOne('SELECT model FROM car WHERE id = ?', [$car->getId()]));
            $details['currentMileage'] = 30;
            self::assertSame([], $cars->save($user, $details, $car));
            self::assertFalse($cars->increaseMileage($car, 30));
            self::assertTrue($cars->increaseMileage($car, 40));

            $category = $em->getRepository(Category::class)->findOneBy(['slug' => 'repair']);
            self::assertNotNull($category);
            $data = [
                'category' => $category, 'date' => $today, 'mileage' => 50,
                'amount' => '10.00', 'description' => 'Скрытый текст', 'liters' => null,
            ];
            self::assertArrayHasKey('amount', $records->save($car, ['amount' => '-1'] + $data));
            self::assertSame([], $records->save($car, $data));
            $record = $em->getRepository(Record::class)->findOneBy(['car' => $car, 'category' => $category]);
            self::assertNotNull($record);
            $recordContext = $context + ['recordId' => $record->getId()];
            self::assertSame([], $records->save($car, $data, $record));
            $data['description'] = '01';
            self::assertSame([], $records->save($car, $data, $record));
            $data['description'] = '1';
            self::assertSame([], $records->save($car, $data, $record));
            self::assertSame('1', $db->fetchOne('SELECT description FROM record WHERE id = ?', [$record->getId()]));
            $data['amount'] = '12.00';
            self::assertSame([], $records->save($car, $data, $record));
            self::assertTrue($records->delete($record));
            self::assertSame(40, $car->getCurrentMileage());
            $cars->delete($car);

            $events = [];
            foreach ($log->getRecords() as $event) {
                self::assertSame(Level::Info, $event->level);
                $events[] = [$event->message, $event->context];
            }
            self::assertSame([
                ['Пользователь зарегистрирован', ['userId' => $user->getId()]],
                ['Письмо подтверждения поставлено в очередь', [
                    'userId' => $user->getId(), 'actor' => 'registration',
                ]],
                ['Автомобиль создан', $context],
                ['Автомобиль изменён', $context],
                ['Автомобиль изменён', $context],
                ['Пробег автомобиля изменён', $context + ['oldMileage' => 20, 'newMileage' => 30]],
                ['Пробег автомобиля изменён', $context + ['newMileage' => 40]],
                ['Запись создана', $recordContext + ['category' => 'repair']],
                ['Запись изменена', $recordContext + ['category' => 'repair']],
                ['Запись изменена', $recordContext + ['category' => 'repair']],
                ['Запись изменена', $recordContext + ['category' => 'repair']],
                ['Запись удалена', $recordContext],
                ['Автомобиль удалён', $context],
            ], $events);
        } finally {
            $db->rollBack();
        }
    }
}
