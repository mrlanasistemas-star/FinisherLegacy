<script setup lang="ts">
/**
 * "Descarga la app" sheet for the pages an NFC tap opens WITHOUT the app
 * installed (/t/{code} → activar / historia / privada / no disponible).
 * Props come from the `appBanner` shared prop (ShareAppDownloadBanner →
 * App\Support\MobileApp\AppStoreLinks): the platform is detected from the
 * User-Agent, the store URLs are set in Admin › Ajustes (or .env) and,
 * while a store URL is empty, the button points to the /app landing.
 * On Android with the app published, "Abrir en la app" uses a Chrome
 * intent URL (falls back to Google Play when the app is not installed).
 * Phones only (Android / iPhone). Dismissed for 7 days (localStorage).
 * Never blocks the page.
 */
import { usePage } from '@inertiajs/vue3';
import { ArrowUpRight, Smartphone, X } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

export type AppBannerProps = {
    platform: 'android' | 'ios' | 'other';
    store_url: string;
    published: boolean;
    play_store_url: string;
    app_store_url: string;
    android_published: boolean;
    ios_published: boolean;
    open_in_app_url: string | null;
};

const STORAGE_KEY = 'fl.appBanner.dismissedAt';
const SNOOZE_MS = 7 * 24 * 60 * 60 * 1000;

const page = usePage();
const banner = computed(
    () => (page.props.appBanner as AppBannerProps | null | undefined) ?? null,
);

const visible = ref(false);
let timer: ReturnType<typeof setTimeout> | null = null;

function snoozed(): boolean {
    try {
        const at = Number(localStorage.getItem(STORAGE_KEY) ?? 0);

        return at > 0 && Date.now() - at < SNOOZE_MS;
    } catch {
        return false;
    }
}

function dismiss() {
    visible.value = false;

    try {
        localStorage.setItem(STORAGE_KEY, String(Date.now()));
    } catch {
        // Private mode: it simply shows again next time.
    }
}

onMounted(() => {
    // Only phones tap NFC tags; on desktop the page already has its own
    // CTAs (and the site guide lives in that corner).
    if (!banner.value || banner.value.platform === 'other' || snoozed()) {
        return;
    }

    // Let the page settle first; the sheet then slides in.
    timer = setTimeout(() => (visible.value = true), 900);
});

onBeforeUnmount(() => {
    if (timer) {
        clearTimeout(timer);
    }
});

const storeName = computed(() =>
    banner.value?.platform === 'ios' ? 'App Store' : 'Google Play',
);
</script>

<template>
    <Transition
        enter-active-class="transition duration-500 ease-[cubic-bezier(0.22,1,0.36,1)]"
        enter-from-class="translate-y-6 opacity-0"
        leave-active-class="transition duration-200 ease-in"
        leave-to-class="translate-y-4 opacity-0"
    >
        <aside
            v-if="banner && visible"
            role="dialog"
            aria-labelledby="fl-app-banner-title"
            class="fixed inset-x-3 bottom-[max(0.75rem,env(safe-area-inset-bottom))] z-50 mx-auto max-w-md sm:right-5 sm:left-auto sm:mx-0 sm:w-[24rem]"
        >
            <div
                class="relative overflow-hidden rounded-2xl border border-fl-line bg-white/95 p-4 shadow-fl-overlay backdrop-blur-md"
            >
                <span
                    aria-hidden="true"
                    class="pointer-events-none absolute inset-x-0 top-0 h-0.5 bg-gradient-to-r from-transparent via-fl-gold to-transparent"
                />
                <button
                    type="button"
                    class="absolute top-2.5 right-2.5 flex size-8 items-center justify-center rounded-full text-fl-graphite-light transition hover:bg-fl-cream hover:text-fl-black focus-visible:ring-2 focus-visible:ring-fl-gold focus-visible:outline-none"
                    :aria-label="$t('Cerrar')"
                    @click="dismiss"
                >
                    <X class="size-4" />
                </button>

                <div class="flex items-start gap-3 pr-7">
                    <img
                        src="/apple-touch-icon.png"
                        alt=""
                        width="48"
                        height="48"
                        class="size-12 shrink-0 rounded-[0.9rem] border border-fl-line shadow-fl-micro"
                    />
                    <div class="min-w-0">
                        <p
                            id="fl-app-banner-title"
                            class="text-[0.95rem] leading-snug font-semibold text-fl-black"
                        >
                            {{ $t('Vive tu Tag en la app Finisher Legacy') }}
                        </p>
                        <p
                            class="mt-0.5 text-[0.8rem] leading-snug text-fl-graphite-light"
                        >
                            {{
                                banner.published
                                    ? $t(
                                          'Activa tus Tags con un toque, guarda tus recuerdos y compártelos.',
                                      )
                                    : $t(
                                          'Muy pronto en App Store y Google Play. Mientras tanto, todo funciona aquí en la web.',
                                      )
                            }}
                        </p>
                    </div>
                </div>

                <div class="mt-3.5 flex flex-col gap-2 sm:flex-row">
                    <a
                        :href="banner.store_url"
                        class="fl-btn-primary inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 text-sm"
                        :target="banner.published ? '_blank' : undefined"
                        :rel="banner.published ? 'noopener' : undefined"
                    >
                        <Smartphone class="size-4" />
                        {{
                            banner.published
                                ? $t('Descargar en {store}', {
                                      store: storeName,
                                  })
                                : $t('Conocer la app')
                        }}
                    </a>
                    <a
                        v-if="banner.open_in_app_url"
                        :href="banner.open_in_app_url"
                        class="fl-btn-secondary inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 text-sm"
                    >
                        {{ $t('Abrir en la app') }}
                        <ArrowUpRight class="size-4" />
                    </a>
                </div>
            </div>
        </aside>
    </Transition>
</template>
