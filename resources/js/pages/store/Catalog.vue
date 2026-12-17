<script setup lang="ts">
/**
 * Store listing (owner spec §18-§19): the whole catalog at
 * /tienda/catalogo and each category at /tienda/categoria/{slug}.
 * Filters live in the query string (shareable, back-button friendly) and
 * are applied server-side; results are paginated.
 */
import { Link, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Nfc, SlidersHorizontal, X } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import I18nT from '@/components/i18n/I18nT.vue';
import Pagination from '@/components/public/Pagination.vue';
import type { PaginationLink } from '@/components/public/Pagination.vue';
import SeoHead from '@/components/public/SeoHead.vue';
import ProductCard from '@/components/shared/ProductCard.vue';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { vReveal } from '@/composables/useReveal';
import { useI18n } from '@/i18n';
import { breadcrumbList, graph } from '@/lib/seo/structuredData';
import { productCardProps } from '@/lib/store';
import { catalog } from '@/routes/store';
import { show as categoryShow } from '@/routes/store/categories';
import { index as storeIndex } from '@/routes/store/products';
import type { PublicProductCard } from '@/types';

type Filters = {
    tipo: string | null;
    talla: string | null;
    nfc: boolean;
    disponibles: boolean;
    orden: string;
};

const props = defineProps<{
    category: { name: string; slug: string; description: string | null } | null;
    products: {
        data: PublicProductCard[];
        links: PaginationLink[];
        total: number;
        current_page: number;
    };
    categories: {
        name: string;
        slug: string;
        description: string | null;
        products_count: number;
    }[];
    sizes: string[];
    types: { value: string; label: string }[];
    filters: Filters;
}>();

const { t } = useI18n();

const state = reactive<Filters>({ ...props.filters });

watch(
    () => props.filters,
    (next) => Object.assign(state, next),
);

/** A filter/sort request is in flight: the grid dims instead of jumping. */
const loading = ref(false);

const baseUrl = computed(() =>
    props.category ? categoryShow(props.category.slug).url : catalog().url,
);

function apply() {
    const query: Record<string, string> = {};

    if (state.tipo) {
        query.tipo = state.tipo;
    }

    if (state.talla) {
        query.talla = state.talla;
    }

    if (state.nfc) {
        query.nfc = '1';
    }

    if (state.disponibles) {
        query.disponibles = '1';
    }

    if (state.orden && state.orden !== 'destacados') {
        query.orden = state.orden;
    }

    router.get(baseUrl.value, query, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
        only: ['products', 'filters'],
        onStart: () => (loading.value = true),
        onFinish: () => (loading.value = false),
    });
}

function set<K extends keyof Filters>(key: K, value: Filters[K]) {
    state[key] = value;
    apply();
}

function clearAll() {
    Object.assign(state, {
        tipo: null,
        talla: null,
        nfc: false,
        disponibles: false,
        orden: 'destacados',
    });
    apply();
}

const activeCount = computed(
    () =>
        Number(!!state.tipo) +
        Number(!!state.talla) +
        Number(state.nfc) +
        Number(state.disponibles),
);

// `label` is the full accessible name; `short` is the compact text shown
// inside the desktop segmented control. Values map 1:1 to the server `orden`.
const sortOptions = computed(() => [
    { value: 'destacados', label: t('Destacados'), short: t('Destacados') },
    { value: 'novedades', label: t('Novedades'), short: t('Novedades') },
    {
        value: 'precio-asc',
        label: t('Precio: menor a mayor'),
        short: t('Precio ↑'),
    },
    {
        value: 'precio-desc',
        label: t('Precio: mayor a menor'),
        short: t('Precio ↓'),
    },
]);

const typeOptions = computed<{ value: string | null; label: string }[]>(() => [
    { value: null, label: t('Todos los tipos') },
    // The retired plate line is no longer offered as a filter.
    ...props.types.filter((type) => type.value !== 'legacy_plate'),
]);

const title = computed(() => props.category?.name ?? t('Todo el catálogo'));

// Tienda › Catálogo/Categoría breadcrumb for Google.
const seoPage = usePage();
const structuredData = computed(() => {
    const url = seoPage.props.seo?.canonical ?? '';

    return graph(
        breadcrumbList(
            [
                { name: t('Tienda'), url: storeIndex().url },
                { name: title.value, url },
            ],
            url,
        ),
    );
});
const lede = computed(
    () =>
        props.category?.description ??
        t(
            'Tags de colección, Racepack, Trisuit, Chill Band y más para tu carrera.',
        ),
);
</script>

<template>
    <SeoHead :title="title" :description="lede" :json-ld="structuredData" />

    <section class="fl-container pt-8 pb-8 sm:pt-12 sm:pb-10">
        <Link
            :href="storeIndex()"
            class="inline-flex min-h-11 items-center gap-2 text-sm text-muted-foreground hover:text-foreground"
        >
            <ArrowLeft class="size-4" />
            {{ $t('Tienda') }}
        </Link>
        <div
            class="mt-4 grid grid-cols-1 items-end gap-x-8 gap-y-5 lg:grid-cols-12"
        >
            <div class="lg:col-span-7">
                <p class="fl-eyebrow flex items-center gap-3">
                    <span class="h-px w-8 bg-fl-gold" aria-hidden="true" />
                    {{ category ? $t('Colección') : $t('Catálogo completo') }}
                </p>
                <h1 class="fl-display mt-5 text-[2.6rem] sm:text-6xl">
                    {{ title }}
                </h1>
            </div>
            <p class="fl-body-lg text-muted-foreground lg:col-span-5 lg:pb-2">
                {{ lede }}
            </p>
        </div>

        <!-- Categories -->
        <nav
            class="-mx-4 mt-8 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0"
            :aria-label="$t('Categorías')"
        >
            <Link
                :href="catalog()"
                class="fl-chip"
                :class="!category ? 'fl-chip--on' : ''"
                :aria-current="!category ? 'page' : undefined"
                >{{ $t('Todo') }}</Link
            >
            <Link
                v-for="item in categories.filter((c) => c.products_count > 0)"
                :key="item.slug"
                :href="categoryShow(item.slug)"
                class="fl-chip"
                :class="category?.slug === item.slug ? 'fl-chip--on' : ''"
                :aria-current="
                    category?.slug === item.slug ? 'page' : undefined
                "
            >
                {{ item.name }}
                <span class="text-xs opacity-60">{{
                    item.products_count
                }}</span>
            </Link>
        </nav>
    </section>

    <!-- Filter bar -->
    <div
        class="sticky top-16 z-30 border-y border-border bg-background/90 backdrop-blur-md"
    >
        <div
            class="fl-container flex flex-wrap items-center gap-x-3 gap-y-2 py-3"
        >
            <p
                class="shrink-0 text-sm text-muted-foreground lg:min-w-24 lg:self-start lg:pt-2"
                aria-live="polite"
            >
                <I18nT
                    :text="
                        $tc(
                            '{number} producto|{number} productos',
                            products.total,
                        )
                    "
                >
                    <template #number>
                        <span
                            class="legacy-numeric font-semibold text-foreground"
                            >{{ products.total }}</span
                        >
                    </template>
                </I18nT>
            </p>

            <div
                class="hidden flex-1 flex-wrap items-center gap-x-3 gap-y-2 lg:flex"
            >
                <!-- Tipo (single-select chips) -->
                <div
                    v-if="!category"
                    class="flex flex-wrap items-center gap-1.5"
                    role="radiogroup"
                    :aria-label="$t('Tipo de producto')"
                >
                    <button
                        v-for="option in typeOptions"
                        :key="option.value ?? 'all'"
                        type="button"
                        role="radio"
                        class="fl-chip fl-chip--sm"
                        :class="
                            state.tipo === option.value ? 'fl-chip--on' : ''
                        "
                        :aria-checked="state.tipo === option.value"
                        @click="set('tipo', option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
                <span
                    v-if="!category"
                    class="h-6 w-px bg-border"
                    aria-hidden="true"
                />
                <div
                    v-if="sizes.length"
                    class="flex items-center gap-1"
                    role="group"
                    :aria-label="$t('Talla')"
                >
                    <button
                        v-for="size in sizes"
                        :key="size"
                        type="button"
                        class="fl-chip fl-chip--sm"
                        :class="state.talla === size ? 'fl-chip--on' : ''"
                        :aria-pressed="state.talla === size"
                        @click="
                            set('talla', state.talla === size ? null : size)
                        "
                    >
                        {{ size }}
                    </button>
                </div>
                <span class="h-6 w-px bg-border" aria-hidden="true" />
                <button
                    type="button"
                    class="fl-chip fl-chip--sm"
                    :class="state.nfc ? 'fl-chip--on' : ''"
                    :aria-pressed="state.nfc"
                    @click="set('nfc', !state.nfc)"
                >
                    <Nfc class="size-3.5" aria-hidden="true" />
                    {{ $t('Con NFC') }}
                </button>
                <button
                    type="button"
                    class="fl-chip fl-chip--sm"
                    :class="state.disponibles ? 'fl-chip--on' : ''"
                    :aria-pressed="state.disponibles"
                    @click="set('disponibles', !state.disponibles)"
                >
                    {{ $t('Disponibles') }}
                </button>
                <button
                    v-if="activeCount"
                    type="button"
                    class="inline-flex min-h-9 items-center gap-1 rounded-full px-3 text-sm text-muted-foreground transition-colors hover:text-foreground focus-visible:ring-2 focus-visible:ring-fl-gold/40 focus-visible:outline-none"
                    @click="clearAll"
                >
                    <X class="size-3.5" /> {{ $t('Limpiar') }}
                </button>
                <!-- Orden (segmented control), pinned right -->
                <div
                    class="fl-seg ml-auto"
                    role="radiogroup"
                    :aria-label="$t('Ordenar')"
                >
                    <button
                        v-for="option in sortOptions"
                        :key="option.value"
                        type="button"
                        role="radio"
                        class="fl-seg__opt"
                        :class="
                            state.orden === option.value
                                ? 'fl-seg__opt--on'
                                : ''
                        "
                        :aria-checked="state.orden === option.value"
                        :aria-label="option.label"
                        @click="set('orden', option.value)"
                    >
                        {{ option.short }}
                    </button>
                </div>
            </div>

            <!-- Mobile: filters in a sheet -->
            <Sheet>
                <SheetTrigger as-child>
                    <Button
                        variant="outline"
                        class="ml-auto h-11 rounded-full lg:hidden"
                    >
                        <SlidersHorizontal class="size-4" />
                        {{ $t('Filtrar') }}
                        <span
                            v-if="activeCount"
                            class="legacy-numeric rounded-full bg-foreground px-1.5 text-[11px] text-background"
                            >{{ activeCount }}</span
                        >
                    </Button>
                </SheetTrigger>
                <SheetContent
                    side="bottom"
                    class="max-h-[85vh] gap-0 overflow-y-auto rounded-t-hero bg-background p-0"
                >
                    <div class="mx-auto mt-3 h-1 w-10 rounded-full bg-border" />
                    <SheetTitle class="px-5 pt-4 font-serif text-2xl">{{
                        $t('Filtrar')
                    }}</SheetTitle>
                    <SheetDescription class="sr-only">{{
                        $t('Ordena y filtra los productos del catálogo.')
                    }}</SheetDescription>
                    <div class="space-y-6 px-5 py-5">
                        <div>
                            <p class="mb-2 text-sm font-medium">
                                {{ $t('Ordenar') }}
                            </p>
                            <div
                                class="flex flex-wrap gap-2"
                                role="radiogroup"
                                :aria-label="$t('Ordenar')"
                            >
                                <button
                                    v-for="option in sortOptions"
                                    :key="option.value"
                                    type="button"
                                    role="radio"
                                    class="fl-chip"
                                    :class="
                                        state.orden === option.value
                                            ? 'fl-chip--on'
                                            : ''
                                    "
                                    :aria-checked="state.orden === option.value"
                                    @click="set('orden', option.value)"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                        </div>
                        <div v-if="!category">
                            <p class="mb-2 text-sm font-medium">
                                {{ $t('Tipo') }}
                            </p>
                            <div
                                class="flex flex-wrap gap-2"
                                role="radiogroup"
                                :aria-label="$t('Tipo de producto')"
                            >
                                <button
                                    v-for="option in typeOptions"
                                    :key="option.value ?? 'all'"
                                    type="button"
                                    role="radio"
                                    class="fl-chip"
                                    :class="
                                        state.tipo === option.value
                                            ? 'fl-chip--on'
                                            : ''
                                    "
                                    :aria-checked="state.tipo === option.value"
                                    @click="set('tipo', option.value)"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                        </div>
                        <div v-if="sizes.length">
                            <p class="mb-2 text-sm font-medium">
                                {{ $t('Talla') }}
                            </p>
                            <div class="flex flex-wrap gap-2">
                                <button
                                    v-for="size in sizes"
                                    :key="size"
                                    type="button"
                                    class="fl-chip"
                                    :class="
                                        state.talla === size
                                            ? 'fl-chip--on'
                                            : ''
                                    "
                                    :aria-pressed="state.talla === size"
                                    @click="
                                        set(
                                            'talla',
                                            state.talla === size ? null : size,
                                        )
                                    "
                                >
                                    {{ size }}
                                </button>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                class="fl-chip"
                                :class="state.nfc ? 'fl-chip--on' : ''"
                                :aria-pressed="state.nfc"
                                @click="set('nfc', !state.nfc)"
                            >
                                <Nfc class="size-3.5" aria-hidden="true" />
                                {{ $t('Con NFC') }}
                            </button>
                            <button
                                type="button"
                                class="fl-chip"
                                :class="state.disponibles ? 'fl-chip--on' : ''"
                                :aria-pressed="state.disponibles"
                                @click="set('disponibles', !state.disponibles)"
                            >
                                {{ $t('Solo disponibles') }}
                            </button>
                        </div>
                    </div>
                    <div
                        class="sticky bottom-0 flex gap-3 border-t border-border bg-background px-5 py-4"
                    >
                        <Button
                            variant="outline"
                            class="h-11 flex-1 rounded-full"
                            :disabled="!activeCount"
                            @click="clearAll"
                            >{{ $t('Limpiar') }}</Button
                        >
                        <SheetClose as-child>
                            <Button class="h-11 flex-1 rounded-full">{{
                                $t('Ver {count}', { count: products.total })
                            }}</Button>
                        </SheetClose>
                    </div>
                </SheetContent>
            </Sheet>
        </div>
    </div>

    <section class="fl-container py-10 sm:py-14" :aria-busy="loading">
        <p class="sr-only" aria-live="polite">
            {{
                loading
                    ? $t('Actualizando productos…')
                    : $t('{count} productos', { count: products.total })
            }}
        </p>
        <div
            v-if="products.data.length"
            class="grid grid-cols-2 gap-x-4 gap-y-12 transition-opacity duration-300 sm:gap-x-6 lg:grid-cols-3 xl:grid-cols-4"
            :class="loading ? 'pointer-events-none opacity-50' : ''"
        >
            <ProductCard
                v-for="(product, index) in products.data"
                :key="product.uuid"
                v-reveal="{ index: index % 4 }"
                v-bind="productCardProps(product)"
                :priority="index < 4"
            />
        </div>
        <div
            v-else
            class="mx-auto max-w-lg rounded-media border border-dashed border-foreground/15 bg-card px-6 py-14 text-center"
        >
            <p class="font-serif text-2xl text-foreground">
                {{ $t('Nada con esos filtros… todavía.') }}
            </p>
            <p class="mt-2 text-sm text-muted-foreground">
                {{ $t('Prueba quitando alguno o mira todo el catálogo.') }}
            </p>
            <Button
                class="mt-6 rounded-full"
                variant="outline"
                @click="clearAll"
                >{{ $t('Quitar filtros') }}</Button
            >
        </div>

        <div class="mt-14">
            <Pagination :links="products.links" />
        </div>
    </section>
</template>

<style scoped>
.fl-chip {
    display: inline-flex;
    flex-shrink: 0;
    align-items: center;
    gap: 0.4rem;
    min-height: 2.75rem;
    border-radius: 9999px;
    border: 1px solid var(--border);
    background: var(--card);
    padding: 0 1rem;
    font-size: 0.875rem;
    font-weight: 500;
    color: var(--foreground);
    white-space: nowrap;
    transition:
        background-color 160ms ease,
        border-color 160ms ease,
        color 160ms ease;
}
.fl-chip--sm {
    min-height: 2.25rem;
    padding: 0 0.8rem;
    font-size: 0.8125rem;
}
.fl-chip:hover {
    border-color: rgb(23 23 20 / 0.35);
}
.fl-chip:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
.fl-chip--on {
    border-color: var(--foreground);
    background: var(--foreground);
    color: var(--background);
}

/* Segmented control — the compact "Orden" switch on desktop. Connected
   pills in a bordered track; the active option is the filled indicator. */
.fl-seg {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    border-radius: 9999px;
    border: 1px solid var(--border);
    background: var(--card);
    padding: 3px;
    box-shadow: var(--shadow-fl-micro);
}
.fl-seg__opt {
    display: inline-flex;
    align-items: center;
    min-height: 2.25rem;
    border-radius: 9999px;
    padding: 0 0.85rem;
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--muted-foreground);
    white-space: nowrap;
    transition:
        background-color 160ms ease,
        color 160ms ease;
}
.fl-seg__opt:hover {
    color: var(--foreground);
}
.fl-seg__opt--on {
    background: var(--foreground);
    color: var(--background);
}
.fl-seg__opt:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
</style>
