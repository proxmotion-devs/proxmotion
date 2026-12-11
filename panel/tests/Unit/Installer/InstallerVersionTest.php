<?php

namespace Tests\Unit\Installer;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * version_is_valid() of deploy/installer/install.sh, which guards every version
 * that becomes a directory under releases/ (also one read from an archive).
 * Run with bash (skipped without it).
 */
class InstallerVersionTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function versions(): array
    {
        return [
            'release' => ['1.2.3', true],
            'release candidate' => ['0.1.8-rc.6', true],
            'leading zero in a pre-release number' => ['1.2.3-rc.01', false],
            'pre-release with dashes' => ['2.0.0-beta-2', true],
            'empty' => ['', false],
            'path' => ['../../etc', false],
            'dots in a pre-release' => ['1.2.3-..', false],
            'slash in a pre-release' => ['1.2.3-rc/../../x', false],
            'two dots in a pre-release' => ['1.2.3-a..b', false],
            'leading v' => ['v1.2.3', false],
            'line break' => ["1.2.3\n../x", false],
        ];
    }

    #[DataProvider('versions')]
    public function test_only_versions_become_release_directories(string $version, bool $valid)
    {
        $bash = (new ExecutableFinder)->find('bash');

        if ($bash === null) {
            $this->markTestSkipped('No bash to run the installer function with.');
        }

        $script = (string) file_get_contents(dirname(base_path()).'/deploy/installer/install.sh');
        $this->assertSame(1, preg_match('/^version_is_valid\(\) \{\n.*?\n\}\n/ms', $script, $function));

        $process = new Process([$bash, '-c', $function[0].'version_is_valid "$1"', 'test', $version]);
        $process->run();

        $this->assertSame($valid ? 0 : 1, $process->getExitCode());
    }
}
