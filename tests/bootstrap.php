<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\User\InMemoryUser;

require dirname(__DIR__) . '/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

// Случайные данные Basic существуют только в процессе PHPUnit.
if ($_SERVER['APP_ENV'] === 'test') {
    $factory = new PasswordHasherFactory([InMemoryUser::class => ['algorithm' => 'auto', 'cost' => 4]]);
    $_SERVER['TEST_ROOT_PASSWORD'] = bin2hex(random_bytes(24));
    // Symfony читает $_ENV раньше $_SERVER, в том числе при наличии .env.test.local.
    $_ENV['TEST_ROOT_HASH'] = $_SERVER['TEST_ROOT_HASH'] = $factory
        ->getPasswordHasher(InMemoryUser::class)
        ->hash($_SERVER['TEST_ROOT_PASSWORD']);
}
