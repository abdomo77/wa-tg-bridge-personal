<script setup lang="ts">
import { onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import type { SignalAccount } from '@/lib/types';
import Alert from '@/components/Alert.vue';
import QrCode from '@/components/QrCode.vue';

/** Links the user's OWN Signal account as a linked device: a QR code scanned in Signal → Settings → Linked devices. */
const props = defineProps<{ failed?: string | null }>();
const emit = defineEmits<{ linked: [] }>();
const { t, te } = useI18n();

const consent = ref(false);
const account = ref<SignalAccount | null>(null);
const error = ref('');
const busy = ref(false);
let timer: number | undefined;

function explain(code: string | null | undefined) {
    return code ? (te(`errors.${code}`) ? t(`errors.${code}`) : code) : '';
}

function stopPolling() {
    clearInterval(timer);
    timer = undefined;
}

async function poll() {
    try {
        const { data } = await api.get('/signal/account');
        account.value = data.account;
        if (data.account?.status === 'active') {
            stopPolling();
            emit('linked');
        } else if (data.account?.status !== 'pending') {
            stopPolling(); // expired or failed: the user asks for a new QR code
        }
    } catch { /* next tick */ }
}

const showQr = async () => {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await api.post('/signal/account/link', { consent: consent.value });
        account.value = data.account;
        stopPolling();
        timer = window.setInterval(poll, 2000);
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
};

onUnmounted(stopPolling);
</script>

<template>
    <div class="space-y-4">
        <div>
            <h3 class="font-medium">{{ t('signalAccount.title') }}</h3>
            <p class="mt-1 text-sm muted">{{ t('signalAccount.why') }}</p>
        </div>
        <Alert v-if="error" tone="error">{{ error }}</Alert>
        <Alert v-else-if="account?.status === 'expired' || account?.status === 'error'" tone="warning">
            {{ explain(account.last_error) || t('signalAccount.expired') }}
        </Alert>
        <Alert v-else-if="!account && props.failed" tone="warning">{{ explain(props.failed) }}</Alert>

        <div v-if="account?.status === 'pending' && account.link_uri" class="grid gap-6 sm:grid-cols-[auto_1fr]">
            <QrCode :value="account.link_uri" :size="200" />
            <ol class="list-decimal space-y-1.5 ps-5 text-sm muted">
                <li>{{ t('signalAccount.step1') }}</li>
                <li>{{ t('signalAccount.step2') }}</li>
                <li>{{ t('signalAccount.step3') }}</li>
                <li class="flex items-center gap-2"><span class="h-2 w-2 animate-pulse rounded-full bg-sky-500" />{{ t('signalAccount.waiting') }}</li>
            </ol>
        </div>

        <template v-else>
            <label class="flex items-start gap-3 text-sm">
                <input v-model="consent" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-zinc-300" />
                <span>{{ t('signalAccount.consent') }}</span>
            </label>
            <button class="btn-primary" :disabled="busy || !consent" @click="showQr">
                {{ account ? t('signalAccount.newQr') : t('signalAccount.showQr') }}
            </button>
        </template>
    </div>
</template>
