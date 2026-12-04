import { computed, reactive, ref } from 'vue';
import { useNdjsonStream } from '@/composables/useNdjsonStream';
import type { AudienceCounts, DraftChecks } from '@/types/campaign';

export type DraftField = 'sms.text' | 'email.subject' | 'email.body';

export interface AudienceEvent {
    type: 'audience';
    rule: unknown;
    summary: string[];
    counts: AudienceCounts;
}

export interface DeltaEvent {
    type: 'delta';
    /** Which variant the piece belongs to, in an A/B generation (DECISIONS.md §25). */
    variant?: 'a' | 'b';
    field: DraftField;
    text: string;
}

export interface DoneEvent {
    type: 'done';
    /** The campaign the checked draft was saved as (revision 1). */
    campaign: { id: number; revision: number };
    draft: { sms: { text: string }; email: { subject: string; body: string } };
    checks: DraftChecks;
    /** Variant B of an A/B generation. */
    draft_b?: { sms: { text: string }; email: { subject: string; body: string } };
    checks_b?: DraftChecks;
}

export interface ErrorEvent {
    type: 'error';
    code:
        | 'needs_changes'
        | 'invalid_output'
        | 'incomplete'
        | 'unavailable'
        | 'configuration'
        | 'account'
        | 'rate_limited'
        | 'refused';
    stage: 'segment' | 'content';
    message: string;
    problems: string[];
    unsupported: { request: string; reason: string }[];
    /** Parts of the brief too vague to act on without guessing (DECISIONS.md §20). */
    unclear: { part: 'audience' | 'offer'; request: string; missing: string }[];
    /** Seconds Claude asked to wait before trying again (429), when it said. */
    retry_after: number | null;
}

export type GenerationEvent = AudienceEvent | DeltaEvent | DoneEvent | ErrorEvent;

export type GenerationPhase = 'idle' | 'segment' | 'content' | 'completed' | 'failed' | 'cancelled';

/**
 * One generation at a time: brief → audience → streamed drafts (DECISIONS.md §15). Starting a new generation
 * clears the screen state and ignores everything the previous one still sends.
 */
export function useCampaignGeneration() {
    const stream = useNdjsonStream<GenerationEvent>();
    const audience = ref<AudienceEvent | null>(null);
    const result = ref<DoneEvent | null>(null);
    const failure = ref<ErrorEvent | null>(null);
    const texts = reactive<Record<DraftField, string>>({ 'sms.text': '', 'email.subject': '', 'email.body': '' });
    /** Variant B's texts while an A/B generation streams. */
    const textsB = reactive<Record<DraftField, string>>({ 'sms.text': '', 'email.subject': '', 'email.body': '' });
    /** Whether the latest generation asked for two variants. */
    const abTest = ref(false);

    const phase = computed<GenerationPhase>(() => {
        if (stream.status.value === 'streaming') {
            return audience.value === null ? 'segment' : 'content';
        }
        return stream.status.value;
    });

    function fill(target: Record<DraftField, string>, draft: DoneEvent['draft'] | null): void {
        target['sms.text'] = draft?.sms.text ?? '';
        target['email.subject'] = draft?.email.subject ?? '';
        target['email.body'] = draft?.email.body ?? '';
    }

    function generate(brief: string, withVariants = false): Promise<void> {
        audience.value = null;
        result.value = null;
        failure.value = null;
        abTest.value = withVariants;
        fill(texts, null);
        fill(textsB, null);

        return stream.start('/api/generations', { brief, ab_test: withVariants }, (event) => {
            switch (event.type) {
                case 'audience':
                    audience.value = event;
                    break;
                case 'delta':
                    (event.variant === 'b' ? textsB : texts)[event.field] += event.text;
                    break;
                case 'done':
                    // The checked draft is authoritative, not the text assembled from the pieces.
                    fill(texts, event.draft);
                    fill(textsB, event.draft_b ?? null);
                    result.value = event;
                    break;
                case 'error':
                    failure.value = event;
                    break;
            }
        });
    }

    return {
        phase,
        error: stream.error,
        audience,
        texts,
        textsB,
        abTest,
        result,
        failure,
        generate,
        cancel: stream.cancel,
    };
}
