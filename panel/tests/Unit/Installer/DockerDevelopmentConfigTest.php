<?php

namespace Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class DockerDevelopmentConfigTest extends TestCase
{
    private function source(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 4).'/deploy/docker/'.$name);
    }

    public function test_the_console_proxy_uses_an_unpublished_nginx_listener_and_a_required_secret(): void
    {
        $compose = Yaml::parse($this->source('compose.yml'));
        $services = $compose['services'];
        $nginx = $this->source('nginx.conf');

        $this->assertSame('http://nginx:8081', $services['console-proxy']['environment']['PANEL_URL']);
        $this->assertSame('development', $services['console-proxy']['environment']['NODE_ENV']);
        $this->assertSame(['127.0.0.1:8000:80'], $services['nginx']['ports']);
        $secret = $services['console-proxy']['environment']['CONSOLE_PROXY_SECRET'];
        $this->assertStringContainsString('CONSOLE_PROXY_SECRET:?', $secret);
        $this->assertSame($secret, $services['app']['environment']['CONSOLE_PROXY_SECRET']);
        $this->assertStringContainsString('location ^~ /internal/ { return 404; }', $nginx);
        $this->assertStringContainsString('location ^~ /index.php/ { return 404; }', $nginx);
        $this->assertStringContainsString('listen 8081;', $nginx);
        $this->assertMatchesRegularExpression('/link\/ \{\s+access_log off;\s+error_log \/dev\/null;/', $nginx);
        $this->assertMatchesRegularExpression('/\/console-ws \{[^}]+access_log off;[^\n]*\n\s+error_log \/dev\/null;/', $nginx);
    }

    public function test_the_nodesource_script_is_pinned_and_verified_before_it_runs(): void
    {
        $dockerfile = $this->source('Dockerfile');

        $this->assertMatchesRegularExpression('#raw\.githubusercontent\.com/nodesource/distributions/[0-9a-f]{40}/scripts/deb/setup_22\.x#', $dockerfile);
        $this->assertMatchesRegularExpression("#echo '[0-9a-f]{64}  /tmp/nodesource-setup-22\.x' \| sha256sum -c -.*\n\s+&& bash /tmp/nodesource-setup-22\.x#", $dockerfile);
    }
}
