<script setup lang="ts">
defineProps<{ label: string; value: string | number | null; hint?: string; loading?: boolean; accent?: 'wa' | 'tg' | 'red' }>();
</script>

<template>
    <div class="card p-4">
        <p class="text-[13px] muted">{{ label }}</p>
        <div v-if="loading" class="skeleton mt-2 h-7 w-20" />
        <p v-else class="mt-1 text-2xl font-semibold tracking-tight tabular-nums"
           :class="{ 'text-wa-deep dark:text-wa': accent === 'wa', 'text-tg-deep dark:text-tg': accent === 'tg', 'text-red-600 dark:text-red-400': accent === 'red' }">
            {{ value ?? '—' }}
        </p>
        <p v-if="hint" class="mt-1 text-xs muted">{{ hint }}</p>
    </div>
</template>
