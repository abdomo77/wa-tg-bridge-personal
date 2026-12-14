<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps<{ status: string; pulse?: boolean }>();
const { t, te } = useI18n();

const tone = computed(() => {
    switch (props.status) {
        case 'active': case 'verified': case 'healthy': case 'delivered': case 'read': case 'sent':
            return { dot: 'bg-emerald-500', text: 'text-emerald-700 dark:text-emerald-400', bg: 'bg-emerald-500/10' };
        case 'paused': case 'pending': case 'queued': case 'held': case 'degraded':
            return { dot: 'bg-amber-500', text: 'text-amber-700 dark:text-amber-400', bg: 'bg-amber-500/10' };
        case 'failed': case 'down':
            return { dot: 'bg-red-500', text: 'text-red-700 dark:text-red-400', bg: 'bg-red-500/10' };
        default:
            return { dot: 'bg-zinc-400', text: 'text-zinc-600 dark:text-zinc-400', bg: 'bg-zinc-500/10' };
    }
});
const label = computed(() => (te(`status.${props.status}`) ? t(`status.${props.status}`) : props.status));
</script>

<template>
    <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium" :class="[tone.bg, tone.text]">
        <span class="relative flex h-1.5 w-1.5">
            <span v-if="pulse" class="absolute inline-flex h-full w-full animate-ping rounded-full opacity-60" :class="tone.dot" />
            <span class="relative inline-flex h-1.5 w-1.5 rounded-full" :class="tone.dot" />
        </span>
        {{ label }}
    </span>
</template>
