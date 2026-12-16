<?php

declare(strict_types=1);

use App\Kernel;

$_SERVER['APP_ENV'] = 'test';
require __DIR__ . '/bootstrap.php';

$kernel = new Kernel('test', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
