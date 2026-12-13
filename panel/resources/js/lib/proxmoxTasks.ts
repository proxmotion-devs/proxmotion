/**
 * What Proxmox's own task types mean, as English keys; types not listed are
 * shown as Proxmox names them.
 */
export const PROXMOX_TASK_LABELS: Record<string, string> = {
    qmstart: 'Start VM',
    qmstop: 'Stop VM',
    qmshutdown: 'Shut down VM',
    qmreboot: 'Restart VM',
    qmreset: 'Reset VM',
    qmsuspend: 'Pause VM',
    qmresume: 'Resume VM',
    qmcreate: 'Create VM',
    qmclone: 'Clone VM',
    qmdestroy: 'Delete VM',
    qmconfig: 'Change VM settings',
    qmmove: 'Move a disk',
    qmigrate: 'Migrate VM',
    qmrestore: 'Restore VM from a backup',
    qmtemplate: 'Make a template',
    resize: 'Grow a disk',
    vzdump: 'Backup',
    vzstart: 'Start container',
    vzstop: 'Stop container',
    vzshutdown: 'Shut down container',
    vzcreate: 'Create container',
    vzdestroy: 'Delete container',
    vncproxy: 'Console of a VM',
    vncshell: 'Shell on the node',
    termproxy: 'Terminal of the node or a container',
    spiceproxy: 'SPICE console',
    imgdel: 'Delete a disk image',
    imgcopy: 'Copy a disk image',
    download: 'Download',
    aptupdate: 'Update the package lists',
    srvreload: 'Reload a service',
    srvrestart: 'Restart a service',
    startall: 'Start VMs at boot',
    stopall: 'Stop all VMs',
    hamigrate: 'HA migration',
    hastart: 'HA start',
    hastop: 'HA stop',
};

/** Console and shell tasks run as long as their window stays open. */
export const PROXMOX_SESSION_TASKS = [
    'vncproxy',
    'vncshell',
    'termproxy',
    'spiceproxy',
];
