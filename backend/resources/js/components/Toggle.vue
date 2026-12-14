<script setup lang="ts">
const model = defineModel<boolean>({ required: true });
defineProps<{ label: string; help?: string; disabled?: boolean }>();
</script>

<template>
    <label class="flex cursor-pointer items-start justify-between gap-4 py-2" :class="{ 'opacity-50': disabled }">
        <span>
            <span class="block text-sm font-medium">{{ label }}</span>
            <span v-if="help" class="mt-0.5 block text-[13px] muted">{{ help }}</span>
        </span>
        <button type="button" role="switch" :aria-checked="model" :disabled="disabled"
                class="relative mt-0.5 inline-flex h-5 w-9 shrink-0 rounded-full transition focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-zinc-400/30"
                :class="model ? 'bg-zinc-900 dark:bg-white' : 'bg-zinc-300 dark:bg-zinc-700'" @click="model = !model">
            <span class="absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition-all dark:bg-zinc-900"
                  :class="model ? 'start-[18px]' : 'start-0.5'" />
        </button>
    </label>
</template>
