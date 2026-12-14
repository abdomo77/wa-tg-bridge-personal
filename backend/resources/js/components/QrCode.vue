<script setup lang="ts">
import { ref, watchEffect } from 'vue';
import QRCode from 'qrcode';

const props = defineProps<{ value: string; size?: number }>();
const src = ref('');
watchEffect(async () => {
    src.value = props.value ? await QRCode.toDataURL(props.value, { margin: 1, width: props.size ?? 160, color: { dark: '#09090b', light: '#ffffff' } }) : '';
});
</script>

<template>
    <img v-if="src" :src="src" :width="size ?? 160" :height="size ?? 160" class="rounded-lg border border-[var(--border)] bg-white p-1" alt="QR code" />
</template>
