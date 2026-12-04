<script setup lang="ts">
import type { AudienceChanges, AudienceCounts, Member, MemberField } from '@/types/campaign';

// Shown when the audience is no longer the one the marketer reviewed (DECISIONS.md §16). Approval stays closed
// until they confirm they have reviewed the current audience.
defineProps<{ changes: AudienceChanges | null }>();
defineEmits<{ review: [] }>();

const COUNTS: { key: keyof Omit<AudienceCounts, 'reference_date'>; label: string }[] = [
    { key: 'matching', label: 'Eşleşen' },
    { key: 'reachable', label: 'Ulaşılabilir' },
    { key: 'sms', label: 'SMS' },
    { key: 'email', label: 'E-posta' },
];

const FIELD_LABEL: Record<MemberField, string> = {
    sms_reachable: 'SMS',
    email_reachable: 'E-posta',
    phone: 'Telefon',
    email: 'E-posta adresi',
    first_name: 'Ad',
    last_name: 'Soyad',
    city: 'Şehir',
    language: 'Dil',
};

const LANGUAGE_NAME: Record<Member['language'], string> = { tr: 'Türkçe', en: 'İngilizce' };

function name(member: Member): string {
    return `${member.first_name} ${member.last_name}`.trim() || `#${member.id}`;
}

function channels(member: Member): string {
    const list = [member.sms_reachable ? 'SMS' : null, member.email_reachable ? 'e-posta' : null].filter(Boolean);
    return list.length ? list.join(', ') : 'ulaşılamıyor';
}

function value(member: Member, field: MemberField): string {
    if (field === 'language') {
        return LANGUAGE_NAME[member.language];
    }
    const raw = member[field];
    if (typeof raw === 'boolean') {
        return raw ? 'ulaşılabilir' : 'ulaşılamaz';
    }
    return raw === null ? 'yok' : raw === '' ? '(boş)' : raw;
}
</script>

<template>
    <section
        data-testid="audience-changes"
        class="notice space-y-3 rounded-xl border-amber-300 bg-amber-50 p-4 text-amber-950"
    >
        <h2 class="font-medium">Kitle, incelemenizden sonra değişti</h2>
        <p>
            Alıcılar, kanalları ya da mesajlara yerleşen bilgileri artık farklı. Onay, değişiklikleri ve güncel kitleyi
            inceledikten sonra verilebilir.
        </p>

        <template v-if="changes">
            <table class="text-left" data-testid="audience-changes-counts">
                <tbody>
                    <tr v-for="item in COUNTS" :key="item.key">
                        <th class="pr-4 font-normal text-amber-800">{{ item.label }}</th>
                        <td>
                            {{ changes.counts.before[item.key] }} →
                            <strong>{{ changes.counts.after[item.key] }}</strong>
                        </td>
                    </tr>
                </tbody>
            </table>

            <div v-if="changes.added.total" data-testid="audience-added">
                <h3 class="font-medium">Kitleye girenler ({{ changes.added.total }})</h3>
                <ul class="list-disc pl-5">
                    <li v-for="member in changes.added.members" :key="member.id">
                        {{ name(member) }} · {{ member.city }} · {{ channels(member) }}
                    </li>
                </ul>
            </div>

            <div v-if="changes.removed.total" data-testid="audience-removed">
                <h3 class="font-medium">Kitleden çıkanlar ({{ changes.removed.total }})</h3>
                <ul class="list-disc pl-5">
                    <li v-for="member in changes.removed.members" :key="member.id">
                        {{ name(member) }} · {{ member.city }} · {{ channels(member) }}
                    </li>
                </ul>
            </div>

            <div v-if="changes.changed.total" data-testid="audience-changed">
                <h3 class="font-medium">Bilgisi değişenler ({{ changes.changed.total }})</h3>
                <ul class="list-disc pl-5">
                    <li v-for="item in changes.changed.members" :key="item.after.id">
                        {{ name(item.after) }}:
                        <span v-for="(field, index) in item.fields" :key="field">
                            {{ index ? '; ' : '' }}{{ FIELD_LABEL[field] }} {{ value(item.before, field) }} →
                            {{ value(item.after, field) }}
                        </span>
                    </li>
                </ul>
            </div>

            <p
                v-if="
                    changes.added.total > changes.added.members.length ||
                    changes.removed.total > changes.removed.members.length ||
                    changes.changed.total > changes.changed.members.length
                "
                class="text-xs text-amber-800"
            >
                Uzun listelerin yalnızca ilk kişileri gösteriliyor; toplamlar başlıklarda.
            </p>
        </template>
        <p v-else>Değişikliğin ayrıntısı alınamadı; aşağıdaki güncel kitleyi inceleyin.</p>

        <button
            type="button"
            data-testid="review-audience"
            class="btn btn-secondary btn-small"
            @click="$emit('review')"
        >
            Değişiklikleri ve güncel kitleyi inceledim
        </button>
    </section>
</template>
