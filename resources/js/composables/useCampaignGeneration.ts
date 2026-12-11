import { computed, reactive, ref } from 'vue';
import { useNdjsonStream } from '@/composables/useNdjsonStream';
import type { AudienceCounts, DraftChecks, Language, Texts } from '@/types/campaign';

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
    /** Which language's texts the piece belongs to (DECISIONS.md §26): Turkish first, then English. */
    language: Language;
    field: DraftField;
    text: string;
}

export interface DoneEvent {
    type: 'done';
    repairs: number;
    /** The campaign the checked draft was saved as (revision 1). */
    campaign: { id: number; revision: number };
    /** Turkish texts at the top, English ones under `en`. */
    draft: Texts;
    checks: DraftChecks;
    /** Variant B of an A/B generation. */
    draft_b?: Texts;
    checks_b?: DraftChecks;
}

export interface RepairEvent {
    type: 'repairing';
    stage: 'segment' | 'content';
    /** The correction number shared by both stages, never a transport retry. */
    attempt: number;
    limit: number;
}

export interface ErrorEvent {
    type: 'error';
    repairs: number;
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

export type GenerationEvent = AudienceEvent | DeltaEvent | DoneEvent | ErrorEvent | RepairEvent;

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
    const repair = ref<RepairEvent | null>(null);
    const empty = (): Record<DraftField, string> => ({ 'sms.text': '', 'email.subject': '', 'email.body': '' });
    /** The texts as they stream, per language. */
    const texts = reactive<Record<Language, Record<DraftField, string>>>({ tr: empty(), en: empty() });
    /** Variant B's texts while an A/B generation streams. */
    const textsB = reactive<Record<Language, Record<DraftField, string>>>({ tr: empty(), en: empty() });
    /** The language whose texts arrived last, while the drafts stream. */
    const writing = ref<Language | null>(null);
    /** Whether the latest generation asked for two variants. */
    const abTest = ref(false);

    const phase = computed<GenerationPhase>(() => {
        if (stream.status.value === 'streaming') {
            return audience.value === null ? 'segment' : 'content';
        }
        return stream.status.value;
    });

    function fill(target: Record<Language, Record<DraftField, string>>, draft: Texts | null): void {
        for (const [language, one] of [
            ['tr', draft],
            ['en', draft?.en ?? null],
        ] as const) {
            target[language]['sms.text'] = one?.sms.text ?? '';
            target[language]['email.subject'] = one?.email.subject ?? '';
            target[language]['email.body'] = one?.email.body ?? '';
        }
    }

    function generate(brief: string, withVariants = false): Promise<void> {
        audience.value = null;
        result.value = null;
        failure.value = null;
        repair.value = null;
        abTest.value = withVariants;
        writing.value = null;
        fill(texts, null);
        fill(textsB, null);

        return stream.start('/api/generations', { brief, ab_test: withVariants }, (event) => {
            switch (event.type) {
                case 'audience':
                    audience.value = event;
                    repair.value = null;
                    break;
                case 'repairing':
                    repair.value = event;
                    result.value = null;
                    failure.value = null;
                    writing.value = null;
                    fill(texts, null);
                    fill(textsB, null);
                    if (event.stage === 'segment') audience.value = null;
                    break;
                case 'delta':
                    (event.variant === 'b' ? textsB : texts)[event.language][event.field] += event.text;
                    writing.value = event.language;
                    break;
                case 'done':
                    // The checked draft is authoritative, not the text assembled from the pieces.
                    fill(texts, event.draft);
                    fill(textsB, event.draft_b ?? null);
                    result.value = event;
                    repair.value = null;
                    writing.value = null;
                    break;
                case 'error':
                    failure.value = event;
                    repair.value = null;
                    writing.value = null;
                    if (event.code === 'invalid_output') {
                        fill(texts, null);
                        fill(textsB, null);
                    }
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
        writing,
        abTest,
        result,
        failure,
        repair,
        generate,
        cancel: stream.cancel,
    };
}
