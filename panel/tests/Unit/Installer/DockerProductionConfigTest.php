<?php

declare(strict_types=1);

namespace Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class DockerProductionConfigTest extends TestCase
{
    public function test_production_services_authenticate_redis_and_drop_unneeded_capabilities(): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 4).'/deploy/docker/production/compose.yml');
        $services = $compose['services'];
        $password = '${REDIS_PASSWORD:?Set REDIS_PASSWORD in .env}';

        foreach (['web', 'worker', 'scheduler', 'reverb', 'migrate'] as $role) {
            $this->assertSame($password, $services[$role]['environment']['REDIS_PASSWORD']);
            $this->assertSame(['ALL'], $services[$role]['cap_drop']);
            $this->assertArrayNotHasKey('cap_add', $services[$role]);
        }

        // The password is read from standard input, never passed as an argument.
        $this->assertSame(
            ['sh', '-c', "exec docker-entrypoint.sh redis-server - <<EOF\nappendonly yes\nrequirepass \$\$REDIS_PASSWORD\nrename-command RESTORE \"\"\nrename-command RESTORE-ASKING \"\"\nEOF\n"],
            $services['redis']['command'],
        );
        $this->assertStringNotContainsString('--requirepass', implode(' ', $services['redis']['command']));
        $this->assertSame($password, $services['redis']['environment']['REDIS_PASSWORD']);
        $this->assertSame($password, $services['redis']['environment']['REDISCLI_AUTH']);

        // The data services keep only what their entrypoints need to hand the data
        // directory to their own user.
        foreach (['mariadb', 'redis'] as $data) {
            $this->assertSame(['ALL'], $services[$data]['cap_drop'], $data);
            $this->assertSame(['CHOWN', 'SETUID', 'SETGID', 'DAC_OVERRIDE'], $services[$data]['cap_add'], $data);
            $this->assertContains('no-new-privileges:true', $services[$data]['security_opt'], $data);
        }
        $this->assertSame(['CMD-SHELL', 'redis-cli ping | grep -qx PONG'], $services['redis']['healthcheck']['test']);
        $this->assertSame(['ALL'], $services['nginx']['cap_drop']);
        $this->assertSame(['CHOWN', 'SETUID', 'SETGID', 'NET_BIND_SERVICE'], $services['nginx']['cap_add']);
        $this->assertSame(['ALL'], $services['console-proxy']['cap_drop']);
    }

    public function test_all_production_services_have_overridable_resource_limits(): void
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 4).'/deploy/docker/production/compose.yml');

        foreach ($compose['services'] as $name => $service) {
            $limits = $service['deploy']['resources']['limits'];
            $this->assertMatchesRegularExpression('/^\$\{PROXMOTION_[A-Z_]+_MEMORY_LIMIT:-\d+[mg]\}$/', $limits['memory'], $name);
            $this->assertMatchesRegularExpression('/^\$\{PROXMOTION_[A-Z_]+_CPU_LIMIT:-\d+\.\d+\}$/', $limits['cpus'], $name);
        }
    }

    public function test_production_console_proxy_uses_the_public_origin_and_allows_an_override(): void
    {
        $root = dirname(__DIR__, 4);
        $compose = Yaml::parseFile($root.'/deploy/docker/production/compose.yml');
        $this->assertSame('${CONSOLE_PROXY_ALLOWED_ORIGINS:-${APP_URL:?Set APP_URL in .env}}', $compose['services']['console-proxy']['environment']['ALLOWED_ORIGINS']);

        $installer = (string) file_get_contents($root.'/deploy/installer/install.sh');
        $this->assertStringContainsString('s/^CONSOLE_PROXY_ALLOWED_ORIGINS=//p', $installer);
        $this->assertStringContainsString('s/^APP_URL=//p', $installer);
        $this->assertStringContainsString('ALLOWED_ORIGINS=%s', $installer);
        $service = (string) file_get_contents($root.'/deploy/installer/systemd/proxmotion-console-proxy.service');
        $this->assertStringContainsString('Environment=NODE_ENV=production', $service);
        $this->assertStringContainsString('EnvironmentFile=@PREFIX@/shared/console-proxy.env', $service);
    }

    public function test_production_nginx_rate_limits_console_and_reverb_websockets(): void
    {
        $nginx = (string) file_get_contents(dirname(__DIR__, 4).'/deploy/docker/production/nginx.conf.template');

        $this->assertStringContainsString('limit_conn_zone $binary_remote_addr zone=proxmotion_console_conn:10m;', $nginx);
        $this->assertStringContainsString('limit_req_zone $binary_remote_addr zone=proxmotion_console_req:10m rate=30r/m;', $nginx);
        $this->assertStringContainsString('limit_conn_zone $binary_remote_addr zone=proxmotion_reverb_conn:10m;', $nginx);
        $this->assertStringContainsString('limit_req_zone $binary_remote_addr zone=proxmotion_reverb_req:10m rate=60r/m;', $nginx);

        $this->assertMatchesRegularExpression('/location = \/console-ws \{[^}]+limit_conn proxmotion_console_conn 10;[^}]+limit_req zone=proxmotion_console_req burst=20 nodelay;[^}]+limit_conn_status 429;[^}]+limit_req_status 429;/', $nginx);
        $this->assertMatchesRegularExpression('/location \/app\/ \{[^}]+limit_conn proxmotion_reverb_conn 20;[^}]+limit_req zone=proxmotion_reverb_req burst=30 nodelay;[^}]+limit_conn_status 429;[^}]+limit_req_status 429;/', $nginx);
    }
}
