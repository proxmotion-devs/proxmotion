<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Backups\BackupJobCollector;
use App\Domain\Errors\ErrorCatalog;
use App\Domain\Extensions\DeviceStorages;
use App\Enums\NotificationEvent;
use App\Enums\Permission;
use App\Enums\StorageHealth;
use App\Enums\UsageAction;
use App\Enums\UsageKind;
use App\Models\AppInstallation;
use App\Models\AppRun;
use App\Models\BackupJob;
use App\Models\Cluster;
use App\Models\ErrorGroup;
use App\Models\ExtensionDevice;
use App\Models\MaintenanceWindow;
use App\Models\PanelBackup;
use App\Models\Task;
use App\Models\UsageViolation;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Notifications\AdminAlert;
use App\Support\Time\PanelTime;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails administrators about events (docs/adr/0044): each administrator gets
 * the events they chose, the further recipients of Panel settings get all of
 * them. No mail is sent while email notifications are off. Telegram,
 * Discord and the webhook get the events chosen for them (docs/adr/0082).
 * All are kept on the Notifications page (docs/adr/0096). A notification
 * problem never changes the outcome of the operation that caused it.
 */
final class AdminNotifier
{
    /** Errors in mails are shortened to this many characters. */
    private const int ERROR_LENGTH = 500;

    public function __construct(private readonly Notices $notices) {}

    public function taskFailed(Task $task): void
    {
        $this->send(NotificationEvent::TaskFailed, $task->server, Permission::ServersView, function () use ($task) {
            $server = $task->server;
            $replace = ['type' => $task->type->value, 'server' => $server->vmName()];

            return new AdminAlert(
                NotificationEvent::TaskFailed,
                'Task ":type" failed on :server',
                $replace,
                [
                    ['The task ":type" of server :server failed.', $replace],
                    ['Error: :error', ['error' => self::error($task->error)]],
                ],
                route('admin.servers.show', $server),
            );
        });
    }

    /**
     * A backup of a server's schedule failed (docs/adr/0051 §6); nobody
     * started it, so nobody saw it fail. Its own event instead of
     * task_failed.
     */
    public function backupFailed(Task $task): void
    {
        $this->send(NotificationEvent::BackupFailed, $task->server, Permission::ServersView, function () use ($task) {
            $server = $task->server;
            $replace = ['server' => $server->vmName()];

            return new AdminAlert(
                NotificationEvent::BackupFailed,
                'Scheduled backup of :server failed',
                $replace,
                [
                    ['The scheduled backup of server :server failed. The next one is taken in the next backup window.', $replace],
                    ['Error: :error', ['error' => self::error($task->error)]],
                ],
                route('admin.servers.show', $server),
            );
        });
    }

    /**
     * A scheduled backup succeeded, but older ones could not be deleted, so
     * the server has more backups than slots (docs/adr/0051 §6). Each later
     * scheduled backup would add one more; manual backups are refused
     * meanwhile. Once per server per throttle window.
     *
     * @param  list<string>  $errors
     */
    public function backupsOverSlots(Task $task, int $excess, array $errors): void
    {
        $this->send(NotificationEvent::BackupFailed, $task->server, Permission::ServersView, function () use ($task, $excess, $errors) {
            $server = $task->server;
            $replace = ['server' => $server->vmName()];

            return new AdminAlert(
                NotificationEvent::BackupFailed,
                'Old backups of :server could not be deleted',
                $replace,
                [
                    ['Server :server has :count more backups than it may have: older scheduled backups could not be deleted. Delete them by hand, or check their backup storage.', [...$replace, 'count' => (string) $excess]],
                    ...($errors === [] ? [] : [['Error: :error', ['error' => self::error(implode(' ', $errors))]]]),
                ],
                route('admin.servers.show', $server),
            );
        }, throttle: "over-slots:{$task->server_id}");
    }

    /**
     * An installation attempt failed. Trials of drafts (docs/adr/0018 §7) are not reported.
     */
    public function appInstallFailed(AppInstallation $installation): void
    {
        $this->send(NotificationEvent::AppFailed, $installation->server, Permission::ServersView, function () use ($installation) {
            if ($installation->is_trial) {
                return null;
            }

            $server = $installation->server;
            $replace = ['app' => $installation->recipe->name, 'server' => $server->vmName()];

            return new AdminAlert(
                NotificationEvent::AppFailed,
                'Installing :app failed on :server',
                $replace,
                [
                    ['Installing the app :app on server :server failed.', $replace],
                    ['Error: :error', ['error' => self::error($installation->error)]],
                ],
                route('admin.servers.show', $server),
            );
        });
    }

    /**
     * An uninstall, upgrade or action failed.
     */
    public function appRunFailed(AppRun $run): void
    {
        $this->send(NotificationEvent::AppFailed, $run->installation->server, Permission::ServersView, function () use ($run) {
            $installation = $run->installation;

            if ($installation->is_trial) {
                return null;
            }

            $server = $installation->server;
            $replace = ['kind' => $run->kind->value, 'app' => $installation->recipe->name, 'server' => $server->vmName()];

            return new AdminAlert(
                NotificationEvent::AppFailed,
                'App script ":kind" of :app failed on :server',
                $replace,
                [
                    ['The ":kind" run of the app :app on server :server failed.', $replace],
                    ['Error: :error', ['error' => self::error($run->error)]],
                ],
                route('admin.servers.show', $server),
            );
        });
    }

    public function usageExceeded(UsageViolation $violation): void
    {
        $this->send(NotificationEvent::UsageExceeded, $violation->server, Permission::ServersView, function () use ($violation) {
            $server = $violation->server;
            // Traffic is counted in bytes; mails show decimal GB like the billing modules.
            $traffic = $violation->kind === UsageKind::Traffic;
            $divisor = $traffic ? 1_000_000_000 : 1;

            return new AdminAlert(
                NotificationEvent::UsageExceeded,
                ':server is over its :kind',
                ['server' => $server->vmName(), 'kind' => $violation->kind->label()],
                [
                    ['Server :server went over its :kind: :value of :threshold :unit.', [
                        'server' => $server->vmName(),
                        'kind' => $violation->kind->label(),
                        'value' => self::number($violation->value / $divisor),
                        'threshold' => self::number($violation->threshold / $divisor),
                        'unit' => $traffic ? 'GB' : $violation->kind->unit(),
                    ]],
                    [match ($violation->action) {
                        UsageAction::None => 'The panel only recorded it.',
                        UsageAction::Stop => 'The panel stops the server.',
                        UsageAction::Throttle => 'The panel lowers its port speed.',
                        UsageAction::Suspend => 'The panel suspends the server.',
                    }],
                ],
                route('admin.servers.show', $server),
            );
        });
    }

    /**
     * A sync found drift that was not open before: one mail per cluster per throttle window.
     */
    public function driftDetected(Cluster $cluster, int $count): void
    {
        $this->send(NotificationEvent::DriftDetected, $cluster, Permission::DriftView, fn () => new AdminAlert(
            NotificationEvent::DriftDetected,
            'Drift found on cluster :cluster',
            ['cluster' => $cluster->name],
            [['The last sync of cluster :cluster found :count new differences between the panel and Proxmox. Nothing was changed; review them in the drift report.', ['cluster' => $cluster->name, 'count' => $count]]],
            route('admin.drifts.index'),
        ), "cluster:{$cluster->id}");
    }

    /**
     * A sync failed after the previous one succeeded.
     */
    public function clusterUnreachable(Cluster $cluster, string $error): void
    {
        $this->send(NotificationEvent::ClusterUnreachable, $cluster, Permission::ClustersView, fn () => new AdminAlert(
            NotificationEvent::ClusterUnreachable,
            'Cluster :cluster cannot be reached',
            ['cluster' => $cluster->name],
            [
                ['The panel could not sync cluster :cluster. New servers are not placed on it until a sync succeeds again.', ['cluster' => $cluster->name]],
                ['Error: :error', ['error' => self::error($error)]],
            ],
            route('admin.clusters.show', $cluster),
        ), "cluster:{$cluster->id}");
    }

    /**
     * Storages or disks of a cluster got worse at its last sync (docs/adr/0047).
     * Not throttled: only a change for the worse is mailed, so a mail dropped by a
     * throttle would never come again.
     *
     * @param  list<array{0: string, 1?: array<string, string|int>}>  $lines  what got worse, as paragraphs
     */
    public function storageUnhealthy(Cluster $cluster, array $lines, ?StorageHealth $networkOutage = null): void
    {
        $this->send(NotificationEvent::StorageUnhealthy, $cluster, Permission::NodesView, fn () => new AdminAlert(
            NotificationEvent::StorageUnhealthy,
            'Storage problem on cluster :cluster',
            ['cluster' => $cluster->name],
            [
                ['The last sync of cluster :cluster found storages or disks in worse health than before.', ['cluster' => $cluster->name]],
                ...$lines,
            ],
            $networkOutage !== null ? route('admin.network-storages.index', ['cluster' => $cluster->uuid]) : route('admin.clusters.show', $cluster),
        ), key: "cluster:{$cluster->id}", severity: $networkOutage?->value);
    }

    /** A backup or replication job of Proxmox failed, is overdue or left no archives (docs/adr/0111 §5). */
    public function backupJobUnhealthy(BackupJob $job): void
    {
        $this->send(NotificationEvent::BackupJobUnhealthy, $job->node ?? $job->cluster, Permission::NodesView, fn () => new AdminAlert(
            NotificationEvent::BackupJobUnhealthy,
            $job->kind === BackupJob::REPLICATION ? 'Problem with replication job :job' : 'Problem with backup job :job',
            ['job' => $job->label()],
            [
                ['Cluster: :cluster', ['cluster' => $job->cluster->name]],
                ...array_map(fn (array $problem): array => [$problem['message'], $problem['replace']], $job->health_problems ?? []),
                ...($job->last_error === null ? [] : [['Error: :error', ['error' => self::error($job->last_error)]]]),
            ],
            route('admin.backup-jobs.index', ['kind' => $job->kind, 'state' => 'attention']),
        ), key: BackupJobCollector::key($job), severity: $job->health === StorageHealth::Critical ? 'critical' : 'warning');
    }

    /** @param list<string> $parts */
    public function deviceUnhealthy(ExtensionDevice $device, string $key, string $severity, array $parts, bool $unreadable): void
    {
        $replace = ['device' => $device->name];
        $lines = [];
        if ($device->node !== null) {
            $lines[] = ['Node: :node', ['node' => $device->node->name]];
        } elseif ($device->location !== null) {
            $lines[] = ['Location: :location', ['location' => $device->location->name]];
        }
        if ($device->responsible !== null) {
            $lines[] = ['Responsible: :name', ['name' => $device->responsible->name]];
        }
        if ($unreadable) {
            $lines[] = ['The last three attempts to read this device failed.'];
        } else {
            $lines[] = ['Health: :health', ['health' => $severity === 'critical' ? 'Critical' : 'Warning']];
            foreach ($parts as $part) {
                $lines[] = ['Affected part: :part', ['part' => $part]];
            }
        }

        // What the trouble may reach; the alert goes out without it when it cannot be read.
        array_push($lines, ...rescue(fn (): array => DeviceStorages::lines($device), []));

        // DeviceAlerts owns the retry transaction. A failed raise must roll it back.
        $alert = new AdminAlert(NotificationEvent::DeviceUnhealthy,
            $unreadable ? 'Cannot read device :device' : 'Device :device reported a problem',
            $replace, $lines, route('admin.extensions.devices.show', [$device->extension, $device]));
        $this->notices->raise($alert, NotificationEvent::DeviceUnhealthy, $device, Permission::ExtensionsView, null, $key, false, $severity);
    }

    public function maintenanceStarted(MaintenanceWindow $window): void
    {
        $this->maintenance($window, 'Maintenance of node :node has begun', [
            ['No new server is placed on node :node until the maintenance ends.', ['node' => $window->node->name]],
            ['Planned end: :time', ['time' => PanelTime::local($window->ends_at)->format('Y-m-d H:i T')]],
        ]);
    }

    /** It should be over by now: somebody has to look (docs/adr/0100). */
    public function maintenanceOverdue(MaintenanceWindow $window): void
    {
        $this->maintenance($window, 'Maintenance of node :node did not end in time', [
            ['The planned time is over and node :node still takes no new servers. Look at the checks and end the maintenance.', ['node' => $window->node->name]],
        ]);
    }

    public function maintenanceFinished(MaintenanceWindow $window, int $failedChecks): void
    {
        $this->maintenance($window, 'Maintenance of node :node has ended', [
            $window->was_maintenance
                ? ['Node :node was in maintenance before and stays so.', ['node' => $window->node->name]]
                : ['Node :node takes new servers again.', ['node' => $window->node->name]],
            ...($failedChecks > 0 ? [['It was ended although :count checks failed.', ['count' => $failedChecks]]] : []),
        ]);
    }

    public function maintenanceMissed(MaintenanceWindow $window): void
    {
        $this->maintenance($window, 'Maintenance of node :node did not begin', [[$window->note['key'] ?? 'unknown']]);
    }

    /** @param list<array{0: string, 1?: array<string, string|int>}> $lines */
    private function maintenance(MaintenanceWindow $window, string $subject, array $lines): void
    {
        $this->send(NotificationEvent::NodeMaintenance, $window->node, Permission::NodesView, fn () => new AdminAlert(
            NotificationEvent::NodeMaintenance,
            $subject,
            ['node' => $window->node->name],
            $lines,
            route('admin.maintenance-windows.index', ['node' => $window->node->uuid]),
        ));
    }

    /**
     * A delivery gave up after its last attempt: one mail per endpoint per throttle window.
     */
    public function webhookFailed(WebhookDelivery $delivery): void
    {
        $this->send(NotificationEvent::WebhookFailed, null, Permission::BillingView, function () use ($delivery) {
            $billingSystem = $delivery->endpoint->billingSystem->name;

            return new AdminAlert(
                NotificationEvent::WebhookFailed,
                'A webhook to :billing_system was not delivered',
                ['billing_system' => $billingSystem],
                [
                    ['The event :event could not be delivered to the webhook endpoint of :billing_system after :attempts attempts.', [
                        'event' => $delivery->event,
                        'billing_system' => $billingSystem,
                        'attempts' => $delivery->attempts,
                    ]],
                    ['Error: :error', ['error' => self::error($delivery->error)]],
                ],
                route('admin.billing-systems.index'),
            );
        }, "endpoint:{$delivery->webhook_endpoint_id}");
    }

    /**
     * A serious error of the error center that no other event reports
     * (docs/adr/0073 §5). It names neither the record nor the message: the
     * extra recipients have no permissions to check.
     */
    public function errorRecorded(ErrorGroup $group): void
    {
        $this->send(NotificationEvent::ErrorRecorded, $group, Permission::ErrorsView, function () use ($group) {
            $entry = ErrorCatalog::entry($group->errorCode());

            // Texts whose placeholders would name a record are left to the page.
            return new AdminAlert(
                NotificationEvent::ErrorRecorded,
                'An error was recorded: :code',
                ['code' => $group->code],
                [
                    ...(str_contains($entry['title'], ':') ? [] : [[$entry['title'], []]]),
                    ['Open the error center to see what is affected and how to fix it.', []],
                ],
                route('admin.errors.show', $group),
            );
        }, "error:{$group->uuid}", Permission::from($group->permission));
    }

    /**
     * One mail about everything a check found for the first time.
     *
     * @param  non-empty-list<array{id: string, packages: list<array{name: string, version: string}>}>  $findings
     */
    public function componentVulnerabilities(array $findings): void
    {
        $this->send(NotificationEvent::ComponentVulnerability, null, Permission::UpdatesManage, fn () => new AdminAlert(
            NotificationEvent::ComponentVulnerability,
            'Known vulnerabilities in panel components: :count',
            ['count' => count($findings)],
            [
                ...array_map(fn (array $finding): array => [':package: :id', [
                    'package' => implode(', ', array_map(fn (array $package): string => $package['name'].' '.$package['version'], $finding['packages'])),
                    'id' => $finding['id'],
                ]], array_slice($findings, 0, 20)),
                ['Review the affected packages and available fixes on Updates.'],
            ],
            route('admin.updates.index'),
        ), key: 'packages');
    }

    /**
     * Notices about the software the panel runs on, seen for the first time (docs/adr/0095).
     *
     * @param  non-empty-list<array{key: string, name: string, detail: string|null, critical: bool}>  $notices
     */
    public function hostAdvisories(array $notices): void
    {
        $this->send(NotificationEvent::ComponentVulnerability, null, Permission::UpdatesManage, fn () => new AdminAlert(
            NotificationEvent::ComponentVulnerability,
            'Security notices about the host software: :count',
            ['count' => count($notices)],
            [
                ...array_map(fn (array $notice): array => [':name: :detail', ['name' => $notice['name'], 'detail' => $notice['detail'] ?? '']], array_slice($notices, 0, 20)),
                ['Review the affected software and the vendors\' guidance on Updates.'],
            ],
            route('admin.updates.index'),
        ), key: 'host');
    }

    public function panelUpdate(string $version): void
    {
        $this->send(NotificationEvent::PanelUpdate, null, Permission::UpdatesManage, fn () => new AdminAlert(
            NotificationEvent::PanelUpdate,
            'Panel version :version is available',
            ['version' => $version],
            [['Review the release notes and upgrade instructions on the Updates page.']],
            route('admin.updates.index'),
        ), "version:{$version}");
    }

    /**
     * A scheduled or pre-update backup of the panel itself failed
     * (docs/adr/0068 §5). The archive is never attached.
     */
    public function panelBackupFailed(PanelBackup $backup): void
    {
        $this->send(NotificationEvent::PanelBackupFailed, null, Permission::PanelBackupsView, fn () => new AdminAlert(
            NotificationEvent::PanelBackupFailed,
            'A panel backup failed',
            [],
            [
                [$backup->kind === 'pre_update'
                    ? 'The backup taken before an upgrade failed, so the upgrade did not run. The panel stays in maintenance mode until it is fixed.'
                    : 'The scheduled backup of the panel failed. The previous backups are kept.'],
                ['Error: :error', ['error' => self::error(__($backup->error['key'] ?? '', $backup->error['replace'] ?? []))]],
            ],
            route('admin.panel-backups.index'),
        ), "panel-backup:{$backup->kind}");
    }

    public function adminCreated(User $user, User $by): void
    {
        $this->send(NotificationEvent::AdminCreated, null, Permission::UsersView, fn () => new AdminAlert(
            NotificationEvent::AdminCreated,
            'New administrator :email',
            ['email' => $user->email],
            [['The administrator :by created an administrator account for :name (:email).', ['by' => $by->name, 'name' => $user->name, 'email' => $user->email]]],
            route('admin.users.index'),
        ));
    }

    /**
     * A test mail through the configured mailer, also while notifications are off.
     */
    public function test(User $user): void
    {
        $user->notify(new AdminAlert(
            null,
            'Test email',
            [],
            [['This is a test email from the panel. If you can read it, the mail server is set up correctly.']],
            route('admin.settings.edit', 'notifications'),
        ));
    }

    /** A state is over (docs/adr/0096 §3): the cluster answers again, the webhook arrives. */
    public function recovered(NotificationEvent $event, ?string $key = null): void
    {
        try {
            $this->notices->recovered($event, $key);
        } catch (Throwable $e) {
            if ($event === NotificationEvent::DeviceUnhealthy) {
                throw $e; // DeviceAlerts retries it with the pending transition.
            }
            // The backup before an upgrade runs before the migration that brings the table.
            if (Schema::hasTable('notices')) {
                report($e);
            }
        }
    }

    /**
     * @param  Closure(): (AdminAlert|null)  $alert  null to send none
     * @param  Model|null  $about  the record it is about: only administrators who have it in scope get it (docs/adr/0067 §2.8)
     * @param  Permission  $needs  the permission to see what it is about
     * @param  string|null  $throttle  events with the same key are sent once per throttle window
     * @param  Permission|null  $also  a second permission they need
     * @param  string|null  $key  like $throttle, for events that are always news
     */
    private function send(NotificationEvent $event, ?Model $about, Permission $needs, Closure $alert, ?string $throttle = null, ?Permission $also = null, ?string $key = null, ?string $severity = null): void
    {
        try {
            $notification = $alert();

            if ($notification !== null) {
                $this->notices->raise($notification, $event, $about, $needs, $also, $throttle ?? $key, $throttle !== null, $severity);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function error(?string $error): string
    {
        return Str::limit($error ?? 'unknown', self::ERROR_LENGTH);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
