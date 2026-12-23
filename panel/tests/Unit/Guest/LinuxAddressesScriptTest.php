<?php

namespace Tests\Unit\Guest;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs resources/guest/linux/addresses.sh with /bin/sh, its files in a
 * temporary directory and `ip` replaced by a stub that logs its arguments
 * (skipped on Windows).
 */
class LinuxAddressesScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The stubs need a Unix system.');
        }

        $this->dir = sys_get_temp_dir().'/proxmotion-linux-addresses-'.bin2hex(random_bytes(4));

        foreach (['bin', 'etc', 'state', 'net/eth1'] as $folder) {
            mkdir($this->dir.'/'.$folder, 0755, true);
        }

        file_put_contents($this->dir.'/net/eth1/address', "52:54:00:12:34:57\n");
        file_put_contents($this->dir.'/polls', '');

        // The address is $STUB_STATE until it was looked at twice, and like the
        // kernel the stub refuses it as a source until then.
        $stubs = [
            'ip' => <<<'SH'
                echo "ip $*" >> "$STUB_DIR/log"
                case "$*" in
                    '-6 -o addr show dev eth1')
                        echo x >> "$STUB_DIR/polls"
                        [ "$(wc -l < "$STUB_DIR/polls")" -gt 2 ] && [ "$STUB_STATE" = tentative ] && : > "$STUB_DIR/ready"
                        [ -f "$STUB_DIR/ready" ] && STUB_STATE=''
                        echo "3: eth1    inet6 2001:db8::2/64 scope global $STUB_STATE" ;;
                    '-6 route replace'*' src '*) [ -f "$STUB_DIR/ready" ] || { echo 'Error: Invalid source address.' >&2; exit 2; } ;;
                esac
                SH,
            'sleep' => ':',
            'sysctl' => ':',
            'networkctl' => ':',
            'systemctl' => ':',
        ];

        foreach ($stubs as $name => $body) {
            file_put_contents($this->dir.'/bin/'.$name, "#!/bin/sh\n{$body}\n");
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

    /** @return array<string, array{string, string}> */
    public static function states(): array
    {
        return [
            'the duplicate check ends' => ['tentative', 'ip -6 route replace default via 2001:db8::1 dev eth1 onlink src 2001:db8::2'],
            'another machine has the address' => ['dadfailed tentative', 'ip -6 route replace default via 2001:db8::1 dev eth1 onlink'],
        ];
    }

    #[DataProvider('states')]
    public function test_a_new_ipv6_primary_on_another_card_gets_its_default_route(string $state, string $route): void
    {
        file_put_contents($this->dir.'/etc/addresses.vars', "mac=52:54:00:12:34:56\ncards=net1|52:54:00:12:34:57|||2001:db8::2/64|2001:db8::1|||\n");
        file_put_contents($this->dir.'/addresses.sh', strtr((string) file_get_contents(resource_path('guest/linux/addresses.sh')), [
            'CONFIG_DIR=/etc/proxmotion' => 'CONFIG_DIR='.$this->dir.'/etc',
            'STATE_DIR=/var/lib/proxmotion' => 'STATE_DIR='.$this->dir.'/state',
            '/sys/class/net' => $this->dir.'/net',
            '/etc/systemd' => $this->dir.'/systemd',
            '/etc/NetworkManager' => $this->dir.'/nm',
            '/etc/network/' => $this->dir.'/network/',
        ]));
        mkdir($this->dir.'/systemd/system', 0755, true);

        $process = new Process(['sh', $this->dir.'/addresses.sh'], null, [
            'PATH' => $this->dir.'/bin:'.getenv('PATH'),
            'STUB_DIR' => $this->dir,
            'STUB_STATE' => $state,
        ]);
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $calls = explode("\n", trim((string) file_get_contents($this->dir.'/log')));
        $routes = array_values(array_filter($calls, fn (string $call): bool => str_contains($call, 'route')));
        $this->assertSame($route, end($routes));
        $this->assertSame("2001:db8::2/64\n", file_get_contents($this->dir.'/state/cards/525400123457/primary-ipv6.applied'));
    }
}
