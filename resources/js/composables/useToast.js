import { ref } from 'vue';

const message = ref('');
const visible = ref(false);
let timer = null;

export function useToast() {
    // `ms` — how long it stays; an error that tells the user what to do next (e.g. "check Sales History before
    // billing again") needs longer than the 2.6 s of a plain confirmation.
    function toast(msg, ms = 2600) {
        message.value = msg;
        visible.value = true;
        clearTimeout(timer);
        timer = setTimeout(() => (visible.value = false), ms);
    }

    return { message, visible, toast };
}
