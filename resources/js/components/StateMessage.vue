<script setup lang="ts">
// Loading, empty and error states, shown the same way on every screen.
defineProps<{
    kind: 'loading' | 'empty' | 'error';
    title: string;
    detail?: string;
    retryLabel?: string;
}>();

defineEmits<{ retry: [] }>();
</script>

<template>
    <div
        class="flex flex-col items-center gap-2 rounded-xl border px-4 py-8 text-center text-sm"
        :class="{
            'border-line bg-white text-ink-soft': kind === 'loading',
            'border-dashed border-line-strong bg-white/60 text-ink-soft': kind === 'empty',
            'border-red-200 bg-red-50 text-red-900': kind === 'error',
        }"
        :role="kind === 'error' ? 'alert' : 'status'"
        :aria-busy="kind === 'loading' ? 'true' : undefined"
    >
        <span
            v-if="kind === 'loading'"
            class="size-5 animate-spin rounded-full border-2 border-line-strong border-t-accent"
            aria-hidden="true"
        ></span>
        <p class="font-medium">{{ title }}</p>
        <p v-if="detail" class="max-w-prose text-xs opacity-80">{{ detail }}</p>
        <button v-if="retryLabel" type="button" class="btn btn-secondary btn-small mt-1" @click="$emit('retry')">
            {{ retryLabel }}
        </button>
    </div>
</template>
