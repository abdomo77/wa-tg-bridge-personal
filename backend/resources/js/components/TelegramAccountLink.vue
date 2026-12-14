<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import type { TelegramAccount } from '@/lib/types';
import QrCode from '@/components/QrCode.vue';
import Alert from '@/components/Alert.vue';

/** Links the user's OWN Telegram account: QR code first, phone number + code (+ 2FA password) as fallback. */
const emit = defineEmits<{ linked: [] }>();
const { t, te } = useI18n();

const account = ref<TelegramAccount | null>(null);
const mode = ref<'qr' | 'phone'>('qr');
const consent = ref(false);
const phone = ref('');
const code = ref('');
const password = ref('');
const error = ref('');
const busy = ref(false);
let timer: number | undefined;

const step = computed(() => (account.value?.status === 'pending' ? account.value.step ?? null : null));
const failed = computed(() => (account.value?.status === 'error' || account.value?.status === 'revoked' ? account.value.last_error : null));

function explain(code: string | null | undefined) {
    return code ? (te(`errors.${code}`) ? t(`errors.${code}`) : code) : '';
}

function apply(next: TelegramAccount) {
    account.value = next;
    if (next.status === 'active') {
        stopPolling();
        emit('linked');
    } else if (next.status === 'pending' && (next.step === 'qr' || next.step === 'password_needed')) {
        startPolling(); // the QR is scanned on the phone: we only learn about it by asking
    } else {
        stopPolling();
    }
}

async function poll() {
    try { apply((await api.get('/telegram/account')).data.account); } catch { /* keep last */ }
}
function startPolling() {
    if (!timer) timer = window.setInterval(poll, 2500);
}
function stopPolling() {
    clearInterval(timer);
    timer = undefined;
}

async function run(fn: () => Promise<void>) {
    busy.value = true;
    error.value = '';
    try { await fn(); } catch (e) { error.value = errorMessage(e); } finally { busy.value = false; }
}
const startQr = () => run(async () => apply((await api.post('/telegram/account/login/qr', { consent: consent.value })).data.account));
const startPhone = () => run(async () => apply((await api.post('/telegram/account/login/start', { phone: phone.value, consent: consent.value })).data.account));
const sendCode = () => run(async () => {
    apply((await api.post('/telegram/account/login/code', { code: code.value })).data.account);
    code.value = '';
});
const sendPassword = () => run(async () => {
    apply((await api.post('/telegram/account/login/password', { password: password.value })).data.account);
    password.value = '';
});
function restart() {
    stopPolling();
    account.value = null;
    error.value = '';
}

onUnmounted(stopPolling);
</script>

<template>
    <div class="space-y-4">
        <div>
            <h3 class="font-medium">{{ t('tgAccount.title') }}</h3>
            <p class="mt-1 text-sm muted">{{ t('tgAccount.why') }}</p>
        </div>
        <Alert v-if="error" tone="error">{{ error }}</Alert>
        <Alert v-else-if="failed" tone="error">{{ explain(failed) }}</Alert>

        <!-- 2FA password (after the QR scan or the code) -->
        <form v-if="step === 'password_needed'" class="space-y-2" @submit.prevent="sendPassword">
            <p class="text-sm">{{ t('tgAccount.passwordHelp') }}</p>
            <p v-if="account?.password_hint" class="text-xs muted">{{ t('tgAccount.hint') }}: {{ account.password_hint }}</p>
            <div class="flex gap-2">
                <input v-model="password" type="password" class="input" dir="ltr" autocomplete="current-password" :placeholder="t('tgAccount.password')" required />
                <button class="btn-primary shrink-0" :disabled="busy">{{ t('tgAccount.continue') }}</button>
            </div>
        </form>

        <!-- QR code waiting to be scanned -->
        <div v-else-if="step === 'qr'" class="flex flex-col items-center gap-4 sm:flex-row sm:items-start">
            <div class="w-[200px] shrink-0">
                <QrCode v-if="account?.qr_url" :value="account.qr_url" :size="200" />
                <div v-else class="skeleton h-[200px] w-[200px]" />
            </div>
            <ol class="list-decimal space-y-1.5 ps-5 text-sm">
                <li>{{ t('tgAccount.qr1') }}</li>
                <li>{{ t('tgAccount.qr2') }}</li>
                <li>{{ t('tgAccount.qr3') }}</li>
                <li class="list-none pt-2 text-xs muted"><span class="me-1 inline-block h-2 w-2 animate-pulse rounded-full bg-tg" />{{ t('tgAccount.qrWaiting') }}</li>
            </ol>
        </div>

        <!-- Code sent by Telegram -->
        <form v-else-if="step === 'code_sent'" class="space-y-2" @submit.prevent="sendCode">
            <p class="text-sm">{{ account?.via_app === false ? t('tgAccount.codeSms') : t('tgAccount.codeApp') }}</p>
            <div class="flex gap-2">
                <input v-model="code" class="input font-mono" dir="ltr" inputmode="numeric" autocomplete="one-time-code" :placeholder="t('tgAccount.code')" required />
                <button class="btn-primary shrink-0" :disabled="busy">{{ t('tgAccount.continue') }}</button>
            </div>
        </form>

        <!-- Start: consent, then QR or phone -->
        <template v-else>
            <label class="flex items-start gap-3 rounded-lg bg-[var(--surface-2)] p-3 text-sm">
                <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-zinc-300" />
                <span>{{ t('tgAccount.consent') }}</span>
            </label>
            <div v-if="mode === 'qr'" class="flex flex-wrap items-center gap-3">
                <button class="btn-primary" :disabled="busy || !consent" @click="startQr">{{ t('tgAccount.showQr') }}</button>
                <button type="button" class="btn-ghost text-sm" @click="mode = 'phone'">{{ t('tgAccount.usePhone') }}</button>
            </div>
            <form v-else class="space-y-2" @submit.prevent="startPhone">
                <div class="flex gap-2">
                    <input v-model="phone" class="input font-mono" dir="ltr" inputmode="tel" placeholder="+12025550123" :aria-label="t('tgAccount.phone')" required />
                    <button class="btn-primary shrink-0" :disabled="busy || !consent">{{ t('tgAccount.sendCode') }}</button>
                </div>
                <button type="button" class="btn-ghost text-sm" @click="mode = 'qr'">{{ t('tgAccount.useQr') }}</button>
            </form>
        </template>

        <button v-if="step === 'qr' || step === 'code_sent' || step === 'password_needed'" type="button" class="btn-ghost text-xs" @click="restart">{{ t('tgAccount.restart') }}</button>
    </div>
</template>
