<script setup lang="ts">
import type { SmsTransport } from '@/lib/smsSegments';

defineProps<{ value: SmsTransport; label: string }>();
</script>

<template>
    <p
        class="hint tabular-nums"
        :data-encoding="value.encoding"
        :data-units="value.units"
        :data-segments="value.segments"
        title="Standart SMS hesabı; operatöre göre değişebilir. Unicode, UTF-16 birimleriyle ölçülür. Metin değiştirilmez; uygulamanın 160 karakter sınırı korunur."
    >
        {{ label }}: {{ value.encoding }} · {{ value.units }}
        {{ value.encoding === 'GSM-7' ? 'septet' : 'UTF-16 birimi' }} · {{ value.segments }} SMS parçası
    </p>
</template>
