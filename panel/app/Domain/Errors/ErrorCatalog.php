<?php

declare(strict_types=1);

namespace App\Domain\Errors;

/**
 * What each error means and how to fix it (docs/adr/0073 §3): English keys,
 * translated in lang/tr.json (ErrorCatalogTest keeps them in step), with the
 * code's parameters as placeholders. `guide` is a document of this
 * repository, `help` a section of *Admin → Help*.
 */
final class ErrorCatalog
{
    /**
     * @return array{title: string, explanation: string, steps: list<string>, guide: string|null, help: string|null}
     */
    public static function entry(ErrorCode $code): array
    {
        $entry = self::entries()[$code->value];

        return [
            'title' => $entry[0],
            'explanation' => $entry[1],
            'steps' => $entry[2],
            'guide' => $entry[3] ?? null,
            'help' => $entry[4] ?? null,
        ];
    }

    /**
     * Title, explanation, steps, guide and help section by code.
     *
     * @return array<string, array{0: string, 1: string, 2: list<string>, 3?: string|null, 4?: string|null}>
     */
    private static function entries(): array
    {
        return [
            'proxmox_unreachable' => ['Proxmox could not be reached', 'The panel could not connect to the Proxmox API of this cluster.', [
                'Check that the node is running and that port 8006 is open from the panel.',
                'Check the addresses of the cluster on its page.',
                'Start a sync on the cluster page to try the connection again.',
            ], 'docs/guides/real-proxmox-verification.md'],
            'proxmox_access_denied' => ['Proxmox refused the API token', 'Proxmox answered, but the token is not valid or lacks a privilege this operation needs.', [
                'Run the permission check on the cluster page: it lists every missing privilege.',
                'Add the missing privileges to the token\'s role in Proxmox, or save a new token secret on the cluster.',
                'Try the operation again.',
            ], 'docs/guides/real-proxmox-verification.md'],
            'proxmox_tls_failed' => ['The Proxmox certificate was not accepted', 'The panel reached the node but could not verify its TLS certificate.', [
                'Check whether the node\'s certificate was renewed or replaced.',
                'Correct the certificate settings of the cluster on its page, then start a sync.',
            ], 'docs/guides/real-proxmox-verification.md'],
            'proxmox_task_failed' => ['A Proxmox task failed', 'Proxmox started the task but ended it with an error. The message below is Proxmox\'s own.', [
                'Read the message, then open the task\'s log in Proxmox for the details.',
                'Fix what it names and run the operation again.',
            ]],
            'proxmox_request_failed' => ['Proxmox refused a request', 'Proxmox did not accept what the panel asked for. The message below is Proxmox\'s own.', [
                'Read the message: it names the setting or the resource Proxmox refused.',
                'Compare it with the settings of the server, its storage and its network in Proxmox.',
                'Fix the cause and run the operation again.',
            ]],
            'storage_full' => ['A storage has no room left', 'Proxmox could not write to the storage because it is full.', [
                'Check the free space of the storage on the node page.',
                'Remove unused disks, old backups or snapshots, or add space.',
                'Lower the disk over-commit of the node, so new servers go elsewhere.',
            ]],
            'network_bridge_missing' => ['A network bridge is missing on the node', 'The server\'s network card uses a bridge that does not exist on its node.', [
                'Compare the bridge of the IP pool with the bridges of the node on the cluster page.',
                'Create the bridge in Proxmox, or correct the bridge of the IP pool.',
                'Start a sync, then run the operation again.',
            ], 'docs/guides/ip-pools.md'],
            'vm_locked' => ['The VM is locked in Proxmox', 'Another Proxmox operation, such as a backup or a migration, holds the VM.', [
                'Wait until the running task in Proxmox has ended, then try again.',
                'If no task runs any more, a host administrator can remove the lock with qm unlock.',
            ]],
            'foreign_vm' => ['The VM does not belong to this server', 'The VM found under the server\'s ID is not the one the panel created, or it left the resource pool. Nothing was changed.', [
                'Compare the VM ID, its MAC address and its notes with the server page.',
                'Put the VM back into the cluster\'s resource pool if it was taken out.',
                'Open the drift report to see what differs.',
            ]],

            'pipeline_stage_failed' => ['A server operation failed', 'The operation :operation could not finish the step :step.', [
                'Open the server and read the failed task\'s steps.',
                'Fix the cause named in the message below.',
                'Use Retry on the server page, or start the operation again.',
            ], null, 'troubleshooting'],
            'task_deadline_exceeded' => ['A server operation took too long', 'The operation :operation did not finish the step :step before its time limit.', [
                'Check in Proxmox whether the task is still running, and how busy the node and its storage are.',
                'Raise the time limit on Panel settings if operations of this size need longer.',
                'Run the operation again once Proxmox has finished.',
            ], null, 'troubleshooting'],
            'server_order_failed' => ['A server of a bulk order was not created', 'The panel could not reserve a node, a storage or addresses for the server.', [
                'Check the free capacity of the location\'s nodes and the free addresses of its IP pools.',
                'Check that the package and the OS template are still active.',
                'Order the missing servers again.',
            ]],
            'template_copy_failed' => ['A template copy failed', 'The VM template could not be copied to the other node.', [
                'Read the message below, then check the free space and the type of the target storage.',
                'Delete a VM the copy may have left on the source node.',
                'Start the copy again on the cluster page.',
            ], 'docs/guides/os-templates.md'],

            'guest_agent_unavailable' => ['The server\'s guest agent does not answer', 'The panel reaches the inside of a server only through the QEMU guest agent, which did not answer.', [
                'Check that the server is running and has finished starting.',
                'Check inside the server that qemu-guest-agent is installed and running.',
                'If every server of an OS template is affected, add the agent to the template.',
            ], 'docs/guides/os-templates.md'],
            'guest_command_disabled' => ['The guest agent refuses commands', 'The agent answers, but its settings inside the server block the command the panel needs. AlmaLinux, Rocky and RHEL do this by default.', [
                'Allow the command in /etc/sysconfig/qemu-ga inside the server, then restart qemu-guest-agent.',
                'Make the same change in the OS template, so new servers have it.',
            ], 'docs/guides/os-templates.md'],
            'guest_command_failed' => ['A command inside the server failed', 'The guest agent ran the command, but it failed or did not finish in time.', [
                'Read the message below and check the free disk space and the load of the server.',
                'With SELinux enforcing, allow the agent\'s commands as the template guide describes.',
                'Run the operation again.',
            ], 'docs/guides/os-templates.md'],
            'guest_script_failed' => ['A script inside the server failed', 'The script :script did not succeed. The operation itself went on, so the server may miss what the script sets up.', [
                'Open the script\'s log on the server page.',
                'Correct the script of the OS template, or the cause inside the server.',
                'Run the script again from the server page, or use Apply again for addresses.',
            ]],
            'guest_gateway_unreachable' => ['The server cannot reach its gateway', 'The server does not reach its gateway :gateway. It is connected to bridge :bridge with VLAN tag :vlan (bridge VLAN aware: :vlan_aware).', [
                'Compare the VLAN tag and the bridge of the IP pool with the network the gateway is in. A wrong or missing VLAN tag is the most common cause.',
                'With a VLAN tag, the bridge must be VLAN aware in Proxmox and the switch port must carry that VLAN.',
                'Check the gateway and the prefix length of the IP pool.',
                'If the provider ties addresses to a MAC address, enter that MAC on the address in the IP pool.',
                'Check whether the gateway ignores ping: then this check fails although the network works.',
                'Correct the IP pool, use Apply again on the server page, then Check again.',
            ], 'docs/guides/ip-pools.md'],
            'guest_address_missing' => ['An address is not set up inside the server', 'The server does not have all of its addresses on its network cards.', [
                'Use Apply again under the addresses on the server page, then Check again.',
                'If it fails again, open the log of the address script on the server page.',
                'Check whether another tool inside the server manages the network.',
            ], 'docs/guides/ip-pools.md'],
            'guest_dns_failed' => ['The server cannot resolve names', 'A name lookup inside the server failed.', [
                'If the gateway check failed too, fix that first.',
                'Check the DNS servers of the IP pool, and that the server reaches them.',
                'Use Check again on the server page.',
            ], 'docs/guides/ip-pools.md'],
            'guest_check_failed' => ['A check inside the server failed', 'After the operation the check :check found something other than expected inside the server.', [
                'Open the server page: the check shows what was expected and what was found.',
                'Correct it inside the server or in the OS template, then use Check again.',
            ], 'docs/guides/os-templates.md'],
            'app_install_failed' => ['An app could not be installed', 'The installer of :app stopped at the step :step.', [
                'Open the installation\'s log on the server page.',
                'Check the free memory and disk space, and that the server reaches the internet.',
                'Use Retry on the server page.',
            ], null, 'apps'],
            'app_run_failed' => ['An app script failed', 'A script of :app stopped at the step :step.', [
                'Open the script\'s log on the server page.',
                'Fix the cause inside the server and run it again.',
            ], null, 'apps'],

            'webhook_delivery_failed' => ['A webhook was not delivered', 'The billing system did not accept the event :event (attempt :attempt, HTTP status :status).', [
                'Check that the webhook address of the billing system is right and reachable from the panel.',
                'Check the log of the billing system\'s module, and that the signing secret is the same on both sides.',
                'Proxmotion tries again by itself; use Send again in the delivery log for one that gave up.',
            ], null, 'billing'],
            'mail_delivery_failed' => ['An email could not be sent', 'The mail server did not accept a message of the panel.', [
                'Check the MAIL_ settings of the installation and that the mail server is reachable.',
                'Use Send a test email under Panel settings, Notifications.',
            ], 'docs/guides/native-install.md'],
            'chat_delivery_failed' => ['A message to :chat was not sent', ':chat did not take a notification of the panel.', [
                'Send a test message from Panel settings, Notifications: it shows the answer of the service.',
                'Check that the bot is still in the chat, or that the webhook of the channel still exists.',
            ], 'docs/guides/chat-notifications.md'],
            'dns_publish_failed' => ['A reverse DNS entry was not published', 'The DNS provider of the pool :pool did not accept the change for :address.', [
                'Test the connection of the DNS provider.',
                'Check that the reverse zone of the IP pool exists at the provider and that its credentials may change it.',
                'Save the reverse DNS entry on the server page again.',
            ]],

            'queue_job_failed' => ['A background job failed', 'The job :job stopped with an error (:exception).', [
                'Check on System health that the queue worker is running.',
                'Read the message below; if it names another service, fix that first.',
                'Start the action again from the page it belongs to.',
            ]],
            'scheduled_command_failed' => ['A panel command failed', 'The command :command stopped with an error (:exception).', [
                'Read the message below and check System health.',
                'Scheduled commands run again by themselves. If it keeps failing, run it on the panel\'s host to see its output.',
            ]],
            'heartbeat_missed' => ['A background service of the panel does not run', 'The panel has had no sign of life from the :component for more than three minutes. Tasks, syncs and backups wait until it runs.', [
                'On a native installation, restart the service proxmotion-worker or proxmotion-scheduler and read its journal.',
                'With Docker Compose, restart the worker or scheduler container and read its log.',
                'Check System health again after three minutes.',
            ], 'docs/guides/native-install.md'],
            'database_failed' => ['The panel database reported an error', 'A query of the panel failed. The query itself is not shown, since it may hold private data.', [
                'Check that the database runs and that its disk has free space.',
                'If this started after an update, check on Updates that the upgrade finished, including its migrations.',
                'Look up the error code below in the application log.',
            ]],
            'redis_unavailable' => ['Redis could not be reached', 'The panel keeps its queue, cache and locks in Redis, which did not answer.', [
                'Check that Redis runs and that its memory or disk is not full.',
                'Check the REDIS_ settings of the installation.',
            ], 'docs/guides/native-install.md'],
            'web_request_failed' => ['A page or API request failed', 'The panel could not answer the request :route (:exception).', [
                'Open the page again to see whether it still fails.',
                'Look up the reference number below in the application log.',
                'If it keeps failing, report the error with its code, the panel version and the message below.',
            ]],
            'browser_runtime_failed' => ['Something went wrong in an administrator\'s browser', 'A script of the panel failed in the browser (:asset, line :line).', [
                'Reload the page, with the browser cache cleared after an update.',
                'Check whether the action was done before you repeat it.',
                'If it keeps failing, report the error with the panel version and the message below.',
            ]],
            'panel_health_failed' => ['A system health check needs attention', 'System health reports a problem with :check.', [
                'Open System health: it shows what was observed and how to fix it.',
            ]],
            'console_origins_missing' => ['The console proxy has no allowed address', 'ALLOWED_ORIGINS is empty, so the console proxy does not start in production and no console opens.', [
                'Set ALLOWED_ORIGINS to the panel\'s own address, for example https://panel.example.com.',
                'Restart the console proxy: proxmotion-console-proxy on a native installation, the console-proxy container with Docker Compose.',
                'Open a console to check it.',
            ], 'docs/guides/native-install.md'],
            'host_service_failed' => ['A service on the panel\'s host is not running', 'The host agent reports the service :unit as :state.', [
                'Read its journal on the host: journalctl -u followed by the service name.',
                'Fix the setting or the shortage it names, then restart the service.',
            ], 'docs/guides/native-install.md'],
            'panel_install_failed' => ['The installation of the panel did not finish', 'The install command stopped before it was done.', [
                'Read the command\'s output: it lists the requirement that is missing.',
                'Fix it and run the installer again; it goes on where it stopped.',
            ], 'docs/guides/native-install.md'],
            'component_check_failed' => ['The component check keeps failing', 'The panel could not finish two or more consecutive vulnerability checks.', [
                'Check that the release includes its package inventory and that the panel can reach OSV and GitHub over HTTPS.',
                'Open Updates and check again.',
            ], 'docs/adr/0079-component-vulnerabilities.md'],
            'panel_upgrade_failed' => ['The upgrade of the panel failed', 'The upgrade to version :version did not finish.', [
                'Read the failed step on Updates or in the output of the command.',
                'Fix the cause and run the upgrade again.',
                'If the panel stays closed, follow the recovery guide to go back to the previous version.',
            ], 'docs/guides/panel-recovery.md'],
            'panel_backup_failed' => ['A backup of the panel failed', 'The panel could not write or verify a backup of itself.', [
                'Check that PROXMOTION_BACKUP_KEY is set and that the backup disk has free space.',
                'Create a new backup on Panel backups and check it.',
            ], 'docs/guides/panel-backups.md'],
            'backup_export_failed' => ['Backup export failed', 'The archive could not be copied and verified.', [
                'Test the storage reader and check the target credentials and free space.',
                'Request another export to the same target.',
            ], 'docs/guides/backup-exports.md'],
            'panel_backup_email_failed' => ['Panel backup email failed', 'The verified backup is still available on the panel.', [
                'Check the mail settings, recipient and message size limit.',
                'On Panel backups, choose Send again by email.',
            ], 'docs/guides/panel-backups.md'],
            'panel_backup_target_failed' => ['A panel backup was not copied to :target', 'The backup exists on the panel\'s host, but its copy to the remote target failed.', [
                'Check the address, the credentials and the free space of the target.',
                'Create a new backup on Panel backups: it is copied again.',
            ], 'docs/guides/panel-backups.md'],
            'errors_dropped' => ['Some errors were not recorded', 'More errors came in than the panel records at once, so :count of them have no entry of their own.', [
                'Fix the errors with the most occurrences first: the others often have the same cause.',
                'The application log holds the details of the rest.',
            ]],
            'unknown_error' => ['An unexpected error', 'Something failed in a way the panel has no explanation for yet (:exception).', [
                'Check whether the action was done before you repeat it.',
                'Look up the reference number below in the application log.',
                'Report the error with its code, the panel version and the message below, so it gets an explanation of its own.',
            ]],
        ];
    }
}
