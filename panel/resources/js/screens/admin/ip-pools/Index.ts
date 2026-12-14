import { ref } from 'vue';
import { NETWORK_MODELS } from '@/types/admin';
import type { IpPool, LocationOption, Option } from '@/types/admin';

export type Props = {
    pools: IpPool[];
    locations: LocationOption[];
    dnsProviders: Option[];
};

export function useIndex() {
    const dialogOpen = ref(false);
    const modelLabel = (value: string) =>
        NETWORK_MODELS.find((model) => model.value === value)?.label ?? value;
    return { dialogOpen, modelLabel };
}
