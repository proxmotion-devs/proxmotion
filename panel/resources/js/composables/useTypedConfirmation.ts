import { computed, shallowRef, watch, type Ref } from 'vue';
import type { ThemeConfirmation } from '@/types/theme';

type Choice<Action extends string> = {
    readonly action: Action;
    readonly targets: readonly { readonly id: string; readonly name: string }[];
    readonly warning: string;
    readonly phrase: string;
};

// Only domain controllers supply choices and send requests. Never accept a
// destination or a replacement target list from the confirmation button.
export function useTypedConfirmation<Action extends string>(
    source: () => Choice<Action> | null,
    input: Ref<string>,
    processing: () => boolean,
    mode: 'hostname' | 'phrase',
    send: (choice: Choice<Action>) => void,
) {
    const current = computed(source);
    const choice = shallowRef<Choice<Action> | null>(null);
    function cancel() {
        choice.value = null;
        input.value = '';
    }
    function choose() {
        const next = current.value;
        if (
            processing() ||
            choice.value ||
            !next?.targets.length ||
            !next.phrase.trim()
        )
            return;
        input.value = '';
        choice.value = Object.freeze({
            ...next,
            targets: Object.freeze(
                next.targets.map((target) => Object.freeze({ ...target })),
            ),
        });
    }
    const valid = computed(() => {
        const before = choice.value;
        const now = current.value;
        return (
            !!before &&
            !!now &&
            before.action === now.action &&
            before.warning === now.warning &&
            before.phrase === now.phrase &&
            before.targets.length === now.targets.length &&
            before.targets.every(
                ({ id, name }, i) =>
                    id === now.targets[i].id && name === now.targets[i].name,
            )
        );
    });
    watch(
        valid,
        (ok) => {
            if (!ok) cancel();
        },
        { flush: 'sync' },
    );
    const canConfirm = computed(() => {
        if (!valid.value || !choice.value || processing()) return false;
        const typed = input.value.trim();
        const required = choice.value.phrase;
        return mode === 'hostname'
            ? typed.toLowerCase() === required.toLowerCase()
            : typed === required;
    });
    function confirm() {
        if (choice.value && canConfirm.value) send(choice.value);
    }
    const open = computed({
        get: () => choice.value !== null,
        set: (value: boolean) => {
            if (!value) cancel();
        },
    });
    return {
        pending: computed(() => choice.value),
        input,
        canConfirm,
        confirm,
        cancel,
        choose,
        open,
    } satisfies ThemeConfirmation<Action> & {
        choose(): void;
        open: Ref<boolean>;
    };
}
