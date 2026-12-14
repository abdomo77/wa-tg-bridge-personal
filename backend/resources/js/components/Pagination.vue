<script setup lang="ts">
import { useI18n } from 'vue-i18n';

defineProps<{ page: number; last: number }>();
const emit = defineEmits<{ (e: 'go', page: number): void }>();
const { t } = useI18n();
</script>

<template>
    <div v-if="last > 1" class="flex items-center justify-between border-t border-[var(--border)] px-4 py-3 text-sm">
        <span class="muted">{{ t('common.page', { page, last }) }}</span>
        <div class="flex gap-2">
            <button class="btn-secondary px-2.5 py-1" :disabled="page <= 1" @click="emit('go', page - 1)">{{ t('common.previous') }}</button>
            <button class="btn-secondary px-2.5 py-1" :disabled="page >= last" @click="emit('go', page + 1)">{{ t('common.next') }}</button>
        </div>
    </div>
</template>
