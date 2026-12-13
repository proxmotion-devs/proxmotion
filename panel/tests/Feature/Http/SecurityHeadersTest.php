<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_carry_the_security_headers()
    {
        $response = $this->get(route('login'))->assertOk();

        foreach (SecurityHeaders::HEADERS as $name => $value) {
            $response->assertHeader($name, $value);
        }

        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_the_referer_goes_only_to_the_panel_itself()
    {
        // no-referrer broke redirects back to the page an action came from.
        $this->get(route('login'))->assertHeader('Referrer-Policy', 'same-origin');
    }

    public function test_hsts_is_sent_only_over_https()
    {
        $this->get('https://localhost/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', SecurityHeaders::HSTS);
    }

    public function test_a_forwarded_https_counts_only_from_a_trusted_proxy()
    {
        config(['trustedproxy.proxies' => null]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('http://localhost/login')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_error_pages_carry_them_too()
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }
}
