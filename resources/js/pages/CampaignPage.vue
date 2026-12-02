<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { onBeforeRouteLeave, RouterLink, useRouter } from 'vue-router';
import AudienceChangesPanel from '@/components/AudienceChangesPanel.vue';
import { useCampaign } from '@/composables/useCampaign';
import { BLOCKER_TEXT } from '@/lib/campaignEditor';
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

/** An approval queues the messages; follow the delivery on its own screen. */
async function approveAndFollow(): Promise<void> {
    if (await approve()) {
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

function warnBeforeUnload(event: BeforeUnloadEvent): void {
    if (dirty.value) {
        event.preventDefault();
    }
}

onBeforeRouteLeave(() => !dirty.value || window.confirm('Kaydedilmemiş değişiklikler var. Sayfadan çıkılsın mı?'));

onMounted(() => {
    void load();
    window.addEventListener('beforeunload', warnBeforeUnload);
    document.addEventListener('visibilitychange', onVisible);
});

onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', warnBeforeUnload);
    document.removeEventListener('visibilitychange', onVisible);
    dispose();
});
</script>

<template>
    <main class="min-h-screen bg-stone-50 px-4 py-8 text-stone-900">
        <div class="mx-auto max-w-5xl space-y-6">
            <RouterLink to="/" class="text-sm text-stone-600 underline">← Yeni kampanya</RouterLink>

            <p
                v-if="loadError"
                data-testid="load-error"
                class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-900"
            >
                {{ loadError }}
            </p>

            <template v-if="campaign && editor">
                <header class="space-y-1">
                    <h1 class="text-2xl font-semibold">Kampanya #{{ campaign.id }}</h1>
                    <p
                        class="text-sm text-stone-600"
                        data-testid="campaign-state"
                        :data-status="campaign.status"
                        :data-revision="campaign.revision.number"
                    >
                        {{ approved ? 'Onaylandı' : 'Taslak' }} · son kaydedilen revizyon
                        {{ campaign.revision.number }} ({{
                            campaign.revision.source === 'generated' ? 'model' : 'düzenleme'
                        }})
                    </p>
                    <p class="text-sm"><span class="mr-1 text-stone-500">Brief:</span>{{ campaign.brief }}</p>
                </header>

                <p
                    v-if="notice"
                    data-testid="notice"
                    :data-kind="notice.kind"
                    class="rounded-md border p-3 text-sm"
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
                    class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900"
                >
                    <p class="font-medium">
                        Siz revizyon {{ editor.baseRevision }} üzerinde düzenlerken başka bir yerde revizyon
                        {{ campaign.revision.number }} kaydedildi. Düzenleyicide sizin kaydedilmemiş metniniz duruyor;
                        güncel kaydedilmiş hal:
                    </p>
                    <p class="whitespace-pre-wrap rounded bg-white p-2">
                        <span class="mr-1 text-stone-500">SMS:</span>{{ campaign.revision.sms.text }}
                    </p>
                    <p class="whitespace-pre-wrap rounded bg-white p-2">
                        <span class="mr-1 text-stone-500">Konu:</span>{{ campaign.revision.email.subject }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            type="button"
                            data-testid="load-latest"
                            class="rounded-md border border-amber-400 bg-white px-3 py-1.5"
                            @click="discard"
                        >
                            Güncel hali yükle (benim değişikliklerim silinir)
                        </button>
                        <button
                            type="button"
                            data-testid="keep-mine"
                            class="rounded-md border border-amber-400 bg-white px-3 py-1.5"
                            @click="keepMine"
                        >
                            Benim metnimle devam et (kaydedince güncel halin yerine geçer)
                        </button>
                    </div>
                </section>

                <section data-testid="audience" class="space-y-3 rounded-md border border-stone-200 bg-white p-4">
                    <h2 class="font-medium">Kitle</h2>
                    <ul class="list-disc space-y-0.5 pl-5 text-sm">
                        <li v-for="line in campaign.audience.summary" :key="line">{{ line }}</li>
                    </ul>
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div v-for="item in counts" :key="item.label" class="rounded bg-stone-100 p-2">
                            <dt class="text-xs text-stone-500">{{ item.label }}</dt>
                            <dd class="text-lg font-semibold" :data-testid="`count-${item.label}`">{{ item.value }}</dd>
                        </div>
                    </dl>
                    <p v-if="approved" class="text-xs text-stone-500">
                        Onaylanan kitle, onay anında saklandığı haliyle gösteriliyor; önizleme de bu bilgileri kullanır.
                        Gönderimde her mesaj için izin ve adres yeniden kontrol edilir. Referans tarihi:
                        {{ campaign.audience.counts.reference_date }}.
                    </p>
                    <p v-else class="text-xs text-stone-500">
                        Kampanya kaydedildikten sonra kural değişmez; kitle her açılışta güncel veriyle hesaplanır.
                        İncelediğiniz kitle değişirse onay, değişiklikleri inceleyene kadar kapalı kalır. Referans
                        tarihi: {{ campaign.audience.counts.reference_date }}.
                    </p>
                </section>

                <AudienceChangesPanel
                    v-if="audienceChangedSinceReview"
                    :changes="audienceChanges"
                    @review="markAudienceReviewed"
                />

                <div class="grid gap-6 lg:grid-cols-2">
                    <section class="space-y-4" data-testid="editor">
                        <h2 class="font-medium">Metinler</h2>

                        <div class="space-y-1">
                            <label for="edit-sms" class="text-sm font-medium">SMS</label>
                            <textarea
                                id="edit-sms"
                                v-model="editor.texts.sms.text"
                                data-testid="edit-sms"
                                rows="4"
                                :disabled="readOnly"
                                class="w-full rounded-md border border-stone-300 bg-white p-2 text-sm disabled:bg-stone-100"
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
                            <label for="edit-subject" class="text-sm font-medium">E-posta konusu</label>
                            <input
                                id="edit-subject"
                                v-model="editor.texts.email.subject"
                                data-testid="edit-subject"
                                :disabled="readOnly"
                                class="w-full rounded-md border border-stone-300 bg-white p-2 text-sm disabled:bg-stone-100"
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
                            <label for="edit-body" class="text-sm font-medium">E-posta gövdesi</label>
                            <textarea
                                id="edit-body"
                                v-model="editor.texts.email.body"
                                data-testid="edit-body"
                                rows="8"
                                :disabled="readOnly"
                                class="w-full rounded-md border border-stone-300 bg-white p-2 text-sm disabled:bg-stone-100"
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
                            class="list-disc space-y-1 rounded-md border border-amber-300 bg-amber-50 p-3 pl-8 text-sm text-amber-900"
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
                                class="rounded-md bg-stone-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-40"
                                @click="save"
                            >
                                {{ saving ? 'Kaydediliyor…' : 'Kaydet' }}
                            </button>
                            <button
                                type="button"
                                data-testid="discard"
                                :disabled="!dirty || readOnly"
                                class="rounded-md border border-stone-300 px-4 py-2 text-sm disabled:opacity-40"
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

                    <section class="space-y-4" data-testid="preview">
                        <h2 class="font-medium">Önizleme</h2>
                        <div class="space-y-1">
                            <label for="preview-recipient" class="text-sm font-medium">Örnek alıcı</label>
                            <select
                                id="preview-recipient"
                                v-model="previewRecipient"
                                data-testid="preview-recipient"
                                class="w-full rounded-md border border-stone-300 bg-white p-2 text-sm"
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
                            <article class="space-y-1 rounded-md border border-stone-200 bg-white p-4">
                                <h3 class="text-sm font-medium">
                                    SMS ·
                                    {{ preview.recipient.sms_reachable ? preview.recipient.phone : 'gönderilmez' }}
                                </h3>
                                <p v-if="!preview.recipient.sms_reachable" class="text-xs text-amber-800">
                                    Bu alıcıya SMS gitmez (izin ya da numara yok).
                                </p>
                                <p
                                    data-testid="preview-sms"
                                    class="rounded-lg bg-stone-100 p-3 text-sm whitespace-pre-wrap"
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
                            <article class="space-y-2 rounded-md border border-stone-200 bg-white p-4 text-sm">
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

                <section data-testid="approval" class="space-y-3 rounded-md border border-stone-200 bg-white p-4">
                    <h2 class="font-medium">Onay</h2>
                    <template v-if="approved">
                        <p data-testid="approved" class="text-sm text-green-800">
                            Revizyon {{ campaign.approved_revision }} onaylandı ({{
                                new Date(campaign.approved_at ?? '').toLocaleString('tr-TR')
                            }}). Metinler artık değiştirilemez; önizleme onaylanan kitleyle yapılır.
                        </p>
                        <RouterLink
                            :to="{ name: 'delivery', params: { id: campaign.id } }"
                            data-testid="delivery-link"
                            class="inline-block rounded-md bg-stone-900 px-4 py-2 text-sm font-medium text-white"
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
                        <button
                            type="button"
                            data-testid="approve"
                            :disabled="blockers.length > 0"
                            class="rounded-md bg-green-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-40"
                            @click="approveAndFollow"
                        >
                            {{ approving ? 'Onaylanıyor…' : `Onayla (revizyon ${editor.baseRevision})` }}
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
                            {{ campaign.audience.counts.email }} e-posta alıcısı. Onay anında kitle farklıysa onay
                            verilmez ve değişiklikler gösterilir. Onaylanınca mesajlar hemen kuyruğa alınır ve gönderim
                            başlar.
                        </p>
                    </template>
                </section>
            </template>
        </div>
    </main>
</template>
