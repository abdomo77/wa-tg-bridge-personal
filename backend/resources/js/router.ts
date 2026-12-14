import { createRouter, createWebHistory } from 'vue-router';
import { auth, loadUser } from '@/stores/auth';
import AppShell from '@/layouts/AppShell.vue';

export const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/login', component: () => import('@/pages/Login.vue'), meta: { guest: true } },
        {
            path: '/', component: AppShell, meta: { auth: true },
            children: [
                { path: '', component: () => import('@/pages/Overview.vue'), meta: { title: 'nav.overview' } },
                { path: 'setup', component: () => import('@/pages/Onboarding.vue'), meta: { title: 'nav.onboarding' } },
                { path: 'connections', component: () => import('@/pages/Connections.vue'), meta: { title: 'nav.connections' } },
                { path: 'logs', component: () => import('@/pages/Logs.vue'), meta: { title: 'nav.logs' } },
                { path: 'settings', component: () => import('@/pages/Settings.vue'), meta: { title: 'nav.settings' } },
            ],
        },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

router.beforeEach(async (to) => {
    if (!auth.loaded) await loadUser();
    if (to.meta.auth && !auth.user) return '/login';
    if (to.meta.guest && auth.user) return '/';
    return true;
});
