<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import { setLocale } from '@/i18n';
import { toggleTheme } from '@/lib/theme';

defineProps<{ title: string }>();
const { t, locale } = useI18n();
</script>

<template>
    <div class="flex min-h-screen flex-col">
        <div class="flex justify-end gap-1 p-4">
            <button class="btn-ghost px-2.5 py-1.5 text-[13px]" @click="setLocale(locale === 'ar' ? 'en' : 'ar')">{{ t('common.language') }}</button>
            <button class="btn-ghost px-2.5 py-1.5 text-[13px]" @click="toggleTheme">◐</button>
        </div>
        <div class="flex flex-1 items-center justify-center px-4 pb-16">
            <div class="w-full max-w-sm">
                <div class="mb-8 flex flex-col items-center text-center">
                    <img src="/icon.svg" class="h-10 w-10" alt="" />
                    <h1 class="mt-4 text-xl font-semibold tracking-tight">{{ title }}</h1>
                    <p class="mt-1 text-sm muted">{{ t('app.tagline') }}</p>
                </div>
                <div class="card p-6"><slot /></div>
                <p class="mt-4 text-center text-sm muted"><slot name="footer" /></p>
            </div>
        </div>
    </div>
</template>
