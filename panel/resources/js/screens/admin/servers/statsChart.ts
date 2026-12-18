import { HISTORY_MS } from '@/composables/useServerStats';
import { linePath, nearestPoint } from '@/lib/charts';
export const serverStatsChart = { HISTORY_MS, linePath, nearestPoint } as const;
