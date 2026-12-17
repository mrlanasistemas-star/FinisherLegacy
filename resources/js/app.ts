import { createInertiaApp } from '@inertiajs/vue3';
import { defineAsyncComponent } from 'vue';
import type { Component } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import { initializeI18n, installI18n } from '@/i18n';
import PublicLayout from '@/layouts/PublicLayout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import { initializeNotificationRealtime } from '@/lib/notificationRealtime';
import { initializeSubmitLoading } from '@/lib/submitLoading';

const appName = import.meta.env.VITE_APP_NAME || 'Finisher Legacy';

/**
 * Back-office surfaces keep the sidebar App Shell at full width (see
 * layouts/AppLayout.vue + config/navigation.ts). `photographer/` is the
 * photographer's own portal (/fotografo), not the public `photographers/`
 * landing.
 */
const BACK_OFFICE_PREFIXES = [
    'admin/',
    'operator/',
    'imports/',
    'ally/',
    'photographer/',
];

/*
 * Only the public shell ships in the entry chunk. The back-office shell
 * (sidebar + every admin route helper of config/navigation.ts), the auth
 * card and the settings frame are separate chunks: a store visitor never
 * downloads them. The one the FIRST page needs is loaded before mount, so
 * SSR hydration stays synchronous (an async wrapper there makes Vue skip
 * hydration and repaint); later visits get a cached async wrapper.
 */
type LazyLayout = 'app' | 'auth' | 'settings';

const layoutLoaders: Record<LazyLayout, () => Promise<{ default: Component }>> =
    {
        app: () => import('@/layouts/AppLayout.vue'),
        auth: () => import('@/layouts/AuthLayout.vue'),
        settings: () => import('@/layouts/settings/Layout.vue'),
    };
const loadedLayouts: Partial<Record<LazyLayout, Component>> = {};
const asyncLayouts: Partial<Record<LazyLayout, Component>> = {};

function lazyLayout(key: LazyLayout): Component {
    return (
        loadedLayouts[key] ??
        (asyncLayouts[key] ??= defineAsyncComponent(layoutLoaders[key]))
    );
}

function layoutKeyFor(name: string): LazyLayout | null {
    if (name.startsWith('auth/')) {
        return 'auth';
    }

    if (BACK_OFFICE_PREFIXES.some((prefix) => name.startsWith(prefix))) {
        return 'app';
    }

    return name.startsWith('settings/') ? 'settings' : null;
}

/** Component name of the page in the initial HTML (browser only). */
function initialPageComponent(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    const json = document.querySelector('script[data-page]')?.textContent ?? '';

    return /"component":"([^"]+)"/.exec(json)?.[1]?.replace(/\\\//g, '/') ?? '';
}

const initialLayout = layoutKeyFor(initialPageComponent());

// Language of this page: downloads its catalog before the app mounts (no
// flash of Spanish). Instant in Spanish — docs/renovacion/idiomas.md. The
// first page's lazy layout downloads in parallel.
// On the SSR server every lazy layout is loaded up front (once per process):
// an async wrapper there adds an async boundary that prefixes useId() ids
// (reka "v-0-15" vs "v-15" in the browser) and breaks hydration.
const preloadLayouts: LazyLayout[] =
    typeof document === 'undefined'
        ? ['app', 'auth', 'settings']
        : initialLayout
          ? [initialLayout]
          : [];

await Promise.all([
    initializeI18n(),
    ...preloadLayouts.map((key) =>
        layoutLoaders[key]().then(
            (module) => (loadedLayouts[key] = module.default),
        ),
    ),
]);

createInertiaApp({
    // `$t` / `$tc` in every template + the instance behind useI18n().
    withApp: installI18n,
    // "Nosotros | Finisher Legacy"; a title that already carries the brand
    // (Home: "Finisher Legacy — Tu esfuerzo merece una historia") is kept as is.
    title: (title) =>
        !title
            ? appName
            : title.includes(appName)
              ? title
              : `${title} | ${appName}`,
    // ONE site shell: every non-admin page, signed in or not, renders under
    // the same top navbar (PublicLayout). Only the auth screens and the back
    // office opt out. Pages may still pass `layout: []` for immersive views
    // (historia, seguimiento en vivo).
    layout: (name) => {
        const key = layoutKeyFor(name);

        if (key === 'settings') {
            return [PublicLayout, lazyLayout('settings')];
        }

        if (key) {
            return lazyLayout(key);
        }

        return PublicLayout;
    },
    // Gold bar (styled in app.css #nprogress); slow page visits also get
    // the branded NavigationLoader.
    progress: {
        color: '#C9AE8B',
        delay: 120,
        showSpinner: false,
    },
});

// Light is the only theme — clears any stale dark preference...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();

// Spinner on the button that submitted an Inertia form...
initializeSubmitLoading();

// Live notification badge/toasts (Reverb, with polling fallback)...
initializeNotificationRealtime();
