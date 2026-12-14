<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import { api, errorMessage } from '@/lib/api';
import { auth } from '@/stores/auth';
import { setLocale } from '@/i18n';
import AuthFrame from './AuthFrame.vue';
import Alert from '@/components/Alert.vue';

const { t } = useI18n();
const router = useRouter();
const form = reactive({ email: '', password: '', remember: true });
const error = ref('');
const busy = ref(false);

async function submit() {
    busy.value = true;
    error.value = '';
    try {
        const { data } = await api.post('/auth/login', form);
        auth.user = data.user;
        setLocale(data.user.locale);
        router.push('/');
    } catch (e) {
        error.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AuthFrame :title="t('auth.welcome')">
        <form class="space-y-4" @submit.prevent="submit">
            <Alert v-if="error" tone="error">{{ error }}</Alert>
            <div><label class="label" for="email">{{ t('auth.email') }}</label><input id="email" v-model="form.email" type="email" class="input" autocomplete="email" required dir="ltr" /></div>
            <div><label class="label" for="password">{{ t('auth.password') }}</label><input id="password" v-model="form.password" type="password" class="input" autocomplete="current-password" required /></div>
            <button class="btn-primary w-full" :disabled="busy">{{ busy ? t('common.loading') : t('auth.login') }}</button>
        </form>
        <template #footer>{{ t('auth.owner') }}</template>
    </AuthFrame>
</template>
