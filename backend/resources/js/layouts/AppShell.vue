<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { auth, logout } from '@/stores/auth';
import { isDark, toggleTheme } from '@/lib/theme';
import { setLocale } from '@/i18n';
import { api } from '@/lib/api';

const { t, locale } = useI18n();
const route = useRoute();
const open = ref(false);

const nav = computed(() => [
        { to: '/', label: t('nav.overview'), icon: 'M3 12h4l3-8 4 16 3-8h4' },
        { to: '/connections', label: t('nav.connections'), icon: 'M8 12h8M5 8a4 4 0 0 0 0 8m14-8a4 4 0 0 1 0 8' },
        { to: '/logs', label: t('nav.logs'), icon: 'M4 6h16M4 12h16M4 18h10' },
        { to: '/settings', label: t('nav.settings'), icon: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm7.4-3a7.4 7.4 0 0 0-.1-1.3l2-1.6-2-3.4-2.4 1a7 7 0 0 0-2.2-1.3L14.3 3h-4l-.4 2.4a7 7 0 0 0-2.2 1.3l-2.4-1-2 3.4 2 1.6a7.4 7.4 0 0 0 0 2.6l-2 1.6 2 3.4 2.4-1a7 7 0 0 0 2.2 1.3l.4 2.4h4l.4-2.4a7 7 0 0 0 2.2-1.3l2.4 1 2-3.4-2-1.6c.1-.4.1-.9.1-1.3Z' },
    ]);

function isActive(to: string) {
    return to === '/' ? route.path === to : route.path.startsWith(to);
}

async function switchLocale() {
    const next = locale.value === 'ar' ? 'en' : 'ar';
    setLocale(next as 'en' | 'ar');
    if (auth.user) await api.put('/settings', { locale: next }).catch(() => undefined);
}
</script>

<template>
    <div class="min-h-screen md:grid md:grid-cols-[232px_1fr]">
        <!-- Sidebar -->
        <aside class="fixed inset-y-0 start-0 z-40 w-[232px] -translate-x-full border-e border-[var(--border)] bg-[var(--surface)] transition-transform rtl:translate-x-full md:sticky md:top-0 md:h-screen md:translate-x-0 rtl:md:translate-x-0"
               :class="{ 'translate-x-0! rtl:translate-x-0!': open }">
            <div class="flex h-14 items-center gap-2.5 px-4">
                <img src="/icon.svg" class="h-7 w-7" alt="" />
                <span class="text-sm font-semibold">{{ t('app.name') }}</span>
            </div>
            <nav class="space-y-0.5 px-2 py-2" aria-label="Main">
                <RouterLink v-for="item in nav" :key="item.to" :to="item.to" @click="open = false"
                            class="flex items-center gap-2.5 rounded-md px-2.5 py-1.5 text-sm transition"
                            :class="isActive(item.to) ? 'bg-[var(--surface-2)] font-medium' : 'muted hover:bg-[var(--surface-2)] hover:text-[var(--text)]'">
                    <svg viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path :d="item.icon" /></svg>
                    {{ item.label }}
                </RouterLink>
            </nav>
            <div class="absolute inset-x-0 bottom-0 space-y-0.5 border-t border-[var(--border)] p-2">
                <div class="flex items-center gap-1 px-1 pt-1">
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-[13px] font-medium">{{ auth.user?.name }}</p>
                        <p class="truncate text-xs muted">{{ auth.user?.email }}</p>
                    </div>
                    <button class="btn-ghost p-1.5" :title="t('nav.logout')" :aria-label="t('nav.logout')" @click="logout">
                        <svg viewBox="0 0 24 24" class="h-4 w-4 rtl:rotate-180" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M15 17l5-5-5-5M20 12H9M12 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7"/></svg>
                    </button>
                </div>
            </div>
        </aside>
        <div v-if="open" class="fixed inset-0 z-30 bg-black/30 md:hidden" @click="open = false" />

        <!-- Main -->
        <div class="min-w-0">
            <header class="sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-[var(--border)] bg-[var(--bg)]/80 px-4 backdrop-blur md:px-8">
                <button class="btn-ghost p-1.5 md:hidden" aria-label="Menu" @click="open = true">
                    <svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
                </button>
                <h1 class="text-sm font-medium">{{ $route.meta.title ? t($route.meta.title as string) : '' }}</h1>
                <div class="ms-auto flex items-center gap-1">
                    <button class="btn-ghost px-2.5 py-1.5 text-[13px]" @click="switchLocale">{{ t('common.language') }}</button>
                    <button class="btn-ghost p-2" :aria-label="t('common.theme')" @click="toggleTheme">
                        <svg v-if="isDark" viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.9 4.9l1.4 1.4m11.4 11.4 1.4 1.4M2 12h2m16 0h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
                        <svg v-else viewBox="0 0 24 24" class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/></svg>
                    </button>
                </div>
            </header>
            <main class="mx-auto max-w-6xl px-4 py-6 md:px-8 md:py-8">
                <RouterView v-slot="{ Component }">
                    <Transition name="fade" mode="out-in"><component :is="Component" /></Transition>
                </RouterView>
            </main>
        </div>
    </div>
</template>
