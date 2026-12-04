import { computed, ref, watch } from 'vue';
import { api } from '@/lib/api';
import {
    adopt,
    approvalBlockers,
    approvalOutcome,
    audienceChanged,
    copyTexts,
    hasConflict,
    isDirty,
    receive,
    reviewAudience,
    type EditorState,
} from '@/lib/campaignEditor';
import { responseOrder } from '@/lib/responseOrder';
import type { Campaign, Preview, Texts } from '@/types/campaign';

export interface Notice {
    /** `info`: neither success nor failure, e.g. an approval whose outcome is not known yet. */
    kind: 'success' | 'info' | 'warning' | 'error';
    message: string;
}

const PREVIEW_DELAY_MS = 300;
/** How often, and how many times, the server is asked about an approval whose answer was lost. */
const APPROVAL_CHECK_MS = 1500;
const APPROVAL_CHECKS = 6;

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

    // The revision of an approval whose answer was lost and whose outcome is not known yet. Every campaign the
    // screen receives is looked at: once it tells, the notice says so.
    let approvalInDoubt: number | null = null;

    // Answers that arrive late never take the screen back: an approval or a later revision always wins over an
    // answer computed before it, and equal answers are shown in the order they were asked for.
    const order = responseOrder<Campaign>((latest) => [latest.status === 'approved' ? 1 : 0, latest.revision.number]);

    /** Shows the campaign from an answer to request `ticket`, unless something newer is already shown. */
    function take(ticket: number, latest: Campaign): boolean {
        if (!order.accept(ticket, latest)) {
            return false;
        }
        show(latest);
        return true;
    }

    function show(latest: Campaign): void {
        campaign.value = latest;
        if (approvalInDoubt !== null) {
            settleDoubt(latest, approvalInDoubt);
        }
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
        const ticket = order.issue();
        const result = await api<Campaign>('GET', `/api/campaigns/${id}${since}`);
        if (result.ok) {
            const before = campaign.value;
            if (!take(ticket, result.data)) {
                return;
            }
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
        const ticket = order.issue();
        const result = await api<Campaign>('POST', `/api/campaigns/${id}/revisions`, {
            base_revision: editor.value.baseRevision,
            ...editor.value.texts,
            ...(editor.value.textsB === null ? {} : { b: editor.value.textsB }),
        });
        saving.value = false;

        if (result.ok) {
            saveErrors.value = {};
            // The saved texts are now the base, even if the server normalised them, and even if an answer that
            // already shows this revision arrived first.
            editor.value = adopt(editor.value, result.data);
            take(ticket, result.data);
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
            take(ticket, result.error.campaign);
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
                baseTextsB: campaign.value.revision.b === null ? null : copyTexts(campaign.value.revision.b),
            };
            notice.value = null;
        }
    }

    /** Drops the unsaved texts and shows the latest saved revision. */
    function discard(): void {
        if (campaign.value !== null) {
            editor.value = adopt(editor.value, campaign.value);
            saveErrors.value = {};
            show(campaign.value);
            notice.value = null;
        }
    }

    /** True when the campaign was approved: its messages are then queued and sending has started. */
    /** `scheduledFor`: an absolute time (ISO 8601) to start delivery at, or null to start at once (DECISIONS.md §24). */
    async function approve(scheduledFor: string | null = null): Promise<boolean> {
        if (editor.value === null || blockers.value.length > 0) {
            return false;
        }
        approving.value = true;
        notice.value = null;
        const revision = editor.value.baseRevision;
        const ticket = order.issue();
        const result = await api<Campaign>('POST', `/api/campaigns/${id}/approval`, {
            revision,
            audience_version: editor.value.reviewedAudience,
            scheduled_for: scheduledFor,
        });

        if (result.ok) {
            approving.value = false;
            approvalInDoubt = null;
            take(ticket, result.data);
            notice.value = { kind: 'success', message: `Revizyon ${result.data.approved_revision} onaylandı.` };
            return true;
        }

        if (result.error.campaign !== undefined) {
            approving.value = false;
            // Refused with the campaign as it is. If an earlier approval of this revision was in doubt, this tells
            // its outcome (e.g. "already approved": it went through after all).
            const doubted = approvalInDoubt === revision;
            take(ticket, result.error.campaign);
            if (doubted && approvalInDoubt === null) {
                return approvalOutcome(result.error.campaign, revision) === 'approved';
            }
            saveErrors.value = result.error.errors;
            notice.value = {
                kind: result.status === 409 ? 'warning' : 'error',
                message: `Onay verilmedi: ${result.error.message}`,
            };
            return false;
        }

        // No answer, a server error, or a success whose body broke off: the approval may have gone through, or may
        // still be on its way. Ask the server; until it tells, say neither "approved" nor "not approved".
        if (result.status === 0 || result.status >= 500 || result.error.code === 'unreadable_answer') {
            return checkApproval(revision);
        }

        approving.value = false;
        saveErrors.value = result.error.errors;
        notice.value = { kind: 'error', message: `Onay verilmedi: ${result.error.message}` };
        return false;
    }

    async function checkApproval(revision: number): Promise<boolean> {
        approvalInDoubt = revision;
        notice.value = { kind: 'info', message: 'Onay isteğinin cevabı alınamadı; sonucu sunucudan soruluyor…' };

        // A screen that is gone stops asking; the approval itself goes on on the server either way.
        for (let check = 0; check < APPROVAL_CHECKS && approvalInDoubt === revision && !disposed; check++) {
            if (check > 0) {
                await new Promise((resolve) => setTimeout(resolve, APPROVAL_CHECK_MS));
            }
            const ticket = order.issue();
            const latest = await api<Campaign>('GET', `/api/campaigns/${id}`);
            if (latest.ok) {
                take(ticket, latest.data);
            }
        }

        approving.value = false;
        if (approvalInDoubt !== revision) {
            return campaign.value !== null && approvalOutcome(campaign.value, revision) === 'approved';
        }
        notice.value = {
            kind: 'info',
            message:
                'Onayın sonucu henüz belli değil: kampanya şu an onaylı görünmüyor, ama istek sunucuda hâlâ işleniyor ' +
                'olabilir. Sayfayı biraz sonra yenileyin ya da yeniden onaylayın; kampanya iki kez onaylanmaz.',
        };
        return false;
    }

    /** Tells the outcome of the approval in doubt, once the campaign `latest` shows it. */
    function settleDoubt(latest: Campaign, revision: number): void {
        const outcome = approvalOutcome(latest, revision);
        if (outcome === 'unknown') {
            return;
        }
        approvalInDoubt = null;
        notice.value =
            outcome === 'approved'
                ? { kind: 'success', message: `Revizyon ${revision} onaylandı.` }
                : {
                      kind: 'warning',
                      message:
                          outcome === 'approved_other'
                              ? `Onay verilmedi: kampanya bu arada revizyon ${latest.approved_revision} ile onaylandı.`
                              : `Onay verilmedi: bu arada revizyon ${latest.revision.number} kaydedildi; onay yalnızca son revizyona verilir.`,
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
    let disposed = false;

    async function refreshPreview(texts: Texts, textsB: Texts | null, recipient: number | null): Promise<void> {
        previewController?.abort();
        const controller = new AbortController();
        previewController = controller;
        try {
            const result = await api<Preview>(
                'POST',
                `/api/campaigns/${id}/preview`,
                { recipient_id: recipient, ...texts, ...(textsB === null ? {} : { b: textsB }) },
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
        [() => editor.value?.texts, () => editor.value?.textsB, previewRecipient],
        ([texts, textsB, recipient]) => {
            clearTimeout(previewTimer);
            if (texts !== undefined) {
                const snapshot = copyTexts(texts);
                const snapshotB = textsB === undefined || textsB === null ? null : copyTexts(textsB);
                previewTimer = setTimeout(() => void refreshPreview(snapshot, snapshotB, recipient), PREVIEW_DELAY_MS);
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
        disposed = true;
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
