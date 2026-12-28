<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Infrastructure\StorageHealthCheck;
use App\Enums\StorageHealth;
use App\Proxmox\Data\StorageConfig;
use PHPUnit\Framework\TestCase;

class NetworkStorageTest extends TestCase
{
    public function test_only_a_whole_nfs_version_option_survives(): void
    {
        $nfs = ['storage' => 'nas', 'type' => 'nfs'];
        foreach (['vers=4.2' => '4.2', 'rw,nfsvers=3,soft' => '3', 'vers=4.22' => null, 'xvers=4' => null, 'vers=4x' => null] as $options => $version) {
            $this->assertSame($version, StorageConfig::fromArray($nfs + ['options' => $options])->version);
        }

        foreach ([1, '1', true] as $flag) {
            $this->assertTrue(StorageConfig::fromArray($nfs + ['disable' => $flag])->disabled);
        }
    }

    public function test_missing_and_unexpected_optional_values_are_safe(): void
    {
        foreach (['nfs', 'cifs'] as $type) {
            $entry = ['storage' => 'nas', 'type' => $type];
            $this->assertEquals(StorageConfig::fromArray($entry), StorageConfig::fromArray($entry + [
                'server' => [], 'share' => false, 'export' => 42, 'options' => [], 'smbversion' => [],
                'nodes' => [], 'content' => false, 'disable' => '0', 'subdir' => '/only',
            ]));
        }

        $config = StorageConfig::fromArray([
            'storage' => 'nas', 'type' => 'cifs', 'share' => 'backup/', 'subdir' => '/a/b',
            'smbversion' => '3.11', 'nodes' => 'pve1, pve2,', 'content' => 'backup,iso',
            'username' => 'private-user', 'domain' => 'private-domain', 'password' => 'private-password',
            'options' => 'vers=4,private-option',
        ]);
        $this->assertSame('backup/a/b', $config->target);
        $this->assertSame('3.11', $config->version);
        $this->assertSame(['pve1', 'pve2'], $config->nodes);
        $this->assertSame(['backup', 'iso'], $config->content);
        $this->assertStringNotContainsString('private-', serialize($config));
    }

    public function test_only_confirmed_losses_are_judged(): void
    {
        $check = new StorageHealthCheck(80, 95);
        $this->assertSame([StorageHealth::Unknown, []], $check->networkOutage(false, true, true));
        $this->assertSame(StorageHealth::Warning, $check->networkOutage(true, false, false)[0]);
        $this->assertSame(StorageHealth::Critical, $check->networkOutage(true, false, true)[0]);
        $this->assertSame(StorageHealth::Critical, $check->networkOutage(true, true, false)[0]);
    }
}
