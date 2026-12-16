<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import type { Bot, BridgeState, Platform } from '@/lib/types';
import { relativeTime } from '@/lib/theme';
import QrCode from '@/components/QrCode.vue';
import CopyField from '@/components/CopyField.vue';
import Alert from '@/components/Alert.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import ConnectionDiagram from '@/components/ConnectionDiagram.vue';
import SlackAccountLink from '@/components/SlackAccountLink.vue';
import TelegramAccountLink from '@/components/TelegramAccountLink.vue';
import SignalAccountLink from '@/components/SignalAccountLink.vue';

const { t, te, locale } = useI18n();
const state = ref<BridgeState | null>(null);
const phone = ref('');
const phoneCode = ref<{ message: string; wa_link: string | null; expires_at: string } | null>(null);
const botUsername = ref('');
const route = useRoute();
const picked = ref<Platform | null>(null);
const challenge = ref<{ code: string | null; bot: Bot; probe_error: string | null } | null>(null);
const token = ref('');
const showToken = ref(false);
const consent = ref(false);
const error = ref('');
const busy = ref(false);
let timer: number | undefined;

const steps = ['whatsapp', 'telegram', 'activate'] as const;
const stepIndex = computed(() => (state.value ? (state.value.step === 'done' ? 3 : steps.indexOf(state.value.step as any)) : 0));
const verifiedBot = computed(() => state.value?.bots.find((b) => b.status === 'verified') ?? null);
const bridgeBot = computed(() => '@' + (state.value?.bridge_bot_username ?? 'BridgeBot'));
// Telegram or Slack: the user's choice, or the only destination this bridge offers.
const platform = computed<Platform>(() => picked.value ?? (state.value?.destinations.length === 1 ? state.value.destinations[0] : null) ?? 'telegram');
const mustPick = computed(() => (state.value?.destinations.length ?? 0) > 1 && !picked.value);
// Telegram account mode: the user's own Telegram account must be linked before picking a bot.
const needsAccount = computed(() => platform.value === 'telegram' && state.value?.telegram_mode === 'account' && state.value.telegram_account?.status !== 'active');
// Signal: the owner's own Signal account must be linked (QR) before picking the contact.
const needsSignal = computed(() => platform.value === 'signal' && state.value?.signal_account?.status !== 'active');
const platformDot = (p: Platform) => (p === 'telegram' ? 'bg-tg' : p === 'signal' ? 'bg-[#3A76F0]' : 'bg-[#E01E5A]');
const botLabel = (b: { platform: Platform; username: string }) => (b.platform === 'telegram' ? '@' + b.username : b.username);
const quickBots = computed(() => state.value?.quick_bots[platform.value] ?? []);
const testing = computed(() => {
    const b = verifiedBot.value;
    return !!b?.test_started_at && (!b.test_passed_at || b.test_passed_at < b.test_started_at);
});

function explain(code: string | null | undefined) {
    return code ? (te(`errors.${code}`) ? t(`errors.${code}`) : code) : '';
}

async function load() {
    const { data } = await api.get('/bridge');
    state.value = data;
}

async function run(fn: () => Promise<void>) {
    busy.value = true;
    error.value = '';
    try { await fn(); } catch (e) { error.value = errorMessage(e); } finally { busy.value = false; }
}

const startPhone = () => run(async () => {
    const { data } = await api.post('/whatsapp/verification', { phone: phone.value });
    phoneCode.value = data;
    await load();
});
const startBot = () => run(async () => {
    const { data } = await api.post('/telegram/bots', { username: botUsername.value, platform: platform.value });
    challenge.value = data;
    await load();
});
function quickPick(name: string) {
    botUsername.value = name;
    startBot();
}
const verifyToken = () => run(async () => {
    await api.post(`/telegram/bots/${challenge.value!.bot.id}/token`, { token: token.value });
    token.value = '';
    await load();
});
const runTest = () => run(async () => {
    try { await api.post(`/telegram/bots/${verifiedBot.value!.id}/test`); } finally { await load(); }
});
const activate = () => run(async () => {
    await api.post('/bridge/activate', { telegram_bot_id: verifiedBot.value!.id, consent: consent.value });
    await load();
});

onMounted(async () => {
    await load();
    picked.value = state.value?.destinations.find(p => p === route.query.platform) ?? null;
    timer = window.setInterval(load, 4000); // live progress while waiting for webhooks
});
onUnmounted(() => clearInterval(timer));
</script>

<template>
    <div class="mx-auto max-w-2xl">
        <div class="mb-6">
            <h2 class="text-xl font-semibold tracking-tight">{{ t('onboarding.title') }}</h2>
            <p class="mt-1 text-sm muted">{{ t('onboarding.subtitle') }}</p>
        </div>

        <!-- Stepper -->
        <ol class="mb-6 flex items-center gap-2 text-[13px]">
            <li v-for="(s, i) in steps" :key="s" class="flex flex-1 items-center gap-2">
                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold"
                      :class="i < stepIndex ? 'bg-emerald-500 text-white' : i === stepIndex ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'bg-[var(--surface-2)] muted'">
                    {{ i < stepIndex ? '✓' : i + 1 }}
                </span>
                <span :class="i === stepIndex ? 'font-medium' : 'muted'">{{ t(`onboarding.steps.${s}`) }}</span>
                <span v-if="i < steps.length - 1" class="h-px flex-1 bg-[var(--border)]" />
            </li>
        </ol>

        <Alert v-if="error" tone="error" class="mb-4">{{ error }}</Alert>

        <div v-if="!state" class="card space-y-3 p-6"><div class="skeleton h-5 w-1/3" /><div class="skeleton h-9 w-full" /><div class="skeleton h-9 w-1/2" /></div>

        <!-- Step 1: WhatsApp -->
        <section v-else-if="state.step === 'whatsapp'" class="card p-6">
            <div v-if="!state.business_number" class="space-y-4">
                <p class="text-sm muted">{{ t('onboarding.noBridgeNumber') }}</p>
                <RouterLink to="/settings" class="btn-primary">{{ t('nav.settings') }} →</RouterLink>
            </div>
            <form v-else-if="!phoneCode" class="space-y-4" @submit.prevent="startPhone">
                <div>
                    <label class="label" for="phone">{{ t('onboarding.phoneLabel') }}</label>
                    <input id="phone" v-model="phone" class="input font-mono" dir="ltr" inputmode="tel" placeholder="+12025550123" required />
                    <p class="mt-1 text-xs muted">{{ t('onboarding.phoneHint') }}</p>
                </div>
                <button class="btn-primary" :disabled="busy">{{ t('onboarding.sendCode') }}</button>
            </form>
            <div v-else class="grid gap-6 sm:grid-cols-[1fr_auto]">
                <div class="space-y-4">
                    <div>
                        <h3 class="font-medium">{{ t('onboarding.codeTitle') }}</h3>
                        <p class="mt-1 text-sm muted">{{ t('onboarding.codeHelp', { time: relativeTime(phoneCode.expires_at, locale) }) }}</p>
                    </div>
                    <CopyField :value="phoneCode.message" large />
                    <p v-if="state.business_number" class="font-mono text-sm muted" dir="ltr">+{{ state.business_number }}</p>
                    <a v-if="phoneCode.wa_link" :href="phoneCode.wa_link" target="_blank" rel="noopener" class="btn-wa">{{ t('onboarding.openWhatsApp') }}</a>
                    <p class="flex items-center gap-2 text-sm muted"><span class="h-2 w-2 animate-pulse rounded-full bg-wa" />{{ t('onboarding.waiting') }}</p>
                </div>
                <div v-if="phoneCode.wa_link" class="flex flex-col items-center gap-2">
                    <QrCode :value="phoneCode.wa_link" />
                    <span class="text-xs muted">{{ t('onboarding.scan') }}</span>
                </div>
            </div>
        </section>

        <!-- Step 2: Telegram bot -->
        <section v-else-if="state.step === 'telegram'" class="space-y-4">
            <Alert tone="success">✓ {{ t('onboarding.verified') }} · <bdi dir="ltr" class="font-mono">{{ state.whatsapp?.phone }}</bdi></Alert>
            <!-- Where should messages go? -->
            <div v-if="mustPick" class="card p-6">
                <h3 class="font-medium">{{ t('onboarding.pickTitle') }}</h3>
                <p class="mt-1 text-sm muted">{{ t('onboarding.pickHelp') }}</p>
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <button v-for="p in state.destinations" :key="p" type="button"
                            class="rounded-xl border border-[var(--border)] p-4 text-start transition hover:border-zinc-400 hover:bg-[var(--surface-2)] focus-visible:outline-2"
                            @click="picked = p">
                        <span class="flex items-center gap-2 font-medium">
                            <span class="h-2.5 w-2.5 rounded-full" :class="platformDot(p)" />{{ t(`onboarding.platform.${p}`) }}
                        </span>
                        <span class="mt-1 block text-sm muted">{{ t(`onboarding.platformHelp.${p}`, { bridge: bridgeBot }) }}</span>
                    </button>
                </div>
            </div>

            <template v-else>
                <div v-if="state.destinations.length > 1" class="flex items-center justify-between text-sm">
                    <span class="muted">{{ t('onboarding.sendingTo') }} <span class="font-medium text-[var(--text)]">{{ t(`onboarding.platform.${platform}`) }}</span></span>
                    <button type="button" class="btn-ghost text-sm" @click="picked = null; challenge = null; botUsername = ''; error = ''; token = ''">{{ t('onboarding.changePlatform') }}</button>
                </div>

                <SlackAccountLink v-if="platform === 'slack' && !state.slack_account" :state="state" @changed="load" />
                <div v-else-if="needsAccount" class="card p-6">
                    <TelegramAccountLink @linked="load" />
                </div>
                <div v-else-if="needsSignal" class="card p-6">
                    <SignalAccountLink :failed="state.signal_account?.last_error" @linked="load" />
                </div>

                <div v-else class="card p-6">
                    <template v-if="platform === 'signal'">
                        <h3 class="font-medium">{{ t('onboarding.signalTitle') }}</h3>
                        <p v-if="state.signal_account?.number" class="mt-1 text-xs muted">
                            {{ t('onboarding.fromSignal') }} <bdi dir="ltr" class="font-mono">{{ state.signal_account.number }}</bdi>
                        </p>
                        <ol class="mt-3 list-decimal space-y-1.5 ps-5 text-sm muted">
                            <li>{{ t('onboarding.signal1') }}</li>
                            <li>{{ t('onboarding.signal2') }}</li>
                            <li>{{ t('onboarding.signal3') }}</li>
                        </ol>
                    </template>
                    <template v-else-if="platform === 'slack'">
                        <h3 class="font-medium">{{ t('onboarding.slackTitle') }}</h3>
                        <ol class="mt-3 list-decimal space-y-1.5 ps-5 text-sm muted">
                            <li>{{ t('onboarding.slack1') }}</li>
                            <li>{{ t('onboarding.slack2') }}</li>
                            <li>{{ t('onboarding.slack3') }}</li>
                        </ol>
                    </template>
                    <template v-else-if="state.telegram_mode === 'account'">
                        <h3 class="font-medium">{{ t('onboarding.accountTitle') }}</h3>
                        <p v-if="state.telegram_account?.username" class="mt-1 text-xs muted">
                            {{ t('onboarding.fromAccount') }} <bdi dir="ltr" class="font-mono">{{ '@' + state.telegram_account.username }}</bdi>
                        </p>
                        <ol class="mt-3 list-decimal space-y-1.5 ps-5 text-sm muted">
                            <li>{{ t('onboarding.account1') }}</li>
                            <li>{{ t('onboarding.account2') }}</li>
                            <li>{{ t('onboarding.account3') }}</li>
                        </ol>
                    </template>
                    <template v-else>
                        <h3 class="font-medium">{{ t('onboarding.b2bTitle') }}</h3>
                        <ol class="mt-3 list-decimal space-y-1.5 ps-5 text-sm muted">
                            <li>{{ t('onboarding.b2b1') }}</li>
                            <li>{{ t('onboarding.b2b2') }}</li>
                            <li>{{ t('onboarding.b2b3', { bridge: bridgeBot }) }}</li>
                        </ol>
                    </template>

                    <div v-if="quickBots.length" class="mt-5">
                        <p class="text-xs font-medium muted">{{ t('onboarding.quickPick') }}</p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button v-for="name in quickBots" :key="name" type="button" class="btn-secondary font-mono text-sm" dir="ltr"
                                    :disabled="busy" @click="quickPick(name)">
                                {{ platform === 'telegram' ? '@' + name : name }}
                            </button>
                        </div>
                    </div>
                    <form class="mt-5 flex gap-2" @submit.prevent="startBot">
                        <label class="sr-only" for="bot">{{ platform === 'slack' ? t('connections.slackBot') : platform === 'signal' ? t('connections.signalDest') : t('onboarding.botLabel') }}</label>
                        <input id="bot" v-model="botUsername" class="input font-mono" dir="ltr" :placeholder="platform === 'signal' ? t('onboarding.signalPlaceholder') : platform === 'slack' ? t('onboarding.slackPlaceholder') : t('onboarding.botPlaceholder')" required />
                        <button class="btn-primary shrink-0" :disabled="busy">{{ t('onboarding.connectBot') }}</button>
                    </form>
                </div>
            </template>

            <div v-if="challenge && challenge.code" class="card space-y-4 p-6">
                <div class="flex items-center justify-between">
                    <h3 class="font-medium">{{ t('onboarding.challengeTitle') }}</h3>
                    <StatusBadge :status="state.bots.find((b) => b.id === challenge!.bot.id)?.status ?? 'pending'" pulse />
                </div>
                <Alert v-if="challenge.probe_error" tone="warning">{{ explain(challenge.probe_error) }}</Alert>
                <CopyField :value="challenge.code" large />
                <p class="text-sm muted">{{ t('onboarding.challengeHelp', { bridge: bridgeBot, time: relativeTime(challenge.bot.challenge_expires_at, locale) }) }}</p>
                <details class="text-sm" :open="showToken" @toggle="showToken = ($event.target as HTMLDetailsElement).open">
                    <summary class="cursor-pointer font-medium">{{ t('onboarding.tokenAlt') }}</summary>
                    <p class="mt-2 muted">{{ t('onboarding.tokenHelp') }}</p>
                    <form class="mt-3 flex gap-2" @submit.prevent="verifyToken">
                        <input v-model="token" type="password" class="input font-mono" dir="ltr" :placeholder="t('onboarding.tokenLabel')" autocomplete="off" required />
                        <button class="btn-secondary shrink-0" :disabled="busy">{{ t('onboarding.verifyToken') }}</button>
                    </form>
                </details>
            </div>
            <Alert v-for="b in state.bots.filter((b) => b.status === 'failed')" :key="b.id" tone="error">{{ botLabel(b) }} — {{ explain(b.last_error) }}</Alert>
        </section>

        <!-- Step 3: test + consent + activate -->
        <section v-else-if="state.step === 'activate' && verifiedBot" class="space-y-4">
            <ConnectionDiagram :phone="state.whatsapp?.phone" :platform="verifiedBot.platform" :bot="verifiedBot.username" status="pending" />
            <div class="card p-6">
                <div class="flex items-center justify-between gap-4">
                    <div>
                        <h3 class="font-medium">{{ t('onboarding.testTitle') }}</h3>
                        <p class="mt-1 text-sm muted">{{ verifiedBot.platform === 'signal' ? t('onboarding.signalTestHelp') : verifiedBot.platform === 'slack' ? t('onboarding.slackTestHelp') : state.telegram_mode === 'account' ? t('onboarding.accountTestHelp') : t('onboarding.testHelp') }}</p>
                    </div>
                    <StatusBadge v-if="verifiedBot.test_passed_at && !testing" status="verified" />
                </div>
                <Alert v-if="verifiedBot.last_error" tone="error" class="mt-3">{{ explain(verifiedBot.last_error) }}</Alert>
                <p v-if="testing" class="mt-3 flex items-center gap-2 text-sm muted"><span class="h-2 w-2 animate-pulse rounded-full bg-tg" />{{ t('onboarding.testWaiting') }}</p>
                <p v-else-if="verifiedBot.test_passed_at" class="mt-3 text-sm text-emerald-600 dark:text-emerald-400">✓ {{ t('onboarding.testPassed') }}</p>
                <button class="btn-secondary mt-4" :disabled="busy || testing" @click="runTest">{{ t('onboarding.runTest') }}</button>
            </div>
            <div class="card space-y-4 p-6">
                <label class="flex items-start gap-3 text-sm">
                    <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-zinc-300" />
                    <span>{{ t('onboarding.consent') }}</span>
                </label>
                <button class="btn-primary" :disabled="busy || !consent || !verifiedBot.test_passed_at" @click="activate">{{ t('onboarding.activate') }}</button>
            </div>
        </section>

        <!-- Done -->
        <section v-else-if="state.step === 'done' && state.connection" class="space-y-4">
            <ConnectionDiagram :phone="state.whatsapp?.phone" :platform="state.connection.bot.platform" :bot="state.connection.bot.username" :status="state.connection.status" />
            <div class="card flex flex-col items-center gap-4 p-8 text-center sm:flex-row sm:text-start">
                <div class="flex-1">
                    <h3 class="text-lg font-semibold">🎉 {{ t('onboarding.done') }}</h3>
                    <p class="mt-1 text-sm muted">{{ t('onboarding.doneText', { number: '+' + state.business_number, bot: state.connection.bot.username }) }}</p>
                    <a v-if="state.click_to_chat" :href="state.click_to_chat" target="_blank" rel="noopener" class="btn-wa mt-4">{{ t('onboarding.openWhatsApp') }}</a>
                </div>
                <QrCode v-if="state.click_to_chat" :value="state.click_to_chat" :size="128" />
            </div>
        </section>
    </div>
</template>
