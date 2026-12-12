<?php

namespace Tests\Feature\Apps;

use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The bundled PowerShell files (panel/recipes/_lib and the Windows recipes,
 * docs/adr/0029) parse, and recipe scripts stop on errors. Parsing needs
 * PowerShell (pwsh on Linux runners, Windows PowerShell locally); without it
 * that part is skipped.
 */
class PowerShellScriptsTest extends TestCase
{
    /**
     * The panel's library (recipes/_lib) and the Windows recipes of the fixtures;
     * the bundled recipes themselves live in proxmotion-recipes (docs/adr/0041).
     *
     * @return array<string, string> path => path relative to its recipes directory
     */
    private function scripts(): array
    {
        $files = [];

        foreach ([base_path('recipes'), base_path('tests/Fixtures/recipes')] as $root) {
            foreach ((new Finder)->files()->in($root)->name('*.ps1') as $file) {
                $files[(string) $file->getRealPath()] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }

        ksort($files);

        return $files;
    }

    public function test_recipe_scripts_stop_on_errors_and_use_the_helpers()
    {
        $checked = 0;

        foreach ($this->scripts() as $file => $relative) {
            if (str_starts_with($relative, '_lib/') || str_ends_with($relative, '/lib.ps1')) {
                continue;
            }

            $content = (string) file_get_contents($file);
            $this->assertStringContainsString("\$ErrorActionPreference = 'Stop'", $content, $relative);
            $this->assertStringContainsString('. "$env:PROXMOTION_APP_DIR\proxmotion.ps1"', $content, $relative);
            $checked++;
        }

        $this->assertGreaterThan(0, $checked, 'No recipe script was checked.');
    }

    public function test_every_powershell_file_parses()
    {
        $shell = (new ExecutableFinder)->find('pwsh') ?? (PHP_OS_FAMILY === 'Windows' ? (new ExecutableFinder)->find('powershell') : null);

        if ($shell === null) {
            $this->markTestSkipped('PowerShell is not installed.');
        }

        $check = <<<'PS1'
            $failed = 0
            foreach ($path in $input) {
                $tokens = $null; $errors = $null
                [void][System.Management.Automation.Language.Parser]::ParseFile($path, [ref] $tokens, [ref] $errors)
                foreach ($e in $errors) { $failed++; [Console]::Out.WriteLine("${path}:$($e.Extent.StartLineNumber): $($e.Message)") }
            }
            exit $failed
            PS1;

        $process = new Process([$shell, '-NoProfile', '-NonInteractive', '-Command', $check]);
        $process->setInput(implode("\n", array_keys($this->scripts())));
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    public function test_pm_exec_keeps_the_exit_code_it_accepted()
    {
        $shell = (new ExecutableFinder)->find('pwsh') ?? (PHP_OS_FAMILY === 'Windows' ? (new ExecutableFinder)->find('powershell') : null);

        if ($shell === null) {
            $this->markTestSkipped('PowerShell is not installed.');
        }

        // A native program exiting with an accepted code other than 0, like
        // 3010 of a Windows installer asking for a restart (Linux exit codes
        // stop at 255, so the test uses a smaller one).
        $exit = PHP_OS_FAMILY === 'Windows' ? "'cmd.exe' @('/c', 'exit 101')" : "'sh' @('-c', 'exit 101')";
        $check = ". '".str_replace("'", "''", base_path('recipes/_lib/proxmotion.ps1'))."'; "
            ."Pm-Exec {$exit} -SuccessCodes 0, 101; "
            .'[Console]::Out.WriteLine("$global:PmLastExitCode $LASTEXITCODE")';

        $process = new Process([$shell, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $check], null, ['PROXMOTION_APP_DIR' => sys_get_temp_dir()]);
        $process->run();

        $this->assertSame('101 0', trim($process->getOutput()), $process->getErrorOutput());
    }

    public function test_pm_exec_fails_when_the_program_does_not_exist()
    {
        $shell = (new ExecutableFinder)->find('pwsh') ?? (PHP_OS_FAMILY === 'Windows' ? (new ExecutableFinder)->find('powershell') : null);

        if ($shell === null) {
            $this->markTestSkipped('PowerShell is not installed.');
        }

        // As in a recipe: no try around it, and $LASTEXITCODE 0 from the
        // program before. A missing program stopped only its own statement
        // inside Pm-Exec, so the script went on as if it had succeeded.
        $ok = PHP_OS_FAMILY === 'Windows' ? "'cmd.exe' @('/c', 'exit 0')" : "'sh' @('-c', 'exit 0')";
        $check = "\$ErrorActionPreference = 'Stop'; "
            .". '".str_replace("'", "''", base_path('recipes/_lib/proxmotion.ps1'))."'; "
            ."Pm-Exec {$ok}; "
            ."Pm-Exec 'proxmotion-no-such-program' @('--version'); "
            ."[Console]::Out.WriteLine('succeeded')";

        $process = new Process([$shell, '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $check], null, ['PROXMOTION_APP_DIR' => sys_get_temp_dir()]);
        $process->run();

        $this->assertStringNotContainsString('succeeded', $process->getOutput());
        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('Program not found: proxmotion-no-such-program', $process->getOutput().$process->getErrorOutput());
    }
}
