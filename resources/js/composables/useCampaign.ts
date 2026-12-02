import { computed, ref, watch } from 'vue';
import { api } from '@/lib/api';
import {
    adopt,
    approvalBlockers,
    audienceChanged,
    copyTexts,
    hasConflict,
    isDirty,
    receive,
    reviewAudience,
    type EditorState,
} from '@/lib/campaignEditor';
import type { Campaign, Preview, Texts } from '@/types/campaign';

export interface Notice {
    kind: 'success' | 'warning' | 'error';
    message: string;
}

const PREVIEW_DELAY_MS = 300;

/**
 * One saved campaign on the review screen: load, edit, save as a new revision, preview with an audience member,
 * review audience changes and approve (DECISIONS.md §16). The server decides; this keeps the screen honest about
 * what is saved, and about which audience the marketer has actually reviewed.
 */
export function useCampaign(id: number) {
    const campaign = ref<Campaign | null>(null);
    const editor = ref<EditorState | null>(null);
    const loadError = ref<string | null>(null);
    const saving = ref(false);
    const approving = ref(false);
    const notice = ref<Notice | null>(null);
    const saveErrors = ref<Record<string, string[]>>({});
    const previewRecipient = ref<number | null>(null);
    const preview = ref<Preview | null>(null);
    const previewError = ref<string | null>(null);

    const dirty = computed(() => editor.value !== null && isDirty(editor.value));
    const conflict = computed(
        () => editor.value !== null && campaign.value !== null && hasConflict(editor.value, campaign.value),
    );
    const audienceChangedSinceReview = computed(
        () => editor.value !== null && campaign.value !== null && audienceChanged(editor.value, campaign.value),
    );
    /** What changed since the reviewed audience; null while unknown. */
    const audienceChanges = computed(() => {
        const changes = campaign.value?.audience.changes ?? null;
        return audienceChangedSinceReview.value && changes?.since === editor.value?.reviewedAudience ? changes : null;
    });
    const blockers = computed(() =>
        editor.value === null || campaign.value === null
            ? []
            : approvalBlockers(editor.value, campaign.value, saving.value || approving.value),
    );

    // The audience change last asked about, so a change whose details the server cannot give is asked about once.
    let changesAskedFor = '';

    function take(latest: Campaign): void {
        campaign.value = latest;
        editor.value = receive(editor.value, latest);
        if (previewRecipient.value === null || !latest.samples.some((member) => member.id === previewRecipient.value)) {
            previewRecipient.value = latest.samples[0]?.id ?? null;
        }

        // The audience changed since it was reviewed: fetch what changed, unless this answer already says.
        const reviewed = editor.value.reviewedAudience;
        const asking = `${reviewed}>${latest.audience.version}`;
        if (
            audienceChanged(editor.value, latest) &&
            latest.audience.changes?.since !== reviewed &&
            changesAskedFor !== asking
        ) {
            changesAskedFor = asking;
            void load();
        }
    }

    async function load(): Promise<void> {
        const since = editor.value === null ? '' : `?audience_since=${editor.value.reviewedAudience}`;
        const result = await api<Campaign>('GET', `/api/campaigns/${id}${since}`);
        if (result.ok) {
            const before = campaign.value;
            take(result.data);
            if (before !== null && before.revision.number !== result.data.revision.number && !dirty.value) {
                notice.value = {
                    kind: 'warning',
                    message: `Kampanya başka bir yerde güncellendi; revizyon ${result.data.revision.number} gösteriliyor.`,
                };
            }
        } else if (campaign.value === null) {
            loadError.value = result.status === 404 ? 'Kampanya bulunamadı.' : result.error.message;
        }
    }

    async function save(): Promise<void> {
        if (editor.value === null || saving.value) {
            return;
        }
        saving.value = true;
        notice.value = null;
        const result = await api<Campaign>('POST', `/api/campaigns/${id}/revisions`, {
            base_revision: editor.value.baseRevision,
            ...editor.value.texts,
        });
        saving.value = false;

        if (result.ok) {
            saveErrors.value = {};
            // The saved texts are now the base, even if the server normalised them.
            editor.value = adopt(editor.value, result.data);
            take(result.data);
            notice.value = {
                kind: 'success',
                message:
                    result.status === 201
                        ? `Revizyon ${result.data.revision.number} kaydedildi.`
                        : 'Değişiklik yoktu; yeni revizyon oluşturulmadı.',
            };
            return;
        }

        saveErrors.value = result.error.errors;
        if (result.error.campaign !== undefined) {
            take(result.error.campaign);
        }
        notice.value = { kind: result.status === 409 ? 'warning' : 'error', message: result.error.message };
    }

    /** Keeps the texts on screen and makes the latest revision their base, so the next save replaces it. */
    function keepMine(): void {
        if (editor.value !== null && campaign.value !== null) {
            editor.value = {
                ...editor.value,
                baseRevision: campaign.value.revision.number,
                baseTexts: copyTexts(campaign.value.revision),
            };
            notice.value = null;
        }
    }

    /** Drops the unsaved texts and shows the latest saved revision. */
    function discard(): void {
        if (campaign.value !== null) {
            editor.value = adopt(editor.value, campaign.value);
            saveErrors.value = {};
            take(campaign.value);
            notice.value = null;
        }
    }

    async function approve(): Promise<void> {
        if (editor.value === null || blockers.value.length > 0) {
            return;
        }
        approving.value = true;
        notice.value = null;
        const result = await api<Campaign>('POST', `/api/campaigns/${id}/approval`, {
            revision: editor.value.baseRevision,
            audience_version: editor.value.reviewedAudience,
        });
        approving.value = false;

        if (result.ok) {
            take(result.data);
            notice.value = { kind: 'success', message: `Revizyon ${result.data.approved_revision} onaylandı.` };
            return;
        }

        if (result.error.campaign !== undefined) {
            take(result.error.campaign);
        }
        saveErrors.value = result.error.errors;
        notice.value = {
            kind: result.status === 409 ? 'warning' : 'error',
            message: `Onay verilmedi: ${result.error.message}`,
        };
    }

    /** The marketer has looked at the changes and the current audience; approvals now name the current one. */
    function markAudienceReviewed(): void {
        if (editor.value !== null && campaign.value !== null) {
            editor.value = reviewAudience(editor.value, campaign.value);
            notice.value = { kind: 'success', message: 'Güncel kitle incelendi; onay artık bu kitleye verilir.' };
        }
    }

    // Preview: the texts on screen, checked and filled in by the server. Only the latest request counts.
    let previewTimer: ReturnType<typeof setTimeout> | undefined;
    let previewController: AbortController | null = null;

    async function refreshPreview(texts: Texts, recipient: number | null): Promise<void> {
        previewController?.abort();
        const controller = new AbortController();
        previewController = controller;
        try {
            const result = await api<Preview>(
                'POST',
                `/api/campaigns/${id}/preview`,
                { recipient_id: recipient, ...texts },
                controller.signal,
            );
            if (previewController !== controller) {
                return;
            }
            preview.value = result.ok ? result.data : null;
            previewError.value = result.ok ? null : result.error.message;
            // Computed with an audience the screen does not show yet: show it.
            if (
                result.ok &&
                campaign.value !== null &&
                result.data.audience_version !== campaign.value.audience.version
            ) {
                void load();
            }
        } catch {
            // Aborted: a newer preview request replaced this one.
        }
    }

    watch(
        [() => editor.value?.texts, previewRecipient],
        ([texts, recipient]) => {
            clearTimeout(previewTimer);
            if (texts !== undefined) {
                const snapshot = copyTexts(texts);
                previewTimer = setTimeout(() => void refreshPreview(snapshot, recipient), PREVIEW_DELAY_MS);
            }
        },
        { deep: true },
    );

    // Another tab may have saved or approved meanwhile: look again whenever this tab comes back into view.
    function onVisible(): void {
        if (document.visibilityState === 'visible' && campaign.value !== null) {
            void load();
        }
    }

    function clearSaveError(field: string): void {
        if (saveErrors.value[field] !== undefined) {
            saveErrors.value = Object.fromEntries(Object.entries(saveErrors.value).filter(([key]) => key !== field));
        }
    }

    function dispose(): void {
        clearTimeout(previewTimer);
        previewController?.abort();
    }

    return {
        campaign,
        editor,
        loadError,
        saving,
        approving,
        notice,
        saveErrors,
        previewRecipient,
        preview,
        previewError,
        dirty,
        conflict,
        audienceChangedSinceReview,
        audienceChanges,
        blockers,
        load,
        save,
        keepMine,
        discard,
        approve,
        markAudienceReviewed,
        onVisible,
        clearSaveError,
        dispose,
    };
}
