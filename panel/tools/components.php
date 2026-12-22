<?php

declare(strict_types=1);

use App\Domain\Installation\Components;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
echo json_encode([
    'release' => trim((string) file_get_contents(base_path('VERSION'))),
    'packages' => (new Components)->installed(),
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
