<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { onBeforeRouteLeave, RouterLink, useRouter } from 'vue-router';
import AudienceChangesPanel from '@/components/AudienceChangesPanel.vue';
import StateMessage from '@/components/StateMessage.vue';
import { useCampaign } from '@/composables/useCampaign';
import { BLOCKER_TEXT } from '@/lib/campaignEditor';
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
import type { LengthCheck, Member } from '@/types/campaign';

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

/**
 * An approval queues the messages; follow the delivery on its own screen, but only from this screen. If the user has
 * gone elsewhere meanwhile, they stay there: the approval itself is never cancelled and its delivery goes on.
 */
async function approveAndFollow(): Promise<void> {
    clock.value = new Date();
    if (scheduleError.value !== null) {
        return;
    }
    if ((await approve(sendAt.value?.toISOString() ?? null)) && !left) {
        await router.push({ name: 'delivery', params: { id: props.id } });
    }
}
const readOnly = computed(() => approved.value || saving.value || approving.value);

const counts = computed(() => {
    const value = campaign.value?.audience.counts;
    return value === undefined
        ? []
        : [
              { label: 'Eşleşen', value: value.matching },
              { label: 'Ulaşılabilir', value: value.reachable },
              { label: 'SMS', value: value.sms },
              { label: 'E-posta', value: value.email },
          ];
});

// Live checks of the texts on screen come with the preview; the saved revision's checks come with the campaign.
const checks = computed(() => preview.value?.checks ?? campaign.value?.checks ?? null);

function fieldErrors(field: string): string[] {
    const live = (checks.value?.problems ?? [])
        .filter((problem) => problem.field === field)
        .map((problem) => problem.message);
    return [...new Set([...(saveErrors.value[field] ?? []), ...live])];
}

function edited(field: string): void {
    clearSaveError(field);
}

function rendered(check: LengthCheck | undefined): string {
    if (check === undefined) {
        return '';
    }
    return check.recipients === 0
        ? 'bu kanaldan ulaşılabilir alıcı yok'
        : `değerler yerleşince en uzun ${check.longest} / ${check.limit} · ${check.recipients} alıcı`;
}

function memberLabel(member: Member): string {
    const channels = [member.sms_reachable ? 'SMS' : null, member.email_reachable ? 'e-posta' : null].filter(Boolean);
    return `${member.first_name} ${member.last_name} · ${member.city} · ${channels.length ? channels.join(', ') : 'ulaşılamıyor'}`;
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

onBeforeRouteLeave(() => !dirty.value || window.confirm('Kaydedilmemiş değişiklikler var. Sayfadan çıkılsın mı?'));

onMounted(() => {
    void load();
    clockTimer = setInterval(() => (clock.value = new Date()), 15_000);
    window.addEventListener('beforeunload', warnBeforeUnload);
    document.addEventListener('visibilitychange', onVisible);
});

onBeforeUnmount(() => {
    left = true;
    clearInterval(clockTimer);
    window.removeEventListener('beforeunload', warnBeforeUnload);
    document.removeEventListener('visibilitychange', onVisible);
    dispose();
});
</script>

<template>
    <main class="mx-auto max-w-6xl space-y-6 px-4 py-6 sm:py-8">
        <RouterLink to="/" class="link text-sm">← Yeni kampanya</RouterLink>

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
            <header class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-3">
                    <h1 class="text-2xl font-semibold tracking-tight">Kampanya #{{ campaign.id }}</h1>
                    <span
                        class="badge"
                        :class="approved ? 'bg-emerald-100 text-emerald-900' : 'bg-stone-200 text-stone-700'"
                        >{{ approved ? 'Onaylandı' : 'Taslak' }}</span
                    >
                    <RouterLink
                        v-if="approved"
                        :to="{ name: 'delivery', params: { id: campaign.id } }"
                        class="link ml-auto text-sm"
                        >Gönderim panosu →</RouterLink
                    >
                </div>
                <p
                    class="text-sm text-stone-600"
                    data-testid="campaign-state"
                    :data-status="campaign.status"
                    :data-revision="campaign.revision.number"
                >
                    {{ approved ? 'Onaylandı' : 'Taslak' }} · son kaydedilen revizyon {{ campaign.revision.number }} ({{
                        campaign.revision.source === 'generated' ? 'model' : 'düzenleme'
                    }})
                </p>
                <p class="max-w-3xl text-sm text-stone-700">
                    <span class="mr-1 text-stone-500">Brief:</span>{{ campaign.brief }}
                </p>
            </header>

            <p
                v-if="notice"
                data-testid="notice"
                :data-kind="notice.kind"
                class="notice"
                role="status"
                :class="{
                    'border-green-300 bg-green-50 text-green-900': notice.kind === 'success',
                    'border-sky-300 bg-sky-50 text-sky-900': notice.kind === 'info',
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
                    {{ campaign.revision.number }} kaydedildi. Düzenleyicide sizin kaydedilmemiş metniniz duruyor;
                    güncel kaydedilmiş hal:
                </p>
                <p class="rounded-lg bg-white p-2 whitespace-pre-wrap">
                    <span class="mr-1 text-stone-500">SMS:</span>{{ campaign.revision.sms.text }}
                </p>
                <p class="rounded-lg bg-white p-2 whitespace-pre-wrap">
                    <span class="mr-1 text-stone-500">Konu:</span>{{ campaign.revision.email.subject }}
                </p>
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
                        Benim metnimle devam et (kaydedince güncel halin yerine geçer)
                    </button>
                </div>
            </section>

            <section data-testid="audience" class="card space-y-3">
                <h2 class="card-title">Kitle</h2>
                <ul class="list-disc space-y-0.5 pl-5 text-sm">
                    <li v-for="line in campaign.audience.summary" :key="line">{{ line }}</li>
                </ul>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div v-for="item in counts" :key="item.label" class="stat">
                        <dt>{{ item.label }}</dt>
                        <dd :data-testid="`count-${item.label}`">{{ item.value }}</dd>
                    </div>
                </dl>
                <p v-if="approved" class="text-xs text-stone-500">
                    Onaylanan kitle, onay anında saklandığı haliyle gösteriliyor; önizleme de bu bilgileri kullanır.
                    Gönderimde her mesaj için izin ve adres yeniden kontrol edilir. Referans tarihi:
                    {{ campaign.audience.counts.reference_date }}.
                </p>
                <p v-else class="text-xs text-stone-500">
                    Kampanya kaydedildikten sonra kural değişmez; kitle her açılışta güncel veriyle hesaplanır.
                    İncelediğiniz kitle değişirse onay, değişiklikleri inceleyene kadar kapalı kalır. Referans tarihi:
                    {{ campaign.audience.counts.reference_date }}.
                </p>
            </section>

            <AudienceChangesPanel
                v-if="audienceChangedSinceReview"
                :changes="audienceChanges"
                @review="markAudienceReviewed"
            />

            <div class="grid gap-6 lg:grid-cols-2">
                <section class="card space-y-4" data-testid="editor">
                    <h2 class="card-title">Metinler</h2>

                    <div class="space-y-1">
                        <label for="edit-sms" class="label">SMS</label>
                        <textarea
                            id="edit-sms"
                            v-model="editor.texts.sms.text"
                            data-testid="edit-sms"
                            rows="4"
                            :disabled="readOnly"
                            class="field"
                            @input="edited('sms.text')"
                        />
                        <p class="text-xs text-stone-500" data-testid="sms-counter">
                            Şablon: {{ textLength(editor.texts.sms.text) }} karakter ·
                            {{ rendered(checks?.lengths.sms) }}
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

                    <div class="space-y-1">
                        <label for="edit-subject" class="label">E-posta konusu</label>
                        <input
                            id="edit-subject"
                            v-model="editor.texts.email.subject"
                            data-testid="edit-subject"
                            :disabled="readOnly"
                            class="field"
                            @input="edited('email.subject')"
                        />
                        <p class="text-xs text-stone-500" data-testid="subject-counter">
                            Şablon: {{ textLength(editor.texts.email.subject) }} karakter ·
                            {{ rendered(checks?.lengths.email_subject) }}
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

                    <div class="space-y-1">
                        <label for="edit-body" class="label">E-posta gövdesi</label>
                        <textarea
                            id="edit-body"
                            v-model="editor.texts.email.body"
                            data-testid="edit-body"
                            rows="8"
                            :disabled="readOnly"
                            class="field"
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
                        v-if="checks?.missing_values.length"
                        data-testid="missing-values"
                        class="notice list-disc space-y-1 border-amber-300 bg-amber-50 pl-8 text-amber-900"
                    >
                        <li v-for="item in checks.missing_values" :key="`${item.channel}-${item.field}`">
                            {{ item.channel === 'sms' ? 'SMS' : 'E-posta' }}: {{ item.recipients }} alıcıda
                            <code>{{ variable(item.field) }}</code> boş; mesajda boş kalacak.
                        </li>
                    </ul>

                    <div v-if="!approved" class="flex flex-wrap items-center gap-3">
                        <button
                            type="button"
                            data-testid="save"
                            :disabled="!dirty || readOnly"
                            class="btn btn-primary"
                            @click="save"
                        >
                            {{ saving ? 'Kaydediliyor…' : 'Kaydet' }}
                        </button>
                        <button
                            type="button"
                            data-testid="discard"
                            :disabled="!dirty || readOnly"
                            class="btn btn-secondary"
                            @click="discard"
                        >
                            Değişiklikleri geri al
                        </button>
                        <span
                            data-testid="dirty-state"
                            :data-dirty="dirty"
                            class="text-sm"
                            :class="dirty ? 'text-amber-700' : 'text-stone-500'"
                        >
                            {{ dirty ? 'Kaydedilmemiş değişiklikler var' : 'Tüm değişiklikler kaydedildi' }}
                        </span>
                    </div>
                </section>

                <section class="card space-y-4" data-testid="preview">
                    <h2 class="card-title">Önizleme</h2>
                    <div class="space-y-1">
                        <label for="preview-recipient" class="label">Örnek alıcı</label>
                        <select
                            id="preview-recipient"
                            v-model="previewRecipient"
                            data-testid="preview-recipient"
                            class="field"
                        >
                            <option v-for="member in campaign.samples" :key="member.id" :value="member.id">
                                {{ memberLabel(member) }}
                            </option>
                        </select>
                        <p v-if="campaign.samples.length === 0" class="text-xs text-stone-500">
                            Kitlede kimse yok; önizlenecek alıcı yok.
                        </p>
                    </div>
                    <p class="text-xs text-stone-500">
                        Önizleme düzenleyicideki metni gösterir (kaydedilmemiş olsa da). Onay yalnızca kaydedilmiş
                        revizyon için verilir.
                    </p>
                    <p v-if="previewError" class="text-sm text-red-700">{{ previewError }}</p>

                    <template v-if="preview?.rendered && preview.recipient">
                        <article class="space-y-1 rounded-lg border border-stone-200 bg-stone-50 p-4">
                            <h3 class="text-sm font-medium">
                                SMS ·
                                {{ preview.recipient.sms_reachable ? preview.recipient.phone : 'gönderilmez' }}
                            </h3>
                            <p v-if="!preview.recipient.sms_reachable" class="text-xs text-amber-800">
                                Bu alıcıya SMS gitmez (izin ya da numara yok).
                            </p>
                            <p
                                data-testid="preview-sms"
                                class="rounded-2xl rounded-bl-sm bg-white p-3 text-sm whitespace-pre-wrap shadow-xs"
                            >
                                {{ preview.rendered.sms.text }}
                            </p>
                            <p
                                class="text-xs"
                                :class="
                                    preview.rendered.sms.length > preview.rendered.sms.limit
                                        ? 'text-red-700'
                                        : 'text-stone-500'
                                "
                            >
                                {{ preview.rendered.sms.length }} / {{ preview.rendered.sms.limit }} karakter
                            </p>
                        </article>
                        <article class="space-y-2 rounded-lg border border-stone-200 bg-stone-50 p-4 text-sm">
                            <h3 class="font-medium">
                                E-posta ·
                                {{ preview.recipient.email_reachable ? preview.recipient.email : 'gönderilmez' }}
                            </h3>
                            <p v-if="!preview.recipient.email_reachable" class="text-xs text-amber-800">
                                Bu alıcıya e-posta gitmez (izin ya da adres yok).
                            </p>
                            <p>
                                <span class="mr-1 text-stone-500">Konu:</span
                                ><span data-testid="preview-subject">{{ preview.rendered.email.subject }}</span>
                                <span class="ml-1 text-xs text-stone-500"
                                    >({{ preview.rendered.email.subject_length }} /
                                    {{ preview.rendered.email.subject_limit }})</span
                                >
                            </p>
                            <p data-testid="preview-body" class="whitespace-pre-wrap">
                                {{ preview.rendered.email.body }}
                            </p>
                        </article>
                    </template>
                </section>
            </div>

            <section data-testid="approval" class="card space-y-3">
                <h2 class="card-title">Onay</h2>
                <template v-if="approved">
                    <p data-testid="approved" class="text-sm text-emerald-800">
                        Revizyon {{ campaign.approved_revision }} onaylandı ({{
                            new Date(campaign.approved_at ?? '').toLocaleString('tr-TR')
                        }}). Metinler artık değiştirilemez; önizleme onaylanan kitleyle yapılır.
                    </p>
                    <p v-if="campaign.scheduled_for" data-testid="approved-schedule" class="text-sm">
                        <template v-if="campaign.schedule_cancelled_at">
                            {{ formatInZone(campaign.scheduled_for, zone) }} için planlanan gönderim iptal edildi;
                            hiçbir mesaj gönderilmedi.
                        </template>
                        <template v-else>
                            Gönderim <strong>{{ formatInZone(campaign.scheduled_for, zone) }}</strong> ({{
                                zoneLabel(new Date(campaign.scheduled_for), zone)
                            }}) için planlandı.
                        </template>
                    </p>
                    <RouterLink
                        :to="{ name: 'delivery', params: { id: campaign.id } }"
                        data-testid="delivery-link"
                        class="btn btn-primary"
                    >
                        Gönderimi takip et →
                    </RouterLink>
                    <p v-if="campaign.approved_audience" data-testid="approved-audience" class="text-sm">
                        Onaylanan kitle: {{ campaign.approved_audience.counts.matching }} kişi;
                        {{ campaign.approved_audience.counts.sms }} SMS,
                        {{ campaign.approved_audience.counts.email }}
                        e-posta alıcısı. Bu liste kişi kişi saklandı; sonraki veri değişiklikleri onu etkilemez.
                    </p>
                </template>
                <template v-else>
                    <fieldset data-testid="send-timing" class="space-y-2" :disabled="approving">
                        <legend class="label">Gönderim zamanı</legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm">
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="timing"
                                    type="radio"
                                    name="send-timing"
                                    value="now"
                                    data-testid="send-now"
                                    @change="clearSaveError('scheduled_for')"
                                />
                                Onaylayınca hemen gönder
                            </label>
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="timing"
                                    type="radio"
                                    name="send-timing"
                                    value="later"
                                    data-testid="send-later"
                                    @change="chooseLater"
                                />
                                İleri bir tarih ve saate planla
                            </label>
                        </div>
                        <div v-if="timing === 'later'" class="space-y-1.5">
                            <label for="send-at" class="label">Tarih ve saat</label>
                            <input
                                id="send-at"
                                v-model="sendAtInput"
                                data-testid="send-at"
                                type="datetime-local"
                                step="60"
                                :min="earliestInput"
                                :max="latestInput"
                                class="field max-w-xs"
                                :aria-invalid="scheduleError !== null"
                                aria-describedby="send-at-zone"
                                @input="clearSaveError('scheduled_for')"
                            />
                            <p id="send-at-zone" data-testid="send-at-zone" class="hint">
                                Saat dilimi: <strong>{{ zone }} ({{ utcOffset(clock, zone) }})</strong>, bu tarayıcının
                                saati. En az 1 dakika, en çok 30 gün ileri bir zaman seçilebilir.
                            </p>
                            <p
                                v-if="sendAt && scheduleError === null"
                                data-testid="send-at-summary"
                                class="text-sm text-stone-700"
                            >
                                Gönderim <strong>{{ formatInZone(sendAt, zone) }}</strong> ({{
                                    zoneLabel(sendAt, zone)
                                }}; {{ utcText(sendAt) }}) başlar. O saate kadar hiçbir mesaj gönderilmez ve plan iptal
                                edilebilir; 60 dakikalık gönderim süresi o saatte başlar.
                            </p>
                            <p v-if="shifted" data-testid="send-at-shifted" class="text-xs text-amber-800">
                                Seçtiğiniz saat o gün saat değişikliği nedeniyle yok; gönderim yukarıdaki saatte başlar.
                            </p>
                            <ul
                                v-if="scheduleError || saveErrors.scheduled_for"
                                data-testid="send-at-error"
                                class="space-y-0.5 text-xs text-red-700"
                            >
                                <li v-if="scheduleError">{{ scheduleError }}</li>
                                <li v-for="error in saveErrors.scheduled_for ?? []" :key="error">{{ error }}</li>
                            </ul>
                        </div>
                    </fieldset>
                    <button
                        type="button"
                        data-testid="approve"
                        :disabled="blockers.length > 0 || scheduleError !== null"
                        class="btn btn-approve"
                        @click="approveAndFollow"
                    >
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
                        class="list-disc space-y-0.5 pl-5 text-sm text-stone-600"
                    >
                        <li v-for="blocker in blockers" :key="blocker" :data-blocker="blocker">
                            {{ BLOCKER_TEXT[blocker] }}
                        </li>
                    </ul>
                    <p v-else class="text-sm text-stone-600">
                        Onay, son kaydedilen metne ve incelediğiniz kitleye verilir:
                        {{ campaign.audience.counts.matching }} kişi; {{ campaign.audience.counts.sms }} SMS,
                        {{ campaign.audience.counts.email }} e-posta alıcısı. Onay anında kitle farklıysa onay verilmez
                        ve değişiklikler gösterilir.
                        {{
                            timing === 'later'
                                ? 'Onaylanınca mesajlar kuyruğa alınır ve seçtiğiniz saati bekler.'
                                : 'Onaylanınca mesajlar hemen kuyruğa alınır ve gönderim başlar.'
                        }}
                    </p>
                </template>
            </section>
        </template>
    </main>
</template>
