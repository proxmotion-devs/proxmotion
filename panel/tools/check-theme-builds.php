<?php

declare(strict_types=1);

use App\Support\ThemeBuild;

require __DIR__.'/../vendor/autoload.php';

// Docker images and the native archive consume the same Vite output.
$public = dirname(__DIR__).'/public';
foreach (array_unique([...ThemeBuild::BUILTIN, ...array_slice($argv, 1)]) as $id) {
    $directory = ThemeBuild::directory($id, $public);
    if ($id !== 'default' && $directory === 'build') {
        throw new RuntimeException("Missing or incompatible theme build: $id");
    }
    $path = "$public/$directory";
    $registration = json_decode((string) file_get_contents("$path/theme.json"), true, 16, JSON_THROW_ON_ERROR);
    if (($registration['id'] ?? null) !== $id || ! ThemeBuild::supports($registration['api'] ?? null) || ($registration['portable'] ?? null) !== false) {
        throw new RuntimeException("Invalid deployment registration: $id");
    }
    $manifest = json_decode((string) file_get_contents("$path/manifest.json"), true, 32, JSON_THROW_ON_ERROR);
    foreach (['resources/js/app.ts', 'resources/css/app.css'] as $entry) {
        $asset = $manifest[$entry]['file'] ?? null;
        if (! is_string($asset) || ! is_file("$path/$asset")) {
            throw new RuntimeException("Missing $entry asset for $id");
        }
    }
    echo "$id: Theme API ".ThemeBuild::API.PHP_EOL;
}
