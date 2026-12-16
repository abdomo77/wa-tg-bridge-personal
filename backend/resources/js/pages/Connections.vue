<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { api, errorMessage } from '@/lib/api';
import type { BridgeState, Platform } from '@/lib/types';
import { formatDate, relativeTime } from '@/lib/theme';
import { auth } from '@/stores/auth';
import { onUserEvents } from '@/lib/realtime';
import StatusBadge from '@/components/StatusBadge.vue';
import ConnectionDiagram from '@/components/ConnectionDiagram.vue';
import Alert from '@/components/Alert.vue';
import EmptyState from '@/components/EmptyState.vue';
import SlackAccountLink from '@/components/SlackAccountLink.vue';
import TelegramAccountLink from '@/components/TelegramAccountLink.vue';
import SignalAccountLink from '@/components/SignalAccountLink.vue';

const { t, te, locale } = useI18n();
const router = useRouter();
const state = ref<BridgeState | null>(null);
const error = ref('');
const notice = ref('');
const busy = ref(false);
let stop = () => {};

const conn = computed(() => state.value?.connection ?? null);
const bot = computed(() => conn.value?.bot ?? state.value?.bots.find((b) => b.status === 'verified') ?? null);
const tgAccount = computed(() => state.value?.telegram_account ?? null);
const picked = ref<Platform | null>(null);
const selected = computed(() => picked.value ?? bot.value?.platform ?? (state.value?.slack_account ? 'slack' : state.value?.destinations[0]));
const showAccount = computed(() => selected.value === 'telegram' && state.value?.telegram_mode === 'account');
const signal = computed(() => state.value?.signal_account ?? null);
const showSignal = computed(() => selected.value === 'signal' || (!!signal.value && bot.value?.platform === 'signal'));
const setup = computed(() => ({ path: '/setup', query: { platform: selected.value } }));

async function load() {
    state.value = (await api.get('/bridge')).data;
}
async function act(fn: () => Promise<unknown>, confirmText?: string) {
    if (confirmText && !confirm(confirmText)) return;
    busy.value = true; error.value = ''; notice.value = '';
    try { await fn(); await load(); } catch (e) { error.value = errorMessage(e); } finally { busy.value = false; }
}

onMounted(async () => {
    await load();
    if (auth.user) stop = onUserEvents(auth.user.id, { connection: () => load() });
});
onUnmounted(() => stop());
</script>

<template>
    <div class="space-y-6">
        <Alert v-if="error" tone="error">{{ error }}</Alert>
        <div v-if="!state" class="skeleton h-40 w-full" />
        <template v-else>
            <ConnectionDiagram :phone="state.whatsapp?.phone" :platform="conn?.bot.platform ?? selected" :bot="conn?.bot.username ?? null" :status="conn?.status ?? 'notConnected'" />

            <div class="grid gap-4 md:grid-cols-2">
                <!-- WhatsApp -->
                <section class="card p-5">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-medium">{{ t('connections.whatsapp') }}</h2>
                        <StatusBadge :status="state.whatsapp?.verified ? 'verified' : 'pending'" />
                    </div>
                    <template v-if="state.whatsapp">
                        <p class="mt-3 font-mono text-lg" dir="ltr">{{ state.whatsapp.phone }}</p>
                        <dl class="mt-4 space-y-2 text-sm">
                            <div class="flex justify-between gap-4"><dt class="muted">{{ t('connections.window') }}</dt>
                                <dd class="text-end" :class="state.whatsapp.window_open ? 'text-emerald-600 dark:text-emerald-400' : 'text-amber-600'">
                                    {{ state.whatsapp.window_open ? t('connections.windowOpen') : t('connections.windowClosed') }}</dd></div>
                        </dl>
                        <button class="btn-secondary mt-5 text-red-600" :disabled="busy"
                                @click="act(() => api.delete(`/whatsapp/${state!.whatsapp!.id}`), t('connections.removePhoneConfirm'))">{{ t('connections.removePhone') }}</button>
                    </template>
                    <EmptyState v-else :title="t('connections.addPhone')"><RouterLink :to="setup" class="btn-primary">{{ t('connections.addPhone') }}</RouterLink></EmptyState>
                </section>

                <!-- Telegram -->
                <section class="card p-5">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-medium">{{ bot?.platform === 'signal' ? t('connections.signalDest') : bot?.platform === 'slack' ? t('connections.slackBot') : !bot && state.destinations.includes('slack') ? state.destinations.map(p => t('onboarding.platform.' + p)).join(' / ') : t('connections.telegram') }}</h2>
                        <StatusBadge v-if="conn" :status="conn.status" :pulse="conn.status === 'active'" />
                    </div>
                    <template v-if="bot">
                        <p class="mt-3 font-mono text-lg" dir="ltr">{{ bot.platform === 'telegram' ? '@' + bot.username : bot.username }}</p>
                        <dl class="mt-4 space-y-2 text-sm">
                            <div class="flex justify-between"><dt class="muted">{{ t('connections.health') }}</dt><dd><StatusBadge :status="bot.health_status" /></dd></div>
                            <div class="flex justify-between"><dt class="muted">{{ t('connections.lastSeen') }}</dt><dd>{{ relativeTime(bot.last_seen_at, locale) }}</dd></div>
                            <div class="flex justify-between"><dt class="muted">{{ t('connections.botId') }}</dt><dd class="font-mono" dir="ltr">{{ bot.telegram_id }}</dd></div>
                            <div v-if="conn" class="flex justify-between"><dt class="muted">{{ t('connections.version') }}</dt><dd class="font-mono">v{{ conn.version }}</dd></div>
                            <div v-if="bot.test_passed_at" class="flex justify-between"><dt class="muted">{{ t('onboarding.testPassed') }}</dt><dd>{{ formatDate(bot.test_passed_at, locale) }}</dd></div>
                        </dl>
                        <Alert v-if="bot.last_error" tone="warning" class="mt-3">{{ te(`errors.${bot.last_error}`) ? t(`errors.${bot.last_error}`) : bot.last_error }}</Alert>
                        <div class="mt-5 flex flex-wrap gap-2">
                            <button class="btn-secondary" :disabled="busy" @click="act(() => api.post(`/telegram/bots/${bot!.id}/test`))">{{ t('connections.test') }}</button>
                            <button v-if="conn?.status === 'active'" class="btn-secondary" :disabled="busy" @click="act(() => api.post('/bridge/pause'))">{{ t('connections.pause') }}</button>
                            <button v-if="conn?.status === 'paused'" class="btn-primary" :disabled="busy" @click="act(() => api.post('/bridge/resume'))">{{ t('connections.resume') }}</button>
                            <button class="btn-secondary" :disabled="busy" @click="act(async () => { await api.delete(`/telegram/bots/${bot!.id}`); router.push(setup); }, t('connections.disconnectConfirm'))">{{ t('connections.change') }}</button>
                            <button v-if="conn" class="btn-ghost text-red-600" :disabled="busy" @click="act(() => api.post('/bridge/disconnect'), t('connections.disconnectConfirm'))">{{ t('connections.disconnect') }}</button>
                        </div>
                    </template>
                    <EmptyState v-else :title="t('connections.noBot')"><RouterLink :to="setup" class="btn-primary">{{ t('overview.setupCta') }}</RouterLink></EmptyState>
                </section>

                <div v-if="state.destinations.length > 1" class="space-y-2 md:col-span-2">
                    <h2 class="text-sm font-medium">{{ t('slack.accounts') }}</h2>
                    <div class="flex gap-2">
                        <button v-for="p in state.destinations" :key="p" type="button" :aria-pressed="selected === p"
                                :class="selected === p ? 'btn-primary' : 'btn-secondary'" @click="picked = p">
                            {{ t('onboarding.platform.' + p) }}
                        </button>
                    </div>
                    <p v-if="bot && selected !== bot.platform" class="text-sm muted">{{ t('slack.switch') }}</p>
                </div>
                <SlackAccountLink v-if="selected === 'slack'" class="md:col-span-2" :state="state" @changed="load" />

                <!-- The user's own Telegram account (Telegram account mode) -->
                <section v-if="showAccount" class="card p-5 md:col-span-2">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-medium">{{ t('connections.tgAccount') }}</h2>
                        <StatusBadge :status="tgAccount?.status === 'active' ? 'active' : tgAccount?.status === 'revoked' ? 'failed' : 'pending'" />
                    </div>
                    <template v-if="tgAccount?.status === 'active'">
                        <p class="mt-3 text-sm">{{ t('connections.tgAccountAs') }}
                            <bdi dir="ltr" class="font-mono">{{ tgAccount.username ? '@' + tgAccount.username : tgAccount.display_name }}</bdi></p>
                        <p class="mt-1 text-xs muted">{{ t('connections.tgAccountHelp') }}</p>
                        <button class="btn-ghost mt-4 text-red-600" :disabled="busy"
                                @click="act(() => api.delete('/telegram/account'), t('connections.tgUnlinkConfirm'))">{{ t('connections.tgUnlink') }}</button>
                    </template>
                    <template v-else>
                        <Alert v-if="tgAccount?.status === 'revoked'" tone="warning" class="mt-3">{{ t('connections.tgRevoked') }}</Alert>
                        <div class="mt-4"><TelegramAccountLink @linked="load" /></div>
                    </template>
                </section>

                <!-- The owner's own Signal account (Signal destination) -->
                <section v-if="showSignal" class="card p-5 md:col-span-2">
                    <div class="flex items-center justify-between">
                        <h2 class="text-sm font-medium">{{ t('connections.signalAccount') }}</h2>
                        <StatusBadge :status="signal?.status === 'active' ? 'active' : signal && signal.status !== 'pending' ? 'failed' : 'pending'" />
                    </div>
                    <template v-if="signal?.status === 'active'">
                        <p class="mt-3 text-sm">{{ t('signalAccount.linkedAs') }}
                            <bdi dir="ltr" class="font-mono">{{ signal.number ?? 'Signal' }}</bdi></p>
                        <button class="btn-ghost mt-4 text-red-600" :disabled="busy"
                                @click="act(() => api.delete('/signal/account'), t('signalAccount.unlinkConfirm'))">{{ t('signalAccount.unlink') }}</button>
                    </template>
                    <template v-else>
                        <Alert v-if="signal?.status === 'revoked'" tone="warning" class="mt-3">{{ t('signalAccount.revoked') }}</Alert>
                        <div class="mt-4"><SignalAccountLink :failed="signal?.status === 'revoked' ? null : signal?.last_error" @linked="load" /></div>
                    </template>
                </section>
            </div>
        </template>
    </div>
</template>
