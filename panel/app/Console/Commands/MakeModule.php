<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Extensions\ExtensionManifest;
use App\Domain\Extensions\InvalidExtension;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('modules:make {id} {publisher} {directory}')]
#[Description('Create a module with a page and a read-only route in a new directory')]
final class MakeModule extends Command
{
    public function handle(): int
    {
        $id = $this->argument('id');
        $directory = $this->argument('directory');
        if (! is_string($directory) || ! is_string($id)) {
            return self::FAILURE;
        }
        $json = json_encode([
            'format' => 1, 'api' => '1.1', 'id' => $id, 'name' => $id, 'publisher' => $this->argument('publisher'),
            'version' => '1.0.0', 'namespace' => 'Example\\Starter', 'category' => 'other', 'panel' => '>=1.1.0 <2.0.0',
            'description' => ['en' => 'My panel module', 'tr' => 'Panel modülü'],
            'module' => [
                'permissions' => [],
                'routes' => [['name' => 'hello', 'method' => 'GET', 'path' => '/hello']],
                'pages' => [['key' => 'home', 'path' => '/', 'nav' => true, 'entry' => 'ui/app.js', 'title' => ['en' => 'Home', 'tr' => 'Ana sayfa']]],
            ],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        try {
            ExtensionManifest::parse($json);
        } catch (InvalidExtension $e) {
            array_map($this->components->error(...), $e->problems);

            return self::FAILURE;
        }
        if (! @mkdir($directory, 0700)) {
            $this->components->error('Choose a new directory under an existing parent.');

            return self::FAILURE;
        }
        File::makeDirectory($directory.'/src');
        File::makeDirectory($directory.'/ui');
        File::put($directory.'/extension.json', $json."\n");
        File::put($directory.'/src/Extension.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Example\Starter;

            use Proxmotion\Extension\{ModuleExtension, ModuleRequest, ModuleResponse, Panel};

            final class Extension implements ModuleExtension
            {
                public function handle(Panel $panel, ModuleRequest $request): ModuleResponse
                {
                    return new ModuleResponse(['en' => 'Hello', 'tr' => 'Merhaba'], 200);
                }
            }
            PHP);
        File::put($directory.'/ui/app.js', <<<'JS'
            const { locale } = await window.proxmotion.ready;
            const { data } = await window.proxmotion.request('GET', '/hello');
            document.getElementById('app').textContent = data[locale] ?? data.en;
            JS);

        return self::SUCCESS;
    }
}
