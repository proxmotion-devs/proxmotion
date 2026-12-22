<?php

namespace Tests\Feature\Admin;

use App\Domain\Infrastructure\TemplateCopier;
use App\Enums\TemplateCopyStatus;
use App\Jobs\CopyTemplate;
use App\Models\AuditLog;
use App\Models\ErrorGroup;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\TemplateCopy;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\VmidAllocator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsInfrastructure;
use Tests\Support\FakeProxmoxCluster;
use Tests\TestCase;

/**
 * Copying a VM template to another node of its cluster: a full clone on the
 * template's node, moved offline to the target's storage and made a template
 * there, serving the same OS templates.
 */
class TemplateCopyTest extends TestCase
{
    use BuildsInfrastructure, RefreshDatabase;

    private FakeProxmoxCluster $proxmox;

    private User $admin;

    private Node $target;

    private ProxmoxTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        $this->admin = User::factory()->withTwoFactor()->create();
        $this->buildInfrastructure();
        $this->proxmox = (new FakeProxmoxCluster)->addTemplate(9000);
        $this->proxmox->nodes = ['pve1', 'pve2'];
        $this->proxmox->install();
        $this->target = $this->addNode('pve2');
        $this->template = ProxmoxTemplate::query()->where('vmid', 9000)->firstOrFail();
    }

    private function copy(array $data = []): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.proxmox-templates.copies.store', $this->template), [
            'node' => $this->target->uuid,
            'storage' => 'local-lvm',
            ...$data,
        ]);
    }

    public function test_a_template_is_cloned_moved_and_made_a_template_on_the_target_node(): void
    {
        $this->copy()->assertRedirect()->assertSessionHasNoErrors();

        $copy = TemplateCopy::query()->sole();
        $this->assertSame(TemplateCopyStatus::Succeeded, $copy->status);
        $this->assertNotSame(9000, $copy->vmid);

        $vm = $this->proxmox->vms[$copy->vmid];
        $this->assertSame('pve2', $vm['node']);
        $this->assertTrue($vm['template']);
        $this->assertStringStartsWith('local-lvm:base-'.$copy->vmid.'-disk', (string) $vm['config']['scsi0']);

        // The source is untouched.
        $this->assertSame('pve1', $this->proxmox->vms[9000]['node']);

        $new = ProxmoxTemplate::query()->where('vmid', $copy->vmid)->sole();
        $this->assertSame($this->target->id, $new->node_id);
        $this->assertSame(['local-lvm'], $new->disk_storages, 'Known before the next sync, so it is not taken for a template on shared storage.');
        $this->assertFalse($new->onSharedStorage());
        $this->assertSame([$this->osTemplate->id], $new->osTemplates()->pluck('os_templates.id')->all());
        $this->assertTrue(AuditLog::query()->where('action', 'template.copy_started')->exists());
    }

    public function test_the_copy_is_refused_on_the_templates_own_node_and_on_shared_storage(): void
    {
        $this->copy(['node' => $this->node->uuid])->assertSessionHasErrors('copy');

        $this->target->storages()->update(['is_shared' => true]);
        $this->copy()->assertSessionHasErrors('copy');

        $this->assertSame(0, TemplateCopy::query()->count());
    }

    public function test_a_storage_of_another_type_is_refused_before_anything_is_cloned(): void
    {
        $this->target->storages()->forceCreate([
            'name' => 'tank', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
        ]);

        // The template's disk is on LVM-thin: Proxmox cannot copy it to ZFS offline.
        $this->copy(['storage' => 'tank'])->assertSessionHasErrors('copy');

        $this->assertSame(0, TemplateCopy::query()->count());
        $this->assertSame([9000], array_keys($this->proxmox->vms));
    }

    public function test_a_node_of_another_cluster_is_refused(): void
    {
        $other = Node::factory()->create();

        $this->copy(['node' => $other->uuid])->assertSessionHasErrors('node');
    }

    public function test_a_busy_copy_to_the_same_node_refuses_a_second(): void
    {
        $this->busyCopy(9100);

        $refusal = TemplateCopier::refusal($this->template, $this->target, $this->target->storages()->first());
        $this->assertSame('This template is already being copied to :node.', $refusal[0] ?? null);
    }

    public function test_a_failed_migration_fails_the_copy_and_deletes_the_clone(): void
    {
        $this->proxmox->failMigration = 'migration aborted';

        $this->copy()->assertSessionHasNoErrors();

        $copy = TemplateCopy::query()->sole();
        $this->assertSame(TemplateCopyStatus::Failed, $copy->status);
        $this->assertNotNull($copy->error);
        $this->assertArrayNotHasKey($copy->vmid, $this->proxmox->vms);
        $this->assertArrayHasKey(9000, $this->proxmox->vms);
        $this->assertFalse(ProxmoxTemplate::query()->where('vmid', $copy->vmid)->exists());

        $error = ErrorGroup::query()->where('source', 'template_copy')->sole();
        $this->assertNull($error->recovered_at);
        $this->proxmox->failMigration = null;
        $this->copy()->assertSessionHasNoErrors();
        $this->assertNotNull($error->refresh()->recovered_at);
    }

    public function test_a_running_copy_holds_its_vmid_against_new_servers(): void
    {
        $this->busyCopy(100);

        $this->assertNotSame(100, app(VmidAllocator::class)->firstFree($this->cluster, 100));
    }

    public function test_the_cluster_page_lists_templates_and_copies(): void
    {
        $this->copy();

        $this->actingAs($this->admin)->get(route('admin.clusters.show', $this->cluster->uuid))
            ->assertInertia(fn (Assert $page) => $page
                ->where('templates.0.id', $this->template->id)
                ->where('templates.0.node_uuid', $this->node->uuid)
                ->where('templateCopies.0.status', 'succeeded')
                ->where('templateCopies.0.to', 'pve2'));
    }

    public function test_the_copy_dialog_offers_only_storages_of_the_templates_type(): void
    {
        $this->target->storages()->forceCreate([
            'name' => 'tank', 'type' => 'zfspool', 'content' => ['images'], 'is_shared' => false,
            'is_available' => true, 'use_for_servers' => true, 'total_bytes' => 900 * 1024 ** 3, 'used_bytes' => 0,
        ]);
        // As the sync records it (ClusterSynchronizerTest).
        $this->template->forceFill(['disk_storages' => ['local-lvm']])->save();

        $this->actingAs($this->admin)->get(route('admin.clusters.show', $this->cluster->uuid))
            ->assertInertia(fn (Assert $page) => $page
                ->where('templates.0.vmid', 9000)
                ->where('templates.0.copy_storages', ["{$this->target->uuid}/local-lvm"]));
    }

    public function test_a_lost_connection_while_looking_at_a_running_copy_is_tried_again(): void
    {
        $this->proxmox->runningPolls['qmigrate'] = 1;
        $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#'] = 3;

        $this->copy()->assertSessionHasNoErrors();

        $copy = TemplateCopy::query()->sole();
        $this->assertSame(TemplateCopyStatus::Succeeded, $copy->status, (string) $copy->error);
        $this->assertSame(0, $this->proxmox->timeouts['GET #^/nodes/[^/]+/tasks/[^/]+/status$#']);
        $this->assertTrue($this->proxmox->vms[$copy->vmid]['template']);
    }

    public function test_a_start_that_may_have_reached_proxmox_fails_the_copy(): void
    {
        $this->proxmox->timeouts['POST #^/nodes/[^/]+/qemu/\d+/migrate$#'] = 1;

        $this->copy()->assertSessionHasNoErrors();

        $copy = TemplateCopy::query()->sole();
        $this->assertSame(TemplateCopyStatus::Failed, $copy->status);
        $this->assertStringContainsString('the request may have been received', (string) $copy->error);
        $this->assertArrayNotHasKey($copy->vmid, $this->proxmox->vms, 'The clone is deleted.');
    }

    public function test_a_copy_that_started_meanwhile_is_found_again_under_the_lock(): void
    {
        // Another request starts the same copy between the first check and the lock.
        $this->proxmox->onRequest = function (string $method, string $path): void {
            if ($method === 'GET' && $path === '/nodes/pve1/qemu/9000/config' && TemplateCopy::query()->doesntExist()) {
                $this->busyCopy(9100);
            }
        };

        try {
            app(TemplateCopier::class)->start($this->template, $this->target, $this->target->storages()->where('name', 'local-lvm')->sole(), $this->admin);
            $this->fail('The second copy was not refused.');
        } catch (ProvisioningException $e) {
            $this->assertSame('This template is already being copied to :node.', $e->getMessage());
        }

        $this->assertSame(1, TemplateCopy::query()->count());
        $this->assertSame([9000], array_keys($this->proxmox->vms));
    }

    public function test_a_failed_copy_never_deletes_a_vm_it_did_not_clone(): void
    {
        $this->busyCopy(9100);
        $copy = TemplateCopy::query()->sole();
        $this->proxmox->addVm(9100, 'customer-vm', 'pve2');

        // Not named after the template: someone else's VM with this VMID.
        app(TemplateCopier::class)->fail($copy, 'migration aborted');
        $this->assertArrayHasKey(9100, $this->proxmox->vms);
        $this->assertSame(TemplateCopyStatus::Failed, $copy->refresh()->status);

        // Before the clone started, not even a VM named like the template is touched.
        $this->proxmox->vms[9100]['config']['name'] = 'template-9000';
        $copy->forceFill(['status' => TemplateCopyStatus::Running, 'stage' => 'clone', 'upid' => null])->save();
        app(TemplateCopier::class)->fail($copy, 'VM 9100 already exists');
        $this->assertArrayHasKey(9100, $this->proxmox->vms);
    }

    public function test_a_copy_past_its_deadline_stops_its_migration_before_deleting_the_clone(): void
    {
        Queue::fake([CopyTemplate::class]);
        $this->proxmox->runningPolls['qmigrate'] = 50;
        $this->copy()->assertSessionHasNoErrors();
        $copy = TemplateCopy::query()->sole();

        $this->assertSame(10, app(TemplateCopier::class)->advance($copy));
        $copy->refresh();
        $this->assertSame('migrate', $copy->stage);
        $upid = (string) $copy->upid;
        $this->assertContains($copy->vmid, TemplateCopy::heldVmids($this->cluster));

        $this->travelTo($copy->deadline_at->addMinute());
        $this->assertNull(app(TemplateCopier::class)->advance($copy));

        $copy->refresh();
        $this->assertSame(TemplateCopyStatus::Failed, $copy->status);
        $this->assertSame('The copy did not finish in time.', $copy->error);
        $this->assertContains($upid, $this->proxmox->stoppedTasks);
        $this->assertArrayNotHasKey($copy->vmid, $this->proxmox->vms, 'The clone is deleted.');
        $this->assertNotContains($copy->vmid, TemplateCopy::heldVmids($this->cluster));
    }

    public function test_a_migration_that_ended_before_the_deadline_was_noticed_still_finishes_the_copy(): void
    {
        Queue::fake([CopyTemplate::class]);
        $this->proxmox->runningPolls['qmigrate'] = 1;
        $this->copy()->assertSessionHasNoErrors();
        $copy = TemplateCopy::query()->sole();

        $this->assertSame(10, app(TemplateCopier::class)->advance($copy));
        $this->assertSame('migrate', $copy->refresh()->stage);

        // The migration ended while no run looked; the next run comes after the deadline.
        $this->travelTo($copy->deadline_at->addMinute());
        $this->assertNull(app(TemplateCopier::class)->advance($copy));

        $copy->refresh();
        $this->assertSame(TemplateCopyStatus::Succeeded, $copy->status, (string) $copy->error);
        $this->assertTrue($this->proxmox->vms[$copy->vmid]['template']);
        $this->assertSame('pve2', $this->proxmox->vms[$copy->vmid]['node']);
    }

    public function test_a_clone_past_its_deadline_is_left_to_end_before_the_vm_is_deleted(): void
    {
        Queue::fake([CopyTemplate::class]);
        $this->proxmox->runningPolls['qmclone'] = 3;
        $this->copy()->assertSessionHasNoErrors();
        $copy = TemplateCopy::query()->sole();

        $this->assertIsInt(app(TemplateCopier::class)->advance($copy));
        $copy->refresh();
        $this->assertSame('clone', $copy->stage);
        $this->assertStringContainsString(':qmclone:9000:', (string) $copy->upid, 'Proxmox runs a clone as a task of the source VM.');

        // Past the deadline while Proxmox still clones: a stopped clone would leave
        // its VM locked, so it is looked at again instead of being stopped.
        $this->travelTo($copy->deadline_at->addMinute());
        $this->assertSame(30, app(TemplateCopier::class)->advance($copy));
        $copy->refresh();
        $this->assertSame(TemplateCopyStatus::Running, $copy->status);
        $this->assertStringContainsString('did not finish in time', (string) $copy->error);
        $this->assertSame([], $this->proxmox->stoppedTasks);
        $this->assertContains($copy->vmid, TemplateCopy::heldVmids($this->cluster));

        // The clone ended: the copy fails and its VM is deleted.
        $this->proxmox->runningPolls['qmclone'] = 0;
        $this->assertNull(app(TemplateCopier::class)->advance($copy));

        $copy->refresh();
        $this->assertSame(TemplateCopyStatus::Failed, $copy->status);
        $this->assertSame([], $this->proxmox->stoppedTasks);
        $this->assertArrayNotHasKey($copy->vmid, $this->proxmox->vms, 'The clone is deleted.');
        $this->assertArrayHasKey(9000, $this->proxmox->vms, 'The template is kept.');
        $this->assertNotContains($copy->vmid, TemplateCopy::heldVmids($this->cluster));
    }

    public function test_a_clone_still_running_long_past_its_deadline_is_stopped_and_a_lock_it_leaves_is_reported(): void
    {
        Queue::fake([CopyTemplate::class]);
        $this->proxmox->runningPolls['qmclone'] = 50;
        $this->proxmox->runningAfterStop['qmclone'] = 2;
        $this->copy()->assertSessionHasNoErrors();
        $copy = TemplateCopy::query()->sole();

        $this->assertIsInt(app(TemplateCopier::class)->advance($copy));
        $copy->refresh();
        $upid = (string) $copy->upid;
        // What Proxmox leaves after a stopped clone (verified 2026-12-11, PVE 9.3.1).
        $this->proxmox->vms[$copy->vmid]['config']['lock'] = 'clone';

        $this->travelTo($copy->deadline_at->addMinutes(TemplateCopier::CLONE_GRACE_MINUTES + 1));
        $this->assertNull(app(TemplateCopier::class)->advance($copy));

        $copy->refresh();
        $this->assertSame(TemplateCopyStatus::Failed, $copy->status);
        $this->assertContains($upid, $this->proxmox->stoppedTasks);
        $this->assertSame(0, $this->proxmox->runningAfterStop['qmclone'], 'The stopped clone is waited for until it has ended.');
        $this->assertArrayHasKey($copy->vmid, $this->proxmox->vms, 'A locked VM cannot be deleted.');
        $this->assertStringContainsString("qm unlock {$copy->vmid}", (string) $copy->error);
        $this->assertNotContains($copy->vmid, TemplateCopy::heldVmids($this->cluster));
    }

    public function test_a_concurrent_copy_does_not_advance_or_fail_under_another_workers_lock(): void
    {
        $this->busyCopy(9100);
        $copy = TemplateCopy::query()->sole();
        $lock = Cache::lock("template-copy:{$copy->id}", 960);
        $this->assertTrue($lock->get());

        try {
            $copier = app(TemplateCopier::class);
            $this->assertNull($copier->advance($copy));
            $copier->fail($copy, 'stale job');
            $this->assertSame(TemplateCopyStatus::Running, $copy->refresh()->status);
        } finally {
            $lock->release();
        }
    }

    public function test_overdue_copies_are_redispatched_and_can_be_abandoned(): void
    {
        Queue::fake([CopyTemplate::class]);
        $this->busyCopy(9100);
        $copy = TemplateCopy::query()->sole();
        $copy->forceFill(['deadline_at' => now()->subMinute(), 'updated_at' => now()->subMinutes(3)])->save();
        $this->artisan('templates:recheck-copies')->assertExitCode(0);
        Queue::assertPushed(CopyTemplate::class, fn (CopyTemplate $job) => $job->copyId === $copy->id);

        $this->actingAs($this->admin)->post(route('admin.template-copies.abandon', $copy))->assertSessionHasNoErrors();
        $this->assertNotNull($copy->refresh()->abandon_requested_at);
        $this->assertTrue(AuditLog::query()->where('action', 'template.copy_abandon_requested')->exists());
        $this->assertSame(TemplateCopyStatus::Running, $copy->status);

        app(TemplateCopier::class)->advance($copy);
        $this->assertSame(TemplateCopyStatus::Failed, $copy->refresh()->status);
    }

    public function test_the_copy_job_outlasts_the_cleanup_of_a_failed_copy(): void
    {
        $this->assertGreaterThan(3 * TemplateCopier::CLEANUP_SECONDS, (new CopyTemplate(1))->timeout);
    }

    private function busyCopy(int $vmid): void
    {
        (new TemplateCopy)->forceFill([
            'cluster_id' => $this->cluster->id,
            'source_template_id' => $this->template->id,
            'source_node_id' => $this->node->id,
            'source_vmid' => 9000,
            'target_node_id' => $this->target->id,
            'target_storage' => 'local-lvm',
            'vmid' => $vmid,
            'status' => TemplateCopyStatus::Running,
            'stage' => 'migrate',
        ])->save();
    }
}
