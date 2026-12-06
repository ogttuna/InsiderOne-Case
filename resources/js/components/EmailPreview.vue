<script setup lang="ts">
import AppIcon from '@/components/AppIcon.vue';

// An email as a mail client's reading pane shows it: who it is to, the subject, then the plain-text body.
defineProps<{
    subject: string;
    body: string;
    to?: string | null;
    /** A note after the subject, e.g. its length against the limit. */
    subjectNote?: string | null;
    subjectNoteTone?: 'muted' | 'error';
    subjectTestid?: string;
    bodyTestid?: string;
    muted?: boolean;
    /** Still being written: empty texts show grey lines. */
    pending?: boolean;
}>();
</script>

<template>
    <figure class="overflow-hidden rounded-2xl border border-line bg-white" :class="{ 'opacity-55': muted }">
        <figcaption class="flex items-center gap-2 border-b border-line bg-paper/70 px-3.5 py-2 text-xs text-ink-soft">
            <AppIcon name="mail" class="text-ink-muted" />
            <span class="font-medium text-ink">E-posta</span>
            <span v-if="to" class="truncate">{{ to }}</span>
        </figcaption>
        <div class="space-y-3 px-4 py-4">
            <p class="text-[15px] leading-snug font-semibold break-words text-ink">
                <span :data-testid="subjectTestid">{{ subject }}</span><span
                    v-if="pending && subject === ''"
                    class="skeleton-line w-56"
                    aria-hidden="true"
                ></span>
                <span
                    v-if="subjectNote"
                    class="ml-1.5 align-middle text-[11px] font-normal tabular-nums"
                    :class="subjectNoteTone === 'error' ? 'text-red-700' : 'text-ink-muted'"
                    >{{ subjectNote }}</span
                >
            </p>
            <p :data-testid="bodyTestid" class="text-sm leading-relaxed break-words whitespace-pre-wrap text-ink-soft">
                {{ body
                }}<span v-if="pending && body === ''" class="block space-y-2" aria-hidden="true"
                    ><span class="skeleton-line w-full"></span><span class="skeleton-line w-5/6"></span
                    ><span class="skeleton-line w-2/3"></span
                ></span>
            </p>
        </div>
    </figure>
</template>
