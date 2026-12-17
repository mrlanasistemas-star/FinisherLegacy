<script setup lang="ts">
/**
 * Slow-navigation screen. The gold Inertia progress bar (app.ts) covers
 * every visit; when a PAGE visit (GET, new component, not a partial
 * reload / filter / prefetch) takes longer than DELAY_MS, this veil fades
 * in over the content area:
 *
 * - public shell: a skeleton shaped like the destination page (store grid,
 *   product, cart, orders / my legacy) or the branded Tag loader;
 * - back office (`variant="admin"`): the compact Tag loader only.
 *
 * It never shows for fast visits, so there is no flash.
 */
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import BrandLoader from '@/components/loading/BrandLoader.vue';
import PageSkeleton from '@/components/loading/PageSkeleton.vue';
import type { SkeletonKind } from '@/components/loading/PageSkeleton.vue';

const props = withDefaults(defineProps<{ variant?: 'public' | 'admin' }>(), {
    variant: 'public',
});

const DELAY_MS = 400;

const visible = ref(false);
const kind = ref<SkeletonKind | null>(null);
let timer = 0;
const offs: (() => void)[] = [];

function skeletonFor(path: string): SkeletonKind | null {
    if (props.variant === 'admin') {
        return null;
    }

    if (path === '/carrito') {
        return 'cart';
    }

    if (
        path === '/tienda/catalogo' ||
        path.startsWith('/tienda/categoria/') ||
        path.startsWith('/colecciones')
    ) {
        return 'grid';
    }

    if (/^\/tienda\/[^/]+$/.test(path)) {
        return 'product';
    }

    if (path.startsWith('/mis-pedidos') || path === '/mi-legacy') {
        return 'list';
    }

    return null;
}

function hide() {
    window.clearTimeout(timer);
    visible.value = false;
}

onMounted(() => {
    offs.push(
        router.on('start', (event) => {
            const visit = event.detail.visit;
            const target = new URL(String(visit.url), location.href);
            const samePage = target.pathname === location.pathname;

            if (
                visit.method !== 'get' ||
                visit.prefetch ||
                visit.only.length > 0 ||
                visit.preserveState === true ||
                samePage
            ) {
                return;
            }

            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                kind.value = skeletonFor(target.pathname);
                visible.value = true;
            }, DELAY_MS);
        }),
        router.on('finish', hide),
    );
});

onBeforeUnmount(() => {
    hide();
    offs.splice(0).forEach((off) => off());
});
</script>

<template>
    <Transition
        enter-active-class="transition-opacity duration-200 ease-out"
        enter-from-class="opacity-0"
        leave-active-class="transition-opacity duration-200 ease-in"
        leave-to-class="opacity-0"
    >
        <div
            v-if="visible"
            class="fixed inset-x-0 bottom-0 z-40 overflow-hidden backdrop-blur-[2px] motion-reduce:transition-none"
            :class="
                variant === 'admin'
                    ? 'top-0 bg-background/70'
                    : 'top-[4.25rem] bg-background'
            "
            data-testid="navigation-loader"
        >
            <PageSkeleton v-if="kind" :kind="kind" />
            <div v-else class="flex h-full items-center justify-center pb-16">
                <BrandLoader :size="variant === 'admin' ? 'sm' : 'md'" />
            </div>
            <span v-if="kind" class="sr-only" role="status">{{
                $t('Cargando…')
            }}</span>
        </div>
    </Transition>
</template>
