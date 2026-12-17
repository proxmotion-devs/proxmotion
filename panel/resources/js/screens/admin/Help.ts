import { onBeforeUnmount, onMounted, ref } from 'vue';
import { index as apps } from '@/routes/admin/apps';
import { index as billingSystems } from '@/routes/admin/billing-systems';
import { index as locations } from '@/routes/admin/locations';
import type { SetupProgress } from '@/types/admin';

export type Props = {
    setup: SetupProgress;
    docsUrl: string | null;
};

export function useHelp() {
    const topics = [
        ['getting-started', 'Getting started'],
        ['os-templates', 'OS templates'],
        ['apps', 'Apps'],
        ['billing', 'Billing systems'],
        ['troubleshooting', 'Troubleshooting'],
    ] as const;
    const questions = [
        {
            topic: 'os-templates',
            id: 'template-needs',
            title: 'What does a template need?',
            items: [
                'cloud-init installed and enabled: the panel sets the IP addresses, hostname, root password and SSH keys through it.',
                'qemu-guest-agent installed and QEMU Guest Agent enabled on the VM: new servers wait for it, and password resets and apps need it.',
                'One root partition at the end of the disk, without swap and without LVM, so the disk can be grown for each package.',
                'Root login allowed: customers get a root password and SSH keys.',
                'No machine ID, SSH host keys or installer network files: every clone gets its own.',
                'A CloudInit drive, only the disk in the boot order, and no ISO attached.',
            ],
            kind: 'ul',
            href: null,
            label: null,
        },
        {
            topic: 'os-templates',
            id: 'iso-update',
            title: 'How do I update a Linux template?',
            items: [
                'Make a full clone of the template. In its Cloud-Init tab set the user root and a temporary password, start it and log in on the console.',
                'Install the updates, check that steps 3 to 6 of the guide still hold (an update can bring a configuration file back), then run step 7 again. Clear the Cloud-Init user and password.',
                'Convert the clone to a template with a new dated name, sync the cluster and tick it on the OS template in the panel.',
                'Delete the old template. Full clones do not depend on it; while linked clones use it, Proxmox refuses to delete it, so keep it until they are reinstalled or terminated.',
            ],
            kind: 'ol',
            href: null,
            label: null,
        },
        {
            topic: 'os-templates',
            id: 'template-missing',
            title: 'Why does my template not appear in the panel?',
            items: [
                "It is not in the panel's resource pool, it was not converted to a template, or the cluster has not been synced since. Fix it in Proxmox and sync the cluster again.",
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'os-templates',
            id: 'template-agent',
            title: 'Why does a new server take 10 minutes to become active?',
            items: [
                'The panel waits for the guest agent. Check that qemu-guest-agent is installed in the template and that QEMU Guest Agent is enabled under Options, then build the template again.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'apps',
            id: 'apps-bundled',
            title: 'Which apps come with the panel?',
            items: [
                'Apps come as .proxapp packages; the recipes repository keeps one for each app in its packages folder. Install package shows what a package changes before anything is installed. Deactivate the ones you do not want to offer. You can edit an installed app in place; Back to bundled version undoes your changes.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'apps',
            id: 'apps-own',
            title: 'How do I add my own app?',
            items: [
                'New app: choose a slug, a name and the platform (Linux or Windows). The app starts as a draft made from a working skeleton.',
                'Details and Requirements: description and category, then the versions of your OS templates it runs on (ticked), the smallest server it needs in GB and its network models.',
                'Customer form: what the customer fills in (each with a type the panel checks) and what the script hands back, such as a URL or a password.',
                'Scripts & actions: install.sh and uninstall.sh, and optional extra scripts such as adding a VPN client. Edit as YAML shows the whole recipe as text.',
                'Save draft. Problems are listed above the tabs and must be fixed before you can publish.',
                'Try the draft before publishing: mark a server without a billing system as a test server on its Apps tab, then use Trial runs → Try on a test server and check the log and outputs there. Deactivate the app while something is wrong.',
                'A trial really changes the test server. Reset after trial on its Apps tab reinstalls it from its template, so the next trial starts clean.',
            ],
            kind: 'ol',
            href: apps(),
            label: 'Open Apps',
        },
        {
            topic: 'apps',
            id: 'apps-scripts',
            title: 'What rules do app scripts follow?',
            items: [
                'Scripts run as root: start with set -euo pipefail and make them safe to run twice.',
                'Read inputs with pm_input KEY. Never paste inputs into commands unquoted.',
                'Report progress with pm_step PERCENT TEXT, hand back results with pm_output KEY VALUE and pm_output_file, stop with pm_fail REASON.',
                'Install packages with pm_pkg_install; it works on Debian, Ubuntu and RHEL-family servers.',
                'Windows apps use PowerShell scripts (.ps1) run as SYSTEM: start with $ErrorActionPreference = Stop, load proxmotion.ps1 and use Pm-Input, Pm-Step, Pm-Output and Pm-Fail. When Windows needs a restart, call Pm-RequestRestart: the server restarts and the script runs again from the start.',
            ],
            kind: 'ul',
            href: null,
            label: null,
        },
        {
            topic: 'apps',
            id: 'apps-paid',
            title: 'How do paid apps work?',
            items: [
                'Paid apps can only be installed on servers with a right to them: the billing system grants it, or you grant it on the server page.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'apps',
            id: 'apps-missing',
            title: 'Why is an app not offered for a server?',
            items: [
                "The app is inactive, or the server's operating system and version, its package resources or its network model do not fit what the app's Compatibility tab asks for.",
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'billing',
            id: 'billing-connect',
            title: 'How do I connect WHMCS or WISECP?',
            items: [
                'Add the billing system and create an API token for it. The token is shown once.',
                'Install the module from its own repository: proxmotion-WHMCS (WHMCS 8 and 9) or proxmotion-WISECP (WISECP 5) under proxmotion-devs on GitHub. Their README files list the settings.',
                "Enter the panel address and the token on the billing system's server, then test the connection.",
                'Optional: add a webhook so the billing system hears about finished tasks at once.',
            ],
            kind: 'ol',
            href: billingSystems(),
            label: 'Open Billing systems',
        },
        {
            topic: 'billing',
            id: 'billing-hostnames',
            title: 'Can servers be named automatically, e.g. ip-203-0-113-5.example.com?',
            items: [
                'Give the location a hostname template such as ip-{ip}.example.com. A server ordered there without a hostname (or a WHMCS or WISECP order without a valid domain) is named from its primary address, and that name becomes the PTR of its primary addresses. Your DNS should resolve these names too. Without a template a hostname is required, and the modules send vps followed by the service id.',
            ],
            kind: 'p',
            href: locations(),
            label: 'Open Locations',
        },
        {
            topic: 'troubleshooting',
            id: 'trouble-permissions',
            title: 'Why does the cluster sync fail, or why can servers not be created?',
            items: [
                'Open the cluster and run Check permissions: it lists missing and excess privileges.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'troubleshooting',
            id: 'trouble-task',
            title: 'What do I do when a task never finishes?',
            items: [
                'Check that the queue worker and the scheduler run. A stuck task can be ended with Mark as failed on the server page.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'troubleshooting',
            id: 'trouble-drift',
            title: 'What if Proxmox differs from the panel?',
            items: [
                'The drift report lists the differences. Nothing is changed automatically; decide there what to do.',
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'troubleshooting',
            id: 'trouble-anti-spoofing',
            title: 'Why does a cluster say anti-spoofing does not work?',
            items: [
                "Each server's VM firewall lets it use only its own addresses and MAC address and stops ARP replies for other addresses, router advertisements and DHCP server replies. Proxmox applies none of it while the datacenter firewall or its ebtables option is off, so the panel places no new servers on such a cluster.",
                'In Proxmox, open Datacenter → Firewall → Options and turn on Firewall and ebtables, then sync the cluster. Check the input policy first: with DROP, allow the API (8006) and SSH to the nodes, or you lock yourself out.',
                "Adopted servers and servers whose VM firewall was changed in Proxmox get Enable anti-spoofing on their page. On a shared IPv6 /64 a server can still claim a neighbour's IPv6 address through NDP; give each server a routed /64 to avoid it.",
            ],
            kind: 'p',
            href: null,
            label: null,
        },
        {
            topic: 'troubleshooting',
            id: 'trouble-isolation',
            title: 'Why can two servers not reach each other?',
            items: [
                'Servers with addresses of the same IP pool cannot reach each other when Isolate servers from each other is turned on for the pool (off by default), also when they belong to one customer. Turn it off if they must, then press Enable anti-spoofing on each of its servers.',
                "No server can open connections to the Proxmox nodes of its location or to the location's protected networks. A node that is the servers' gateway therefore cannot serve them DNS or NTP.",
            ],
            kind: 'p',
            href: null,
            label: null,
        },
    ];
    const questionsFor = (topic: string) =>
        questions.filter((q) => q.topic === topic);
    return { topics, questionsFor };
}

export function useTemplateGuide() {
    type Os = 'linux' | 'windows' | 'freebsd' | 'macos';
    type WindowsWay = 'sysprep' | 'nosysprep';

    const tabs: { os: Os; label: string }[] = [
        { os: 'linux', label: 'Linux' },
        { os: 'windows', label: 'Windows' },
        { os: 'freebsd', label: 'FreeBSD' },
        { os: 'macos', label: 'macOS' },
    ];

    const ways: { way: WindowsWay; label: string }[] = [
        { way: 'sysprep', label: 'With Sysprep' },
        { way: 'nosysprep', label: 'Without Sysprep' },
    ];

    const active = ref<Os>('linux');
    const windowsWay = ref<WindowsWay>('sysprep');

    const openLinkedTab = () => {
        const way = ways.find(
            (item) =>
                window.location.hash === `#template-guide-windows-${item.way}`,
        );

        if (way) {
            active.value = 'windows';
            windowsWay.value = way.way;

            return;
        }

        const linked = tabs.find(
            (tab) => window.location.hash === `#template-guide-${tab.os}`,
        );

        if (linked) {
            active.value = linked.os;
        }
    };

    onMounted(() => {
        openLinkedTab();
        window.addEventListener('hashchange', openLinkedTab);
    });
    onBeforeUnmount(() =>
        window.removeEventListener('hashchange', openLinkedTab),
    );
    return { tabs, ways, active, windowsWay };
}
