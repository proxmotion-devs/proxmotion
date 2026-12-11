<?php

namespace Tests\Unit\Guest;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs resources/guest/linux/hostname.sh with /bin/sh against files in a
 * temporary directory instead of /etc and /proc (skipped without sh).
 */
class HostnameScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        // Forward slashes: sh on Windows reads backslashes as escapes.
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()).'/proxmotion-hostname-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    private function run_(string $hosts, string $name, string $previous): string
    {
        $sh = (new ExecutableFinder)->find('sh');

        if ($sh === null) {
            $this->markTestSkipped('No sh to run the script with.');
        }

        file_put_contents($this->dir.'/hostname.vars', "hostname={$name}\nprevious_hostname={$previous}\n");
        file_put_contents($this->dir.'/hosts', $hosts);
        // The kernel already has the new name, so neither hostnamectl nor hostname runs.
        file_put_contents($this->dir.'/kernel-hostname', $name."\n");

        $script = strtr((string) file_get_contents(resource_path('guest/linux/hostname.sh')), [
            '/etc/proxmotion/hostname.vars' => $this->dir.'/hostname.vars',
            '/proc/sys/kernel/hostname' => $this->dir.'/kernel-hostname',
            '/etc/cloud/cloud.cfg.d' => $this->dir.'/no-cloud-init',
            '/etc/hosts' => $this->dir.'/hosts',
            // Never touch the systemd of the machine running the tests.
            'command -v systemctl' => 'false',
        ]);
        file_put_contents($this->dir.'/hostname.sh', $script);

        $process = new Process([$sh, $this->dir.'/hostname.sh']);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return (string) file_get_contents($this->dir.'/hosts');
    }

    public function test_the_previous_name_is_removed_from_the_localhost_lines()
    {
        $hosts = $this->run_("127.0.0.1 localhost web web.example.com\n::1 localhost web\n127.0.1.1 web.example.com web\n", 'db.example.com', 'web.example.com');

        $this->assertSame("127.0.0.1 localhost\n::1 localhost\n127.0.1.1 db.example.com db\n", $hosts);
    }

    public function test_a_server_that_was_called_localhost_keeps_its_localhost_lines()
    {
        $hosts = $this->run_("127.0.0.1 localhost localhost.localdomain\n::1 localhost localhost.localdomain\n", 'web.example.com', 'localhost.localdomain');

        $this->assertSame("127.0.0.1 localhost localhost.localdomain\n::1 localhost localhost.localdomain\n127.0.1.1 web.example.com web\n", $hosts);

        $hosts = $this->run_("127.0.0.1 localhost\n::1 localhost\n", 'web.example.com', 'localhost');

        $this->assertSame("127.0.0.1 localhost\n::1 localhost\n127.0.1.1 web.example.com web\n", $hosts);
    }
}
