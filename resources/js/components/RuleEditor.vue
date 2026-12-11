<script setup lang="ts">
import { computed } from 'vue';
import type { RuleCondition, SegmentRule } from '@/types/campaign';

const props = defineProps<{
    modelValue: SegmentRule;
    cities: string[];
    disabled: boolean;
    errors: Record<string, string[]>;
    maxConditions: number;
    maxDays: number;
}>();
const emit = defineEmits<{ 'update:modelValue': [rule: SegmentRule] }>();
const cities = computed(() => [
    ...new Set([...props.cities, ...props.modelValue.conditions.flatMap((c) => (c.type === 'city' ? [c.equals] : []))]),
]);

function change(index: number, condition: RuleCondition): void {
    emit('update:modelValue', {
        conditions: props.modelValue.conditions.map((c, i) => (i === index ? condition : { ...c })),
    });
}
function kind(index: number, type: string): void {
    change(
        index,
        type === 'city'
            ? { type: 'city', equals: props.cities[0] ?? '' }
            : { type: 'activity', event: 'cart_add', happened: true, within_days: 30 },
    );
}
function add(type: 'city' | 'activity'): void {
    if (props.disabled || props.modelValue.conditions.length >= props.maxConditions) return;
    emit('update:modelValue', {
        conditions: [
            ...props.modelValue.conditions,
            type === 'city'
                ? { type, equals: props.cities[0] ?? '' }
                : { type, event: 'purchase', happened: false, within_days: 30 },
        ],
    });
}
function errorsFor(index: number): string[] {
    return Object.entries(props.errors)
        .filter(([key]) => key === `rule.conditions.${index}` || key.startsWith(`rule.conditions.${index}.`))
        .flatMap(([, messages]) => messages);
}
</script>

<template>
    <fieldset :disabled="disabled" class="space-y-3" data-testid="rule-editor">
        <legend class="label mb-2">Hedefleme koşulları</legend>
        <p class="hint">Bir kişinin bütün koşulları sağlaması gerekir. Değişiklikler kaydedilene kadar taslaktır.</p>
        <div
            v-for="(condition, index) in modelValue.conditions"
            :key="index"
            class="rounded-xl border border-line bg-paper p-3"
            :data-testid="`rule-condition-${index}`"
        >
            <div class="flex flex-wrap items-end gap-3">
                <label class="min-w-32 flex-1 space-y-1">
                    <span class="label">Koşul {{ index + 1 }}</span>
                    <select
                        class="field"
                        :value="condition.type"
                        :aria-label="`Koşul ${index + 1} türü`"
                        @change="kind(index, ($event.target as HTMLSelectElement).value)"
                    >
                        <option value="city">Şehir</option>
                        <option value="activity">Alışveriş hareketi</option>
                    </select>
                </label>
                <label v-if="condition.type === 'city'" class="min-w-36 flex-1 space-y-1">
                    <span class="label">Şehir</span>
                    <select
                        class="field"
                        :value="condition.equals"
                        :aria-label="`Koşul ${index + 1} şehir`"
                        :data-testid="`rule-city-${index}`"
                        @change="change(index, { ...condition, equals: ($event.target as HTMLSelectElement).value })"
                    >
                        <option v-for="city in cities" :key="city" :value="city">{{ city }}</option>
                    </select>
                </label>
                <template v-else>
                    <label class="min-w-36 flex-1 space-y-1">
                        <span class="label">Hareket</span>
                        <select
                            class="field"
                            :value="condition.event"
                            :aria-label="`Koşul ${index + 1} hareket`"
                            @change="
                                change(index, {
                                    ...condition,
                                    event: ($event.target as HTMLSelectElement).value as 'cart_add' | 'purchase',
                                })
                            "
                        >
                            <option value="cart_add">Sepete ekleme</option>
                            <option value="purchase">Alışveriş</option>
                        </select>
                    </label>
                    <label class="w-24 space-y-1">
                        <span class="label">Son kaç gün?</span>
                        <input
                            class="field"
                            type="number"
                            min="1"
                            :max="maxDays"
                            step="1"
                            :value="condition.within_days"
                            :aria-label="`Koşul ${index + 1} gün sayısı`"
                            :data-testid="`rule-days-${index}`"
                            @input="
                                change(index, {
                                    ...condition,
                                    within_days: ($event.target as HTMLInputElement).valueAsNumber,
                                })
                            "
                        />
                    </label>
                    <label class="min-w-32 flex-1 space-y-1">
                        <span class="label">Bu dönemde</span>
                        <select
                            class="field"
                            :value="String(condition.happened)"
                            :aria-label="`Koşul ${index + 1} gerçekleşme`"
                            @change="
                                change(index, {
                                    ...condition,
                                    happened: ($event.target as HTMLSelectElement).value === 'true',
                                })
                            "
                        >
                            <option value="true">Yapmış</option>
                            <option value="false">Yapmamış</option>
                        </select>
                    </label>
                </template>
                <button
                    type="button"
                    class="btn btn-secondary"
                    :aria-label="`Koşul ${index + 1} kaldır`"
                    @click="
                        emit('update:modelValue', { conditions: modelValue.conditions.filter((_, i) => i !== index) })
                    "
                >
                    Kaldır
                </button>
            </div>
            <ul v-if="errorsFor(index).length" class="mt-2 text-sm text-red-700" role="alert">
                <li v-for="message in errorsFor(index)" :key="message">{{ message }}</li>
            </ul>
        </div>
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                class="btn btn-secondary"
                :disabled="modelValue.conditions.length >= maxConditions"
                @click="add('city')"
            >
                Şehir ekle
            </button>
            <button
                type="button"
                class="btn btn-secondary"
                :disabled="modelValue.conditions.length >= maxConditions"
                @click="add('activity')"
            >
                Hareket ekle
            </button>
        </div>
        <p v-if="!modelValue.conditions.length" class="text-sm text-red-700" role="alert">
            En az bir koşul ekleyin. Boş kural herkesi seçmez.
        </p>
        <ul v-if="errors.rule || errors['rule.conditions']" class="text-sm text-red-700" role="alert">
            <li v-for="message in [...(errors.rule ?? []), ...(errors['rule.conditions'] ?? [])]" :key="message">
                {{ message }}
            </li>
        </ul>
    </fieldset>
</template>
