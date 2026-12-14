<script setup lang="ts">
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ value: string; large?: boolean }>();
const { t } = useI18n();
const copied = ref(false);
async function copy() {
    await navigator.clipboard.writeText(props.value);
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
}
</script>

<template>
    <div class="flex items-center gap-2 rounded-lg border border-[var(--border)] bg-[var(--surface-2)] p-1.5 ps-3">
        <code class="flex-1 select-all font-mono" :class="large ? 'text-lg font-semibold tracking-wider' : 'text-sm'" dir="ltr">{{ value }}</code>
        <button type="button" class="btn-secondary px-2.5 py-1 text-xs" @click="copy">{{ copied ? t('common.copied') : t('common.copy') }}</button>
    </div>
</template>
