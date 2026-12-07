import { activeRegional } from '@/i18n';

/**
 * Screenshot of the app in the page's language (never mixed):
 * public/images/app/{es|en}/{name}.webp.
 */
export function appShot(name: string, locale?: string): string {
    const lang = (locale ?? activeRegional()).startsWith('en') ? 'en' : 'es';

    return `/images/app/${lang}/${name}.webp`;
}
