<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminGatesBeforeBindingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_unverified_user_is_sent_to_verification_before_a_record_is_looked_up(): void
    {
        config(['proxmotion.require_admin_two_factor' => false]);

        $this->actingAs(User::factory()->unverified()->create())
            ->get('/admin/servers/'.Str::uuid())
            ->assertRedirect(route('verification.notice'));
    }

    public function test_a_user_without_two_factor_is_sent_to_security_before_a_record_is_looked_up(): void
    {
        config(['proxmotion.require_admin_two_factor' => true]);

        $this->actingAs(User::factory()->create())
            ->get('/admin/servers/'.Str::uuid())
            ->assertRedirect(route('security.edit'));
    }

    public function test_pages_outside_the_admin_gates_share_no_reverb_settings_or_alerts(): void
    {
        config([
            'proxmotion.require_admin_two_factor' => true,
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('reverb', null)->where('alerts', []));
    }

    public function test_an_admin_who_passed_the_gates_gets_the_reverb_settings(): void
    {
        config([
            'proxmotion.require_admin_two_factor' => true,
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
        ]);

        $this->actingAs(User::factory()->withTwoFactor()->create())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->whereNot('reverb', null));
    }
}
