<script setup lang="ts">
import QrCode from '@/components/QrCode.vue';
import { reactive, ref, onMounted, onUnmounted } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import { auth } from '@/stores/auth';
import { setLocale } from '@/i18n';
import Toggle from '@/components/Toggle.vue';
import Alert from '@/components/Alert.vue';

const { t } = useI18n();
const u = auth.user!;
const form = reactive({
    name: u.name, locale: u.locale, store_message_content: u.store_message_content, retention_days: u.retention_days,
    notification_preferences: { ...u.notification_preferences },
});
const pw = reactive({ current_password: '', password: '', password_confirmation: '' });
const del = ref('');
const msg = ref<{ tone: 'success' | 'error'; text: string } | null>(null);

async function run(fn: () => Promise<void>) {
    msg.value = null;
    try { await fn(); msg.value = { tone: 'success', text: t('common.saved') }; } catch (e) { msg.value = { tone: 'error', text: errorMessage(e) }; }
}
const save = () => run(async () => {
    const { data } = await api.put('/settings', form);
    auth.user = data.user;
    setLocale(form.locale);
});
const changePassword = () => run(async () => {
    await api.put('/settings/password', pw);
    Object.assign(pw, { current_password: '', password: '', password_confirmation: '' });
});
async function exportData() {
    const { data } = await api.get('/settings/export');
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: 'bridge-export.json' });
    a.click();
    URL.revokeObjectURL(a.href);
}
const revoke = () => { if (confirm(t('settings.revokeHelp'))) run(async () => { await api.post('/settings/revoke-consent'); }); };
const destroy = () => run(async () => {
    await api.delete('/account', { data: { password: del.value } });
    location.href = '/login';
});
type WaSession = { driver: 'cloud' | 'baileys'; connection?: string; qr?: string | null; qr_age_ms?: number | null; me?: { number: string; name: string | null } | null; last_error?: string | null };
const wa = ref<WaSession | null>(null);
let timer: ReturnType<typeof setInterval> | undefined;
async function loadWa() {
    try { wa.value = (await api.get('/whatsapp-session')).data; } catch { wa.value = { driver: 'baileys', connection: 'service_down' }; }
}
async function unlink() {
    if (!confirm(t('pairing.waUnlinkConfirm'))) return;
    try { await api.post('/whatsapp-session/logout'); await loadWa(); } catch (e) { msg.value = { tone: 'error', text: errorMessage(e) }; }
}
let active = true;
onMounted(async () => {
    await loadWa();
    if (active && wa.value?.driver === 'baileys') timer = setInterval(loadWa, 5000);
});
onUnmounted(() => { active = false; clearInterval(timer); });
</script>

<template>
    <div class="mx-auto max-w-2xl space-y-6">
        <section v-if="wa?.driver === 'baileys'" class="card p-6">
            <h2 class="font-medium">{{ t('pairing.waSession') }}</h2>
            <p class="mt-1 text-xs muted">{{ t('pairing.waWarning') }}</p>
            <div v-if="wa.connection === 'open'" class="mt-4 flex items-center justify-between gap-4">
                <div>
                    <p class="text-sm">{{ t('pairing.waConnected') }} <bdi class="font-mono" dir="ltr">+{{ wa.me?.number }}</bdi></p>
                    <p v-if="wa.me?.name" class="text-xs muted">{{ wa.me.name }}</p>
                </div>
                <button class="btn-secondary" @click="unlink">{{ t('pairing.waUnlink') }}</button>
            </div>
            <div v-else-if="wa.connection === 'service_down'" class="mt-4"><Alert tone="error">{{ t('pairing.waServiceDown') }}</Alert></div>
            <div v-else class="mt-4 flex flex-col items-center gap-3 sm:flex-row sm:items-start">
                <div class="w-[220px]">
                    <QrCode v-if="wa.qr" :value="wa.qr" :size="220" />
                    <div v-else class="skeleton flex h-[220px] w-[220px] items-center justify-center text-xs muted">{{ t('pairing.waQrRefreshing') }}</div>
                </div>
                <div class="text-sm">
                    <p>{{ t('pairing.waScan') }}</p>
                    <p class="mt-2 text-xs muted">{{ t('pairing.waQrAuto') }}</p>
                    <p v-if="wa.connection === 'reconnecting' && wa.last_error" class="mt-1 text-xs muted font-mono" dir="ltr">{{ wa.last_error }}</p>
                </div>
            </div>
        </section>
        <Alert v-if="msg" :tone="msg.tone">{{ msg.text }}</Alert>

        <section class="card p-6">
            <h2 class="font-medium">{{ t('settings.account') }}</h2>
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div><label class="label" for="name">{{ t('auth.name') }}</label><input id="name" v-model="form.name" class="input" /></div>
                <div><label class="label" for="locale">{{ t('settings.language') }}</label>
                    <select id="locale" v-model="form.locale" class="input"><option value="en">English</option><option value="ar">العربية</option></select></div>
            </div>
        </section>

        <section class="card p-6">
            <h2 class="font-medium">{{ t('settings.notifications') }}</h2>
            <div class="mt-2 divide-y divide-[var(--border)]">
                <Toggle v-model="form.notification_preferences.email_on_failure" :label="t('settings.emailFailure')" />
                <Toggle v-model="form.notification_preferences.email_on_disconnect" :label="t('settings.emailDisconnect')" />
            </div>
        </section>

        <section class="card p-6">
            <h2 class="font-medium">{{ t('settings.privacy') }}</h2>
            <div class="mt-2 space-y-3">
                <Toggle v-model="form.store_message_content" :label="t('settings.storeContent')" :help="t('settings.storeContentHelp')" />
                <div class="max-w-[200px]"><label class="label" for="ret">{{ t('settings.retention') }}</label><input id="ret" v-model.number="form.retention_days" type="number" min="1" max="90" class="input" /></div>
            </div>
            <button class="btn-primary mt-5" @click="save">{{ t('common.save') }}</button>
        </section>

        <section class="card p-6">
            <h2 class="font-medium">{{ t('settings.password') }}</h2>
            <form class="mt-4 grid gap-4 sm:grid-cols-3" @submit.prevent="changePassword">
                <input v-model="pw.current_password" type="password" class="input" :placeholder="t('settings.currentPassword')" autocomplete="current-password" />
                <input v-model="pw.password" type="password" class="input" :placeholder="t('settings.newPassword')" autocomplete="new-password" />
                <input v-model="pw.password_confirmation" type="password" class="input" :placeholder="t('auth.confirm')" autocomplete="new-password" />
                <button class="btn-secondary w-fit">{{ t('common.save') }}</button>
            </form>
        </section>

        <section class="card space-y-4 p-6">
            <div class="flex items-center justify-between gap-4">
                <div><p class="text-sm font-medium">{{ t('settings.export') }}</p><p class="text-[13px] muted">{{ t('settings.exportHelp') }}</p></div>
                <button class="btn-secondary shrink-0" @click="exportData">{{ t('settings.export') }}</button>
            </div>
            <div class="flex items-center justify-between gap-4 border-t border-[var(--border)] pt-4">
                <div><p class="text-sm font-medium">{{ t('settings.revokeConsent') }}</p><p class="text-[13px] muted">{{ t('settings.revokeHelp') }}</p></div>
                <button class="btn-secondary shrink-0" @click="revoke">{{ t('settings.revokeConsent') }}</button>
            </div>
        </section>

        <section class="card border-red-500/40 p-6">
            <h2 class="font-medium text-red-600">{{ t('settings.danger') }}</h2>
            <p class="mt-1 text-[13px] muted">{{ t('settings.deleteHelp') }}</p>
            <form class="mt-4 flex gap-2" @submit.prevent="destroy">
                <input v-model="del" type="password" class="input" :placeholder="t('settings.deleteConfirm')" required />
                <button class="btn-danger shrink-0">{{ t('settings.deleteAccount') }}</button>
            </form>
        </section>
    </div>
</template>
