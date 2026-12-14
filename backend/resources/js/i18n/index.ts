import { createI18n } from 'vue-i18n';
import en from './en';
import ar from './ar';

const saved = (localStorage.getItem('locale') as 'en' | 'ar' | null) ?? (navigator.language.startsWith('ar') ? 'ar' : 'en');

export const i18n = createI18n({ legacy: false, locale: saved, fallbackLocale: 'en', messages: { en, ar } });

export function setLocale(locale: 'en' | 'ar'): void {
    i18n.global.locale.value = locale;
    localStorage.setItem('locale', locale);
    document.documentElement.lang = locale;
    document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr';
}

setLocale(saved);
