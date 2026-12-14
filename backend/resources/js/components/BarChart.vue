<script setup lang="ts">
import { computed, ref } from 'vue';

/** Dependency-free stacked bar chart (incoming = WhatsApp green, outgoing = Telegram blue). */
const props = defineProps<{ points: { label: string; a: number; b: number }[]; labels: [string, string]; height?: number }>();
const hover = ref<number | null>(null);
const h = computed(() => props.height ?? 140);
const max = computed(() => Math.max(1, ...props.points.map((p) => p.a + p.b)));
</script>

<template>
    <div>
        <div class="flex items-end gap-[3px]" :style="{ height: h + 'px' }" role="img" :aria-label="labels.join(' / ')">
            <div v-for="(p, i) in points" :key="p.label" class="group relative flex h-full flex-1 flex-col justify-end"
                 @mouseenter="hover = i" @mouseleave="hover = null">
                <div class="w-full rounded-t-[3px] bg-tg/80 transition-all" :style="{ height: (p.b / max) * 100 + '%' }" />
                <div class="w-full bg-wa/80 transition-all" :class="{ 'rounded-t-[3px]': p.b === 0 }" :style="{ height: (p.a / max) * 100 + '%' }" />
                <div v-if="hover === i" class="pointer-events-none absolute bottom-full start-1/2 z-10 mb-2 -translate-x-1/2 whitespace-nowrap rounded-md border border-[var(--border)] bg-[var(--surface)] px-2 py-1 text-xs shadow-sm rtl:translate-x-1/2">
                    <div class="font-medium">{{ p.label }}</div>
                    <div><span class="text-wa-deep dark:text-wa">●</span> {{ labels[0] }}: {{ p.a }}</div>
                    <div><span class="text-tg">●</span> {{ labels[1] }}: {{ p.b }}</div>
                </div>
            </div>
        </div>
        <div class="mt-3 flex gap-4 text-xs muted">
            <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-sm bg-wa" />{{ labels[0] }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-2 w-2 rounded-sm bg-tg" />{{ labels[1] }}</span>
        </div>
    </div>
</template>
