<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { onBeforeRouteLeave, RouterLink, useRouter } from 'vue-router';
import AppIcon from '@/components/AppIcon.vue';
import AudienceChangesPanel from '@/components/AudienceChangesPanel.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import RuleEditor from '@/components/RuleEditor.vue';
import EmailPreview from '@/components/EmailPreview.vue';
import SmsPreview from '@/components/SmsPreview.vue';
import SmsSegmentNote from '@/components/SmsSegmentNote.vue';
import StateMessage from '@/components/StateMessage.vue';
import { useCampaign } from '@/composables/useCampaign';
import {
    BLOCKER_TEXT,
    changedSinceBase,
    isLanguageDirty,
    isVariantDirty,
    type MessageField,
    savedMessage,
    sameRule,
} from '@/lib/campaignEditor';
import {
    browserTimeZone,
    formatInZone,
    fromLocalInput,
    latestTime,
    MIN_LEAD_MS,
    scheduleProblem,
    suggestedTime,
    toLocalInput,
    utcOffset,
    zoneLabel,
} from '@/lib/schedule';
import { textLength } from '@/lib/textLength';
import { smsSegments } from '@/lib/smsSegments';
import type {
    ApprovalContext,
    AudienceCounts,
    Campaign,
    DraftChecks,
    Language,
    LanguageChecks,
    LengthCheck,
    Member,
    MessageTexts,
    RecipientLanguage,
    Texts,
    Variant,
} from '@/types/campaign';

const props = defineProps<{ id: number }>();

const {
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
    previewErrors,
    previewBusy,
    displayedAudience,
    displayedSplit,
    samples,
    ruleDirty,
    editRule,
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
} = useCampaign(props.id);

const router = useRouter();
const approved = computed(() => campaign.value?.status === 'approved');
const abTest = computed(() => campaign.value?.ab_test === true);

/** Set once this screen is gone: a late answer must not take the user away from where they went. */
let left = false;

// When delivery starts (DECISIONS.md §24): at approval, or at a time the user picks on their own clock. The zone is
// always named; the server gets the absolute time.
const zone = browserTimeZone();
const timing = ref<'now' | 'later'>('now');
const sendAtInput = ref('');
const clock = ref(new Date());
let clockTimer: ReturnType<typeof setInterval> | undefined;
const sendAt = computed(() => (timing.value === 'later' ? fromLocalInput(sendAtInput.value) : null));
const scheduleError = computed(() => (timing.value === 'later' ? scheduleProblem(sendAt.value, clock.value) : null));
/** The time typed does not exist on that day (summer time starts): the clock moves it forward. */
const shifted = computed(() => sendAt.value !== null && toLocalInput(sendAt.value) !== sendAtInput.value.slice(0, 16));
const earliestInput = computed(() => toLocalInput(new Date(clock.value.getTime() + MIN_LEAD_MS + 60_000)));
const latestInput = computed(() => toLocalInput(latestTime(clock.value)));

function chooseLater(): void {
    clearSaveError('scheduled_for');
    if (sendAtInput.value === '') {
        sendAtInput.value = toLocalInput(suggestedTime(new Date()));
    }
}

function utcText(at: Date | string): string {
    return `${new Date(at).toISOString().slice(0, 16).replace('T', ' ')} UTC`;
}

interface ApprovalReview {
    context: ApprovalContext;
    summary: string[];
    counts: AudienceCounts;
    languages: Campaign['audience']['languages'];
    split: Campaign['split'];
}
const approvalReview = ref<ApprovalReview | null>(null);
const approvalStale = computed(
    () =>
        approvalReview.value !== null &&
        (blockers.value.length > 0 ||
            editor.value?.baseRevision !== approvalReview.value.context.revision ||
            editor.value?.reviewedAudience !== approvalReview.value.context.audience_version ||
            campaign.value?.revision.number !== approvalReview.value.context.revision ||
            campaign.value?.audience.version !== approvalReview.value.context.audience_version),
);
const approvalTimeError = computed(() =>
    approvalReview.value?.context.scheduled_for
        ? scheduleProblem(new Date(approvalReview.value.context.scheduled_for), clock.value)
        : null,
);

function beginApproval(): void {
    clock.value = new Date();
    if (!campaign.value || !editor.value || blockers.value.length || scheduleError.value !== null) return;
    const current = campaign.value;
    // Freeze exactly what is shown. A later GET must never silently replace this approval's revision or audience.
    approvalReview.value = {
        context: {
            revision: editor.value.baseRevision,
            audience_version: editor.value.reviewedAudience,
            scheduled_for: sendAt.value?.toISOString() ?? null,
        },
        summary: [...current.audience.summary],
        counts: { ...current.audience.counts },
        languages: { ...current.audience.languages },
        split: current.split === null ? null : { a: { ...current.split.a }, b: { ...current.split.b } },
    };
}

async function approveAndFollow(): Promise<void> {
    clock.value = new Date();
    if (approvalReview.value === null || approvalStale.value || approvalTimeError.value !== null) return;
    const context = { ...approvalReview.value.context };
    approvalReview.value = null;
    // Closing this dialog is not cancellation of an accepted approval. Navigation stays possible while it runs.
    if ((await approve(context)) && !left) {
        await router.push({ name: 'delivery', params: { id: props.id } });
    }
}
const leaveOpen = ref(false);
let leaveAnswer: ((answer: boolean) => void) | null = null;
function answerLeave(answer: boolean): void {
    leaveOpen.value = false;
    leaveAnswer?.(answer);
    leaveAnswer = null;
}
const readOnly = computed(() => approved.value || saving.value || approving.value);

const counts = computed(() => {
    const value = displayedAudience.value?.counts;
    return value === undefined
        ? []
        : [
              { label: 'Eşleşen', value: value.matching },
              { label: 'Ulaşılabilir', value: value.reachable },
              { label: 'SMS', value: value.sms },
              { label: 'E-posta', value: value.email },
          ];
});

// A/B campaigns (DECISIONS.md §25): the editor and the preview show one variant at a time. Variant A's texts and
// checks are at the top of the campaign, variant B's under `b`; B's field errors are keyed `b.sms.text`, ….
const VARIANTS: Variant[] = ['a', 'b'];
const variant = ref<Variant>('a');
const shownVariant = computed<Variant>(() => (abTest.value ? variant.value : 'a'));
const prefix = computed(() => (shownVariant.value === 'b' ? 'b.' : ''));

// Languages (DECISIONS.md §26): every content has Turkish and English texts, edited one language at a time. The
// English ones are under `en` in the texts, the checks and the field errors (`en.sms.text`, `b.en.sms.text`).
const LANGUAGES: { key: Language; label: string }[] = [
    { key: 'tr', label: 'Türkçe' },
    { key: 'en', label: 'İngilizce' },
];
const FIELDS = ['sms.text', 'email.subject', 'email.body'];
const language = ref<Language>('tr');
const languagePath = (lang: Language): string => (lang === 'en' ? 'en.' : '');

/** The content of the variant on screen, in both languages. */
const content = computed<Texts | null>(() =>
    editor.value === null ? null : shownVariant.value === 'b' ? editor.value.textsB : editor.value.texts,
);
/** A tab as a conflict names it: "B · İngilizce", or only the language when there is no A/B. */
const tabName = (which: Variant, lang: Language): string =>
    (abTest.value ? `${which.toUpperCase()} · ` : '') + (LANGUAGES.find((item) => item.key === lang)?.label ?? lang);
const FIELD_NAMES: Record<MessageField, string> = { sms: 'SMS', subject: 'konu', body: 'gövde' };
/** With a conflict: what is now saved on the tab on screen, and what the newer revision changed anywhere. */
const conflictSaved = computed<MessageTexts | null>(() =>
    campaign.value === null ? null : savedMessage(campaign.value, shownVariant.value, language.value),
);
const conflictChanges = computed<string[]>(() =>
    editor.value === null || campaign.value === null
        ? []
        : changedSinceBase(editor.value, campaign.value).map(
              (part) =>
                  `${tabName(part.variant, part.language)}: ${part.fields.map((field) => FIELD_NAMES[field]).join(', ')}`,
          ),
);

/** The texts being edited: the variant and the language on screen. */
const texts = computed<MessageTexts | null>(() =>
    content.value === null ? null : language.value === 'en' ? content.value.en : content.value,
);

// Live checks of the texts on screen come with the preview; the saved revision's checks come with the campaign.
function checksOf(which: Variant): DraftChecks | null {
    return which === 'b'
        ? (preview.value?.checks_b ?? (ruleDirty.value ? null : campaign.value?.checks_b) ?? null)
        : (preview.value?.checks ?? (ruleDirty.value ? null : campaign.value?.checks) ?? null);
}
const checks = computed(() => checksOf(shownVariant.value));
/** Lengths and blank values of the language on screen, measured with the people who get it. */
const languageChecks = computed<LanguageChecks | null>(() =>
    checks.value === null ? null : language.value === 'en' ? checks.value.en : checks.value,
);

function fieldErrors(field: string, which: Variant = shownVariant.value, lang: Language = language.value): string[] {
    // An approved campaign's texts can no longer change: there is nothing to fix.
    if (approved.value) {
        return [];
    }
    const path = `${languagePath(lang)}${field}`;
    const live = (checksOf(which)?.problems ?? [])
        .filter((problem) => problem.field === path)
        .map((problem) => problem.message);
    return [...new Set([...(saveErrors.value[`${which === 'b' ? 'b.' : ''}${path}`] ?? []), ...live])];
}

/** Problems in one language of a variant, for the marks on the tabs. */
function languageProblems(lang: Language, which: Variant = shownVariant.value): number {
    return FIELDS.reduce((sum, field) => sum + fieldErrors(field, which, lang).length, 0);
}

/** Problems in a variant, in either language. */
function variantProblems(which: Variant): number {
    return languageProblems('tr', which) + languageProblems('en', which);
}

function languageDirty(lang: Language): boolean {
    if (editor.value === null) {
        return false;
    }
    return shownVariant.value === 'b'
        ? isLanguageDirty(editor.value.textsB, editor.value.baseTextsB, lang)
        : isLanguageDirty(editor.value.texts, editor.value.baseTexts, lang);
}

function edited(field: string): void {
    clearSaveError(`${prefix.value}${languagePath(language.value)}${field}`);
}

const LANGUAGE_NAME: Record<Language, string> = { tr: 'Türkçe', en: 'İngilizce' };

/** Why a previewed person gets the language they get: their stored locale, and whether Turkish is the default. */
function localeText(value: RecipientLanguage): string {
    if (value.locale === null) {
        return 'kayıtlı dil bilgisi yok';
    }
    if (value.locale.trim() === '') {
        return 'kayıtlı dili boş; varsayılan Türkçe';
    }
    return value.fallback
        ? `kayıtlı dili „${value.locale}“ desteklenmiyor; varsayılan Türkçe`
        : `kayıtlı dili „${value.locale}“`;
}

const rendered = computed(() =>
    shownVariant.value === 'b' ? (preview.value?.rendered_b ?? null) : preview.value?.rendered,
);

function lengthText(check: LengthCheck | undefined): string {
    if (check === undefined) {
        return '';
    }
    return check.recipients === 0
        ? 'bu kanaldan ulaşılabilir alıcı yok'
        : `değerler yerleşince en uzun ${check.longest} / ${check.limit} · ${check.recipients} alıcı`;
}

function memberLabel(member: Member): string {
    const channels = [member.sms_reachable ? 'SMS' : null, member.email_reachable ? 'e-posta' : null].filter(Boolean);
    return `${member.first_name} ${member.last_name} (${member.city}): ${channels.length ? channels.join(', ') : 'ulaşılamıyor'} · ${LANGUAGE_NAME[member.language]}`;
}

function variable(name: string): string {
    return `{{${name}}}`;
}

function retryLoad(): void {
    loadError.value = null;
    void load();
}

function warnBeforeUnload(event: BeforeUnloadEvent): void {
    if (dirty.value) {
        event.preventDefault();
    }
}

onBeforeRouteLeave(() => {
    if (!dirty.value) return true;
    // A second navigation replaces the first question; neither promise is left unresolved.
    leaveAnswer?.(false);
    leaveOpen.value = true;
    return new Promise<boolean>((resolve) => {
        leaveAnswer = resolve;
    });
});

onMounted(() => {
    void load();
    clockTimer = setInterval(() => (clock.value = new Date()), 15_000);
    window.addEventListener('beforeunload', warnBeforeUnload);
    document.addEventListener('visibilitychange', onVisible);
});

onBeforeUnmount(() => {
    left = true;
    answerLeave(false);
    clearInterval(clockTimer);
    window.removeEventListener('beforeunload', warnBeforeUnload);
    document.removeEventListener('visibilitychange', onVisible);
    dispose();
});
</script>

<template>
    <main class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        <nav class="flex items-center gap-1.5 text-sm text-ink-muted" aria-label="Konum">
            <RouterLink to="/campaigns" class="hover:text-ink">Kampanyalar</RouterLink>
            <AppIcon name="chevron" class="size-3.5" />
            <span class="text-ink">Kampanya #{{ id }}</span>
        </nav>

        <StateMessage
            v-if="loadError"
            data-testid="load-error"
            kind="error"
            :title="loadError"
            retry-label="Yeniden dene"
            @retry="retryLoad"
        />
        <StateMessage v-else-if="!campaign" kind="loading" title="Kampanya yükleniyor…" />

        <template v-if="campaign && editor">
            <header class="space-y-3">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="page-title">Kampanya #{{ campaign.id }}</h1>
                    <span
                        class="badge"
                        :class="
                            approved ? 'bg-accent-soft text-accent-strong' : 'bg-white text-ink-soft ring-1 ring-line'
                        "
                        >{{ approved ? 'Onaylandı' : 'Taslak' }}</span
                    >
                    <span v-if="abTest" class="badge bg-variant-a-soft text-variant-a" data-testid="ab-badge"
                        ><AppIcon name="split" class="size-3.5" /> A/B testi</span
                    >
                    <RouterLink
                        v-if="approved"
                        :to="{ name: 'delivery', params: { id: campaign.id } }"
                        class="btn btn-secondary btn-small ml-auto"
                        ><AppIcon name="pulse" /> Gönderim panosu</RouterLink
                    >
                </div>
                <p
                    class="text-sm text-ink-muted"
                    data-testid="campaign-state"
                    :data-status="campaign.status"
                    :data-revision="campaign.revision.number"
                >
                    Son kaydedilen revizyon {{ campaign.revision.number }} ({{
                        campaign.revision.source === 'generated' ? 'model' : 'düzenleme'
                    }})
                </p>
                <blockquote
                    class="max-w-3xl border-l-2 border-accent/50 pl-3 text-[15px] leading-relaxed text-ink-soft"
                >
                    {{ campaign.brief }}
                </blockquote>
            </header>

            <p
                v-if="notice"
                data-testid="notice"
                :data-kind="notice.kind"
                class="notice"
                role="status"
                :class="{
                    'border-emerald-200 bg-emerald-50 text-emerald-900': notice.kind === 'success',
                    'border-sky-200 bg-sky-50 text-sky-900': notice.kind === 'info',
                    'border-amber-300 bg-amber-50 text-amber-900': notice.kind === 'warning',
                    'border-red-200 bg-red-50 text-red-900': notice.kind === 'error',
                }"
            >
                {{ notice.message }}
            </p>

            <section
                v-if="conflict"
                data-testid="conflict"
                class="notice space-y-2 border-amber-300 bg-amber-50 text-amber-900"
            >
                <p class="font-medium">
                    Siz revizyon {{ editor.baseRevision }} üzerinde düzenlerken başka bir yerde revizyon
                    {{ campaign.revision.number }} kaydedildi. Düzenleyicide sizin kaydedilmemiş kuralınız ve
                    metinleriniz duruyor.
                </p>
                <p v-if="conflictChanges.length > 0" data-testid="conflict-changes">
                    Revizyon {{ campaign.revision.number }} şunları değiştirdi: {{ conflictChanges.join('; ') }}.
                </p>
                <p v-if="!sameRule(editor.baseRule, campaign.revision.rule)" data-testid="conflict-rule">
                    Kitle kuralı da değişti. Güncel kayıt: {{ campaign.audience.summary.join(' · ') }}
                </p>
                <template v-if="conflictSaved">
                    <p data-testid="conflict-tab">
                        Açık sekmenin ({{ tabName(shownVariant, language) }}) güncel kaydedilmiş hali:
                    </p>
                    <p data-testid="conflict-sms" class="rounded-lg bg-white p-2 whitespace-pre-wrap">
                        <span class="mr-1 text-ink-muted">SMS:</span>{{ conflictSaved.sms.text }}
                    </p>
                    <p data-testid="conflict-subject" class="rounded-lg bg-white p-2 whitespace-pre-wrap">
                        <span class="mr-1 text-ink-muted">Konu:</span>{{ conflictSaved.email.subject }}
                    </p>
                    <p
                        data-testid="conflict-body"
                        class="max-h-40 overflow-auto rounded-lg bg-white p-2 whitespace-pre-wrap"
                    >
                        <span class="mr-1 text-ink-muted">Gövde:</span>{{ conflictSaved.email.body }}
                    </p>
                </template>
                <div class="flex flex-wrap gap-2">
                    <button
                        type="button"
                        data-testid="load-latest"
                        class="btn btn-secondary btn-small"
                        @click="discard"
                    >
                        Güncel hali yükle (benim değişikliklerim silinir)
                    </button>
                    <button type="button" data-testid="keep-mine" class="btn btn-secondary btn-small" @click="keepMine">
                        Benim değişikliklerimle devam et (kaydedince güncel halin yerine geçer)
                    </button>
                </div>
            </section>

            <section data-testid="audience" class="card space-y-4">
                <div class="flex items-center gap-2">
                    <AppIcon name="users" class="text-ink-muted" />
                    <h2 class="card-title">Kitle</h2>
                    <span class="hint ml-auto">Referans tarihi {{ campaign.audience.counts.reference_date }}</span>
                </div>
                <RuleEditor
                    v-if="!approved"
                    :model-value="editor.rule"
                    :cities="campaign.rule_options?.cities ?? []"
                    :disabled="readOnly"
                    :max-conditions="campaign.rule_options?.max_conditions ?? 10"
                    :max-days="campaign.rule_options?.max_days ?? 365"
                    :errors="{ ...saveErrors, ...previewErrors }"
                    @update:model-value="editRule"
                />
                <p
                    v-if="ruleDirty"
                    data-testid="candidate-audience"
                    class="notice border-amber-200 bg-amber-50 text-amber-900"
                    role="status"
                >
                    {{
                        previewBusy
                            ? 'Yeni kitle hesaplanıyor…'
                            : previewError
                              ? 'Yeni kural doğrulanamadı; eski kitle kullanılmıyor.'
                              : 'Kaydedilmemiş kuralın kitlesi gösteriliyor. Kitle değiştiği için mesajları yeniden inceleyip kural ve metinleri birlikte kaydedin.'
                    }}
                </p>
                <template v-if="displayedAudience">
                    <ul class="flex flex-wrap gap-1.5 text-sm">
                        <li
                            v-for="line in displayedAudience.summary"
                            :key="line"
                            class="rounded-lg bg-paper px-2.5 py-1 text-ink"
                        >
                            {{ line }}
                        </li>
                    </ul>
                    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div v-for="item in counts" :key="item.label" class="stat">
                            <dt>{{ item.label }}</dt>
                            <dd :data-testid="`count-${item.label}`">{{ item.value }}</dd>
                        </div>
                    </dl>
                    <p
                        data-testid="languages"
                        :data-tr="displayedAudience.languages.tr"
                        :data-en="displayedAudience.languages.en"
                        :data-fallback="displayedAudience.languages.fallback"
                        class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-soft"
                    >
                        <AppIcon name="globe" class="text-ink-muted" />
                        <span
                            ><strong class="text-ink tabular-nums">{{ displayedAudience.languages.tr }}</strong> kişi
                            Türkçe</span
                        >
                        <span
                            ><strong class="text-ink tabular-nums">{{ displayedAudience.languages.en }}</strong> kişi
                            İngilizce</span
                        >
                        <span v-if="displayedAudience.languages.fallback > 0" class="hint">
                            Türkçe alanların {{ displayedAudience.languages.fallback }} kişisinin kayıtlı dili boş ya da
                            desteklenmiyor.
                        </span>
                    </p>
                    <div
                        v-if="displayedSplit"
                        data-testid="split"
                        :data-a="displayedSplit.a.people"
                        :data-b="displayedSplit.b.people"
                        class="grid gap-2 sm:grid-cols-2"
                    >
                        <p
                            v-for="key in VARIANTS"
                            :key="key"
                            class="flex items-center gap-3 rounded-lg px-3 py-2 text-sm"
                            :class="key === 'a' ? 'variant-a' : 'variant-b'"
                        >
                            <span class="variant-dot" :class="key === 'a' ? 'bg-variant-a' : 'bg-variant-b'">{{
                                key.toUpperCase()
                            }}</span>
                            <span class="text-ink">
                                <strong class="tabular-nums">{{ displayedSplit[key].people }} kişi</strong>
                                <span class="text-ink-soft">
                                    ({{ displayedSplit[key].sms }} SMS, {{ displayedSplit[key].email }} e-posta)</span
                                >
                            </span>
                        </p>
                    </div>
                </template>
                <p v-if="approved" class="hint">
                    Onaylanan kitle, onay anında saklandığı haliyle gösteriliyor; önizleme de bu bilgileri kullanır.
                    Gönderimde her mesaj için izin ve adres yeniden kontrol edilir.
                    <template v-if="abTest">Varyantlar onayda kişi kişi saklandı.</template>
                </p>
                <p v-else class="hint">
                    Kural ve metinler birlikte yeni bir revizyona kaydedilir; onaydan sonra değiştirilemez.
                    İncelediğiniz kitle değişirse onay, değişiklikleri inceleyene kadar kapalı kalır.
                    <template v-if="abTest">
                        Varyant bölünmesi kişi bazındadır ve onay anındaki kitleyle kesinleşir.</template
                    >
                </p>
            </section>

            <AudienceChangesPanel
                v-if="audienceChangedSinceReview"
                :changes="audienceChanges"
                @review="markAudienceReviewed"
            />

            <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <section class="card space-y-5" data-testid="editor">
                    <div class="flex flex-wrap items-center gap-3">
                        <h2 class="card-title">İçerik</h2>
                        <div v-if="abTest" class="tabs ml-auto" role="tablist" aria-label="Varyant">
                            <button
                                v-for="key in VARIANTS"
                                :id="`variant-tab-${key}`"
                                :key="key"
                                type="button"
                                role="tab"
                                class="tab"
                                :data-testid="`variant-tab-${key}`"
                                :aria-selected="variant === key"
                                aria-controls="variant-panel"
                                @click="variant = key"
                            >
                                <span class="variant-dot" :class="key === 'a' ? 'bg-variant-a' : 'bg-variant-b'">{{
                                    key.toUpperCase()
                                }}</span>
                                Varyant {{ key.toUpperCase() }}
                                <span
                                    v-if="variantProblems(key) > 0"
                                    class="size-1.5 rounded-full bg-red-600"
                                    :title="`${variantProblems(key)} sorun`"
                                ></span>
                                <span
                                    v-else-if="isVariantDirty(editor, key)"
                                    class="size-1.5 rounded-full bg-amber-500"
                                    title="Kaydedilmemiş değişiklik"
                                ></span>
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="texts"
                        id="variant-panel"
                        :role="abTest ? 'tabpanel' : undefined"
                        :aria-labelledby="abTest ? `variant-tab-${shownVariant}` : undefined"
                        :data-variant="shownVariant"
                        :data-language="language"
                        class="space-y-5"
                    >
                        <div class="flex flex-wrap items-center gap-3">
                            <div class="tabs" role="tablist" aria-label="Dil">
                                <button
                                    v-for="item in LANGUAGES"
                                    :id="`language-tab-${item.key}`"
                                    :key="item.key"
                                    type="button"
                                    role="tab"
                                    class="tab"
                                    :data-testid="`language-tab-${item.key}`"
                                    :aria-selected="language === item.key"
                                    @click="language = item.key"
                                >
                                    <span class="lang-code">{{ item.key.toUpperCase() }}</span>
                                    {{ item.label }}
                                    <span
                                        v-if="languageProblems(item.key) > 0"
                                        class="size-1.5 rounded-full bg-red-600"
                                        :title="`${languageProblems(item.key)} sorun`"
                                    ></span>
                                    <span
                                        v-else-if="languageDirty(item.key)"
                                        class="size-1.5 rounded-full bg-amber-500"
                                        title="Kaydedilmemiş değişiklik"
                                    ></span>
                                </button>
                            </div>
                            <p class="hint">
                                Herkes kayıtlı diline göre Türkçe ya da İngilizce metni alır; dili boş ya da
                                desteklenmiyorsa Türkçe.
                            </p>
                        </div>

                        <div class="space-y-1.5">
                            <label for="edit-sms" class="label flex items-center gap-2"
                                ><AppIcon name="sms" class="text-ink-muted" /> SMS</label
                            >
                            <textarea
                                id="edit-sms"
                                v-model="texts.sms.text"
                                data-testid="edit-sms"
                                rows="4"
                                :disabled="readOnly"
                                class="field leading-relaxed"
                                :aria-invalid="fieldErrors('sms.text').length > 0"
                                @input="edited('sms.text')"
                            />
                            <p class="hint tabular-nums" data-testid="sms-counter">
                                Şablon {{ textLength(texts.sms.text) }} karakter ·
                                {{ lengthText(languageChecks?.lengths.sms) }}
                            </p>
                            <SmsSegmentNote
                                :value="smsSegments(texts.sms.text.normalize('NFC'))"
                                label="Şablon tahmini"
                                data-testid="sms-template-segments"
                            />
                            <p class="hint">Kişisel bilgiler yerleşince parça sayısı değişebilir.</p>
                            <p
                                v-if="languageChecks && (preview || !dirty) && !previewBusy && !previewError"
                                class="hint"
                                data-testid="sms-audience-segments"
                            >
                                <template v-if="languageChecks.lengths.sms.recipients > 0">
                                    Bu dilin SMS kitlesinde bu metinle kişi başına en fazla
                                    {{ languageChecks.sms_segments.max }} parça;
                                    {{ languageChecks.sms_segments.multipart }} alıcıda birden fazla parça.
                                    <span v-if="abTest">A/B bölünmesinden önceki tahmin.</span>
                                </template>
                                <template v-else>Bu dilde SMS ile ulaşılabilir alıcı yok.</template>
                            </p>
                            <ul
                                v-if="fieldErrors('sms.text').length"
                                data-testid="errors-sms"
                                class="space-y-0.5 text-xs text-red-700"
                            >
                                <li
                                    v-for="message in fieldErrors('sms.text')"
                                    :key="message"
                                    class="first-letter:uppercase"
                                >
                                    {{ message }}
                                </li>
                            </ul>
                        </div>

                        <div class="space-y-1.5">
                            <label for="edit-subject" class="label flex items-center gap-2"
                                ><AppIcon name="mail" class="text-ink-muted" /> E-posta konusu</label
                            >
                            <input
                                id="edit-subject"
                                v-model="texts.email.subject"
                                data-testid="edit-subject"
                                :disabled="readOnly"
                                class="field"
                                :aria-invalid="fieldErrors('email.subject').length > 0"
                                @input="edited('email.subject')"
                            />
                            <p class="hint tabular-nums" data-testid="subject-counter">
                                Şablon {{ textLength(texts.email.subject) }} karakter ·
                                {{ lengthText(languageChecks?.lengths.email_subject) }}
                            </p>
                            <ul
                                v-if="fieldErrors('email.subject').length"
                                data-testid="errors-subject"
                                class="space-y-0.5 text-xs text-red-700"
                            >
                                <li
                                    v-for="message in fieldErrors('email.subject')"
                                    :key="message"
                                    class="first-letter:uppercase"
                                >
                                    {{ message }}
                                </li>
                            </ul>
                        </div>

                        <div class="space-y-1.5">
                            <label for="edit-body" class="label">E-posta gövdesi</label>
                            <textarea
                                id="edit-body"
                                v-model="texts.email.body"
                                data-testid="edit-body"
                                rows="9"
                                :disabled="readOnly"
                                class="field leading-relaxed"
                                :aria-invalid="fieldErrors('email.body').length > 0"
                                @input="edited('email.body')"
                            />
                            <ul
                                v-if="fieldErrors('email.body').length"
                                data-testid="errors-body"
                                class="space-y-0.5 text-xs text-red-700"
                            >
                                <li
                                    v-for="message in fieldErrors('email.body')"
                                    :key="message"
                                    class="first-letter:uppercase"
                                >
                                    {{ message }}
                                </li>
                            </ul>
                        </div>

                        <ul
                            v-if="languageChecks?.missing_values.length && !approved"
                            data-testid="missing-values"
                            class="notice list-disc space-y-1 border-amber-300 bg-amber-50 pl-8 text-amber-900"
                        >
                            <li v-for="item in languageChecks.missing_values" :key="`${item.channel}-${item.field}`">
                                {{ item.channel === 'sms' ? 'SMS' : 'E-posta' }}: {{ item.recipients }} alıcıda
                                <code>{{ variable(item.field) }}</code> boş; mesajda boş kalacak.
                            </li>
                        </ul>
                        <p class="hint">
                            Kullanılabilen değişkenler: <code>{{ variable('first_name') }}</code>,
                            <code>{{ variable('last_name') }}</code>, <code>{{ variable('city') }}</code>.
                        </p>
                    </div>

                    <div
                        v-if="!approved"
                        data-testid="save-bar"
                        class="sticky bottom-0 z-10 -mx-4 -mb-4 flex flex-wrap items-center gap-x-3 gap-y-2 rounded-b-xl border-t border-line bg-white/95 px-4 py-3 backdrop-blur sm:-mx-5 sm:-mb-5 sm:px-5"
                    >
                        <button
                            type="button"
                            data-testid="save"
                            :disabled="!dirty || readOnly"
                            class="btn btn-primary"
                            @click="save"
                        >
                            {{ saving ? 'Kaydediliyor…' : abTest ? 'İki varyantı kaydet' : 'Kaydet' }}
                        </button>
                        <button
                            type="button"
                            data-testid="discard"
                            :disabled="!dirty || readOnly"
                            class="btn btn-ghost"
                            @click="discard"
                        >
                            <span class="sm:hidden">Geri al</span
                            ><span class="hidden sm:inline">Değişiklikleri geri al</span>
                        </button>
                        <span
                            data-testid="dirty-state"
                            :data-dirty="dirty"
                            class="order-first flex w-full items-center gap-1.5 text-sm sm:order-none sm:ml-auto sm:w-auto"
                            :class="dirty ? 'text-amber-700' : 'text-ink-muted'"
                        >
                            <span
                                class="size-1.5 rounded-full"
                                :class="dirty ? 'bg-amber-500' : 'bg-accent'"
                                aria-hidden="true"
                            ></span>
                            {{ dirty ? 'Kaydedilmemiş değişiklikler var' : 'Tüm değişiklikler kaydedildi' }}
                        </span>
                    </div>
                </section>

                <div class="space-y-6">
                    <section class="card space-y-4" data-testid="preview">
                        <div class="flex items-center gap-2">
                            <h2 class="card-title">Önizleme</h2>
                            <span
                                v-if="abTest"
                                class="badge ml-auto"
                                :class="shownVariant === 'a' ? 'variant-a' : 'variant-b'"
                                >Varyant {{ shownVariant.toUpperCase() }}</span
                            >
                        </div>
                        <div class="space-y-1.5">
                            <label for="preview-recipient" class="label">Örnek alıcı</label>
                            <select
                                id="preview-recipient"
                                v-model="previewRecipient"
                                data-testid="preview-recipient"
                                class="field"
                            >
                                <option v-for="member in samples" :key="member.id" :value="member.id">
                                    {{ memberLabel(member) }}
                                </option>
                            </select>
                            <p v-if="samples.length === 0" class="hint">
                                {{
                                    previewBusy
                                        ? 'Örnek alıcılar hesaplanıyor…'
                                        : previewError
                                          ? 'Kitle doğrulanmadan alıcı gösterilmez.'
                                          : 'Kitlede kimse yok; önizlenecek alıcı yok.'
                                }}
                            </p>
                        </div>
                        <p
                            v-if="preview?.recipient && preview.language"
                            data-testid="preview-language"
                            :data-language="preview.language.code"
                            :data-fallback="preview.language.fallback"
                            class="flex items-center gap-2 rounded-lg bg-paper px-3 py-2 text-xs text-ink-soft"
                        >
                            <span class="lang-code">{{ preview.language.code.toUpperCase() }}</span>
                            <span>
                                <strong class="font-medium text-ink">{{ preview.language.label }}</strong>
                                {{ approved ? 'yazıldı' : 'gider' }} ({{ localeText(preview.language) }})<template
                                    v-if="preview.language.code !== language"
                                    >; düzenleyicide {{ LANGUAGE_NAME[language] }} metin açık</template
                                >.
                            </span>
                            <button
                                v-if="preview.language.code !== language"
                                type="button"
                                data-testid="show-recipient-language"
                                class="link ml-auto shrink-0"
                                @click="language = preview.language.code"
                            >
                                {{ preview.language.label }} metni aç
                            </button>
                        </p>
                        <p
                            v-if="abTest && preview?.recipient && preview.recipient_variant"
                            data-testid="preview-variant"
                            :data-variant="preview.recipient_variant"
                            class="flex items-center gap-2 rounded-lg bg-paper px-3 py-2 text-xs text-ink-soft"
                        >
                            <span
                                class="variant-dot"
                                :class="preview.recipient_variant === 'a' ? 'bg-variant-a' : 'bg-variant-b'"
                                >{{ preview.recipient_variant.toUpperCase() }}</span
                            >
                            <span>
                                {{ preview.recipient.first_name }}
                                {{ approved ? 'varyant' : 'onaylanırsa varyant' }}
                                {{ preview.recipient_variant.toUpperCase() }} alır<template
                                    v-if="preview.recipient_variant !== shownVariant"
                                    >; burada varyant {{ shownVariant.toUpperCase() }} gösteriliyor</template
                                >.
                            </span>
                            <button
                                v-if="preview.recipient_variant !== shownVariant"
                                type="button"
                                data-testid="show-recipient-variant"
                                class="link ml-auto shrink-0"
                                @click="variant = preview.recipient_variant"
                            >
                                {{ preview.recipient_variant === 'a' ? "Varyant A'yı göster" : "Varyant B'yi göster" }}
                            </button>
                        </p>
                        <p v-if="previewError" class="text-sm text-red-700">{{ previewError }}</p>

                        <template v-if="rendered && preview?.recipient">
                            <SmsPreview
                                :text="rendered.sms.text"
                                :transport="rendered.sms.transport"
                                text-testid="preview-sms"
                                :to="
                                    preview.recipient.sms_reachable
                                        ? preview.recipient.phone
                                        : 'gönderilmez: izin ya da numara yok'
                                "
                                :muted="!preview.recipient.sms_reachable"
                                :note="`${rendered.sms.length} / ${rendered.sms.limit} karakter`"
                                :note-tone="rendered.sms.length > rendered.sms.limit ? 'error' : 'muted'"
                            />
                            <EmailPreview
                                :subject="rendered.email.subject"
                                :body="rendered.email.body"
                                subject-testid="preview-subject"
                                body-testid="preview-body"
                                :to="
                                    preview.recipient.email_reachable
                                        ? preview.recipient.email
                                        : 'gönderilmez: izin ya da adres yok'
                                "
                                :muted="!preview.recipient.email_reachable"
                                :subject-note="`${rendered.email.subject_length} / ${rendered.email.subject_limit}`"
                                :subject-note-tone="
                                    rendered.email.subject_length > rendered.email.subject_limit ? 'error' : 'muted'
                                "
                            />
                        </template>
                        <p class="hint">
                            Önizleme düzenleyicideki metni gösterir (kaydedilmemiş olsa da). Onay yalnızca kaydedilmiş
                            revizyon için verilir.
                        </p>
                    </section>

                    <section data-testid="approval" class="card space-y-4">
                        <h2 class="card-title">Onay</h2>
                        <template v-if="approved">
                            <p data-testid="approved" class="flex items-start gap-2 text-sm text-accent-strong">
                                <AppIcon name="check" class="mt-0.5" />
                                <span>
                                    Revizyon {{ campaign.approved_revision }} onaylandı ({{
                                        new Date(campaign.approved_at ?? '').toLocaleString('tr-TR')
                                    }}). Metinler artık değiştirilemez; önizleme onaylanan kitleyle yapılır.
                                </span>
                            </p>
                            <p
                                v-if="campaign.scheduled_for"
                                data-testid="approved-schedule"
                                class="rounded-lg bg-paper px-3 py-2 text-sm"
                            >
                                <template v-if="campaign.schedule_cancelled_at">
                                    {{ formatInZone(campaign.scheduled_for, zone) }} için planlanan gönderim iptal
                                    edildi; hiçbir mesaj gönderilmedi.
                                </template>
                                <template v-else>
                                    Gönderim <strong>{{ formatInZone(campaign.scheduled_for, zone) }}</strong> ({{
                                        zoneLabel(new Date(campaign.scheduled_for), zone)
                                    }}) için planlandı.
                                </template>
                            </p>
                            <p
                                v-if="campaign.approved_audience"
                                data-testid="approved-audience"
                                class="text-sm text-ink-soft"
                            >
                                Onaylanan kitle: {{ campaign.approved_audience.counts.matching }} kişi;
                                {{ campaign.approved_audience.counts.sms }} SMS,
                                {{ campaign.approved_audience.counts.email }}
                                e-posta alıcısı. Bu liste kişi kişi saklandı; sonraki veri değişiklikleri onu etkilemez.
                            </p>
                            <RouterLink
                                :to="{ name: 'delivery', params: { id: campaign.id } }"
                                data-testid="delivery-link"
                                class="btn btn-primary w-full"
                            >
                                <AppIcon name="pulse" /> Gönderimi takip et
                            </RouterLink>
                        </template>
                        <template v-else>
                            <fieldset data-testid="send-timing" class="space-y-3" :disabled="approving">
                                <legend class="label mb-2">Gönderim zamanı</legend>
                                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                                    <label
                                        class="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors"
                                        :class="
                                            timing === 'now'
                                                ? 'border-accent bg-accent-soft/60'
                                                : 'border-line hover:border-line-strong'
                                        "
                                    >
                                        <input
                                            v-model="timing"
                                            type="radio"
                                            name="send-timing"
                                            value="now"
                                            data-testid="send-now"
                                            class="accent-accent"
                                            @change="clearSaveError('scheduled_for')"
                                        />
                                        <AppIcon name="send" class="text-ink-muted" />
                                        Hemen gönder
                                    </label>
                                    <label
                                        class="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors"
                                        :class="
                                            timing === 'later'
                                                ? 'border-accent bg-accent-soft/60'
                                                : 'border-line hover:border-line-strong'
                                        "
                                    >
                                        <input
                                            v-model="timing"
                                            type="radio"
                                            name="send-timing"
                                            value="later"
                                            data-testid="send-later"
                                            class="accent-accent"
                                            @change="chooseLater"
                                        />
                                        <AppIcon name="clock" class="text-ink-muted" />
                                        İleri bir zamana planla
                                    </label>
                                </div>
                                <div v-if="timing === 'later'" class="space-y-2">
                                    <label for="send-at" class="label">Tarih ve saat</label>
                                    <input
                                        id="send-at"
                                        v-model="sendAtInput"
                                        data-testid="send-at"
                                        type="datetime-local"
                                        step="60"
                                        :min="earliestInput"
                                        :max="latestInput"
                                        class="field"
                                        :aria-invalid="scheduleError !== null"
                                        aria-describedby="send-at-zone"
                                        @input="clearSaveError('scheduled_for')"
                                    />
                                    <p id="send-at-zone" data-testid="send-at-zone" class="hint">
                                        Saat dilimi: <strong>{{ zone }} ({{ utcOffset(clock, zone) }})</strong>, bu
                                        tarayıcının saati. En az 1 dakika, en çok 30 gün ileri bir zaman seçilebilir.
                                    </p>
                                    <p
                                        v-if="sendAt && scheduleError === null"
                                        data-testid="send-at-summary"
                                        class="rounded-lg bg-paper px-3 py-2 text-sm text-ink-soft"
                                    >
                                        Gönderim <strong class="text-ink">{{ formatInZone(sendAt, zone) }}</strong> ({{
                                            zoneLabel(sendAt, zone)
                                        }}; {{ utcText(sendAt) }}) başlar. O saate kadar hiçbir mesaj gönderilmez ve
                                        plan iptal edilebilir; 60 dakikalık gönderim süresi o saatte başlar.
                                    </p>
                                    <p v-if="shifted" data-testid="send-at-shifted" class="text-xs text-amber-800">
                                        Seçtiğiniz saat o gün saat değişikliği nedeniyle yok; gönderim yukarıdaki saatte
                                        başlar.
                                    </p>
                                    <ul
                                        v-if="scheduleError || saveErrors.scheduled_for"
                                        data-testid="send-at-error"
                                        class="space-y-0.5 text-xs text-red-700"
                                    >
                                        <li v-if="scheduleError">{{ scheduleError }}</li>
                                        <li v-for="error in saveErrors.scheduled_for ?? []" :key="error">
                                            {{ error }}
                                        </li>
                                    </ul>
                                </div>
                            </fieldset>

                            <p v-if="displayedSplit" class="text-xs leading-relaxed text-ink-soft">
                                A/B: onaylanınca kitle kişi bazında bölünür; varyant A {{ displayedSplit.a.people }},
                                varyant B {{ displayedSplit.b.people }} kişiye gider. Herkes iki kanalda da aynı
                                varyantı alır ve bu seçim yeniden denemede ya da yeniden başlatmada değişmez.
                            </p>

                            <button
                                type="button"
                                data-testid="approve"
                                :disabled="blockers.length > 0 || scheduleError !== null"
                                class="btn btn-approve w-full py-2.5"
                                @click="beginApproval"
                            >
                                <AppIcon :name="timing === 'later' ? 'clock' : 'send'" />
                                {{
                                    approving
                                        ? 'Onaylanıyor…'
                                        : timing === 'later'
                                          ? `Onayla ve planla (revizyon ${editor.baseRevision})`
                                          : `Onayla ve gönder (revizyon ${editor.baseRevision})`
                                }}
                            </button>
                            <ul
                                v-if="blockers.length"
                                data-testid="approval-blockers"
                                class="space-y-1 text-sm text-ink-soft"
                            >
                                <li
                                    v-for="blocker in blockers"
                                    :key="blocker"
                                    :data-blocker="blocker"
                                    class="flex items-start gap-2"
                                >
                                    <AppIcon name="alert" class="mt-0.5 text-amber-600" />
                                    {{ BLOCKER_TEXT[blocker] }}
                                </li>
                            </ul>
                            <p v-else class="text-xs leading-relaxed text-ink-muted">
                                Onay, son kaydedilen kurala, metne ve incelediğiniz kitleye verilir:
                                {{ campaign.audience.counts.reachable }} farklı kişi;
                                {{ campaign.audience.counts.sms }} SMS, {{ campaign.audience.counts.email }} e-posta
                                alıcısı. Onay anında kitle farklıysa onay verilmez ve değişiklikler gösterilir.
                                {{
                                    timing === 'later'
                                        ? 'Onaylanınca mesajlar kuyruğa alınır ve seçtiğiniz saati bekler.'
                                        : 'Onaylanınca mesajlar hemen kuyruğa alınır ve gönderim başlar.'
                                }}
                            </p>
                        </template>
                    </section>
                </div>
            </div>
        </template>
        <ConfirmDialog
            id="approval-dialog"
            :open="approvalReview !== null"
            title="Gönderimi onaylıyor musunuz?"
            :confirm-label="approvalReview?.context.scheduled_for ? 'Onayla ve planla' : 'Gönderimi başlat'"
            :disabled="approvalStale || approvalTimeError !== null"
            @cancel="approvalReview = null"
            @confirm="approveAndFollow"
        >
            <template v-if="approvalReview">
                <p>
                    <strong>Revizyon {{ approvalReview.context.revision }}</strong> ·
                    {{ approvalReview.counts.reference_date }} referans tarihine göre
                </p>
                <ul class="list-disc space-y-1 pl-5">
                    <li v-for="line in approvalReview.summary" :key="line">{{ line }}</li>
                </ul>
                <p data-testid="approval-summary" class="rounded-lg bg-paper p-3 text-base">
                    <strong>{{ approvalReview.counts.reachable }} farklı kişiye</strong>,
                    <strong>{{ approvalReview.counts.sms }} SMS</strong> ve
                    <strong>{{ approvalReview.counts.email }} e-posta</strong> gönderilecek.
                </p>
                <p>
                    {{ approvalReview.languages.tr }} kişi Türkçe, {{ approvalReview.languages.en }} kişi İngilizce
                    alacak.
                </p>
                <p v-if="approvalReview.split">
                    A/B: A {{ approvalReview.split.a.people }} kişi, B {{ approvalReview.split.b.people }} kişi.
                </p>
                <p v-if="approvalReview.context.scheduled_for" data-testid="approval-schedule">
                    Gönderim: {{ formatInZone(approvalReview.context.scheduled_for, zone) }} ({{
                        zoneLabel(new Date(approvalReview.context.scheduled_for), zone)
                    }}). {{ utcText(approvalReview.context.scheduled_for) }}
                </p>
                <p v-else>Gönderim onayınızdan sonra başlayacak.</p>
                <p class="hint">
                    Gönderim anında izni geri çekilmiş veya adresi değişmiş alıcılar atlanır; yeni alıcı eklenmez.
                </p>
                <p v-if="approvalStale" class="text-red-700" role="alert">
                    Kural, revizyon veya kitle değişti. Pencereyi kapatıp güncel hali inceleyin.
                </p>
                <p v-if="approvalTimeError" class="text-red-700" role="alert">
                    {{ approvalTimeError }} Pencereyi kapatıp yeni bir zaman seçin.
                </p>
            </template>
        </ConfirmDialog>
        <ConfirmDialog
            id="leave-dialog"
            :open="leaveOpen"
            title="Kaydedilmemiş değişiklikler var"
            confirm-label="Kaydetmeden ayrıl"
            cancel-label="Düzenlemeye dön"
            @cancel="answerLeave(false)"
            @confirm="answerLeave(true)"
        >
            <p>
                Kural ve mesajlarda yaptığınız kaydedilmemiş değişiklikler kaybolacak. Sayfadan ayrılmak istiyor
                musunuz?
            </p>
        </ConfirmDialog>
    </main>
</template>
