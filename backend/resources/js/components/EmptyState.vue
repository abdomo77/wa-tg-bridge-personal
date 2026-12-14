<script setup lang="ts">
defineProps<{ title: string; text?: string }>();
</script>

<template>
    <div class="flex flex-col items-center justify-center px-6 py-12 text-center">
        <div class="mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-[var(--surface-2)]">
            <svg viewBox="0 0 24 24" class="h-5 w-5 muted" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 6h16M4 12h10M4 18h6"/></svg>
        </div>
        <p class="text-sm font-medium">{{ title }}</p>
        <p v-if="text" class="mt-1 max-w-sm text-sm muted">{{ text }}</p>
        <div class="mt-4"><slot /></div>
    </div>
</template>
