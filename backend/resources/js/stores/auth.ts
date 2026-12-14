import { reactive } from 'vue';
import { api } from '@/lib/api';
import type { User } from '@/lib/types';
import { setLocale } from '@/i18n';

export const auth = reactive<{ user: User | null; loaded: boolean }>({ user: null, loaded: false });

export async function loadUser(): Promise<User | null> {
    try {
        const { data } = await api.get('/me');
        auth.user = data.user;
        if (auth.user) setLocale(auth.user.locale);
    } catch {
        auth.user = null;
    } finally {
        auth.loaded = true;
    }
    return auth.user;
}

export async function logout(): Promise<void> {
    await api.post('/auth/logout').catch(() => undefined);
    auth.user = null;
    location.href = '/login';
}
