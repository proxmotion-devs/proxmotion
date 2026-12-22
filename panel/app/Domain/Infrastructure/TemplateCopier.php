<?php

declare(strict_types=1);

namespace App\Domain\Infrastructure;

use App\Domain\Errors\OperationErrors;
use App\Domain\Settings\PanelSettings;
use App\Enums\NodeStatus;
use App\Enums\TemplateCopyStatus;
use App\Jobs\CopyTemplate;
use App\Models\AuditLog;
use App\Models\Node;
use App\Models\ProxmoxTemplate;
use App\Models\Storage;
use App\Models\TemplateCopy;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\VmidAllocator;
use App\Proxmox\Data\Upid;
use App\Proxmox\Exceptions\ProxmoxTaskFailed;
use App\Proxmox\Exceptions\ProxmoxUnreachable;
use App\Proxmox\ProxmoxClient;
use App\Proxmox\ProxmoxClientFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Copies a VM template to another node of its cluster. Proxmox clones a
 * template to another node only onto shared storage ("can't clone to
 * non-shared storage", PVE 9.3.1), so the copy is a full clone on the
 * template's own node, moved offline to the target node's storage and turned
 * into a template there. The new template serves the same OS templates.
 *
 * Each run of CopyTemplate advances the copy as far as it can and returns how
 * long to wait for the running Proxmox task, so no worker waits on a disk copy.
 */
final readonly class TemplateCopier
{
    /** The stages, in order. */
    public const array STAGES = ['clone', 'migrate', 'convert', 'record'];

    /** The longest wait of each step of a failed copy's cleanup. */
    public const int CLEANUP_SECONDS = 240;

    /**
     * How long past its deadline a clone still copying is waited for before it
     * is stopped. A stopped clone leaves its VM locked with its disks, which
     * only root may unlock (verified 2026-12-11, PVE 9.3.1).
     */
    public const int CLONE_GRACE_MINUTES = 120;

    public function __construct(
        private ProxmoxClientFactory $clients,
        private VmidAllocator $vmids,
    ) {}

    /**
     * Why $template cannot be copied to $node's $storage, or null.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public static function refusal(ProxmoxTemplate $template, Node $node, ?Storage $storage): ?array
    {
        if ($node->cluster_id !== $template->cluster_id) {
            return ['A template can only be copied to a node of its own cluster.', []];
        }

        if ($node->id === $template->node_id) {
            return ['The template is on this node already.', []];
        }

        if ($node->status !== NodeStatus::Online || $template->node->status !== NodeStatus::Online) {
            return ['Both nodes must be online.', []];
        }

        if ($storage === null || $storage->node_id !== $node->id || ! $storage->is_available || ! $storage->supportsVmDisks()) {
            return ['Choose a storage of the node that takes VM disks.', []];
        }

        if ($storage->is_shared) {
            return ['On shared storage the template needs no copy: servers on every node of the cluster can be cloned from it.', []];
        }

        $busy = TemplateCopy::query()->busy()
            ->where('source_template_id', $template->id)
            ->where('target_node_id', $node->id)
            ->exists();

        return $busy ? ['This template is already being copied to :node.', ['node' => $node->name]] : null;
    }

    /**
     * @throws ProvisioningException
     */
    public function start(ProxmoxTemplate $template, Node $node, Storage $storage, User $admin, ?string $ip = null): TemplateCopy
    {
        $refusal = self::refusal($template, $node, $storage);

        if ($refusal !== null) {
            throw new ProvisioningException(...$refusal);
        }

        $this->checkStorageTypes($template, $storage);

        $cluster = $template->cluster;

        // The lock new servers take their VMIDs under: no server gets the copy's.
        $copy = Cache::lock("provisioning:location:{$cluster->location_id}", 30)->block(15, function () use ($template, $node, $storage, $admin, $cluster) {
            $vmid = $this->vmids->firstFree($cluster, $template->vmid + 1);

            return DB::transaction(function () use ($template, $node, $storage, $admin, $cluster, $vmid): TemplateCopy {
                $this->vmids->assertAvailableForReservation($cluster, $vmid);

                // Checked again under the lock: two requests at once copy it only once.
                $busy = TemplateCopy::query()->busy()
                    ->where('source_template_id', $template->id)
                    ->where('target_node_id', $node->id)
                    ->exists();

                if ($busy) {
                    throw new ProvisioningException('This template is already being copied to :node.', ['node' => $node->name]);
                }

                $copy = new TemplateCopy;
                $copy->forceFill([
                    'cluster_id' => $cluster->id,
                    'source_template_id' => $template->id,
                    'source_node_id' => $template->node_id,
                    'source_vmid' => $template->vmid,
                    'target_node_id' => $node->id,
                    'target_storage' => $storage->name,
                    'name' => $template->name,
                    'vmid' => $vmid,
                    'status' => TemplateCopyStatus::Queued,
                    'stage' => self::STAGES[0],
                    'user_id' => $admin->id,
                    'deadline_at' => now()->addMinutes((int) PanelSettings::get('move_deadline_minutes')),
                ])->save();

                return $copy;
            });
        });

        AuditLog::record('template.copy_started', $admin, $copy, [
            'template' => $template->name,
            'vmid' => $template->vmid,
            'from' => $template->node->name,
            'to' => $node->name,
            'storage' => $storage->name,
            'new_vmid' => $copy->vmid,
        ], $ip);

        CopyTemplate::dispatch($copy->id);

        return $copy;
    }

    /**
     * Refuse a target storage Proxmox cannot copy the template's disks to
     * (Storage::copiesTo()): the offline migration would fail after the clone.
     * The configuration is read again (the sync's record may be old). Disks on
     * storages the panel does not know are left to Proxmox.
     *
     * @throws ProvisioningException
     */
    private function checkStorageTypes(ProxmoxTemplate $template, Storage $target): void
    {
        $config = $this->clients->forCluster($template->cluster)->qemu($template->node->name)->config($template->vmid) ?? [];

        foreach (ProxmoxTemplate::diskStoragesOf($config) as $name) {
            $source = $template->node->storages->firstWhere('name', $name);

            if ($source instanceof Storage && ! $source->copiesTo($target)) {
                throw new ProvisioningException('Proxmox cannot copy the disks from :source (:source_type) to :storage (:type): choose a storage of the same type (LVM-thin and file storages also copy into each other).', [
                    'source' => $source->name,
                    'source_type' => $source->type,
                    'storage' => $target->name,
                    'type' => $target->type,
                ]);
            }
        }

        // The copy is an offline migration: images other than raw go only to file storages.
        $formats = ProxmoxTemplate::imageFormatsOf($config);

        if (! $target->takesImagesOffline($formats)) {
            throw new ProvisioningException('The template has a :format disk image, which Proxmox copies only to file storages: choose a file storage.', [
                'format' => implode(', ', array_diff($formats, ['raw'])),
            ]);
        }
    }

    /**
     * Advance the copy: null once it has finished (or failed), else the
     * seconds to wait before looking at it again.
     */
    public function advance(TemplateCopy $copy): ?int
    {
        $lock = Cache::lock("template-copy:{$copy->id}", 960);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $this->advanceLocked($copy->refresh());
        } finally {
            $lock->release();
        }
    }

    private function advanceLocked(TemplateCopy $copy): ?int
    {
        if (! $copy->status->isBusy()) {
            return null;
        }

        if ($copy->abandon_requested_at !== null && ! $this->finishedLate($copy)) {
            $this->failLocked($copy, 'The template copy was abandoned by an administrator.');

            return null;
        }

        if ($copy->deadline_at !== null && $copy->deadline_at->isPast() && ! $this->finishedLate($copy)) {
            if (($delay = $this->awaitLateClone($copy)) !== null) {
                return $delay;
            }

            $this->failLocked($copy, 'The copy did not finish in time.');

            return null;
        }

        $copy->forceFill(['status' => TemplateCopyStatus::Running])->save();

        try {
            $client = $this->clients->forCluster($copy->cluster);

            while ($copy->stage !== null) {
                // A stage's Proxmox task: look once, come back while it runs.
                if ($copy->upid !== null) {
                    if (! $client->taskWaiter()->check(Upid::parse($copy->upid))) {
                        $copy->touch();

                        return 10;
                    }

                    $this->next($copy);

                    continue;
                }

                $upid = $this->begin($copy, $client);

                if ($upid === null) {
                    $this->next($copy);
                } else {
                    $copy->forceFill(['upid' => $upid->value])->save();
                }
            }
        } catch (ProxmoxUnreachable $e) {
            report($e);

            // A lost connection while looking at a running task, or before a
            // request reached Proxmox, is tried again; the deadline ends a copy
            // that stays unreachable. A start that may have reached Proxmox
            // cannot be repeated safely.
            if ($copy->upid !== null || ! $e->maybeSent) {
                $copy->touch();

                return 10;
            }

            $this->failLocked($copy, $e->getMessage());

            return null;
        } catch (Throwable $e) {
            report($e);
            $this->failLocked($copy, $e->getMessage());

            return null;
        }

        return null;
    }

    /**
     * Whether a copy past its deadline has already done its last slow step: its
     * migration or conversion ended successfully before this run looked, or only
     * recording it is left. Failing it then would delete a finished template.
     */
    private function finishedLate(TemplateCopy $copy): bool
    {
        if ($copy->stage === 'record') {
            return true;
        }

        if (! in_array($copy->stage, ['migrate', 'convert'], true) || $copy->upid === null) {
            return false;
        }

        try {
            return $this->clients->forCluster($copy->cluster)->taskWaiter()->check(Upid::parse($copy->upid));
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * When to look again at a clone still copying past the copy's deadline, or
     * null to fail the copy now. Proxmox does not clean up after a stopped
     * clone: the VM stays locked ("clone") with its disks, and only root may
     * unlock it. So the clone is left to end, and the copy fails once it has
     * (or once CLONE_GRACE_MINUTES have passed, when it is stopped after all).
     */
    private function awaitLateClone(TemplateCopy $copy): ?int
    {
        if ($copy->stage !== 'clone' || $copy->upid === null || $copy->deadline_at === null
            || $copy->deadline_at->copy()->addMinutes(self::CLONE_GRACE_MINUTES)->isPast()) {
            return null;
        }

        try {
            $running = $this->clients->forCluster($copy->cluster)->tasks()->status(Upid::parse($copy->upid))['running'];
        } catch (ProxmoxUnreachable $e) {
            report($e);

            return 30;
        }

        if (! $running) {
            return null;
        }

        $copy->forceFill([
            'status' => TemplateCopyStatus::Running,
            'error' => 'The copy did not finish in time. It is deleted once Proxmox has finished cloning.',
        ])->save();

        return 30;
    }

    /**
     * Start the copy's stage: the Proxmox task to wait for, or null when it is done.
     */
    private function begin(TemplateCopy $copy, ProxmoxClient $client): ?Upid
    {
        $source = $copy->sourceNode->name;
        $target = $copy->targetNode->name;

        return match ($copy->stage) {
            // A full clone on the template's own node, into the panel's resource pool.
            'clone' => $client->cluster()->isVmidFree($copy->vmid)
                ? $client->qemu($source)->clone($copy->source_vmid, $copy->vmid, (string) ($copy->name ?: "template-{$copy->source_vmid}"), null, $copy->cluster->resource_pool)
                : throw new RuntimeException("VMID {$copy->vmid} is no longer free on the cluster. Copy the template again."),
            // Stopped, so offline: its disks are copied to the target node's storage.
            'migrate' => $client->qemu($source)->migrate(
                $copy->vmid,
                $target,
                online: false,
                targetStorage: $copy->target_storage,
                bwlimitKib: ($limit = PanelSettings::get('move_bwlimit_kib')) === null ? null : (int) $limit,
            ),
            'convert' => $client->qemu($target)->convertToTemplate($copy->vmid),
            'record' => $this->record($copy),
            default => throw new \LogicException("Unknown template copy stage {$copy->stage}."),
        };
    }

    private function next(TemplateCopy $copy): void
    {
        $index = array_search($copy->stage, self::STAGES, true);
        $stage = self::STAGES[$index + 1] ?? null;

        $copy->forceFill(['stage' => $stage, 'upid' => null])->save();
    }

    /**
     * The new template, serving the OS templates of its source; the sync would find it too.
     */
    private function record(TemplateCopy $copy): null
    {
        DB::transaction(function () use ($copy) {
            $template = ProxmoxTemplate::query()->where('cluster_id', $copy->cluster_id)->where('vmid', $copy->vmid)->first() ?? new ProxmoxTemplate;
            $template->forceFill([
                'cluster_id' => $copy->cluster_id,
                'vmid' => $copy->vmid,
                'node_id' => $copy->target_node_id,
                'name' => $copy->name,
                // The offline migration put every disk there; unknown storages would count as shared.
                'disk_storages' => [$copy->target_storage],
            ])->save();

            $osTemplates = $copy->sourceTemplate?->osTemplates()->pluck('os_templates.id')->all() ?? [];
            $template->osTemplates()->syncWithoutDetaching($osTemplates);

            $copy->forceFill([
                'status' => TemplateCopyStatus::Succeeded,
                'finished_at' => now(),
            ])->save();
        });

        app(OperationErrors::class)->templateCopied($copy);

        return null;
    }

    /**
     * Fail the copy and delete the half-made VM, which is the panel's own
     * (never a template yet, or the source would be at risk). The copy stays
     * busy until the cleanup has ended, so its VMID is held against new
     * servers until then (TemplateCopy::heldVmids()).
     */
    public function fail(TemplateCopy $copy, string $error): void
    {
        $lock = Cache::lock("template-copy:{$copy->id}", 960);

        if (! $lock->get()) {
            return;
        }

        try {
            $copy->refresh();

            if ($copy->status->isBusy()) {
                $this->failLocked($copy, $error);
            }
        } finally {
            $lock->release();
        }
    }

    public function abandon(TemplateCopy $copy, User $admin, ?string $ip): void
    {
        $lock = Cache::lock("template-copy:{$copy->id}", 960);

        if (! $lock->get()) {
            throw new ProvisioningException('The template copy is being checked. Try again shortly.');
        }

        try {
            $copy->refresh();

            if (! $copy->status->isBusy() || $copy->deadline_at === null || ! $copy->deadline_at->isPast()) {
                throw new ProvisioningException('Only an expired unfinished template copy can be abandoned.');
            }

            DB::transaction(function () use ($copy, $admin, $ip): void {
                $copy->forceFill(['abandon_requested_at' => now()])->save();
                AuditLog::record('template.copy_abandon_requested', $admin, $copy, ['vmid' => $copy->vmid], $ip);
            });
        } finally {
            $lock->release();
        }

        CopyTemplate::dispatch($copy->id);
    }

    private function failLocked(TemplateCopy $copy, string $error): void
    {
        $copy->forceFill(['error' => mb_substr($error, 0, 2000)])->save();

        $this->cleanUp($copy);

        $copy->forceFill([
            'status' => TemplateCopyStatus::Failed,
            'upid' => null,
            'finished_at' => now(),
        ])->save();

        // An administrator who gave a copy up knows about it.
        if ($copy->abandon_requested_at === null) {
            app(OperationErrors::class)->templateCopyFailed($copy, $error);
        }
    }

    /**
     * Stop the copy's running Proxmox task (a copy past its deadline) and
     * delete its VM. Waits at most three times CLEANUP_SECONDS
     * (CopyTemplate::$timeout covers it).
     */
    private function cleanUp(TemplateCopy $copy): void
    {
        if ($copy->stage === 'record' || $copy->vmid === $copy->source_vmid) {
            return;
        }

        // The clone was never started: a VM with this VMID is someone else's
        // (Proxmox refused the clone because the VMID was taken).
        if ($copy->stage === 'clone' && $copy->upid === null) {
            return;
        }

        try {
            $client = $this->clients->forCluster($copy->cluster);

            if ($copy->upid !== null) {
                $upid = Upid::parse($copy->upid);

                // It holds the VM's lock, and would go on copying the disks.
                if ($client->tasks()->status($upid)['running']) {
                    $client->tasks()->stop($upid);

                    // Waited for by its UPID: a clone's task belongs to the source
                    // VMID, so waiting for tasks of the copy's VMID would return at
                    // once while the clone still holds the lock. A stopped task ends
                    // with an error; it is over unless it still runs.
                    try {
                        $client->taskWaiter()->wait($upid, timeoutSeconds: self::CLEANUP_SECONDS);
                    } catch (ProxmoxTaskFailed $e) {
                        if ($client->tasks()->status($upid)['running']) {
                            throw $e;
                        }
                    }
                }
            }

            $name = (string) ($copy->name ?: "template-{$copy->source_vmid}");

            foreach ([$copy->targetNode->name, $copy->sourceNode->name] as $node) {
                $qemu = $client->qemu($node);
                $config = $qemu->config($copy->vmid);

                // Only the copy this run cloned: named after the template, not a template.
                // Never a server's VM that happens to have the same name.
                $notes = is_string($config['description'] ?? null) ? $config['description'] : '';

                if ($config !== null && ($config['template'] ?? 0) != 1 && ($config['name'] ?? null) === $name && preg_match('/(?:Managed by Proxmotion\. Server|Proxmotion server) /i', $notes) !== 1) {
                    // A stopped clone leaves its lock behind, which only root may remove.
                    if (($config['lock'] ?? null) === 'clone') {
                        $copy->forceFill(['error' => mb_substr("{$copy->error} Proxmox left VM {$copy->vmid} locked on {$node}: delete it there with qm unlock {$copy->vmid} and qm destroy {$copy->vmid}.", 0, 2000)])->save();

                        return;
                    }

                    $client->taskWaiter()->waitForVm($node, $copy->vmid, timeoutSeconds: self::CLEANUP_SECONDS);
                    $client->taskWaiter()->wait($qemu->destroy($copy->vmid), timeoutSeconds: self::CLEANUP_SECONDS);

                    return;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Could not delete the VM of a failed template copy.', ['copy' => $copy->uuid, 'vmid' => $copy->vmid, 'error' => $e->getMessage()]);
        }
    }
}
