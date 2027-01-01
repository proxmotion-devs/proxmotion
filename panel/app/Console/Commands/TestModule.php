<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Extensions\ExtensionPackages;
use App\Domain\Extensions\ExtensionProcess;
use App\Domain\Extensions\ModuleBroker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

#[Signature('modules:test {directory} {path} {--method=GET} {--body= : JSON request body file} {--status=200} {--fixtures= : JSON file of ordered call and data pairs}')]
#[Description('Test one module route with recorded service replies and no live panel access')]
final class TestModule extends Command
{
    public function handle(ExtensionPackages $packages, ExtensionProcess $process): int
    {
        $work = sys_get_temp_dir().'/module-'.bin2hex(random_bytes(16));
        if (! mkdir($work, 0700)) {
            return self::FAILURE;
        }
        try {
            $directory = $this->argument('directory');
            $path = $this->argument('path');
            if (! is_string($directory) || ! is_string($path)) {
                return self::FAILURE;
            }
            $package = $packages->pack($directory, null, $work.'/test.proxext')['package'];
            $method = $this->option('method');
            $module = $package->manifest->module;
            if (! is_string($method) || ! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) || $module === null) {
                throw new RuntimeException;
            }
            $route = $module->match($method, $path);
            $bodyFile = $this->option('body');
            $body = null;
            if (is_string($bodyFile)) {
                if (File::size($bodyFile) > 262144) {
                    throw new RuntimeException;
                }
                $body = json_decode(File::get($bodyFile), true, 60, JSON_THROW_ON_ERROR);
            }
            if ($route !== null && ! $module->accepts($route['name'], $body)) {
                throw new RuntimeException;
            }
            if ($route === null || ! $package->manifest->isSupported()) {
                throw new RuntimeException;
            }
            foreach ($package->files as $name => $data) {
                if (str_starts_with($name, 'src/')) {
                    File::ensureDirectoryExists(dirname($work.'/'.$name));
                    File::put($work.'/'.$name, $data);
                }
            }
            $file = $this->option('fixtures');
            $fixtures = is_string($file) ? json_decode(File::get($file), true, 64, JSON_THROW_ON_ERROR) : [];
            if (! is_array($fixtures) || ! array_is_list($fixtures)) {
                throw new RuntimeException;
            }
            $broker = new class($fixtures) implements ModuleBroker
            {
                /** @param list<mixed> $fixtures */
                public function __construct(public array $fixtures) {}

                public function answer(array $call): mixed
                {
                    $pair = array_shift($this->fixtures);
                    if (! is_array($pair) || ($pair['call'] ?? null) !== $call || ! array_key_exists('data', $pair)) {
                        throw new RuntimeException;
                    }

                    return $pair['data'];
                }
            };
            $response = $process->call($work, $package->manifest, $broker, $route, $method, $body);
            if ((string) $response['status'] !== $this->option('status') || $broker->fixtures !== []) {
                throw new RuntimeException;
            }
            $this->components->info('The route returned the expected status and used every recorded reply.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->components->error('Check the package, route, fixture sequence and expected status.');

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }
    }
}
