<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import type { MessageEvent } from '@/lib/types';
import { relativeTime } from '@/lib/theme';
import StatusBadge from './StatusBadge.vue';

defineProps<{ message: MessageEvent }>();
const { t, locale } = useI18n();
</script>

<template>
    <li class="flex items-center gap-3 border-t border-[var(--border)] px-5 py-3 text-sm">
        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs"
              :class="message.direction === 'wa_to_tg' ? 'bg-wa/15 text-wa-deep dark:text-wa' : 'bg-tg/15 text-tg-deep dark:text-tg'"
              :title="t(`dir.${message.direction}`)">
            {{ message.direction === 'wa_to_tg' ? '↗' : '↙' }}
        </span>
        <div class="min-w-0 flex-1">
            <p class="truncate">{{ t(`dir.${message.direction}`) }} · <span class="muted">{{ message.type }}</span></p>
            <p v-if="message.error_code" class="truncate text-xs text-red-600 dark:text-red-400">{{ message.error_code }}</p>
        </div>
        <StatusBadge :status="message.status" />
        <span class="hidden w-24 text-end text-xs muted sm:block">{{ relativeTime(message.created_at, locale) }}</span>
    </li>
</template>
