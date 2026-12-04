<script setup lang="ts">
// Line icons drawn inline (24 × 24 grid, 1.75 stroke), so no icon package is needed. Decorative: the text next to an
// icon carries the meaning, so every icon is hidden from assistive technology.
export type IconName =
    | 'compose'
    | 'list'
    | 'pulse'
    | 'users'
    | 'sms'
    | 'mail'
    | 'clock'
    | 'send'
    | 'check'
    | 'alert'
    | 'refresh'
    | 'back'
    | 'chevron'
    | 'sparkle'
    | 'split'
    | 'globe'
    | 'x';

defineProps<{ name: IconName }>();

const PATHS: Record<IconName, string[]> = {
    compose: ['M4 20h4L19 9l-4-4L4 16v4Z', 'M13.5 6.5l4 4'],
    list: ['M9 6h11', 'M9 12h11', 'M9 18h11', 'M4.5 6h.01', 'M4.5 12h.01', 'M4.5 18h.01'],
    pulse: ['M3 12h4l2.5-6 5 12 2.5-6H21'],
    users: [
        'M16 20v-1.5a3.5 3.5 0 0 0-3.5-3.5h-5A3.5 3.5 0 0 0 4 18.5V20',
        'M10 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7Z',
        'M20 20v-1.5a3.5 3.5 0 0 0-2.5-3.35',
        'M15.5 4.15a3.5 3.5 0 0 1 0 6.7',
    ],
    sms: ['M5 5h14a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H9l-4 3v-3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z', 'M8 10h8', 'M8 13h5'],
    mail: ['M4 6h16v12H4z', 'M4 7l8 6 8-6'],
    clock: ['M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Z', 'M12 7v5l3 2'],
    send: ['M4 12 20 4l-4 16-4-7-8-1Z', 'M12 13l8-9'],
    check: ['M5 12.5 10 17 19 7'],
    alert: ['M12 4 2.8 19.5h18.4L12 4Z', 'M12 10v4', 'M12 17h.01'],
    refresh: ['M20 12a8 8 0 1 1-2.34-5.66', 'M20 4v4h-4'],
    back: ['M15 5l-7 7 7 7'],
    chevron: ['M9 6l6 6-6 6'],
    sparkle: [
        'M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8L12 3Z',
        'M19 16l.7 1.8 1.8.7-1.8.7-.7 1.8-.7-1.8-1.8-.7 1.8-.7.7-1.8Z',
    ],
    split: ['M12 20v-6', 'M12 14 6 8', 'M12 14l6-6', 'M6 4v4h4', 'M18 4v4h-4'],
    globe: [
        'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Z',
        'M3.5 9h17',
        'M3.5 15h17',
        'M12 3c2.3 2.4 3.5 5.4 3.5 9s-1.2 6.6-3.5 9c-2.3-2.4-3.5-5.4-3.5-9s1.2-6.6 3.5-9Z',
    ],
    x: ['M6 6l12 12', 'M18 6 6 18'],
};
</script>

<template>
    <svg
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="1.75"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
        focusable="false"
        class="size-4 shrink-0"
    >
        <path v-for="path in PATHS[name]" :key="path" :d="path" />
    </svg>
</template>
