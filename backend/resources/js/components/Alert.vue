<script setup lang="ts">
defineProps<{ tone?: 'error' | 'success' | 'info' | 'warning' }>();
</script>

<template>
    <div role="alert" class="rounded-lg border px-3 py-2 text-sm"
         :class="{
            'border-red-500/30 bg-red-500/10 text-red-700 dark:text-red-300': tone === 'error',
            'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300': tone === 'success',
            'border-amber-500/30 bg-amber-500/10 text-amber-800 dark:text-amber-300': tone === 'warning',
            'border-[var(--border)] bg-[var(--surface-2)]': !tone || tone === 'info',
         }">
        <slot />
    </div>
</template>
