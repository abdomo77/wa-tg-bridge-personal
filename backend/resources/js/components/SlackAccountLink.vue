<script setup lang="ts">
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import type { BridgeState } from '@/lib/types';
import Alert from './Alert.vue';
import CopyField from './CopyField.vue';

defineProps<{ state: BridgeState }>();
const emit = defineEmits<{ changed: [] }>();
const { t } = useI18n();
const token = ref('');
const secret = ref('');
const busy = ref(false);
const error = ref('');
async function update(remove = false) {
    if (remove && !confirm(t('slack.confirm'))) return;
    busy.value = true;
    error.value = '';
    try {
        if (remove) await api.delete('/slack/account');
        else await api.post('/slack/account', { user_token: token.value.trim(), signing_secret: secret.value.trim() });
        emit('changed');
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        token.value = secret.value = '';
        busy.value = false;
    }
}
</script>

<template>
    <section class="card min-w-0 space-y-4 p-5">
        <h2 class="flex items-center gap-2 font-medium"><span class="h-3 w-3 rounded-full bg-[#611f69]" />{{ t('slack.title') }}</h2>
        <Alert v-if="error" tone="error">{{ error }}</Alert>
        <template v-if="state.slack_account">
            <p v-if="state.slack_account.manual">{{ t('slack.manual') }}</p>
            <p v-else class="text-sm">{{ t('slack.as') }} <bdi>{{ state.slack_account.member }} · {{ state.slack_account.workspace }}</bdi></p>
        </template>
        <form v-else class="space-y-3" @submit.prevent="update()">
            <p class="text-sm muted">{{ t('slack.explain') }}</p>
            <div class="flex flex-wrap gap-3 text-sm">
                <a class="underline" href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer">{{ t('slack.app') }} ↗</a>
                <a class="underline" href="/slack-manifest.json" target="_blank" rel="noopener">{{ t('slack.manifest') }} ↗</a>
            </div>
            <label class="block text-sm">User OAuth Token
                <input v-model="token" class="input mt-1" type="password" dir="ltr" placeholder="xoxp-…" required autocomplete="new-password" />
            </label>
            <label class="block text-sm">Signing Secret
                <input v-model="secret" class="input mt-1" type="password" dir="ltr" required autocomplete="new-password" />
            </label>
            <button class="btn-primary" :disabled="busy">{{ busy ? t('common.loading') : t('slack.link') }}</button>
        </form>
        <p class="text-sm muted">{{ t('slack.events') }}</p>
        <div v-if="state.slack_webhook.startsWith('https://')" class="wrap-anywhere"><CopyField :value="state.slack_webhook" /></div>
        <Alert v-else tone="warning">{{ t('slack.https') }} <code dir="ltr">/webhooks/slack</code></Alert>
        <button v-if="state.slack_account && !state.slack_account.manual" class="btn-ghost text-red-600" :disabled="busy" @click="update(true)">{{ t('slack.unlink') }}</button>
    </section>
</template>
