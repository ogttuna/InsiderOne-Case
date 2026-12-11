<script setup lang="ts">
import { computed } from 'vue';
import AppIcon from '@/components/AppIcon.vue';
import SmsSegmentNote from '@/components/SmsSegmentNote.vue';
import { smsSegments, type SmsTransport } from '@/lib/smsSegments';

// An SMS as the recipient's phone shows it: a message bubble on the phone's screen.
const props = defineProps<{
    text: string;
    /** Who it goes to, or why it does not go. */
    to?: string | null;
    /** A line under the bubble, e.g. the length against the limit. */
    note?: string | null;
    noteTone?: 'muted' | 'error';
    textTestid?: string;
    muted?: boolean;
    /** Still being written: an empty text shows grey lines instead of an empty bubble. */
    pending?: boolean;
    isTemplate?: boolean;
    transport?: SmsTransport;
}>();

const measured = computed(
    () => props.transport ?? smsSegments(props.isTemplate ? props.text.normalize('NFC') : props.text),
);
</script>

<template>
    <figure class="overflow-hidden rounded-2xl border border-line bg-[#eef1f5]" :class="{ 'opacity-55': muted }">
        <figcaption class="flex items-center gap-2 border-b border-line bg-white/70 px-3.5 py-2 text-xs text-ink-soft">
            <AppIcon name="sms" class="text-ink-muted" />
            <span class="font-medium text-ink">SMS</span>
            <span v-if="to" class="truncate">{{ to }}</span>
        </figcaption>
        <div class="space-y-1.5 px-3.5 py-4">
            <p
                :data-testid="textTestid"
                class="max-w-[92%] rounded-2xl rounded-bl-md bg-white px-3.5 py-2.5 text-sm leading-relaxed break-words whitespace-pre-wrap text-ink shadow-[0_1px_0_rgba(24,32,47,0.06)]"
                :class="{ 'min-h-10 text-ink-muted': text === '' }"
            >
                {{ text
                }}<span v-if="pending && text === ''" class="block space-y-2 py-1" aria-hidden="true"
                    ><span class="skeleton-line w-48"></span><span class="skeleton-line w-32"></span
                ></span>
            </p>
            <p
                v-if="note"
                class="pl-1 text-[11px] tabular-nums"
                :class="noteTone === 'error' ? 'text-red-700' : 'text-ink-muted'"
            >
                {{ note }}
            </p>
            <SmsSegmentNote
                :value="measured"
                :label="isTemplate ? 'Şablon tahmini' : 'Bu alıcı için tahmin'"
                :data-testid="`${textTestid}-segments`"
            />
            <p v-if="isTemplate" class="hint">Kişisel bilgiler yerleşince parça sayısı değişebilir.</p>
        </div>
    </figure>
</template>
