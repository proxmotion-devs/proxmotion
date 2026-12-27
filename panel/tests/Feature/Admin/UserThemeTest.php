<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domain\Settings\PanelSettings;
use App\Domain\Settings\Themes;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

/** Per-user themes (docs/adr/0067 §4). */
class UserThemeTest extends AdminTestCase
{
    private string $original;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = public_path();
        $this->tmp = sys_get_temp_dir().'/user-themes-'.bin2hex(random_bytes(8));
        $path = $this->tmp.'/build/themes/harbor';
        File::ensureDirectoryExists($path);
        file_put_contents("$path/manifest.json", '{"resources/js/app.ts":{"file":"app.js"},"resources/css/app.css":{"file":"app.css"}}');
        file_put_contents("$path/theme.json", '{"id":"harbor","name":"Harbor","api":"1.2"}');
        touch("$path/app.js");
        touch("$path/app.css");
        // The Default build's manifest, so the pages still render.
        File::ensureDirectoryExists($this->tmp.'/build');
        File::copy($this->original.'/build/manifest.json', $this->tmp.'/build/manifest.json');
        $this->app->usePublicPath($this->tmp);
    }

    protected function tearDown(): void
    {
        $this->app->usePublicPath($this->original);
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    public function test_themes_are_managed_only_with_two_factor_authentication(): void
    {
        config(['proxmotion.require_admin_two_factor' => true]);
        $this->get('/admin/themes')->assertInertia(fn (Assert $page) => $page->has('manage.themes'));

        $this->actingAs(User::factory()->create())->get('/settings/appearance')
            ->assertInertia(fn (Assert $page) => $page->has('themes')->where('manageThemes', false)->missing('manage'));
    }

    public function test_a_user_chooses_their_own_theme_and_others_keep_the_panels(): void
    {
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('settings/Appearance')
            ->where('theme', null)
            ->where('panelTheme', 'Default')
            ->where('themes.0.key', 'default')
            ->where('themes.1.key', 'harbor'));

        $this->put('/settings/appearance/theme', ['theme' => 'harbor'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('harbor', $this->admin->refresh()->theme);
        $this->assertSame('harbor', app(Themes::class)->active($this->admin));
        $this->assertSame('default', PanelSettings::theme());

        $entry = AuditLog::query()->where('action', 'user.theme_changed')->sole();
        $this->assertSame(['previous' => null, 'theme' => 'harbor'], $entry->properties);

        $other = User::factory()->withTwoFactor()->create();
        $this->assertSame('default', app(Themes::class)->active($other));
        // Guests (the sign-in page) always get the panel-wide theme.
        $this->assertSame('default', app(Themes::class)->active());

        // The same choice again records nothing; null follows the panel again.
        $this->put('/settings/appearance/theme', ['theme' => 'harbor']);
        $this->assertSame(1, AuditLog::query()->where('action', 'user.theme_changed')->count());
        $this->put('/settings/appearance/theme', ['theme' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->admin->refresh()->theme);
    }

    public function test_only_deployed_complete_themes_may_be_chosen(): void
    {
        foreach (['missing', '../harbor', 'harbor@1.0.0', ['harbor']] as $theme) {
            $this->put('/settings/appearance/theme', ['theme' => $theme])->assertSessionHasErrors('theme');
        }
        $this->assertNull($this->admin->refresh()->theme);

        config(['proxmotion.force_default' => true]);
        $this->put('/settings/appearance/theme', ['theme' => 'harbor'])->assertSessionHasErrors('theme');
    }

    public function test_a_chosen_theme_that_breaks_falls_back_to_the_panels(): void
    {
        $this->admin->forceFill(['theme' => 'harbor'])->save();
        $this->assertSame('harbor', app(Themes::class)->active($this->admin));

        unlink($this->tmp.'/build/themes/harbor/app.js');
        $this->assertSame('default', app(Themes::class)->active($this->admin));
        $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page->where('theme', null));

        // The recovery override wins over every user's choice.
        touch($this->tmp.'/build/themes/harbor/app.js');
        config(['proxmotion.force_default' => true]);
        $this->assertSame('default', app(Themes::class)->active($this->admin));
    }

    public function test_guests_cannot_choose_a_theme(): void
    {
        auth()->logout();
        $this->put('/settings/appearance/theme', ['theme' => 'harbor'])->assertRedirect('/login');
    }
}
