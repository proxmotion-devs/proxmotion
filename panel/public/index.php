<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// API v1 needs JSON from the configured maintenance driver even with down --render.
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')
    && ! preg_match('#^/api/v1(?:/|$)#', rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '')[0]))) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
