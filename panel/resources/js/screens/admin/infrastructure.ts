import { router } from '@inertiajs/vue3';
import { reactive, toRef } from 'vue';
import { destroy as location } from '@/routes/admin/locations';
import { destroy as cluster } from '@/routes/admin/clusters';
import { destroy as node } from '@/routes/admin/nodes';
import { destroy as group } from '@/routes/admin/placement-groups';
import type { Node } from '@/types/admin';

// Expose only the editable fields and feedback. The controller retains the Inertia client.
export function fields<
    T extends { processing: boolean; errors: object },
    K extends keyof T,
>(form: T, keys: K[]): Pick<T, K | 'processing' | 'errors'> {
    const values = Object.fromEntries(
        keys.map((key) => [key, toRef(form, key)]),
    );
    return reactive({
        ...values,
        get processing() {
            return form.processing;
        },
        get errors() {
            return form.errors;
        },
    }) as Pick<T, K | 'processing' | 'errors'>;
}

// Laravel checks dependencies at submit time and reports refusals through the panel toast.
function remove(action: ReturnType<typeof location>, finish: () => void) {
    router.visit(action, { preserveScroll: true, onFinish: finish });
}
export const infrastructureRemoval = {
    location: (uuid: string, finish: () => void) =>
        remove(location(uuid), finish),
    cluster: (uuid: string, finish: () => void) =>
        remove(cluster(uuid), finish),
    group: (uuid: string, finish: () => void) => remove(group(uuid), finish),
    node: (target: Node, finish: () => void) =>
        target.status === 'unknown'
            ? remove(node(target.uuid), finish)
            : finish(),
} as const;
