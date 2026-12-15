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

    public function test_release_channels_and_semantic_ordering(): void
    {
        $process = $this->runBash(<<<'BASH'
            set -e
            source "$PROXMOTION_TEST_INSTALLER"
            is_newer 0.1.10-beta.1 0.1.9
            is_newer 1.2.3-rc.1 1.2.3-beta.99
            is_newer 1.2.3-rc.10 1.2.3-rc.9
            is_newer 1.2.3 1.2.3-rc.10
            if is_newer 1.2.3-beta.1 1.2.3; then exit 1; fi
            if is_newer 1.2.3 1.2.3; then exit 1; fi
            for release in 1.2.3 1.2.3-rc.2 1.2.3-beta.1; do
                release_channel "$release"
            done
            BASH);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame("stable\nrc\nbeta\n", $process->getOutput());
    }

    #[DataProvider('versions')]
    public function test_only_versions_become_release_directories(string $version, bool $valid): void
    {
        $script = (string) file_get_contents(dirname(base_path()).'/deploy/installer/install.sh');
        $this->assertSame(1, preg_match('/^version_is_valid\(\) \{\n.*?\n\}\n/ms', $script, $function));

        $process = $this->runBash($function[0].'version_is_valid "$PROXMOTION_TEST_VERSION"', $version);

        $this->assertSame($valid ? 0 : 1, $process->getExitCode());
    }

    private function runBash(string $script, string $version = ''): Process
    {
        $gitBash = getenv('ProgramFiles').'/Git/bin/bash.exe';
        $bash = PHP_OS_FAMILY === 'Windows' && is_file($gitBash) ? $gitBash : (new ExecutableFinder)->find('bash');

        if ($bash === null) {
            $this->markTestSkipped('No bash to run the installer functions with.');
        }

        // Pass the script over stdin so the Windows command shell cannot rewrite multiline arguments.
        $process = new Process([$bash], env: [
            'PROXMOTION_TEST_INSTALLER' => str_replace('\\', '/', dirname(base_path()).'/deploy/installer/install.sh'),
            'PROXMOTION_TEST_VERSION' => $version,
        ], input: $script."\n");
        $process->run();

        return $process;
    }
}
