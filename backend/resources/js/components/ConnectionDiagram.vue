<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import StatusBadge from './StatusBadge.vue';

const props = defineProps<{ platform?: string; phone?: string | null; bot?: string | null; status: string; botHealth?: string }>();
const { t } = useI18n();
const live = computed(() => props.status === 'active');
</script>

<template>
    <div class="card overflow-hidden p-5">
        <div class="grid grid-cols-[1fr_auto_1fr_auto_1fr] items-center gap-2 sm:gap-4">
            <!-- WhatsApp identity -->
            <div class="flex flex-col items-center text-center">
                <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-wa/15 text-wa-deep dark:text-wa">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="currentColor" aria-hidden="true"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2Zm0 18.2a8.2 8.2 0 0 1-4.2-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2Zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1a6.7 6.7 0 0 1-3.3-2.9c-.3-.4.3-.4.7-1.4.1-.2 0-.3 0-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5a1 1 0 0 0-.7.3 3 3 0 0 0-.9 2.2 5.2 5.2 0 0 0 1.1 2.7 11.8 11.8 0 0 0 4.5 4c1.7.7 2.3.8 3.2.6.5-.1 1.5-.6 1.7-1.2.2-.6.2-1.1.2-1.2-.1-.1-.3-.2-.5-.3Z"/></svg>
                </div>
                <p class="mt-2 text-xs muted">{{ t('diagram.you') }}</p>
                <p class="mt-0.5 font-mono text-[13px]" dir="ltr">{{ phone || '—' }}</p>
            </div>

            <svg class="h-4 w-10 sm:w-20" viewBox="0 0 80 16" aria-hidden="true">
                <line x1="0" y1="8" x2="80" y2="8" stroke-width="2" :class="live ? 'flow-line stroke-wa' : 'stroke-zinc-300 dark:stroke-zinc-700'" />
            </svg>

            <!-- Bridge -->
            <div class="flex flex-col items-center text-center">
                <div class="relative flex h-12 w-12 items-center justify-center rounded-2xl border border-[var(--border)] bg-[var(--surface-2)]">
                    <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M7 7h10M7 7l3-3M7 7l3 3M17 17H7m10 0-3-3m3 3-3 3"/></svg>
                    <span v-if="live" class="absolute -end-0.5 -top-0.5 h-2.5 w-2.5 rounded-full bg-emerald-500 ring-2 ring-[var(--surface)]" />
                </div>
                <p class="mt-2 text-xs muted">{{ t('diagram.bridge') }}</p>
                <div class="mt-1"><StatusBadge :status="status" :pulse="live" /></div>
            </div>

            <svg class="h-4 w-10 sm:w-20" viewBox="0 0 80 16" aria-hidden="true">
                <line x1="0" y1="8" x2="80" y2="8" stroke-width="2" :class="live ? 'flow-line stroke-tg' : 'stroke-zinc-300 dark:stroke-zinc-700'" />
            </svg>

            <!-- Selected destination -->
            <div class="flex flex-col items-center text-center">
                <div v-if="platform === 'slack'" class="flex h-12 w-12 items-center justify-center rounded-2xl bg-[#611f69] text-xl font-bold text-white">S</div>
                <div v-else-if="platform === 'signal'" class="flex h-12 w-12 items-center justify-center rounded-2xl bg-[#3A76F0] text-xl font-bold text-white">S</div>
                <div v-else class="flex h-12 w-12 items-center justify-center rounded-2xl bg-tg/15 text-tg-deep dark:text-tg">
                    <svg viewBox="0 0 24 24" class="h-6 w-6" fill="currentColor" aria-hidden="true"><path d="M21.9 4.3 18.7 19.4c-.2 1-.9 1.3-1.7.8l-4.8-3.5-2.3 2.2c-.3.3-.5.5-1 .5l.3-4.9 8.9-8c.4-.3-.1-.5-.6-.2l-11 6.9-4.7-1.5c-1-.3-1-1 .2-1.5L20.5 3c.9-.3 1.6.2 1.4 1.3Z"/></svg>
                </div>
                <p class="mt-2 text-xs muted">{{ platform === 'slack' ? 'Slack' : platform === 'signal' ? 'Signal' : t('diagram.bot') }}</p>
                <p class="mt-0.5 font-mono text-[13px]" dir="ltr">{{ bot ? (platform === 'telegram' || !platform ? '@' + bot : bot) : '—' }}</p>
            </div>
        </div>
    </div>
</template>
