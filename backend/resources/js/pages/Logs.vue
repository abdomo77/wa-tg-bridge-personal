<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { api, errorMessage } from '@/lib/api';
import type { MessageEvent } from '@/lib/types';
import { formatDate } from '@/lib/theme';
import { auth } from '@/stores/auth';
import StatusBadge from '@/components/StatusBadge.vue';
import EmptyState from '@/components/EmptyState.vue';
import Pagination from '@/components/Pagination.vue';
import Alert from '@/components/Alert.vue';

const { t, locale } = useI18n();
const filters = reactive({ direction: '', status: '', type: '', q: '' });
const rows = ref<MessageEvent[] | null>(null);
const page = ref(1);
const last = ref(1);
const selected = ref<MessageEvent | null>(null);
const notice = ref('');
const error = ref('');

async function load() {
    rows.value = null;
    const params = Object.fromEntries(Object.entries({ ...filters, page: page.value }).filter(([, v]) => v !== ''));
    const { data } = await api.get('/messages', { params });
    rows.value = data.data;
    last.value = data.meta.last_page;
}
async function open(m: MessageEvent) {
    selected.value = (await api.get(`/messages/${m.id}`)).data.data;
}
async function retry(m: MessageEvent) {
    error.value = ''; notice.value = '';
    try { await api.post(`/messages/${m.id}/retry`); notice.value = t('logs.retried'); await load(); selected.value = null; }
    catch (e) { error.value = errorMessage(e); }
}

let debounce: number | undefined;
watch(filters, () => { clearTimeout(debounce); debounce = window.setTimeout(() => { page.value = 1; load(); }, 300); });
watch(page, load);
onMounted(load);
</script>

<template>
    <div class="space-y-4">
        <Alert v-if="notice" tone="success">{{ notice }}</Alert>
        <Alert v-if="error" tone="error">{{ error }}</Alert>
        <div class="flex flex-wrap gap-2">
            <input v-model="filters.q" class="input max-w-xs" :placeholder="t('common.search') + ' (ID, error)'" />
            <select v-model="filters.direction" class="input w-auto" :aria-label="t('logs.direction')">
                <option value="">{{ t('logs.direction') }}: {{ t('common.all') }}</option>
                <option value="wa_to_tg">{{ t('dir.wa_to_tg') }}</option>
                <option value="tg_to_wa">{{ t('dir.tg_to_wa') }}</option>
            </select>
            <select v-model="filters.status" class="input w-auto" :aria-label="t('logs.status')">
                <option value="">{{ t('logs.status') }}: {{ t('common.all') }}</option>
                <option v-for="s in ['queued', 'held', 'sent', 'delivered', 'read', 'failed', 'dropped']" :key="s" :value="s">{{ t(`status.${s}`) }}</option>
            </select>
            <select v-model="filters.type" class="input w-auto" :aria-label="t('logs.type')">
                <option value="">{{ t('logs.type') }}: {{ t('common.all') }}</option>
                <option v-for="s in ['text', 'image', 'video', 'voice', 'audio', 'document', 'sticker', 'location', 'unsupported']" :key="s" :value="s">{{ s }}</option>
            </select>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead><tr>
                        <th class="table-head">{{ t('logs.direction') }}</th><th class="table-head">{{ t('logs.type') }}</th>
                        <th class="table-head">{{ t('logs.status') }}</th><th class="table-head">{{ t('logs.time') }}</th>
                        <th class="table-head">{{ t('logs.duration') }}</th><th class="table-head">{{ t('logs.error') }}</th><th class="table-head" />
                    </tr></thead>
                    <tbody v-if="rows === null">
                        <tr v-for="i in 6" :key="i"><td v-for="j in 7" :key="j" class="table-cell"><div class="skeleton h-4 w-full" /></td></tr>
                    </tbody>
                    <tbody v-else>
                        <tr v-for="m in rows" :key="m.id" class="cursor-pointer hover:bg-[var(--surface-2)]" @click="open(m)">
                            <td class="table-cell whitespace-nowrap"><span :class="m.direction === 'wa_to_tg' ? 'text-wa-deep dark:text-wa' : 'text-tg-deep dark:text-tg'">●</span> {{ t(`dir.${m.direction}`) }}</td>
                            <td class="table-cell">{{ m.type }}<span v-if="m.is_test" class="ms-1 text-xs muted">(test)</span></td>
                            <td class="table-cell"><StatusBadge :status="m.status" /></td>
                            <td class="table-cell whitespace-nowrap muted">{{ formatDate(m.created_at, locale) }}</td>
                            <td class="table-cell tabular-nums muted">{{ m.duration_ms != null ? m.duration_ms + ' ms' : '—' }}</td>
                            <td class="table-cell max-w-[180px] truncate font-mono text-xs text-red-600 dark:text-red-400">{{ m.error_code ?? '' }}</td>
                            <td class="table-cell text-end"><button v-if="m.retry_available" class="btn-secondary px-2 py-1 text-xs" @click.stop="retry(m)">{{ t('common.retry') }}</button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-if="rows && !rows.length" :title="t('logs.empty')" />
            <Pagination :page="page" :last="last" @go="(p) => (page = p)" />
        </div>

        <!-- Detail drawer -->
        <Transition name="fade">
            <div v-if="selected" class="fixed inset-0 z-50 flex justify-end bg-black/30" @click.self="selected = null">
                <aside class="h-full w-full max-w-md overflow-y-auto border-s border-[var(--border)] bg-[var(--surface)] p-6" role="dialog" aria-modal="true">
                    <div class="flex items-center justify-between">
                        <h2 class="font-medium">{{ t('common.details') }}</h2>
                        <button class="btn-ghost p-1.5" :aria-label="t('common.close')" @click="selected = null">✕</button>
                    </div>
                    <dl class="mt-5 space-y-3 text-sm">
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('logs.direction') }}</dt><dd>{{ t(`dir.${selected.direction}`) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('logs.status') }}</dt><dd><StatusBadge :status="selected.status" /></dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('logs.correlation') }}</dt><dd class="truncate font-mono text-xs" dir="ltr">{{ selected.correlation_id }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('logs.attempts') }}</dt><dd>{{ selected.attempts }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('status.sent') }}</dt><dd>{{ formatDate(selected.sent_at, locale) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('status.delivered') }}</dt><dd>{{ formatDate(selected.delivered_at, locale) }}</dd></div>
                        <div class="flex justify-between gap-4"><dt class="muted">{{ t('status.read') }}</dt><dd>{{ formatDate(selected.read_at, locale) }}</dd></div>
                        <div v-if="selected.error_code"><dt class="muted">{{ t('logs.error') }}</dt><dd class="mt-1 rounded-md bg-red-500/10 p-2 font-mono text-xs text-red-700 dark:text-red-300">{{ selected.error_code }}: {{ selected.error_message }}</dd></div>
                    </dl>
                    <div class="mt-5">
                        <p v-if="!auth.user?.store_message_content || !selected.content" class="rounded-md bg-[var(--surface-2)] p-3 text-[13px] muted">{{ t('logs.contentHidden') }}</p>
                        <pre v-else class="whitespace-pre-wrap rounded-md bg-[var(--surface-2)] p-3 text-[13px]">{{ (selected.content as any).text ?? JSON.stringify(selected.content, null, 2) }}</pre>
                    </div>
                    <div v-if="selected.delivery_attempts?.length" class="mt-5">
                        <h3 class="text-xs font-medium uppercase tracking-wide muted">{{ t('logs.attempts') }}</h3>
                        <ul class="mt-2 space-y-1 font-mono text-xs">
                            <li v-for="a in selected.delivery_attempts" :key="a.attempt + a.created_at">#{{ a.attempt }} {{ a.provider }} · {{ a.outcome }} · {{ a.http_status ?? '—' }} · {{ a.duration_ms }}ms {{ a.error ?? '' }}</li>
                        </ul>
                    </div>
                    <button v-if="selected.retry_available" class="btn-primary mt-6 w-full" @click="retry(selected)">{{ t('common.retry') }}</button>
                </aside>
            </div>
        </Transition>
    </div>
</template>
