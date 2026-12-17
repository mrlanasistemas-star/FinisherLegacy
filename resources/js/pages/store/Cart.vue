<script setup lang="ts">
/**
 * Carrito (spec §27) — 2026-12 redesign.
 *
 * - Lines: render thumbnail, product, variant/size/colour, event / NFC /
 *   portrait / cheer badges, quantity stepper and line total.
 * - Quantity is OPTIMISTIC: the number (and the line + summary totals)
 *   change on click with a small roll animation; the PATCH is debounced
 *   and, if the server refuses (stock), the server value comes back.
 * - Remove has UNDO: the line leaves at once and a toast offers "Deshacer"
 *   for 5s; only then the DELETE is sent. Pending changes are flushed
 *   before "Pagar" and when leaving the page.
 * - Summary: subtotal, coupon, discount, shipping estimate with a
 *   free-shipping meter (ShippingRates, same as checkout) and total — a
 *   sticky card on desktop, a sticky bottom bar on phones (safe areas).
 *
 * Prices come from the server (GetCartSummary → the resolver checkout
 * charges); the optimistic numbers are unit × quantity until the server
 * answers. Endpoints: PATCH/DELETE /carrito/items/{id}, POST/DELETE
 * /carrito/coupon.
 */
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowRight,
    Check,
    Lock,
    Minus,
    Nfc,
    Plus,
    ShoppingBag,
    Store,
    Tag,
    Trash2,
    Truck,
    TriangleAlert,
    X,
} from '@lucide/vue';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import I18nT from '@/components/i18n/I18nT.vue';
import Money from '@/components/shared/Money.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useI18n } from '@/i18n';
import { renderSrcset } from '@/lib/store';
import { index as collectionsIndex } from '@/routes/collections';

type CartItem = {
    id: number;
    quantity: number;
    product_name: string;
    product_slug: string | null;
    variant_name: string;
    size: string | null;
    color: string | null;
    unit_price_minor: number | null;
    line_total_minor: number | null;
    currency: string;
    price_available: boolean;
    image_url: string | null;
    in_stock: boolean;
    low_stock: boolean;
    max_quantity: number | null;
    event_edition_name: string | null;
    connected: boolean;
    product_type: string | null;
    /** Saved Portarretrato design this line prints (StoryPrintController). */
    portrait_design?: {
        uuid: string | null;
        title: string | null;
        template_label: string;
        thumb_url: string | null;
    } | null;
    /** Tarjeta de ánimo NFC: the cheer link this card will open (CheerCards). */
    cheer_link?: { uuid: string; title: string } | null;
};

const props = defineProps<{
    items: CartItem[];
    currency: string;
    subtotal_minor: number;
    discount_minor: number;
    total_minor: number;
    coupon: { code: string; name: string } | null;
    shipping?: {
        base_fee_minor: number;
        fee_minor: number;
        free_over_minor: number | null;
    };
}>();

const { t } = useI18n();

/* ---------------------------------------------------------------- *
 * Optimistic quantities                                             *
 * ---------------------------------------------------------------- */
const QTY_DEBOUNCE_MS = 380;
const localQty = reactive<Record<number, number>>({});
const qtyDirection = reactive<Record<number, 'up' | 'down'>>({});
const qtyTimers = new Map<number, number>();
const syncing = ref(0);

function qtyOf(item: CartItem): number {
    return localQty[item.id] ?? item.quantity;
}

function maxFor(item: CartItem) {
    return Math.max(1, item.max_quantity ?? 20);
}

function lineTotal(item: CartItem): number | null {
    if (!item.price_available) {
        return null;
    }

    return item.unit_price_minor !== null
        ? item.unit_price_minor * qtyOf(item)
        : item.line_total_minor;
}

function changeQuantity(item: CartItem, delta: number) {
    const next = qtyOf(item) + delta;

    if (next < 1 || next > maxFor(item)) {
        return;
    }

    qtyDirection[item.id] = delta > 0 ? 'up' : 'down';
    localQty[item.id] = next;

    window.clearTimeout(qtyTimers.get(item.id));
    qtyTimers.set(
        item.id,
        window.setTimeout(() => syncQuantity(item.id), QTY_DEBOUNCE_MS),
    );
}

function syncQuantity(id: number) {
    qtyTimers.delete(id);
    const quantity = localQty[id];

    if (quantity === undefined) {
        return;
    }

    syncing.value++;
    router.patch(
        `/carrito/items/${id}`,
        { quantity },
        {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                syncing.value--;

                // A newer click is still waiting: keep the optimistic value.
                if (localQty[id] === quantity && !qtyTimers.has(id)) {
                    delete localQty[id];
                }
            },
        },
    );
}

/* ---------------------------------------------------------------- *
 * Remove with undo                                                  *
 * ---------------------------------------------------------------- */
const UNDO_MS = 5000;
const pendingRemoval = ref<number[]>([]);
const inFlight = new Map<number, Promise<void>>();

const visibleItems = computed(() =>
    props.items.filter((item) => !pendingRemoval.value.includes(item.id)),
);

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Plain request (no page swap): used for deferred deletes and flushes. */
function send(
    method: 'DELETE' | 'PATCH',
    url: string,
    body?: Record<string, unknown>,
): Promise<void> {
    return fetch(url, {
        method,
        credentials: 'same-origin',
        redirect: 'manual',
        keepalive: true,
        headers: {
            Accept: 'text/html, application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: body ? JSON.stringify(body) : undefined,
    }).then(
        () => undefined,
        () => undefined,
    );
}

/** Undo toasts still on screen (dismissed when the page unmounts). */
const undoToasts = new Set<string | number>();
let disposed = false;

function commitRemoval(id: number) {
    if (disposed || !pendingRemoval.value.includes(id) || inFlight.has(id)) {
        return;
    }

    const request = send('DELETE', `/carrito/items/${id}`).then(() => {
        inFlight.delete(id);
        router.reload({
            onFinish: () => {
                pendingRemoval.value = pendingRemoval.value.filter(
                    (pending) => pending !== id,
                );
            },
        });
    });
    inFlight.set(id, request);
}

function removeItem(item: CartItem) {
    window.clearTimeout(qtyTimers.get(item.id));
    qtyTimers.delete(item.id);
    pendingRemoval.value = [...pendingRemoval.value, item.id];

    const toastId = toast(
        t('Quitaste {product}', { product: item.product_name }),
        {
            duration: UNDO_MS,
            // Phones: keep the sticky "Pagar" bar visible.
            position: window.matchMedia('(min-width: 1024px)').matches
                ? undefined
                : 'top-center',
            action: {
                label: t('Deshacer'),
                onClick: () => {
                    pendingRemoval.value = pendingRemoval.value.filter(
                        (id) => id !== item.id,
                    );
                },
            },
            onAutoClose: () => commitRemoval(item.id),
            onDismiss: () => commitRemoval(item.id),
        },
    );
    undoToasts.add(toastId);
}

/** Sends every pending quantity/removal right away (before paying/leaving). */
function flushPending(): Promise<unknown> {
    const requests: Promise<unknown>[] = [...inFlight.values()];

    qtyTimers.forEach((timer, id) => {
        window.clearTimeout(timer);

        if (localQty[id] !== undefined) {
            requests.push(
                send('PATCH', `/carrito/items/${id}`, {
                    quantity: localQty[id],
                }),
            );
        }
    });
    qtyTimers.clear();

    pendingRemoval.value
        .filter((id) => !inFlight.has(id))
        .forEach((id) => requests.push(send('DELETE', `/carrito/items/${id}`)));

    return Promise.all(requests);
}

const paying = ref(false);

async function goToCheckout() {
    if (paying.value) {
        return;
    }

    paying.value = true;
    await flushPending();
    pendingRemoval.value = [];
    router.visit('/checkout', { onFinish: () => (paying.value = false) });
}

onBeforeUnmount(() => {
    if (!paying.value) {
        void flushPending();
    }

    // Already flushed: the undo toasts must not act on another page.
    disposed = true;
    undoToasts.forEach((id) => toast.dismiss(id));
});

// Fresh server data: drop optimistic values that the server now matches.
watch(
    () => props.items,
    (items) => {
        items.forEach((item) => {
            if (
                localQty[item.id] === item.quantity &&
                !qtyTimers.has(item.id)
            ) {
                delete localQty[item.id];
            }
        });
    },
);

/* ---------------------------------------------------------------- *
 * Summary (optimistic)                                              *
 * ---------------------------------------------------------------- */
const delta = computed(() =>
    props.items.reduce((sum, item) => {
        const server = item.line_total_minor ?? 0;

        if (pendingRemoval.value.includes(item.id)) {
            return sum - server;
        }

        const local = lineTotal(item);

        return local === null ? sum : sum + (local - server);
    }, 0),
);

const subtotal = computed(() =>
    Math.max(0, props.subtotal_minor + delta.value),
);
const total = computed(() => Math.max(0, props.total_minor + delta.value));
const updating = computed(
    () => syncing.value > 0 || qtyTimers.size > 0 || inFlight.size > 0,
);

const blocked = computed(() =>
    visibleItems.value.some((item) => !item.price_available || !item.in_stock),
);
const unitCount = computed(() =>
    visibleItems.value.reduce((sum, item) => sum + qtyOf(item), 0),
);

/** Home-delivery estimate and free-shipping meter. */
const shippingInfo = computed(() => {
    const base = props.shipping?.base_fee_minor ?? 0;
    const freeOver = props.shipping?.free_over_minor ?? null;
    const net = Math.max(0, subtotal.value - props.discount_minor);

    if (base === 0) {
        return { fee: 0, freeOver: null, remaining: 0, progress: 1 };
    }

    if (freeOver === null) {
        return { fee: base, freeOver: null, remaining: 0, progress: 0 };
    }

    const remaining = Math.max(0, freeOver - net);

    return {
        fee: remaining === 0 ? 0 : base,
        freeOver,
        remaining,
        progress: freeOver > 0 ? Math.min(1, net / freeOver) : 1,
    };
});

/* ---------------------------------------------------------------- *
 * Coupon                                                            *
 * ---------------------------------------------------------------- */
const couponForm = useForm({ code: '' });

function applyCoupon() {
    couponForm.post('/carrito/coupon', {
        preserveScroll: true,
        onSuccess: () => couponForm.reset(),
    });
}

const removingCoupon = ref(false);

function removeCoupon() {
    removingCoupon.value = true;
    router.delete('/carrito/coupon', {
        preserveScroll: true,
        onFinish: () => (removingCoupon.value = false),
    });
}

const details = (item: CartItem) =>
    [
        item.size ? t('Talla {size}', { size: item.size }) : null,
        item.color,
        !item.size && !item.color && item.variant_name !== item.product_name
            ? item.variant_name
            : null,
    ].filter(Boolean) as string[];

const steps = computed(() => [t('Carrito'), t('Pago'), t('Confirmación')]);
</script>

<template>
    <Head :title="$t('Tu carrito')" />

    <div
        class="min-h-screen bg-background"
        :class="
            visibleItems.length
                ? 'pb-[calc(6.5rem+env(safe-area-inset-bottom))] lg:pb-0'
                : ''
        "
    >
        <div class="fl-container py-8 md:py-14">
            <!-- Header + checkout steps -->
            <header
                class="mb-8 flex flex-col gap-5 md:mb-10 md:flex-row md:items-end md:justify-between"
            >
                <div>
                    <p class="fl-eyebrow">{{ $t('Tienda') }}</p>
                    <h1 class="fl-display mt-2 text-3xl md:text-4xl">
                        {{ $t('Tu carrito') }}
                    </h1>
                    <p
                        v-if="visibleItems.length"
                        class="mt-2 text-sm text-muted-foreground"
                    >
                        {{ $tc('{count} pieza|{count} piezas', unitCount) }}
                    </p>
                </div>
                <ol
                    v-if="items.length"
                    class="flex items-center gap-2 text-xs font-medium text-muted-foreground"
                    :aria-label="$t('Pasos de compra')"
                >
                    <li
                        v-for="(step, index) in steps"
                        :key="step"
                        class="flex items-center gap-2"
                    >
                        <span
                            class="flex size-6 items-center justify-center rounded-full text-[11px] font-semibold"
                            :class="
                                index === 0
                                    ? 'bg-fl-black text-white'
                                    : 'border border-border bg-card'
                            "
                            :aria-current="index === 0 ? 'step' : undefined"
                            >{{ index + 1 }}</span
                        >
                        <span :class="index === 0 ? 'text-foreground' : ''">{{
                            step
                        }}</span>
                        <span
                            v-if="index < steps.length - 1"
                            class="h-px w-5 bg-border sm:w-8"
                            aria-hidden="true"
                        />
                    </li>
                </ol>
            </header>

            <div
                v-if="visibleItems.length"
                class="grid grid-cols-[minmax(0,1fr)] gap-8 lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-12"
            >
                <!-- Lines -->
                <TransitionGroup
                    tag="ul"
                    name="fl-cart"
                    class="relative space-y-3"
                    :aria-label="$t('Productos en tu carrito')"
                >
                    <li
                        v-for="item in visibleItems"
                        :key="item.id"
                        class="fl-cart-line relative flex gap-3 rounded-card border border-border bg-card p-3 shadow-fl-micro sm:gap-6 sm:p-4"
                    >
                        <component
                            :is="item.product_slug ? Link : 'div'"
                            :href="
                                item.product_slug
                                    ? `/tienda/${item.product_slug}`
                                    : undefined
                            "
                            class="fl-zoom aspect-[4/5] w-20 shrink-0 overflow-hidden rounded-control bg-fl-cream sm:w-32"
                            :aria-label="item.product_name"
                        >
                            <img
                                v-if="item.image_url"
                                :src="item.image_url"
                                :srcset="renderSrcset(item.image_url)"
                                sizes="128px"
                                width="128"
                                height="160"
                                :alt="item.product_name"
                                loading="lazy"
                                decoding="async"
                                class="size-full object-cover"
                            />
                            <div
                                v-else
                                class="flex size-full items-center justify-center text-muted-foreground/60"
                            >
                                <ShoppingBag class="size-7" />
                            </div>
                        </component>

                        <div class="flex min-w-0 flex-1 flex-col">
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <component
                                        :is="item.product_slug ? Link : 'p'"
                                        :href="
                                            item.product_slug
                                                ? `/tienda/${item.product_slug}`
                                                : undefined
                                        "
                                        class="line-clamp-2 leading-snug font-semibold text-foreground hover:underline"
                                    >
                                        {{ item.product_name }}
                                    </component>
                                    <p
                                        v-if="details(item).length"
                                        class="mt-0.5 text-sm text-muted-foreground"
                                    >
                                        {{ details(item).join(' · ') }}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    class="-mt-1 -mr-1 flex size-10 shrink-0 items-center justify-center rounded-full text-muted-foreground transition hover:bg-red-50 hover:text-red-700"
                                    :aria-label="
                                        $t('Quitar {product}', {
                                            product: item.product_name,
                                        })
                                    "
                                    @click="removeItem(item)"
                                >
                                    <Trash2 class="size-4" />
                                </button>
                            </div>

                            <div
                                v-if="
                                    item.event_edition_name ||
                                    item.connected ||
                                    item.cheer_link ||
                                    item.portrait_design ||
                                    (item.low_stock && item.in_stock)
                                "
                                class="mt-2 flex flex-wrap gap-1.5"
                            >
                                <span
                                    v-if="item.event_edition_name"
                                    class="rounded-full bg-fl-cream px-2.5 py-0.5 text-xs font-medium text-fl-gold-ink"
                                    >{{
                                        $t('Para {event}', {
                                            event: item.event_edition_name,
                                        })
                                    }}</span
                                >
                                <span
                                    v-if="item.connected"
                                    class="inline-flex items-center gap-1 rounded-full border border-border px-2.5 py-0.5 text-xs font-medium"
                                    ><Nfc class="size-3" />
                                    {{ $t('Se guarda en Mi equipo') }}</span
                                >
                                <span
                                    v-if="item.cheer_link"
                                    class="inline-flex items-center gap-1 rounded-full border border-fl-gold/40 bg-fl-cream px-2.5 py-0.5 text-xs font-medium text-fl-gold-ink"
                                    ><Nfc class="size-3" />
                                    {{
                                        $t('Abre «{title}»', {
                                            title: item.cheer_link.title,
                                        })
                                    }}</span
                                >
                                <span
                                    v-if="item.portrait_design"
                                    class="inline-flex items-center gap-1.5 rounded-full border border-fl-gold/40 bg-fl-cream px-2.5 py-0.5 text-xs font-medium text-fl-gold-ink"
                                    ><img
                                        v-if="item.portrait_design.thumb_url"
                                        :src="item.portrait_design.thumb_url"
                                        alt=""
                                        class="size-4 rounded-sm object-cover"
                                    />{{
                                        $t('Tu diseño: {template}', {
                                            template:
                                                item.portrait_design.title ||
                                                item.portrait_design
                                                    .template_label,
                                        })
                                    }}</span
                                >
                                <span
                                    v-if="item.low_stock && item.in_stock"
                                    class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-medium text-amber-800"
                                    >{{ $t('Últimas piezas') }}</span
                                >
                            </div>

                            <p
                                v-if="!item.price_available"
                                class="mt-2 flex items-center gap-1 text-xs text-amber-800"
                            >
                                <TriangleAlert class="size-3.5 shrink-0" />
                                {{
                                    $t(
                                        'Este precio ya no está disponible — quítalo para continuar.',
                                    )
                                }}
                            </p>
                            <p
                                v-else-if="!item.in_stock"
                                class="mt-2 flex items-center gap-1 text-xs text-red-700"
                            >
                                <TriangleAlert class="size-3.5 shrink-0" />
                                {{ $t('Se agotó — quítalo para continuar.') }}
                            </p>

                            <div
                                class="mt-auto flex flex-wrap items-end justify-between gap-x-2 gap-y-1 pt-3"
                            >
                                <div
                                    class="inline-flex items-center rounded-full border border-border bg-background"
                                    role="group"
                                    :aria-label="
                                        $t('Cantidad de {product}', {
                                            product: item.product_name,
                                        })
                                    "
                                >
                                    <button
                                        type="button"
                                        class="fl-press flex size-9 items-center justify-center rounded-full text-muted-foreground transition hover:text-foreground disabled:opacity-30 sm:size-11"
                                        :disabled="qtyOf(item) <= 1"
                                        :aria-label="$t('Quitar uno')"
                                        @click="changeQuantity(item, -1)"
                                    >
                                        <Minus class="size-4" />
                                    </button>
                                    <span
                                        class="relative flex h-6 w-7 items-center justify-center overflow-hidden"
                                        aria-live="polite"
                                    >
                                        <Transition
                                            :name="
                                                qtyDirection[item.id] === 'down'
                                                    ? 'fl-qty-down'
                                                    : 'fl-qty-up'
                                            "
                                        >
                                            <span
                                                :key="qtyOf(item)"
                                                class="legacy-numeric absolute text-sm font-semibold"
                                                >{{ qtyOf(item) }}</span
                                            >
                                        </Transition>
                                    </span>
                                    <button
                                        type="button"
                                        class="fl-press flex size-9 items-center justify-center rounded-full text-muted-foreground transition hover:text-foreground disabled:opacity-30 sm:size-11"
                                        :disabled="qtyOf(item) >= maxFor(item)"
                                        :aria-label="
                                            qtyOf(item) >= maxFor(item)
                                                ? $t(
                                                      'No hay más piezas disponibles',
                                                  )
                                                : $t('Agregar uno')
                                        "
                                        @click="changeQuantity(item, 1)"
                                    >
                                        <Plus class="size-4" />
                                    </button>
                                </div>
                                <div class="ml-auto text-right">
                                    <p
                                        v-if="
                                            item.price_available &&
                                            qtyOf(item) > 1
                                        "
                                        class="text-xs text-muted-foreground"
                                    >
                                        <I18nT :text="$t('{price} c/u')"
                                            ><template #price
                                                ><Money
                                                    :minor="
                                                        item.unit_price_minor as number
                                                    "
                                                    :currency="item.currency"
                                            /></template>
                                        </I18nT>
                                    </p>
                                    <p
                                        class="legacy-numeric text-[15px] font-semibold whitespace-nowrap sm:text-lg"
                                    >
                                        <Money
                                            v-if="lineTotal(item) !== null"
                                            :minor="lineTotal(item) as number"
                                            :currency="item.currency"
                                        />
                                        <span
                                            v-else
                                            class="text-muted-foreground"
                                            >—</span
                                        >
                                    </p>
                                </div>
                            </div>
                        </div>
                    </li>
                </TransitionGroup>

                <!-- Summary -->
                <aside class="lg:sticky lg:top-24 lg:self-start">
                    <div
                        class="fl-card space-y-5 p-5 sm:p-6"
                        :aria-busy="updating"
                    >
                        <div class="flex items-center justify-between">
                            <h2 class="font-serif text-xl font-semibold">
                                {{ $t('Resumen') }}
                            </h2>
                            <Transition
                                enter-active-class="transition-opacity duration-200"
                                enter-from-class="opacity-0"
                                leave-active-class="transition-opacity duration-200"
                                leave-to-class="opacity-0"
                            >
                                <span
                                    v-if="updating"
                                    class="inline-flex items-center gap-1.5 text-xs text-muted-foreground"
                                >
                                    <span
                                        class="size-1.5 animate-pulse rounded-full bg-fl-gold"
                                        aria-hidden="true"
                                    />
                                    {{ $t('Actualizando…') }}
                                </span>
                            </Transition>
                        </div>

                        <!-- Coupon -->
                        <div
                            v-if="coupon"
                            class="flex items-center justify-between rounded-control border border-fl-gold/40 bg-fl-cream px-3 py-2 text-sm"
                        >
                            <span
                                class="flex min-w-0 items-center gap-1.5 font-medium text-fl-gold-ink"
                            >
                                <Tag class="size-3.5 shrink-0" />
                                <span class="truncate">{{ coupon.code }}</span>
                            </span>
                            <button
                                type="button"
                                class="flex size-9 items-center justify-center rounded-full text-muted-foreground hover:text-foreground disabled:opacity-40"
                                :aria-label="$t('Quitar cupón')"
                                :disabled="removingCoupon"
                                @click="removeCoupon"
                            >
                                <X class="size-4" />
                            </button>
                        </div>
                        <form
                            v-else
                            class="flex gap-2"
                            @submit.prevent="applyCoupon"
                        >
                            <Input
                                v-model="couponForm.code"
                                :placeholder="$t('Código de descuento')"
                                :aria-label="$t('Código de descuento')"
                                autocomplete="off"
                                class="h-11 uppercase placeholder:normal-case"
                            />
                            <Button
                                type="submit"
                                variant="outline"
                                class="h-11 rounded-full px-5"
                                :loading="couponForm.processing"
                                :disabled="
                                    couponForm.processing || !couponForm.code
                                "
                            >
                                {{ $t('Aplicar') }}
                            </Button>
                        </form>
                        <p
                            v-if="couponForm.errors.code"
                            class="-mt-3 text-xs text-red-700"
                        >
                            {{ couponForm.errors.code }}
                        </p>

                        <!-- Free-shipping meter -->
                        <div
                            v-if="shippingInfo.freeOver !== null"
                            class="rounded-control bg-fl-paper p-3"
                        >
                            <p
                                class="flex items-center gap-2 text-xs font-medium"
                                :class="
                                    shippingInfo.remaining === 0
                                        ? 'text-emerald-700'
                                        : 'text-foreground'
                                "
                            >
                                <Check
                                    v-if="shippingInfo.remaining === 0"
                                    class="size-3.5"
                                />
                                <Truck
                                    v-else
                                    class="size-3.5 text-fl-gold-ink"
                                />
                                <template v-if="shippingInfo.remaining === 0">{{
                                    $t('Tu envío a domicilio es gratis')
                                }}</template>
                                <I18nT
                                    v-else
                                    :text="
                                        $t(
                                            'Te faltan {amount} para envío gratis',
                                        )
                                    "
                                    ><template #amount
                                        ><Money
                                            :minor="shippingInfo.remaining"
                                            :currency="currency"
                                            class="font-semibold" /></template
                                ></I18nT>
                            </p>
                            <div
                                class="mt-2 h-1.5 overflow-hidden rounded-full bg-fl-line"
                                role="progressbar"
                                :aria-valuenow="
                                    Math.round(shippingInfo.progress * 100)
                                "
                                aria-valuemin="0"
                                aria-valuemax="100"
                                :aria-label="$t('Avance hacia el envío gratis')"
                            >
                                <div
                                    class="h-full origin-left rounded-full bg-gradient-to-r from-fl-gold-dim via-fl-gold to-fl-gold-soft transition-transform duration-500 ease-legacy"
                                    :style="{
                                        transform: `scaleX(${shippingInfo.progress})`,
                                    }"
                                />
                            </div>
                        </div>

                        <dl class="space-y-2.5 text-sm">
                            <div
                                class="flex justify-between text-muted-foreground"
                            >
                                <dt>{{ $t('Subtotal') }}</dt>
                                <dd class="legacy-numeric">
                                    <Money
                                        :minor="subtotal"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <div
                                v-if="discount_minor > 0"
                                class="flex justify-between text-emerald-700"
                            >
                                <dt>{{ $t('Descuento') }}</dt>
                                <dd class="legacy-numeric">
                                    −<Money
                                        :minor="discount_minor"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <div
                                class="flex items-start justify-between gap-4 text-muted-foreground"
                            >
                                <dt>
                                    {{ $t('Envío a domicilio') }}
                                    <span
                                        class="mt-0.5 flex items-center gap-1 text-xs"
                                        ><Store class="size-3" />{{
                                            $t('o recoge sin costo')
                                        }}</span
                                    >
                                </dt>
                                <dd class="legacy-numeric text-right">
                                    <span
                                        v-if="shippingInfo.fee === 0"
                                        class="font-medium text-emerald-700"
                                        >{{ $t('Gratis') }}</span
                                    >
                                    <Money
                                        v-else
                                        :minor="shippingInfo.fee"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <div
                                class="flex items-baseline justify-between border-t border-border pt-3 text-base font-semibold"
                            >
                                <dt>{{ $t('Total') }}</dt>
                                <dd class="legacy-numeric text-2xl">
                                    <Money
                                        :minor="total"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <p class="text-right text-xs text-muted-foreground">
                                {{
                                    $t(
                                        'Eliges entrega y pagas en el siguiente paso.',
                                    )
                                }}
                            </p>
                        </dl>

                        <Button
                            v-if="blocked"
                            disabled
                            class="h-12 w-full rounded-full"
                        >
                            {{ $t('Quita los productos no disponibles') }}
                        </Button>
                        <Button
                            v-else
                            class="fl-btn-primary h-12 w-full rounded-full text-base"
                            :loading="paying"
                            @click="goToCheckout"
                        >
                            <Lock class="size-4" />
                            {{ $t('Pagar') }}
                            <ArrowRight class="size-4" />
                        </Button>
                        <p
                            class="flex items-center justify-center gap-1.5 text-center text-xs text-muted-foreground"
                        >
                            <Lock class="size-3 shrink-0" />
                            {{
                                $t(
                                    'Pago seguro con tarjeta. Tus datos no pasan por nuestros servidores.',
                                )
                            }}
                        </p>
                    </div>
                    <Link
                        href="/tienda"
                        class="mt-4 inline-flex min-h-11 items-center text-sm font-medium text-muted-foreground hover:text-foreground"
                        >← {{ $t('Seguir comprando') }}</Link
                    >
                </aside>
            </div>

            <!-- Empty -->
            <div
                v-else
                class="fl-page-enter relative mx-auto mt-2 flex max-w-2xl flex-col items-center overflow-hidden rounded-hero border border-border bg-card px-6 py-12 text-center shadow-fl-micro sm:py-16"
            >
                <div
                    class="pointer-events-none absolute inset-x-0 top-0 h-56 bg-[radial-gradient(60%_100%_at_50%_0%,color-mix(in_srgb,var(--fl-gold)_16%,transparent),transparent_75%)]"
                    aria-hidden="true"
                />
                <!-- Illustration: shopping bag with the Finisher Legacy Tag hanging from it -->
                <svg
                    class="fl-empty-art relative h-40 w-40"
                    viewBox="0 0 160 160"
                    fill="none"
                    aria-hidden="true"
                >
                    <ellipse
                        cx="80"
                        cy="146"
                        rx="46"
                        ry="6"
                        fill="#0b0b0c"
                        opacity=".07"
                    />
                    <path
                        d="M36 56 h88 l-6 82 a8 8 0 0 1 -8 7 H50 a8 8 0 0 1 -8 -7 Z"
                        fill="#fff"
                        stroke="#e7e3da"
                        stroke-width="2"
                    />
                    <path
                        d="M60 62 V48 a20 20 0 0 1 40 0 v14"
                        stroke="#8c7454"
                        stroke-width="3"
                        stroke-linecap="round"
                    />
                    <path d="M48 92 h64" stroke="#f3ede3" stroke-width="10" />
                    <g class="fl-empty-tag">
                        <path
                            d="M100 62 v14"
                            stroke="#c9ae8b"
                            stroke-width="2"
                        />
                        <path
                            d="M93 76 h14 l4 4 v26 l-4 4 h-14 l-4 -4 v-26 Z"
                            fill="#121211"
                        />
                        <path
                            d="M89 100 l22 -6 v2 l-22 6 Z"
                            fill="#c9ae8b"
                            opacity=".8"
                        />
                        <path
                            d="M97 84 a3 3 0 0 1 0 5 M100 82 a6 6 0 0 1 0 9"
                            stroke="#e6d1b5"
                            stroke-width="1.4"
                            stroke-linecap="round"
                        />
                    </g>
                </svg>
                <p class="relative mt-4 font-serif text-3xl">
                    {{ $t('Tu carrito está vacío.') }}
                </p>
                <p
                    class="relative mt-3 max-w-sm text-[15px] leading-relaxed text-muted-foreground"
                >
                    {{
                        $t(
                            'Empieza por el Finisher Legacy Tag de tu carrera, o por el equipo que te acompaña en cada kilómetro.',
                        )
                    }}
                </p>
                <div
                    class="relative mt-8 flex w-full flex-col items-center gap-3 sm:w-auto sm:flex-row"
                >
                    <Link
                        :href="collectionsIndex()"
                        class="fl-btn-primary w-full sm:w-auto"
                        >{{ $t('Explorar colecciones') }}
                        <ArrowRight class="size-4"
                    /></Link>
                    <Link
                        href="/tienda"
                        class="fl-btn-secondary w-full sm:w-auto"
                        >{{ $t('Ver la tienda') }}</Link
                    >
                </div>
            </div>
        </div>

        <!-- Phone: sticky total + CTA (above the home indicator) -->
        <Transition
            enter-active-class="transition duration-300 ease-legacy"
            enter-from-class="translate-y-full"
            leave-active-class="transition duration-200"
            leave-to-class="translate-y-full"
        >
            <div
                v-if="visibleItems.length"
                class="fixed inset-x-0 bottom-0 z-30 border-t border-border bg-card/95 px-4 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] shadow-[0_-12px_32px_-24px_rgb(11_11_12/0.4)] backdrop-blur lg:hidden"
            >
                <div class="mx-auto flex max-w-xl items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <p class="text-xs text-muted-foreground">
                            {{ $t('Total') }} ·
                            {{ $tc('{count} pieza|{count} piezas', unitCount) }}
                        </p>
                        <p class="legacy-numeric text-lg font-semibold">
                            <Money :minor="total" :currency="currency" />
                        </p>
                    </div>
                    <Button
                        v-if="!blocked"
                        class="fl-btn-primary h-12 min-w-36 rounded-full px-6"
                        :loading="paying"
                        @click="goToCheckout"
                    >
                        <Lock class="size-4" />
                        {{ $t('Pagar') }}
                    </Button>
                    <Button
                        v-else
                        disabled
                        class="h-12 rounded-full px-4 text-xs"
                    >
                        {{ $t('Revisa tu carrito') }}
                    </Button>
                </div>
            </div>
        </Transition>
    </div>
</template>

<style scoped>
.fl-cart-move,
.fl-cart-enter-active,
.fl-cart-leave-active {
    transition:
        transform 420ms var(--legacy-ease),
        opacity 300ms ease;
}
.fl-cart-enter-from {
    opacity: 0;
    transform: translateY(10px);
}
.fl-cart-leave-active {
    position: absolute;
    inset-inline: 0;
}
.fl-cart-leave-to {
    opacity: 0;
    transform: translateX(-28px) scale(0.98);
}

.fl-qty-up-enter-active,
.fl-qty-up-leave-active,
.fl-qty-down-enter-active,
.fl-qty-down-leave-active {
    transition:
        transform 220ms var(--legacy-ease),
        opacity 180ms ease;
}
.fl-qty-up-enter-from,
.fl-qty-down-leave-to {
    opacity: 0;
    transform: translateY(70%);
}
.fl-qty-up-leave-to,
.fl-qty-down-enter-from {
    opacity: 0;
    transform: translateY(-70%);
}

.fl-empty-tag {
    transform-origin: 100px 62px;
    animation: fl-empty-swing 3.6s ease-in-out infinite;
}
@keyframes fl-empty-swing {
    0%,
    100% {
        transform: rotate(-6deg);
    }
    50% {
        transform: rotate(6deg);
    }
}

@media (prefers-reduced-motion: reduce) {
    .fl-cart-move,
    .fl-cart-enter-active,
    .fl-cart-leave-active,
    .fl-qty-up-enter-active,
    .fl-qty-up-leave-active,
    .fl-qty-down-enter-active,
    .fl-qty-down-leave-active {
        transition: none;
    }
    .fl-empty-tag {
        animation: none;
    }
}
</style>
