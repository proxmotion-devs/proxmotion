<?php

namespace Tests\Unit\Guest;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs resources/guest/freebsd/addresses.sh with /bin/sh, its files in a
 * temporary directory and `ifconfig`, `route` and `sysrc` replaced by stubs
 * that only log their arguments (skipped without sh or on Windows).
 */
class FreebsdAddressesScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The stubs need a Unix system.');
        }

        $this->dir = sys_get_temp_dir().'/proxmotion-freebsd-addresses-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/bin', 0755, true);
        mkdir($this->dir.'/etc');
        mkdir($this->dir.'/state');

        $stubs = [
            'ifconfig' => "echo \"ifconfig \$*\" >> \"\$STUB_LOG\"\ncase \"\$*\" in\n    -l) echo vtnet0 ;;\n    vtnet0) printf 'vtnet0: flags=0\\n\\tether 52:54:00:12:34:56\\n' ;;\nesac\n",
            'route' => "echo \"route \$*\" >> \"\$STUB_LOG\"\n",
            'sysrc' => ":\n",
        ];

        foreach ($stubs as $name => $body) {
            file_put_contents($this->dir.'/bin/'.$name, "#!/bin/sh\n".$body);
            chmod($this->dir.'/bin/'.$name, 0755);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }

        parent::tearDown();
    }

    /**
     * @return list<string> the stubs' calls
     */
    private function run_(string $vars): array
    {
        $sh = (new ExecutableFinder)->find('sh');

        if ($sh === null) {
            $this->markTestSkipped('No sh to run the script with.');
        }

        file_put_contents($this->dir.'/etc/addresses.vars', "mac=52:54:00:12:34:56\n".$vars);
        file_put_contents($this->dir.'/log', '');
        file_put_contents($this->dir.'/addresses.sh', strtr((string) file_get_contents(resource_path('guest/freebsd/addresses.sh')), [
            'CONFIG_DIR=/etc/proxmotion' => 'CONFIG_DIR='.$this->dir.'/etc',
            'STATE_DIR=/var/lib/proxmotion' => 'STATE_DIR='.$this->dir.'/state',
            'RC=/usr/local/etc/rc.d/proxmotion_addresses' => 'RC='.$this->dir.'/rc/proxmotion_addresses',
        ]));

        $process = new Process([$sh, $this->dir.'/addresses.sh'], null, [
            'PATH' => $this->dir.'/bin:'.getenv('PATH'),
            'STUB_LOG' => $this->dir.'/log',
        ]);
        $process->run();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return array_values(array_filter(explode("\n", (string) file_get_contents($this->dir.'/log'))));
    }

    public function test_the_applied_primary_is_removed_when_the_server_loses_its_last_address_of_that_version()
    {
        $calls = $this->run_("primary_ipv4=203.0.113.12/24\ngateway_ipv4=203.0.113.1\ncloudinit_ipv4=203.0.113.10/24\n");

        $this->assertContains('ifconfig vtnet0 inet 203.0.113.12/24 alias', $calls);
        $this->assertSame("203.0.113.12/24\n", file_get_contents($this->dir.'/state/primary-ipv4.applied'));

        $calls = $this->run_('');

        $this->assertContains('ifconfig vtnet0 inet 203.0.113.12 -alias', $calls);
        $this->assertFileDoesNotExist($this->dir.'/state/primary-ipv4.applied');
    }

    public function test_an_applied_primary_still_listed_as_an_additional_address_stays()
    {
        $this->run_("primary_ipv4=203.0.113.12/24\ngateway_ipv4=203.0.113.1\ncloudinit_ipv4=203.0.113.10/24\n");

        $calls = $this->run_("addresses=203.0.113.12/24\n");

        $this->assertNotContains('ifconfig vtnet0 inet 203.0.113.12 -alias', $calls);
        $this->assertContains('ifconfig vtnet0 inet 203.0.113.12/24 alias', $calls);
        $this->assertFileDoesNotExist($this->dir.'/state/primary-ipv4.applied');
    }

    public function test_multiple_cards_are_found_by_mac_and_keep_separate_address_state(): void
    {
        file_put_contents($this->dir.'/bin/ifconfig', "#!/bin/sh\necho \"ifconfig \$*\" >> \"\$STUB_LOG\"\ncase \"\$*\" in\n-l) echo 'vtnet0 vtnet1' ;;\nvtnet0) echo 'ether 52:54:00:12:34:56' ;;\nvtnet1) echo 'ether 52:54:00:12:34:57' ;;\nesac\n");
        $calls = $this->run_("cards=net0|52:54:00:12:34:56|203.0.113.2/29|203.0.113.1|||||\ncards=net1|52:54:00:12:34:57|||||||198.51.100.2/29\n");
        $this->assertContains('ifconfig vtnet0 inet 203.0.113.2/29 alias', $calls);
        $this->assertContains('ifconfig vtnet1 inet 198.51.100.2/29 alias', $calls);
        $this->assertSame("198.51.100.2/29\n", file_get_contents($this->dir.'/state/cards/525400123457/addresses.applied'));
        $this->assertNotContains('route add default 198.51.100.1', $calls);
    }
}
