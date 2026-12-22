<?php

declare(strict_types=1);

namespace App\Domain\Errors;

use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Models\Cluster;
use App\Models\HostUpgrade;
use App\Models\IpPool;
use App\Models\Location;
use App\Models\PanelBackup;
use App\Models\ProvisioningBatch;
use App\Models\ProvisioningBatchItem;
use App\Models\Server;
use App\Models\Task;
use App\Models\TemplateCopy;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Throwable;

/**
 * The adapters of the panel's own operations (docs/adr/0073 §1): what the
 * code that settles a failure calls, one line each. Like the recorder,
 * nothing here throws into the operation.
 */
final readonly class OperationErrors
{
    public function __construct(private ErrorRecorder $errors) {}

    /**
     * A server task that ended as failed.
     */
    public function taskFailed(Task $task, string $message, ?Throwable $cause = null): void
    {
        $this->errors->capture(function () use ($task, $message, $cause): ErrorEvent {
            $step = self::stoppedAt($task);
            $code = ($cause === null ? null : ExceptionCodes::for($cause)) ?? ExceptionCodes::forMessage($message) ?? ErrorCode::PipelineStageFailed;

            // The task only says "Unexpected error": what it was belongs here.
            if ($cause !== null && str_starts_with($message, 'Unexpected error')) {
                $message .= "\n".ExceptionCodes::origin($cause).': '.ExceptionCodes::message($cause);
            }

            return ErrorEvent::make($code, 'task', $task->type->value, $task->server, $message,
                ['operation' => str_replace('_', ' ', $task->type->value), 'step' => str_replace('_', ' ', $step ?? '')],
                discriminator: (string) $step,
                key: "task:{$task->uuid}:{$task->dispatch}:".$task->finished_at?->getTimestamp(),
                task: $task);
        }, $cause);
    }

    public function taskSucceeded(Task $task): void
    {
        $this->errors->recover('task', $task->type->value, $task->server);
    }

    /**
     * What the checks from inside found (ServerVerifier).
     *
     * @param  list<array{key: string, status: string, params: array<string, string>, detail: string|null}>  $checks
     */
    public function verified(Server $server, array $checks): void
    {
        $states = [];

        foreach ($checks as $check) {
            $operation = self::checkOperation($check);
            // Two checks of one kind: a failed one decides.
            $states[$operation] = in_array('failed', [$check['status'], $states[$operation] ?? null], true) ? 'failed' : $check['status'];

            if ($check['status'] === 'failed') {
                $this->errors->capture(fn (): ErrorEvent => self::checkEvent($server, $check, $operation));
            }
        }

        foreach ($states as $operation => $status) {
            if (! in_array($status, ['failed', 'skipped'], true)) {
                $this->errors->recover('verification', $operation, $server);
            }
        }
    }

    /**
     * A guest script that left a note instead of failing its task. Its
     * output stays in the script's log: it may hold anything.
     */
    public function guestScriptFailed(Task $task, string $script, Throwable $cause): void
    {
        $this->errors->capture(function () use ($task, $script, $cause): ErrorEvent {
            $known = ExceptionCodes::for($cause);

            return ErrorEvent::make($known ?? ErrorCode::GuestScriptFailed, 'script', $script, $task->server,
                $known === null ? null : ExceptionCodes::message($cause),
                ['script' => str_replace('_', ' ', $script)], task: $task);
        }, $cause);
    }

    public function guestScriptSucceeded(Task $task, string $script): void
    {
        $this->errors->recover('script', $script, $task->server);
    }

    public function appInstallFailed(AppInstallation $installation, string $message, ?string $step, ?Throwable $cause = null): void
    {
        $this->errors->capture(fn (): ?ErrorEvent => $installation->is_trial ? null : ErrorEvent::make(
            ($cause === null ? null : ExceptionCodes::for($cause)) ?? ErrorCode::AppInstallFailed, 'app', $installation->recipe->slug, $installation->server, $message,
            ['app' => $installation->recipe->name, 'step' => $step],
            key: "app:{$installation->uuid}:{$installation->attempts}:".$installation->finished_at?->getTimestamp(),
        ), $cause);
    }

    public function appInstalled(AppInstallation $installation): void
    {
        $this->errors->recover('app', $installation->recipe->slug, $installation->server);
    }

    public function appRunFailed(AppRun $run, string $message, ?string $step): void
    {
        $this->errors->capture(fn (): ?ErrorEvent => $run->installation->is_trial ? null : ErrorEvent::make(
            ErrorCode::AppRunFailed, 'app_run', $run->installation->recipe->slug.':'.$run->kind->value, $run->installation->server, $message,
            ['app' => $run->installation->recipe->name, 'step' => $step],
            key: "run:{$run->uuid}",
        ));
    }

    public function appRunSucceeded(AppRun $run): void
    {
        $this->errors->recover('app_run', $run->installation->recipe->slug.':'.$run->kind->value, $run->installation->server);
    }

    public function clusterUnreachable(Cluster $cluster, Throwable $cause): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ExceptionCodes::for($cause) ?? ErrorCode::ProxmoxRequestFailed, 'sync', 'cluster', $cluster, ExceptionCodes::message($cause), condition: true,
        ), $cause);
    }

    public function clusterSynced(Cluster $cluster): void
    {
        $this->errors->recover('sync', 'cluster', $cluster);
    }

    public function templateCopyFailed(TemplateCopy $copy, string $message): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ExceptionCodes::forMessage($message) ?? ErrorCode::TemplateCopyFailed, 'template_copy', $copy->stage, $copy->targetNode, $message, key: "copy:{$copy->uuid}",
        ));
    }

    public function serverOrderFailed(ProvisioningBatchItem $item, string $message, ?Throwable $cause = null): void
    {
        $this->errors->capture(function () use ($item, $message): ErrorEvent {
            $batch = ProvisioningBatch::query()->find($item->provisioning_batch_id);
            $location = Location::query()->where('uuid', $batch->configuration['location'] ?? null)->first();

            return ErrorEvent::make(ErrorCode::ServerOrderFailed, 'bulk_order', null, $location, $message, key: "order:{$item->id}:{$item->attempts}");
        }, $cause);
    }

    /**
     * The endpoint's own secret and body stay out: only what happened and the status.
     */
    public function webhookFailed(WebhookDelivery $delivery, WebhookEndpoint $endpoint, string $message): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::WebhookDeliveryFailed, 'webhook', 'delivery', $endpoint, $message,
            ['event' => $delivery->event, 'attempt' => $delivery->attempts, 'status' => $delivery->response_status],
            key: "webhook:{$delivery->uuid}:{$delivery->attempts}",
        ));
    }

    public function webhookDelivered(WebhookEndpoint $endpoint): void
    {
        $this->errors->recover('webhook', 'delivery', $endpoint);
    }

    public function dnsFailed(?IpPool $pool, string $address, ?Throwable $cause): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::DnsPublishFailed, 'dns', $address, $pool, $cause === null ? null : ExceptionCodes::message($cause),
            ['pool' => $pool?->name, 'address' => $address],
        ), $cause);
    }

    public function dnsPublished(IpPool $pool, string $address): void
    {
        $this->errors->recover('dns', $address, $pool);
    }

    public function panelBackupFailed(PanelBackup $backup, string $operation, Throwable $cause): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::PanelBackupFailed, 'panel_backup', $operation, null, ExceptionCodes::message($cause), key: "panel-backup:{$backup->uuid}:{$operation}",
        ), $cause);
    }

    public function panelBackupSucceeded(string $operation): void
    {
        $this->errors->recover('panel_backup', $operation);
    }

    public function panelBackupCopyFailed(PanelBackup $backup, string $target, Throwable $cause): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::PanelBackupTargetFailed, 'panel_backup_copy', $target, null, ExceptionCodes::message($cause), ['target' => $target], key: "panel-backup-copy:{$backup->uuid}:{$target}",
        ), $cause);
    }

    public function panelBackupCopied(string $target): void
    {
        $this->errors->recover('panel_backup_copy', $target);
    }

    public function panelUpgradeFailed(string $version, ?string $message, ?HostUpgrade $upgrade = null): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(
            ErrorCode::PanelUpgradeFailed, 'upgrade', $upgrade === null ? 'command' : 'host', null, $message, ['version' => $version],
            key: $upgrade === null ? null : "host-upgrade:{$upgrade->uuid}",
        ));
    }

    public function panelUpgraded(): void
    {
        $this->errors->recover('upgrade', 'command');
        $this->errors->recover('upgrade', 'host');
    }

    public function panelInstallFailed(): void
    {
        $this->errors->capture(fn (): ErrorEvent => ErrorEvent::make(ErrorCode::PanelInstallFailed, 'install', 'command'));
    }

    public function panelInstalled(): void
    {
        $this->errors->recover('install', 'command');
    }

    /**
     * The step a failed task stopped at.
     */
    private static function stoppedAt(Task $task): ?string
    {
        foreach (array_reverse($task->steps) as $step) {
            if (in_array($step['status'], ['failed', 'running'], true)) {
                return $step['key'];
            }
        }

        return $task->stage;
    }

    /**
     * @param  array{key: string, status: string, params: array<string, string>, detail: string|null}  $check
     */
    private static function checkOperation(array $check): string
    {
        return $check['key'] === 'gateway' ? 'gateway '.($check['params']['address'] ?? '') : $check['key'];
    }

    /**
     * @param  array{key: string, status: string, params: array<string, string>, detail: string|null}  $check
     */
    private static function checkEvent(Server $server, array $check, string $operation): ErrorEvent
    {
        $replace = [];

        foreach ($check['params'] as $name => $value) {
            $replace[':'.$name] = $value;
        }

        $message = $check['detail'] === null ? null : strtr($check['detail'], $replace);
        $parameters = ['check' => str_replace('_', ' ', $check['key'])];
        $code = match ($check['key']) {
            'gateway' => ErrorCode::GuestGatewayUnreachable,
            'dns' => ErrorCode::GuestDnsFailed,
            'addresses' => ErrorCode::GuestAddressMissing,
            default => ErrorCode::GuestCheckFailed,
        };

        if ($code === ErrorCode::GuestGatewayUnreachable) {
            $gateway = $check['params']['address'] ?? '';
            // The pool this gateway belongs to: its bridge and VLAN tag are what is usually wrong.
            $pool = $server->ipAddresses()->with('pool')->orderByDesc('is_primary')->get()
                ->map(fn ($address) => $address->pool)->first(fn (IpPool $pool): bool => $pool->gateway === $gateway);
            $bridge = $pool === null ? null : $server->node->bridges()->where('name', $pool->bridge)->first();
            $parameters = [
                'gateway' => $gateway,
                'bridge' => $pool?->bridge,
                'vlan' => $pool?->vlan_tag,
                'vlan_aware' => $bridge === null ? null : ($bridge->is_vlan_aware ? 'yes' : 'no'),
            ];
        }

        return ErrorEvent::make($code, 'verification', $operation, $server, $message, $parameters, condition: true);
    }
}
