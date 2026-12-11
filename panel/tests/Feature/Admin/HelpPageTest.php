<?php

namespace Tests\Feature\Admin;

use App\Models\Location;
use Inertia\Testing\AssertableInertia as Assert;

class HelpPageTest extends AdminTestCase
{
    public function test_it_shows_which_setup_steps_are_done()
    {
        Location::factory()->create();

        $this->get(route('admin.help'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Help')
                ->where('setup.locations', true)
                ->where('setup.clusters', false)
                ->where('setup.ip_pools', false)
                ->where('setup.os_templates', false)
                ->where('setup.packages', false)
                ->where('setup.billing_systems', false)
                ->where('docsUrl', null));
    }

    public function test_it_links_to_the_configured_guides()
    {
        config(['proxmotion.docs_url' => 'https://docs.example.com/proxmotion']);

        $this->get(route('admin.help'))
            ->assertInertia(fn (Assert $page) => $page->where('docsUrl', 'https://docs.example.com/proxmotion'));
    }

    public function test_only_https_addresses_become_links()
    {
        foreach (['javascript:alert(1)', 'http://docs.example.com', 'data:text/html,x', 'https://'] as $url) {
            config(['proxmotion.docs_url' => $url]);

            $this->get(route('admin.help'))->assertInertia(fn (Assert $page) => $page->where('docsUrl', null));
        }
    }

    public function test_guests_cannot_open_it()
    {
        auth()->logout();

        $this->get(route('admin.help'))->assertRedirect(route('login'));
    }
}
