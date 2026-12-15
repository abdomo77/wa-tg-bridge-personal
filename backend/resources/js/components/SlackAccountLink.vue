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
const clientToken = ref('');
const clientCookie = ref('');
async function updateClient(remove = false) {
    busy.value = true;
    error.value = '';
    try {
        if (remove) await api.delete('/slack/client');
        else await api.put('/slack/client', { client_token: clientToken.value.trim(), client_cookie: clientCookie.value.trim() });
        emit('changed');
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        clientToken.value = clientCookie.value = '';
        busy.value = false;
    }
}
const tokenSnippet = "JSON.parse(localStorage.localConfig_v2).teams[location.pathname.split('/')[2]].token";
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
            <details v-if="!state.slack_account.manual" class="rounded-lg border border-black/10 p-3 text-sm dark:border-white/10" :open="!state.slack_account.client_session">
                <summary class="cursor-pointer font-medium">
                    {{ t('slack.client.title') }} ·
                    <span :class="state.slack_account.client_session ? 'text-green-600' : 'muted'">{{ state.slack_account.client_session ? t('slack.client.on') : t('slack.client.off') }}</span>
                </summary>
                <div class="mt-3 space-y-3">
                    <p class="muted">{{ t('slack.client.explain') }}</p>
                    <ol class="list-decimal space-y-1 ps-5 muted">
                        <li>{{ t('slack.client.step1') }}</li>
                        <li>{{ t('slack.client.step2') }}</li>
                        <li class="wrap-anywhere"><CopyField :value="tokenSnippet" /></li>
                        <li>{{ t('slack.client.step3') }}</li>
                    </ol>
                    <form class="space-y-3" @submit.prevent="updateClient()">
                        <label class="block">Client token
                            <input v-model="clientToken" class="input mt-1" type="password" dir="ltr" placeholder="xoxc-…" required autocomplete="new-password" />
                        </label>
                        <label class="block">Cookies
                            <input v-model="clientCookie" class="input mt-1" type="password" dir="ltr" placeholder="d=xoxd-…; dbd=v1-signed-…" required autocomplete="new-password" />
                        </label>
                        <p class="muted">{{ t('slack.client.warning') }}</p>
                        <div class="flex flex-wrap gap-2">
                            <button class="btn-primary" :disabled="busy">{{ busy ? t('common.loading') : state.slack_account.client_session ? t('slack.client.replace') : t('slack.client.save') }}</button>
                            <button v-if="state.slack_account.client_session" type="button" class="btn-ghost text-red-600" :disabled="busy" @click="updateClient(true)">{{ t('slack.client.remove') }}</button>
                        </div>
                    </form>
                </div>
            </details>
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
