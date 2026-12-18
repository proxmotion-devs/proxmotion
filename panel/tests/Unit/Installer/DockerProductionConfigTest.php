<?php

declare(strict_types=1);

namespace Tests\Unit\Installer;

use PHPUnit\Framework\TestCase;

class DockerProductionConfigTest extends TestCase
{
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
