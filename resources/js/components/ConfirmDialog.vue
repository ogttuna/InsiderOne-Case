<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = withDefaults(
    defineProps<{
        id: string;
        open: boolean;
        title: string;
        confirmLabel: string;
        cancelLabel?: string;
        disabled?: boolean;
        busy?: boolean;
    }>(),
    { cancelLabel: 'Vazgeç', disabled: false, busy: false },
);
const emit = defineEmits<{ confirm: []; cancel: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
const cancelButton = ref<HTMLButtonElement | null>(null);
let returnFocus: HTMLElement | null = null;

function syncOpen(): void {
    if (props.open && dialog.value !== null && !dialog.value.open) {
        returnFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        dialog.value.showModal();
        cancelButton.value?.focus();
    } else if (!props.open && dialog.value?.open) {
        dialog.value.close();
        if (returnFocus?.isConnected) returnFocus.focus();
    }
}
watch(() => props.open, syncOpen, { flush: 'post' });
onMounted(syncOpen);

function cancel(): void {
    if (!props.busy) emit('cancel');
}

function keepFocus(event: KeyboardEvent): void {
    if (event.key !== 'Tab' || dialog.value === null) return;
    const targets = [
        ...dialog.value.querySelectorAll<HTMLElement>(
            'button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])',
        ),
    ].filter((element) => element.getClientRects().length > 0);
    const first = targets[0];
    const last = targets.at(-1);
    if (event.shiftKey && document.activeElement === first && last) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last && first) {
        event.preventDefault();
        first.focus();
    }
}
onBeforeUnmount(() => dialog.value?.close());
</script>

<template>
    <dialog
        ref="dialog"
        :aria-labelledby="`${id}-title`"
        :aria-describedby="`${id}-body`"
        :data-testid="id"
        class="m-auto max-h-[90dvh] w-[calc(100%_-_2rem)] max-w-lg overflow-y-auto rounded-2xl border border-line bg-white p-5 text-ink shadow-2xl sm:p-6"
        @cancel.prevent="cancel"
        @keydown="keepFocus"
    >
        <h2 :id="`${id}-title`" class="text-xl font-semibold">{{ title }}</h2>
        <div :id="`${id}-body`" class="my-5 space-y-4 text-sm leading-relaxed"><slot /></div>
        <div class="flex flex-wrap justify-end gap-2">
            <button
                ref="cancelButton"
                type="button"
                class="btn btn-secondary"
                :disabled="busy"
                :data-testid="`${id}-cancel`"
                @click="cancel"
            >
                {{ cancelLabel }}
            </button>
            <button
                type="button"
                class="btn btn-primary"
                :disabled="disabled || busy"
                :data-testid="`${id}-confirm`"
                @click="emit('confirm')"
            >
                {{ busy ? 'İşleniyor…' : confirmLabel }}
            </button>
        </div>
    </dialog>
</template>

<style scoped>
dialog::backdrop {
    background: rgb(15 23 42 / 45%);
}
</style>
