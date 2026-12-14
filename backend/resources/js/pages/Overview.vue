<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api } from '@/lib/api';
import type { BridgeState, DailyPoint, MessageEvent } from '@/lib/types';
import { formatNumber } from '@/lib/theme';
import { auth } from '@/stores/auth';
import { onUserEvents } from '@/lib/realtime';
import StatCard from '@/components/StatCard.vue';
import BarChart from '@/components/BarChart.vue';
import ConnectionDiagram from '@/components/ConnectionDiagram.vue';
import EmptyState from '@/components/EmptyState.vue';
import MessageRow from '@/components/MessageRow.vue';

interface Overview {
    month: { incoming: number; outgoing: number; forwarded: number; failed: number; avg_latency_ms: number | null };
    daily: DailyPoint[];
    monthly: { period: string; inbound: number; outbound: number }[];
    recent: MessageEvent[];
}

const { t, locale } = useI18n();
const data = ref<Overview | null>(null);
const bridge = ref<BridgeState | null>(null);
const view = ref<'daily' | 'monthly'>('daily');
let stop = () => {};
let timer: number | undefined;

async function load() {
    const [o, b] = await Promise.all([api.get('/dashboard'), api.get('/bridge')]);
    data.value = o.data;
    bridge.value = b.data;
}

const points = computed(() => {
    if (!data.value) return [];
    if (view.value === 'monthly') return data.value.monthly.map((m) => ({ label: m.period, a: Number(m.inbound), b: Number(m.outbound) }));
    const byDate = new Map(data.value.daily.map((d) => [d.date, d]));
    return Array.from({ length: 30 }, (_, i) => {
        const d = new Date(Date.now() - (29 - i) * 864e5).toISOString().slice(0, 10);
        const p = byDate.get(d);
        return { label: d, a: p?.inbound ?? 0, b: p?.outbound ?? 0 };
    });
});

onMounted(async () => {
    await load();
    if (auth.user) stop = onUserEvents(auth.user.id, { message: () => load(), connection: () => load() });
    timer = window.setInterval(load, 30000);
});
onUnmounted(() => { stop(); clearInterval(timer); });
</script>

<template>
    <div class="space-y-6">
        <div v-if="bridge && bridge.step !== 'done'" class="card flex flex-col items-start justify-between gap-3 border-dashed p-5 sm:flex-row sm:items-center">
            <p class="text-sm">{{ t('overview.setupText') }}</p>
            <RouterLink to="/setup" class="btn-primary">{{ t('overview.setupCta') }}</RouterLink>
        </div>

        <ConnectionDiagram :phone="bridge?.whatsapp?.phone" :platform="bridge?.connection?.bot.platform" :bot="bridge?.connection?.bot.username ?? null"
                           :status="bridge?.connection?.status ?? 'notConnected'" />

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
            <StatCard :label="t('overview.forwarded')" :value="data ? formatNumber(data.month.forwarded, locale) : null" :loading="!data" />
            <StatCard :label="t('overview.incoming')" :value="data ? formatNumber(data.month.incoming, locale) : null" :loading="!data" accent="wa" />
            <StatCard :label="t('overview.outgoing')" :value="data ? formatNumber(data.month.outgoing, locale) : null" :loading="!data" accent="tg" />
            <StatCard :label="t('overview.failed')" :value="data ? formatNumber(data.month.failed, locale) : null" :loading="!data" :accent="data?.month.failed ? 'red' : undefined" />
            <StatCard :label="t('overview.latency')" :value="data?.month.avg_latency_ms != null ? `${formatNumber(data.month.avg_latency_ms, locale)} ms` : '—'" :loading="!data" />
        </div>

        <div class="grid gap-4 ">
            <div class="card p-5 ">
                <div class="mb-4 flex items-center justify-between">
                    <h2 class="text-sm font-medium">{{ view === 'daily' ? t('overview.daily') : t('overview.monthly') }}</h2>
                    <div class="flex rounded-lg border border-[var(--border)] p-0.5 text-xs">
                        <button v-for="v in (['daily', 'monthly'] as const)" :key="v" class="rounded-md px-2.5 py-1"
                                :class="view === v ? 'bg-[var(--surface-2)] font-medium' : 'muted'" @click="view = v">
                            {{ v === 'daily' ? t('overview.daily') : t('overview.monthly') }}
                        </button>
                    </div>
                </div>
                <div v-if="!data" class="skeleton h-[140px] w-full" />
                <BarChart v-else :points="points" :labels="[t('overview.incoming'), t('overview.outgoing')]" />
            </div>
        </div>

        <div class="card">
            <div class="flex items-center justify-between px-5 py-4">
                <h2 class="text-sm font-medium">{{ t('overview.recent') }}</h2>
                <RouterLink to="/logs" class="text-[13px] muted hover:text-[var(--text)]">{{ t('nav.logs') }} →</RouterLink>
            </div>
            <div v-if="!data" class="space-y-2 px-5 pb-5"><div v-for="i in 4" :key="i" class="skeleton h-10 w-full" /></div>
            <EmptyState v-else-if="!data.recent.length" :title="t('overview.recent')" :text="t('overview.emptyRecent')" />
            <ul v-else><MessageRow v-for="m in data.recent" :key="m.id" :message="m" /></ul>
        </div>
    </div>
</template>
