<?php

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\OsIcons;
use App\Enums\OsPlatform;
use App\Models\OperatingSystem;
use App\Models\OsTemplate;
use App\Support\Images\SvgSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** The icons of operating systems and OS templates (docs/adr/0114). */
class OsIconTest extends AdminTestCase
{
    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><script>alert(1)</script><path d="M0 0h8v8z"/></svg>';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function system(string $name = 'Debian', string $kernel = 'linux'): OperatingSystem
    {
        $system = OperatingSystem::query()->create(['name' => $name, 'kernel_family' => $kernel]);
        $system->versions()->create(['version' => '13']);

        return $system;
    }

    private function template(OperatingSystem $system): OsTemplate
    {
        return OsTemplate::factory()->create(['operating_system_version_id' => $system->versions()->sole()->id])->refresh();
    }

    private function file(string $content = self::SVG): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('icon.svg', $content);
    }

    /** @param array<string, mixed> $icon */
    private function saveSystem(OperatingSystem $system, array $icon): TestResponse
    {
        return $this->put(route('admin.operating-systems.update', $system), ['name' => $system->name, 'kernel_family' => $system->kernel_family->value, ...$icon]);
    }

    public function test_the_templates_icon_comes_first_then_the_systems_then_the_built_in_one()
    {
        $template = $this->template($system = $this->system());
        $builtIn = asset('images/os/debian.svg');
        $this->assertSame(['url' => $builtIn, 'fallback' => $builtIn], OsIcons::forTemplate($template));

        $system->update(['icon_source' => 'url', 'icon_value' => 'https://cdn.example.com/a.svg']);
        $this->assertSame('https://cdn.example.com/a.svg', OsIcons::forTemplate($template->refresh())['url']);

        $template->update(['icon_source' => 'preset', 'icon_value' => 'ubuntu']);
        $this->assertSame(['url' => asset('images/os/ubuntu.svg'), 'fallback' => $builtIn], OsIcons::forTemplate($template));
    }

    public function test_the_built_in_icon_follows_the_distribution()
    {
        foreach (['openSUSE Leap' => 'opensuse', 'Rocky Linux' => 'rocky', 'My System' => null] as $name => $icon) {
            $this->assertSame($icon === null ? null : asset("images/os/{$icon}.svg"), OsIcons::forSystem($this->system($name))['url'], $name);
        }
        $windows = $this->system('Windows Server', 'windows');
        $this->assertSame(OsPlatform::Windows, $windows->platform);
        $this->assertSame(asset('images/os/windows.svg'), OsIcons::forSystem($windows)['url']);
    }

    public function test_every_built_in_icon_is_a_clean_file()
    {
        $this->assertEqualsCanonicalizing(array_keys(OsIcons::PRESETS), array_map(fn (string $file) => basename($file, '.svg'), glob(public_path('images/os/*.svg')) ?: []));

        foreach (array_keys(OsIcons::PRESETS) as $key) {
            $bytes = (string) file_get_contents(public_path("images/os/{$key}.svg"));
            $this->assertXmlStringEqualsXmlString($bytes, (string) SvgSanitizer::clean($bytes), $key);
        }
    }

    public function test_an_uploaded_svg_is_cleaned_served_and_deleted_once_replaced()
    {
        $system = $this->system();
        $this->saveSystem($system, ['icon_source' => 'upload', 'icon_file' => $this->file()])->assertSessionHasNoErrors();
        $first = (string) $system->refresh()->icon_value;
        $this->assertStringNotContainsString('alert', (string) Storage::disk('local')->get("os-icons/{$first}"));

        auth()->logout();
        $response = $this->get(OsIcons::forSystem($system)['url'])->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->get('/os-icons/'.str_repeat('a', 40).'.svg')->assertNotFound();
        $this->actingAs($this->admin);

        // Saved again without a new file, it stays; so does a form that knows no icons.
        $this->saveSystem($system, ['icon_source' => 'upload', 'icon_value' => 'other.svg'])->assertSessionHasNoErrors();
        $this->saveSystem($system, [])->assertSessionHasNoErrors();
        $this->assertSame($first, $system->refresh()->icon_value);

        $this->saveSystem($system, ['icon_source' => 'upload', 'icon_file' => $this->file()])->assertSessionHasNoErrors();
        $second = (string) $system->refresh()->icon_value;
        Storage::disk('local')->assertMissing("os-icons/{$first}")->assertExists("os-icons/{$second}");

        $this->saveSystem($system, ['icon_source' => null])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$system->refresh()->icon_source, $system->icon_value]);
        Storage::disk('local')->assertMissing("os-icons/{$second}");
    }

    public function test_deleting_a_template_deletes_its_icon()
    {
        $template = $this->template($this->system());
        $this->post(route('admin.os-templates.update', $template), [
            '_method' => 'put', 'name' => $template->name, 'operating_system_version_id' => $template->operating_system_version_id, 'is_active' => '1',
            'clone_mode' => 'full', 'sort_order' => '0', 'icon_source' => 'upload', 'icon_file' => UploadedFile::fake()->image('icon.png', 64, 64),
        ])->assertSessionHasNoErrors();
        $file = (string) $template->refresh()->icon_value;
        $this->assertStringEndsWith('.png', $file);
        Storage::disk('local')->assertExists("os-icons/{$file}");

        $this->delete(route('admin.os-templates.destroy', $template))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing("os-icons/{$file}");
    }

    public function test_what_is_no_icon_is_refused()
    {
        $system = $this->system();

        foreach ([
            ['icon_source' => 'file'],
            ['icon_source' => 'preset', 'icon_value' => '../ubuntu'],
            ['icon_source' => 'preset'],
            ['icon_source' => 'url', 'icon_value' => 'http://cdn.example.com/a.svg'],
            ['icon_source' => 'url', 'icon_value' => 'javascript:alert(1)'],
            ['icon_source' => 'upload'],
            ['icon_source' => 'upload', 'icon_file' => $this->file('<html/>')],
            ['icon_source' => 'upload', 'icon_file' => UploadedFile::fake()->create('icon.svg', 600)],
            ['icon_source' => 'upload', 'icon_file' => UploadedFile::fake()->image('icon.png', 8, 8)],
            ['icon_source' => 'upload', 'icon_file' => UploadedFile::fake()->image('icon.gif', 64, 64)],
        ] as $icon) {
            $this->saveSystem($system, $icon)->assertSessionHasErrors();
        }
        $this->assertNull($system->refresh()->icon_source);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_pages_get_the_icons()
    {
        $template = $this->template($this->system());

        $this->get(route('admin.os-templates.index'))->assertInertia(fn ($page) => $page
            ->where('templates.0.icon.url', asset('images/os/debian.svg'))
            ->where('templates.0.icon_source', null)
            ->where('systems.0.icon.url', asset('images/os/debian.svg'))
            ->has('iconPresets', count(OsIcons::PRESETS)));
        $this->get(route('admin.servers.create'))->assertInertia(fn ($page) => $page
            ->where('osTemplates.0.value', $template->uuid)
            ->where('osTemplates.0.icon.url', asset('images/os/debian.svg')));
    }
}
