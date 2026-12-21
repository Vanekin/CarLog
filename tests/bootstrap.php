<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\User\InMemoryUser;

require dirname(__DIR__) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

// Случайные данные Basic существуют только в процессе PHPUnit.
if ($_SERVER['APP_ENV'] === 'test') {
    // Подписи и отпечатки тестов не зависят от локальных ключей приложения.
    $_ENV['APP_SECRET'] = $_SERVER['APP_SECRET'] = bin2hex(random_bytes(32));
    // BrowserKit использует localhost. В тестах HTTP и генератор ссылок должны видеть один адрес.
    $_ENV['APP_BASE_URL'] = $_SERVER['APP_BASE_URL'] = 'https://localhost';
    $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = 'null://null';
    $factory = new PasswordHasherFactory([InMemoryUser::class => ['algorithm' => 'auto', 'cost' => 4]]);
    $_SERVER['TEST_ROOT_PASSWORD'] = bin2hex(random_bytes(24));
    // Symfony читает $_ENV раньше $_SERVER, в том числе при наличии .env.test.local.
    $_ENV['TEST_ROOT_HASH'] = $_SERVER['TEST_ROOT_HASH'] = $factory
        ->getPasswordHasher(InMemoryUser::class)
        ->hash($_SERVER['TEST_ROOT_PASSWORD']);
}
