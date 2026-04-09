<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Maintenance mode
if (file_exists($maintenance = __DIR__.'/laravel_project/storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__.'/laravel_project/vendor/autoload.php';
$app = require_once __DIR__.'/laravel_project/bootstrap/app.php';

$kernel = $app->make(Kernel::class);

$response = $kernel->handle(
    $request = Request::capture()
);

$response->send();

$kernel->terminate($request, $response);
