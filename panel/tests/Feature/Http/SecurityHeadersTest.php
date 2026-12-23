<?php

namespace Tests\Feature\Http;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;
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

    public function test_strict_csp_is_enforced_and_scripts_use_the_response_nonce(): void
    {
        $response = $this->get(route('login'))->assertOk();
        $nonce = Vite::cspNonce();
        $policy = $response->headers->get('Content-Security-Policy');

        $this->assertNotEmpty($nonce);
        $this->assertIsString($policy);
        $this->assertSame(SecurityHeaders::policy($nonce), $policy);
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("script-src 'self' 'nonce-{$nonce}' 'strict-dynamic'", $policy);
        $this->assertStringContainsString("connect-src 'self' ws: wss:", $policy);
        foreach (["frame-ancestors 'self'", "form-action 'self'", "object-src 'none'", "base-uri 'self'"] as $directive) {
            $this->assertStringContainsString($directive, $policy);
        }
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');

        preg_match_all('/<script\b[^>]*>/', $response->getContent(), $scripts);
        $this->assertNotEmpty($scripts[0]);
        foreach ($scripts[0] as $script) {
            if (! str_contains($script, 'type="application/json"')) {
                $this->assertStringContainsString('nonce="'.$nonce.'"', $script);
            }
        }

        $next = $this->get(route('login'))->assertOk();
        $this->assertNotSame($nonce, Vite::cspNonce());
        $this->assertStringNotContainsString("'nonce-{$nonce}'", $next->headers->get('Content-Security-Policy'));
    }

    public function test_a_running_vite_dev_server_is_allowed_for_its_assets_only(): void
    {
        $policy = SecurityHeaders::policy('abc', 'http://localhost:5173');

        $this->assertStringContainsString("style-src 'self' 'unsafe-inline' http://localhost:5173", $policy);
        $this->assertStringContainsString("font-src 'self' data: http://localhost:5173", $policy);
        $this->assertStringContainsString("connect-src 'self' ws: wss: http://localhost:5173", $policy);
        // Scripts stay nonce-only: strict-dynamic ignores host sources.
        $this->assertStringContainsString("script-src 'self' 'nonce-abc' 'strict-dynamic';", $policy);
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

    /** nginx reads the headers of an upstream into one buffer of 4 KiB unless told otherwise, else it answers 502. */
    public function test_the_headers_of_a_page_fit_the_default_buffer_of_a_proxy(): void
    {
        $response = $this->get('/login')->assertOk()->assertHeaderMissing('Link');

        $this->assertLessThan(3072, strlen((string) $response->headers));
        $this->assertStringContainsString('rel="modulepreload"', (string) $response->getContent());
    }
}
