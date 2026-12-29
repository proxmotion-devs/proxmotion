<?php

declare(strict_types=1);

// Run on the publisher's build machine. The signing key is supplied on stdin.
use App\Domain\Settings\ThemePackages;
use App\Support\ThemeBuild;

require __DIR__.'/../vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 4 || ! preg_match('/\A[a-z][a-z0-9-]{0,62}\z/', $argv[1]) || in_array($argv[1], ThemeBuild::BUILTIN, true)) {
    throw new InvalidArgumentException('Usage: php tools/pack-theme.php ID PUBLISHER OUTPUT.proxtheme < secret.key');
}

[, $id, $publisher, $output] = $argv;
$root = dirname(__DIR__);
$build = "$root/public/build/themes/$id";
$read = static fn (string $file): array => json_decode(file_get_contents("$build/$file"), true, 32, JSON_THROW_ON_ERROR);
$registration = $read('theme.json');
$manifest = $read('manifest.json');
if (! ThemeBuild::supports($registration['api'] ?? null) || $registration['id'] !== $id || empty($registration['portable'])) {
    throw new RuntimeException('Rebuild with THEME_PACKAGE=1 and PANEL_THEME set to the theme ID.');
}
$key = base64_decode(trim(stream_get_contents(STDIN)), true);
if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
    throw new RuntimeException('Expected a base64 Ed25519 signing key on stdin.');
}
$assets = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$build/assets", FilesystemIterator::SKIP_DOTS)) as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($build) + 1));
    if (! isset(ThemePackages::TYPES[$file->getExtension()])) {
        throw new RuntimeException("Unsupported asset $name");
    }
    $assets[$name] = $file->getPathname();
}
if (is_file("$root/themes/$id/preview.png")) {
    $assets['preview.png'] = "$root/themes/$id/preview.png";
}
$script = $manifest['resources/js/app.ts'];
$styles = [$manifest['resources/css/app.css']['file']];
$pending = ['resources/js/app.ts'];
$seen = [];
while ($pending !== []) {
    $name = array_shift($pending);
    if (isset($seen[$name])) {
        continue;
    }
    $seen[$name] = true;
    $chunk = $manifest[$name];
    $styles = [...$styles, ...($chunk['css'] ?? [])];
    $pending = [...$pending, ...($chunk['imports'] ?? [])];
}
$data = [
    'format' => 1, 'name' => $registration['name'], 'id' => $id, 'version' => $registration['version'],
    'panel' => trim(file_get_contents("$root/VERSION")), 'publisher' => $publisher, 'api' => $registration['api'],
    'public_key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($key)),
    'script' => $script['file'], 'styles' => array_values(array_unique($styles)),
    'admin_themes' => ($registration['admin_themes'] ?? false) === true,
    ...(isset($registration['settings']) ? ['settings' => $registration['settings']] : []),
    'files' => array_map(static fn (string $path): string => hash_file('sha256', $path), $assets),
];
$raw = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$signature = base64_encode(sodium_crypto_sign_detached($raw, $key));
sodium_memzero($key);
$zip = new ZipArchive;
if ($zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Use a new output path.');
}
foreach ($assets as $name => $path) {
    if (! $zip->addFile($path, $name)) {
        throw new RuntimeException("Cannot add $name");
    }
}
$zip->addFromString('package.json', $raw);
$zip->addFromString('package.sig', $signature);
if (! $zip->close()) {
    throw new RuntimeException('Failed to write package.');
}
echo "Created $output\n";
