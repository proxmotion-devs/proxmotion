<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Generated URLs are pinned to APP_URL; forwarded headers count only from trusted proxies.
 */
class ForceAppUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://panel.example.com']);
        Route::get('/_test/url', fn () => ['url' => url('/reset')]);
    }

    public function test_a_trusted_tls_proxy_keeps_https_urls()
    {
        config(['proxmotion.trusted_proxies' => '192.0.2.1']);

        // The proxy speaks http to the panel on the same host name as APP_URL.
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'panel.example.com', 'X-Forwarded-Port' => '443'])
            ->getJson('http://panel.example.com/_test/url')
            ->assertExactJson(['url' => 'https://panel.example.com/reset']);
    }

    public function test_the_same_host_with_another_scheme_or_port_is_pinned_to_app_url()
    {
        $this->getJson('http://panel.example.com/_test/url')
            ->assertExactJson(['url' => 'https://panel.example.com/reset']);

        $this->getJson('https://panel.example.com:8443/_test/url')
            ->assertExactJson(['url' => 'https://panel.example.com/reset']);
    }

    public function test_forwarded_host_from_an_untrusted_client_is_ignored()
    {
        config(['proxmotion.trusted_proxies' => '192.0.2.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example.net'])
            ->getJson('https://panel.example.com/_test/url')
            ->assertExactJson(['url' => 'https://panel.example.com/reset']);
    }

    public function test_a_trusted_proxy_forwarding_another_host_is_pinned_to_app_url()
    {
        config(['proxmotion.trusted_proxies' => '192.0.2.1']);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example.net'])
            ->getJson('http://panel.example.com/_test/url')
            ->assertExactJson(['url' => 'https://panel.example.com/reset']);
    }
}
