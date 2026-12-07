import { usePage } from '@inertiajs/vue3';

/**
 * Absolute URL of the current page, for `<link rel="canonical">` /
 * `og:url`. Comes from the server (`seo.canonical`, shared by
 * HandleInertiaRequests via App\Support\Seo\Seo): APP_URL-based, in the
 * page's language, without query string (except `?page=N`), and present
 * in the SSR HTML — crawlers and social bots see it without running JS.
 *
 * `keepQuery: true` is for pages where the query IS the content (e.g. a
 * filtered event list you want indexed as-is): the browser URL is used.
 * Falls back to `window.location` when the prop is missing.
 */
export function useCanonicalUrl(options?: { keepQuery?: boolean }) {
    const canonical = usePage().props.seo?.canonical;

    if (options?.keepQuery && typeof window !== 'undefined') {
        return window.location.href;
    }

    if (canonical) {
        return canonical;
    }

    if (typeof window === 'undefined') {
        return undefined;
    }

    return `${window.location.origin}${window.location.pathname}`;
}
