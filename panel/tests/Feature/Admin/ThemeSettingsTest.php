<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Settings\ThemeSettings;
use App\Models\AuditLog;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

/** What a theme lets each administrator adjust (docs/adr/0113). */
class ThemeSettingsTest extends AdminTestCase
{
    private string $original;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = public_path();
        $this->tmp = sys_get_temp_dir().'/theme-settings-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->tmp.'/build/themes/harbor');
        File::copy($this->original.'/build/manifest.json', $this->tmp.'/build/manifest.json');
        $this->declare('build', 'default', self::definitions());
        $path = $this->tmp.'/build/themes/harbor';
        file_put_contents("$path/manifest.json", '{"resources/js/app.ts":{"file":"app.js","src":"resources/js/app.ts"},"resources/css/app.css":{"file":"app.css","src":"resources/css/app.css"}}');
        touch("$path/app.js");
        touch("$path/app.css");
        $this->declare('build/themes/harbor', 'harbor', array_slice(self::definitions(), 1, 1));
        $this->app->usePublicPath($this->tmp);
    }

    protected function tearDown(): void
    {
        $this->app->usePublicPath($this->original);
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $settings */
    private function declare(string $directory, string $id, array $settings): void
    {
        file_put_contents("$this->tmp/$directory/theme.json", json_encode(['id' => $id, 'name' => ucfirst($id), 'api' => '1.3', 'settings' => $settings], JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    private static function definitions(): array
    {
        return [
            ['key' => 'actions_layout', 'type' => 'segmented', 'group' => 'Layout', 'label' => 'Actions of a server', 'default' => 'inline_box', 'options' => [['value' => 'inline_box', 'label' => 'Buttons inside a card'], ['value' => 'dock', 'label' => 'Dock on the right']]],
            ['key' => 'radius', 'type' => 'range', 'label' => ['en' => 'Corners', 'tr' => 'Köşeler'], 'default' => 0.5, 'min' => 0, 'max' => 1, 'unit' => 'rem', 'cssVar' => '--radius'],
            ['key' => 'accent', 'type' => 'color', 'label' => 'Accent', 'default' => null, 'cssVar' => '--accent'],
            ['key' => 'dense', 'type' => 'boolean', 'label' => 'Dense', 'default' => false],
            ['key' => 'note', 'type' => 'text', 'label' => 'Note', 'default' => '', 'maxLength' => 10],
        ];
    }

    public function test_saved_values_reach_the_page_and_its_css(): void
    {
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('themeSettingsForm.theme', 'default')
            ->where('themeSettingsForm.fields.0.key', 'actions_layout')
            ->where('themeSettings.values.actions_layout', 'inline_box')
            ->where('themeSettings.css', ''));

        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => ['actions_layout' => 'dock', 'radius' => 0.75, 'accent' => '#112233', 'dense' => false, 'note' => null]])
            ->assertRedirect()->assertSessionHasNoErrors();

        // Only what differs from the theme is kept, so later defaults still apply.
        $this->assertEquals(['default' => ['actions_layout' => 'dock', 'radius' => 0.75, 'accent' => '#112233']], $this->admin->refresh()->theme_settings);
        $css = 'html:root,html.dark{--radius:0.75rem;--accent:#112233;}';
        $this->get('/settings/appearance')->assertSee('<style id="theme-settings">'.$css.'</style>', false)
            ->assertInertia(fn (Assert $page) => $page
                ->where('themeSettings.values.actions_layout', 'dock')
                ->where('themeSettings.css', $css));
        $this->assertSame(['theme' => 'default', 'settings' => ['actions_layout', 'radius', 'accent']], AuditLog::query()->where('action', 'user.theme_settings_changed')->sole()->properties);

        // The same again records nothing; null goes back to the theme.
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => ['actions_layout' => 'dock', 'radius' => 0.75, 'accent' => '#112233']]);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.theme_settings_changed')->count());
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->admin->refresh()->theme_settings);
    }

    public function test_every_value_is_checked_against_its_type(): void
    {
        foreach ([
            'actions_layout' => ['left', 1, ['dock'], 'dock;}'],
            'radius' => [-1, 2, '0.5', '1}body{display:none', [1]],
            'accent' => ['red', '#fff', 'url(//example.com)'],
            'dense' => ['yes', 1],
            'note' => [str_repeat('x', 11), "a\nb", ['a']],
        ] as $key => $values) {
            foreach ($values as $value) {
                $this->putJson('/settings/appearance/settings', ['theme' => 'default', 'values' => [$key => $value]])->assertJsonValidationErrors('values.'.$key);
            }
        }
        $this->putJson('/settings/appearance/settings', ['theme' => 'default', 'values' => ['unknown' => 1]])->assertJsonValidationErrors('values');
        $this->assertNull($this->admin->refresh()->theme_settings);
    }

    public function test_each_theme_keeps_its_own_values(): void
    {
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => ['radius' => 1]])->assertSessionHasNoErrors();
        $this->admin->refresh()->forceFill(['theme' => 'harbor'])->save();

        $this->get('/settings/appearance')->assertInertia(fn (Assert $page) => $page
            ->where('themeSettingsForm.theme', 'harbor')->has('themeSettingsForm.fields', 1)->where('themeSettings.css', ''));
        // A form of the theme used before is refused.
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => ['radius' => 0]])->assertSessionHasErrors('values');

        $this->put('/settings/appearance/settings', ['theme' => 'harbor', 'values' => ['radius' => 0]])->assertSessionHasNoErrors();
        $this->assertEquals(['default' => ['radius' => 1], 'harbor' => ['radius' => 0]], $this->admin->refresh()->theme_settings);
        $this->get('/settings/appearance')->assertInertia(fn (Assert $page) => $page->where('themeSettings.css', 'html:root,html.dark{--radius:0rem;}'));
    }

    public function test_values_an_update_no_longer_allows_follow_the_theme(): void
    {
        $this->admin->forceFill(['theme_settings' => ['default' => ['radius' => 5, 'actions_layout' => 'gone', 'accent' => '#1;}', 'old' => 1, 'dense' => true]]])->save();

        $this->get('/settings/appearance')->assertInertia(fn (Assert $page) => $page
            ->where('themeSettings.values.radius', 0.5)
            ->where('themeSettings.values.actions_layout', 'inline_box')
            ->where('themeSettings.values.dense', true)
            ->where('themeSettings.css', ''));
    }

    public function test_malformed_definitions_are_ignored_as_a_whole(): void
    {
        $good = self::definitions()[1];
        $this->assertTrue(ThemeSettings::valid(self::definitions()));
        foreach ([
            'text', ['a' => $good], [$good, $good], array_fill(0, 41, $good), ['x'],
            [['key' => '1 a'] + $good], [['cssVar' => '--a;}'] + $good], [['cssVar' => 'color'] + $good], [['unit' => 'rem;}'] + $good],
            [['default' => 7] + $good], [['type' => 'html'] + $good], [['script' => 'x'] + $good], [['label' => ['tr' => 'x']] + $good],
            [['key' => 'a', 'type' => 'text', 'label' => 'A', 'default' => '', 'cssVar' => '--a']],
            [['key' => 'a', 'type' => 'select', 'label' => 'A', 'default' => 'x', 'options' => [['value' => 'x', 'label' => 'X'], ['value' => 'url(x)', 'label' => 'Y']]]],
        ] as $raw) {
            $this->assertFalse(ThemeSettings::valid($raw), json_encode($raw, JSON_THROW_ON_ERROR));
        }

        file_put_contents($this->tmp.'/build/theme.json', '{"id":"default","api":"1.3","settings":[{"key":"radius"}]}');
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page->has('themeSettingsForm.fields', 0));
    }

    public function test_guests_get_the_themes_own_values(): void
    {
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => ['radius' => 1]]);
        auth()->logout();
        $this->put('/settings/appearance/settings', ['theme' => 'default', 'values' => null])->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->where('themeSettings.css', '')->where('themeSettings.values.radius', 0.5));
    }

    public function test_texts_come_from_the_translations_or_the_theme_itself(): void
    {
        app()->setLocale('tr');
        $form = ThemeSettings::form(ThemeSettings::definitions(self::definitions()));
        $this->assertSame('Yerleşim', $form[0]['group']);
        $this->assertSame('Köşeler', $form[1]['label']);
    }

    public function test_the_bundled_themes_declare_translated_texts(): void
    {
        $keys = json_decode((string) file_get_contents(lang_path('tr.json')), true, 8, JSON_THROW_ON_ERROR);
        foreach (File::glob(base_path('themes/*/theme.json')) as $file) {
            $data = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
            foreach ($data['settings'] ?? [] as $item) {
                foreach ([$item['label'] ?? null, $item['description'] ?? null, $item['group'] ?? null, ...array_column($item['options'] ?? [], 'label')] as $text) {
                    if (is_string($text)) {
                        $this->assertArrayHasKey($text, $keys);
                    }
                }
            }
        }
    }
}
