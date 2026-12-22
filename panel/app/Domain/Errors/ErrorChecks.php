<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Enums\Permission;
use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Jobs\SyncCluster;
use App\Models\Cluster;
use App\Models\ErrorGroup;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;

/**
 * "Check now" (docs/adr/0073 §2): looks whether an error is still there where
 * the panel can tell without repeating what failed, and says for every error
 * what closes it. Nothing here closes an error by itself: that is up to the
 * check.
 */
final readonly class ErrorChecks
{
    public function __construct(private HealthErrors $health, private TaskRunner $tasks) {}

    /**
     * Whether this administrator can have it checked now.
     */
    public function available(ErrorGroup $group, User $admin): bool
    {
        if ($group->recovered_at !== null || ! $this->permitted($group, $admin)) {
            return false;
        }

        return match ($group->source) {
            'verification' => $this->server($group)?->status === ServerStatus::Active,
            'sync' => $this->cluster($group) !== null,
            default => true,
        };
    }

    /**
     * Whether errors like this one can be checked, and by this administrator.
     */
    public function permitted(ErrorGroup $group, User $admin): bool
    {
        return match ($group->source) {
            'health', 'panel' => HealthErrors::checks($group) !== null && $admin->hasPermission(Permission::SystemHealthView),
            'verification' => $admin->hasPermission(Permission::ServersVerify),
            'sync' => $admin->hasPermission(Permission::ClustersSync),
            default => false,
        };
    }

    /**
     * @return array{'success'|'info'|'error', string} the kind and text of the message to show
     *
     * @throws ProvisioningException when the server cannot be checked now
     */
    public function run(ErrorGroup $group, User $admin): array
    {
        if ($group->source === 'verification' && ($server = $this->server($group)) !== null) {
            $this->tasks->start($server, TaskType::Verify, $admin, allowedFrom: [ServerStatus::Active]);

            return ['info', 'Checking the server…'];
        }

        if ($group->source === 'sync' && ($cluster = $this->cluster($group)) !== null) {
            SyncCluster::dispatch($cluster);

            return ['info', 'Sync started.'];
        }

        $status = $this->health->check($group);

        return match (true) {
            $group->refresh()->recovered_at !== null => ['success', 'The check passed: this error is solved.'],
            in_array($status, ['critical', 'warning'], true) => ['error', 'The check still fails: this error is not solved.'],
            default => ['error', 'The check could not tell whether this error is solved.'],
        };
    }

    /**
     * What closes an open error, as an English key.
     */
    public static function closes(ErrorGroup $group): string
    {
        return match (true) {
            $group->source === 'health' => 'It closes by itself once its check on System health passes. The panel checks every five minutes.',
            HealthErrors::checks($group) !== null => 'It closes by itself once the service has answered for ten minutes. The panel checks every five minutes.',
            in_array($group->source, ErrorRecorder::WITHOUT_SUCCESS, true) => 'Nothing reports a success here. When it does not happen again for 36 hours, it moves to the past problems as not seen again.',
            $group->source === 'verification' => 'It closes by itself once this check passes inside the server: with Check again on the server page or after a reinstall.',
            $group->source === 'sync' => 'It closes by itself once the cluster is synced again. The panel tries every five minutes.',
            $group->source === 'command' => 'It closes by itself once this command runs without an error.',
            default => 'It closes by itself once the same operation succeeds.',
        };
    }

    private function server(ErrorGroup $group): ?Server
    {
        return Server::query()->inScope()->where('uuid', $group->subject_uuid)->first();
    }

    private function cluster(ErrorGroup $group): ?Cluster
    {
        return Cluster::query()->inScope()->where('uuid', $group->subject_uuid)->first();
    }
}
