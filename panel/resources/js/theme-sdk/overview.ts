import { nodeCapacity, toPercent, overcommitRows } from '@/lib/overcommit';
import { storageView } from '@/lib/storageHealth';
import {
    NODE_STATUS_LABELS,
    NODE_STATUS_TONES,
    thresholdText,
    gapFor,
    RANGE_MS,
    RANGE_TIME_FORMAT,
    RANGE_LABELS,
} from '@/lib/dashboard';
import { linePath, nearestPoint } from '@/lib/charts';
import {
    problemText,
    healthLabel,
    healthTone,
    SPACE_USED,
    usageProblems,
} from '@/lib/storageHealth';
import { backingLabel, serverCount, storagesOn } from '@/lib/storageDisks';
import { PROXMOX_SESSION_TASKS, PROXMOX_TASK_LABELS } from '@/lib/proxmoxTasks';
import { TASK_STATUS_LABELS, TASK_TYPE_LABELS } from '@/lib/taskTypes';
export const overview = {
    nodeCapacity,
    toPercent,
    overcommitRows,
    storageView,
    NODE_STATUS_LABELS,
    NODE_STATUS_TONES,
    thresholdText,
    linePath,
    nearestPoint,
    problemText,
    gapFor,
    RANGE_MS,
    RANGE_TIME_FORMAT,
    backingLabel,
    healthLabel,
    healthTone,
    SPACE_USED,
    usageProblems,
    RANGE_LABELS,
    serverCount,
    storagesOn,
    PROXMOX_SESSION_TASKS,
    PROXMOX_TASK_LABELS,
    TASK_STATUS_LABELS,
    TASK_TYPE_LABELS,
} as const;
