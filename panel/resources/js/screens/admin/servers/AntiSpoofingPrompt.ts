import { ref } from 'vue';
export type AntiSpoofingPromptProps = {
    submit: (finish: () => void) => void;
    addresses: string[];
    disabled?: boolean;
};
/**
 * Asks for confirmation, then turns anti-spoofing on (again) in the VM
 * firewall: IP and MAC filter, no router advertisements or DHCP server
 * replies, an IP set of exactly these addresses (docs/adr/0033).
 */
export function useAntiSpoofingPrompt(
    props: Readonly<AntiSpoofingPromptProps>,
) {
    const open = ref(false);
    const processing = ref(false);

    const confirm = () => {
        if (processing.value || props.disabled || !props.addresses.length)
            return;
        processing.value = true;
        props.submit(() => {
            processing.value = false;
            open.value = false;
        });
    };

    return { open, processing, confirm };
}
