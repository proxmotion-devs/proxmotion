<?php

declare(strict_types=1);

namespace Tests\Unit\Extensions;

use App\Domain\Extensions\AllowedRequest;
use App\Domain\Extensions\ExtensionManifest;
use App\Domain\Extensions\InvalidExtension;
use PHPUnit\Framework\TestCase;

class ExtensionManifestTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function sample(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/extensions/sample/extension.json'), true);
    }

    public function test_it_reads_the_sample(): void
    {
        $manifest = ExtensionManifest::parse((string) json_encode(self::sample()));
        $this->assertSame(['sample-sensors', '1.0.0', 443, 'basic', 300], [$manifest->id, $manifest->version, $manifest->port, $manifest->auth, $manifest->intervalSeconds]);
        $this->assertTrue($manifest->isSupported());
        foreach (['1.99', '2.0', '0.9'] as $api) {
            $this->assertFalse(ExtensionManifest::parse((string) json_encode([...self::sample(), 'api' => $api]))->isSupported(), $api);
        }
    }

    public function test_only_api_1_1_modules_may_omit_both_device_fields(): void
    {
        $page = ['key' => 'overview', 'path' => '/', 'title' => ['en' => 'Summary', 'tr' => 'Özet'], 'entry' => 'ui/report.js'];
        $route = ['name' => 'report.show', 'method' => 'GET', 'path' => '/reports/{id}'];
        $module = ['permissions' => ['servers.view'], 'pages' => [$page], 'routes' => [$route]];
        $both = [...self::sample(), 'api' => '1.1', 'module' => $module];
        $only = $both;
        unset($only['connection'], $only['requests']);
        $parse = fn (array $data): ExtensionManifest => ExtensionManifest::parse(json_encode($data, JSON_THROW_ON_ERROR));
        $this->assertSame('https', $parse($both)->scheme);
        $this->assertNull($parse($only)->scheme);
        $this->assertSame(['id' => 'Ab_1'], $parse($only)->module->match('GET', '/reports/Ab_1')['params']);
        foreach (['/reports/../x', '/reports/a/b', '/reports//', '/reports/%2e', '/reports/'.str_repeat('x', 65)] as $path) {
            $this->assertNull($parse($only)->module->match('GET', $path));
        }

        $bad = [[...$both, 'api' => '1.0'], [...$only, 'module' => null], [...$only, 'requests' => $both['requests']],
            [...$only, 'connection' => $both['connection']], array_diff_key($only, ['module' => true])];
        foreach ([
            ['permissions' => ['servers.view', 'servers.view']], ['permissions' => ['billing.view']], ['permissions' => (object) []],
            ['routes' => array_fill(0, 51, $route)], ['pages' => array_fill(0, 21, $page)], ['unexpected' => true],
            ['routes' => [[...$route, 'method' => 'POST']]], ['routes' => [[...$route, 'manage' => 1]]],
            ['routes' => [$route, [...$route, 'name' => 'other', 'path' => '/{section}/new']]],
            ['routes' => [$route, [...$route, 'name' => 'other', 'path' => '/reports/{other}']]],
            ['routes' => [[...$route, 'path' => '/{id}/{id}']]], ['routes' => [[...$route, 'path' => '/a/../b']]],
            ['pages' => [[...$page, 'path' => '/-/api/data']]], ['pages' => [[...$page, 'path' => '/x/{id}']]],
            ['pages' => [[...$page, 'title' => ['tr' => 'Özet']]]], ['pages' => [[...$page, 'title' => ['en' => 'x', 'tr' => '']]]],
            ['pages' => [[...$page, 'entry' => 'ui/../x.js']]], ['pages' => [[...$page, 'style' => 'ui/x.js']]],
            ['pages' => [$page, [...$page, 'key' => 'other']]], ['pages' => [$page, [...$page, 'path' => '/other']]],
        ] as $change) {
            $bad[] = [...$only, 'module' => [...$module, ...$change]];
        }
        foreach ($bad as $data) {
            try {
                $parse($data);
                $this->fail((string) json_encode($data));
            } catch (InvalidExtension $e) {
                $this->assertNotEmpty($e->problems);
            }
        }
    }

    public function test_it_names_what_is_wrong(): void
    {
        foreach ([
            'id' => 'A', 'name' => '<b>', 'version' => '1.0', 'publisher' => '', 'api' => '1', 'namespace' => 'Proxmotion\\Extension\\X', 'description' => ['tr' => 'x'],
            'requests' => ['GET /a', 'DELETE /a'], 'settings' => [['key' => 'password', 'type' => 'text', 'label' => ['en' => 'P']]], 'interval_seconds' => 1,
            'timeout_seconds' => 900, 'connection' => ['scheme' => 'ftp', 'port' => 21, 'auth' => 'basic'], 'install' => 'run.sh',
            'category' => 'games', 'homepage' => 'http://example.com', 'notes' => 'x', 'panel' => '^1.1', 'dependencies' => ['sample-sensors' => '>=1.0.0'],
        ] as $key => $value) {
            try {
                ExtensionManifest::parse((string) json_encode([...self::sample(), $key => $value]));
                $this->fail($key);
            } catch (InvalidExtension $e) {
                $this->assertCount(1, $e->problems, $key);
            }
        }
        $this->expectException(InvalidExtension::class);
        ExtensionManifest::parse('[');
    }

    public function test_it_knows_its_panel_and_dependencies(): void
    {
        $manifest = ExtensionManifest::parse((string) json_encode([...self::sample(), 'dependencies' => ['base-units' => '>=1.2.0 <2.0.0']]));
        $this->assertTrue($manifest->fitsPanel('1.1.0-beta.13'));
        $this->assertFalse($manifest->fitsPanel('1.0.9'));
        $this->assertFalse($manifest->fitsPanel('2.0.0-rc.1'));
        $this->assertSame([], $manifest->missing(['base-units' => '1.2.0']));
        $this->assertSame(['base-units' => '>=1.2.0 <2.0.0'], $manifest->missing(['base-units' => '1.1.9']));
        $this->assertSame(['base-units' => '>=1.2.0 <2.0.0'], $manifest->missing([]));
    }

    public function test_rules_allow_only_what_they_say(): void
    {
        foreach (['PUT /a', 'GET a', 'GET //a', 'GET /a/../b', 'POST /a/*', 'GET /a b', 'GET http://a/', 'GET /a?b?c'] as $rule) {
            $this->assertNull(AllowedRequest::parse($rule), $rule);
        }
        $tree = AllowedRequest::parse('GET /redfish/v1/*');
        $query = AllowedRequest::parse('GET /cgi/info.cgi?sub=sysinfo&sid=*');
        $this->assertNotNull($tree);
        $this->assertNotNull($query);
        $this->assertTrue($tree->allows('GET', "/redfish/v1/Systems('1')/Power"));
        $this->assertTrue($query->allows('GET', '/cgi/info.cgi?sub=sysinfo&sid=a%26b'));
        foreach (['/redfish/v1/a?b=c', '/redfish/v1/./a', '/redfish/v1/..;/a', '/redfish/v1/%2Fa', '/redfish/v1/a#b', "/redfish/v1/a\n", '/redfish/v1/a\\b', '/redfish/v2/a'] as $target) {
            $this->assertFalse($tree->allows('GET', $target), $target);
        }
        $this->assertFalse($tree->allows('POST', '/redfish/v1/a'));
        $this->assertFalse($query->allows('GET', '/cgi/info.cgi?sub=sysinfo&sid=1&sub=reboot'));
    }
}
