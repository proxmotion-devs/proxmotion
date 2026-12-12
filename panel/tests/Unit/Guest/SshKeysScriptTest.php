<?php

namespace Tests\Unit\Guest;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs resources/guest/linux/ssh-keys.sh with /bin/sh against a passwd file and
 * home directories in a temporary directory (skipped without sh or on Windows).
 * The script runs as root inside a server, so links another user puts in
 * their home must never be followed (docs/adr/0049).
 */
class SshKeysScriptTest extends TestCase
{
    private const KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIJ8w0Zr5L9s4i1VQ4bq7X5e2rQw5pGJwqv0vY3yHk2aB admin@example.com';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Links and owners need a Unix system.');
        }

        $this->dir = sys_get_temp_dir().'/proxmotion-ssh-keys-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/root', 0700, true);
        mkdir($this->dir.'/home/nobody', 0755, true);
        file_put_contents($this->dir.'/passwd', "root:x:0:0::{$this->dir}/root:/bin/sh\nnobody:x:65534:65534::{$this->dir}/home/nobody:/bin/sh\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }

        parent::tearDown();
    }

    /**
     * @param  bool  $realRunuser  run another user's change with the real runuser
     *                             (needs root); otherwise a stub runs it as the
     *                             test's own user and records who it was for
     */
    private function run_(string $user, bool $realRunuser = false): Process
    {
        $sh = (new ExecutableFinder)->find('sh');

        if ($sh === null) {
            $this->markTestSkipped('No sh to run the script with.');
        }

        file_put_contents($this->dir.'/ssh-keys.vars', "username={$user}\nssh_keys=".self::KEY."\n");
        file_put_contents($this->dir.'/ssh-keys.sh', strtr((string) file_get_contents(resource_path('guest/linux/ssh-keys.sh')), [
            '/etc/proxmotion/ssh-keys.vars' => $this->dir.'/ssh-keys.vars',
            '/etc/passwd' => $this->dir.'/passwd',
        ]));

        $env = [];

        if (! $realRunuser) {
            @mkdir($this->dir.'/bin');
            file_put_contents($this->dir.'/bin/runuser', "#!/bin/sh\necho \"\$*\" >> \"{$this->dir}/runuser.log\"\nwhile [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
            chmod($this->dir.'/bin/runuser', 0755);
            $env['PATH'] = $this->dir.'/bin:'.getenv('PATH');
        }

        $process = new Process([$sh, $this->dir.'/ssh-keys.sh'], null, $env);
        $process->run();

        return $process;
    }

    public function test_a_linked_ssh_directory_is_refused_for_every_user()
    {
        mkdir($this->dir.'/elsewhere');
        symlink($this->dir.'/elsewhere', $this->dir.'/home/nobody/.ssh');
        symlink($this->dir.'/elsewhere', $this->dir.'/root/.ssh');

        foreach (['nobody', 'root'] as $user) {
            $process = $this->run_($user);

            $this->assertSame(2, $process->getExitCode(), $user);
            $this->assertStringContainsString('is a link; Proxmotion does not follow it.', $process->getErrorOutput());
        }

        $this->assertSame(['.', '..'], scandir($this->dir.'/elsewhere'));
    }

    public function test_another_user_s_linked_authorized_keys_is_refused()
    {
        file_put_contents($this->dir.'/root-only', "root's file\n");
        mkdir($this->dir.'/home/nobody/.ssh', 0700);
        symlink($this->dir.'/root-only', $this->dir.'/home/nobody/.ssh/authorized_keys');

        $process = $this->run_('nobody');

        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString('Proxmotion follows links only for root.', $process->getErrorOutput());
        $this->assertSame("root's file\n", file_get_contents($this->dir.'/root-only'));

        // A link to a file that does not exist yet is not created either.
        unlink($this->dir.'/home/nobody/.ssh/authorized_keys');
        symlink($this->dir.'/created-by-root', $this->dir.'/home/nobody/.ssh/authorized_keys');

        $this->assertSame(2, $this->run_('nobody')->getExitCode());
        $this->assertFileDoesNotExist($this->dir.'/created-by-root');
        $this->assertSame([], glob($this->dir.'/home/nobody/.ssh/.authorized_keys.*'));
    }

    public function test_root_s_linked_authorized_keys_stays_a_link_and_its_target_changes()
    {
        mkdir($this->dir.'/managed');
        file_put_contents($this->dir.'/managed/keys', "ssh-ed25519 AAAAexisting own@example.com\n");
        mkdir($this->dir.'/root/.ssh', 0700);
        symlink($this->dir.'/managed/keys', $this->dir.'/root/.ssh/authorized_keys');

        $process = $this->run_('root');

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->dir.'/runuser.log', 'Root changes its own file.');
        $this->assertTrue(is_link($this->dir.'/root/.ssh/authorized_keys'));
        $this->assertSame("ssh-ed25519 AAAAexisting own@example.com\n".self::KEY."\n", file_get_contents($this->dir.'/managed/keys'));
    }

    public function test_another_user_s_file_is_changed_with_that_user_s_rights_and_the_variables_on_standard_input()
    {
        mkdir($this->dir.'/home/nobody/.ssh', 0700);
        file_put_contents($this->dir.'/home/nobody/.ssh/authorized_keys', "ssh-ed25519 AAAAown own@example.com\n");

        $process = $this->run_('nobody');

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertStringStartsWith('-u nobody -- /bin/sh /tmp/proxmotion-ssh-keys.', (string) file_get_contents($this->dir.'/runuser.log'));
        $this->assertSame("ssh-ed25519 AAAAown own@example.com\n".self::KEY."\n", file_get_contents($this->dir.'/home/nobody/.ssh/authorized_keys'));
        $this->assertSame([], glob('/tmp/proxmotion-ssh-keys.*/edit.sh') ?: [], 'The program is removed afterwards.');
    }

    public function test_a_missing_file_of_another_user_is_created_as_theirs()
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || posix_getpwnam('nobody') === false) {
            $this->markTestSkipped('Giving a file to another user needs root and a user nobody.');
        }

        chown($this->dir.'/home/nobody', 'nobody');
        // runuser reaches the home through the test's own temporary folders.
        chmod($this->dir, 0755);

        $process = $this->run_('nobody', true);

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $file = $this->dir.'/home/nobody/.ssh/authorized_keys';
        $this->assertFalse(is_link($file));
        $this->assertSame(self::KEY."\n", file_get_contents($file));
        $this->assertSame(posix_getpwnam('nobody')['uid'], fileowner($file));
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(posix_getpwnam('nobody')['uid'], fileowner($this->dir.'/home/nobody/.ssh'));
    }
}
