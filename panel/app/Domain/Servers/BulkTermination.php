<?php

declare(strict_types=1);

namespace App\Domain\Servers;

use App\Enums\ServerStatus;
use App\Enums\TaskType;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\User;
use App\Provisioning\Exceptions\ProvisioningException;
use App\Provisioning\TaskRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

final readonly class BulkTermination
{
    public function __construct(private TaskRunner $tasks) {}

    /**
     * @param  list<string>  $uuids
     * @return list<array{uuid: string, hostname: string|null, task: string|null, reason: string|null}>
     */
    public function queue(array $uuids, User $admin, ?string $ip): array
    {
        $request = AuditLog::record('server.bulk_termination_requested', $admin, properties: ['servers' => $uuids], ipAddress: $ip);
        $servers = Server::query()->inScope()->whereIn('uuid', $uuids)->get()->keyBy('uuid');
        $results = [];

        foreach ($uuids as $uuid) {
            $server = $servers->get($uuid);
            $task = null;
            $reason = null;

            if ($server === null) {
                $reason = Lang::string('Server not found.');
            } else {
                try {
                    $task = DB::transaction(function () use ($server, $admin, $ip, $request): string {
                        $task = $this->tasks->start($server, TaskType::Terminate, $admin, allowedFrom: ServerStatus::terminatable());
                        AuditLog::record('server.termination_requested', $admin, $server, [
                            'bulk_request_id' => $request->id,
                            'hostname' => $server->hostname,
                            'task' => $task->uuid,
                        ], $ip);

                        return $task->uuid;
                    }, attempts: 3);
                } catch (ProvisioningException $e) {
                    $reason = $e->translatedMessage();
                }
            }

            if ($reason !== null) {
                AuditLog::record('server.termination_skipped', $admin, $server, [
                    'bulk_request_id' => $request->id,
                    'server' => $uuid,
                    'reason' => $reason,
                ], $ip);
            }

            $results[] = ['uuid' => $uuid, 'hostname' => $server?->hostname, 'task' => $task, 'reason' => $reason];
        }

        return $results;
    }
}
