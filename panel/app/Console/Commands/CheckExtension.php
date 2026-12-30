<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Extensions\DeviceConnection;
use App\Domain\Extensions\ExtensionFailure;
use App\Domain\Extensions\ExtensionManifest;
use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\InvalidExtension;
use App\Domain\Extensions\RecordedDevice;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('extensions:check
    {path : The directory of the extension, or a .proxext package}
    {--recorded= : A file with recorded answers of a device}
    {--host= : Read this device instead}
    {--port= : Its port, else the one of the manifest}
    {--username= : Its user name; the password is asked for}
    {--public-key= : The TLS key of the device to trust, sha256//...}
    {--setting=* : A setting, key=value}')]
#[Description('Check an extension and read a device with it once, for authors (docs/adr/0109)')]
class CheckExtension extends Command
{
    public function handle(ExtensionProcess $process, ExtensionPackages $packages): int
    {
        $path = $this->argument('path');
        $path = rtrim(is_string($path) ? $path : '', '/\\');

        if (is_file($path)) {
            return $this->package($packages, $path);
        }
        if (! is_file($path.'/'.ExtensionManifest::FILE)) {
            $this->components->error("There is no package and no directory with an extension.json at {$path}.");

            return self::FAILURE;
        }

        try {
            $manifest = ExtensionManifest::parse((string) @file_get_contents($path.'/'.ExtensionManifest::FILE));
        } catch (InvalidExtension $e) {
            array_map($this->components->error(...), $e->problems);

            return self::FAILURE;
        }
        if (! $manifest->isSupported()) {
            $this->components->error("The extension needs API {$manifest->api}; this panel has ".ExtensionManifest::API.'.');

            return self::FAILURE;
        }
        $this->components->info("{$manifest->name} {$manifest->version}: the manifest is valid.");

        $recorded = $this->option('recorded');
        $host = $this->option('host');
        if (! is_string($recorded) && ! is_string($host)) {
            return self::SUCCESS;
        }
        if ($manifest->scheme === null) {
            $this->components->error(__('This extension has no devices.'));

            return self::FAILURE;
        }
        if (is_string($recorded)) {
            $answers = json_decode((string) @file_get_contents($recorded), true);
            if (! is_array($answers)) {
                $this->components->error('The recorded answers are not a JSON file.');

                return self::FAILURE;
            }
            $device = new RecordedDevice($answers);
        } else {
            $username = $this->option('username');
            $username = is_string($username) ? $username : '';
            $key = $this->option('public-key');
            $device = new DeviceConnection($manifest, (string) $host, (int) ($this->option('port') ?: $manifest->port), $username,
                $username === '' ? '' : (string) $this->secret('Password of the device'), is_string($key) ? $key : null);
        }

        $settings = array_column($manifest->settings, 'default', 'key');
        /** @var list<string> $given */
        $given = $this->option('setting');
        foreach ($given as $setting) {
            [$name, $value] = [...explode('=', $setting, 2), ''];
            $settings[$name] = $value;
        }

        try {
            $found = $process->collect($path, $manifest, $device, $settings);
        } catch (ExtensionFailure $e) {
            $this->components->error("{$e->kind}: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('Device', implode(' · ', $found->device));
        foreach ($found->components as $component) {
            $this->components->twoColumnDetail("{$component['kind']}: {$component['label']}", $component['health'].($component['problem'] === null ? '' : " ({$component['problem']})"));
        }
        foreach ($found->events ?? [] as $event) {
            $this->components->twoColumnDetail('event: '.($event['time'] === null ? '-' : gmdate('Y-m-d H:i:s', $event['time'])), "{$event['severity']}: {$event['message']}");
        }
        foreach ($found->metrics as $metric) {
            $this->components->twoColumnDetail("{$metric['key']}: {$metric['label']}", "{$metric['value']} {$metric['unit']}");
        }

        return self::SUCCESS;
    }

    private function package(ExtensionPackages $packages, string $path): int
    {
        try {
            $package = $packages->read($path);
        } catch (InvalidExtension $e) {
            array_map($this->components->error(...), $e->problems);

            return self::FAILURE;
        }
        $manifest = $package->manifest;
        $this->components->info("{$manifest->name} {$manifest->version}: every file is right".($package->signature === null ? '.' : ', and so is the signature.'));
        $this->components->twoColumnDetail('Publisher', $manifest->publisher);
        $this->components->twoColumnDetail('Key fingerprint', $package->fingerprint() ?? 'not signed: panels accept it only from the catalog');
        $this->components->twoColumnDetail('Languages', implode(', ', $package->languages()));
        $this->components->twoColumnDetail('Works with this panel', $manifest->isSupported() && $manifest->fitsPanel((string) config('proxmotion.version')) ? 'yes' : 'no');
        foreach ($manifest->requests as $request) {
            $this->components->twoColumnDetail('May send', "{$request->method} {$request->pattern}");
        }

        return self::SUCCESS;
    }
}
