<script setup lang="ts">
/**
 * Where Stripe's return_url and OpenPay's 3D Secure redirect land (and
 * where checkout goes after a successful card payment). It shows ONLY the
 * server's state — never what the redirect claims — and polls `estado`
 * (which re-reads the Stripe/OpenPay attempt server-side) while it settles:
 * procesando → confirmado, or error with a retry. Realtime
 * (`order.updated` on the user's private channel) refreshes it sooner when
 * available; polling is the fallback.
 */
import { Head, Link, usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, Clock, Nfc, ShoppingBag } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import OrderInvoiceLinks from '@/components/commerce/OrderInvoiceLinks.vue';
import type { OrderInvoiceState } from '@/components/commerce/OrderInvoiceLinks.vue';
import Money from '@/components/shared/Money.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { AppCheckoutContext, CheckoutOrderState } from '@/lib/commerce';
import { getJson } from '@/lib/commerce';
import { getEcho } from '@/lib/echo';

type Line = {
    id: number;
    quantity: number;
    product_name: string;
    size: string | null;
    color: string | null;
    line_total_minor: number | null;
    image_url: string | null;
    connected: boolean;
};

const props = defineProps<{
    order: CheckoutOrderState;
    items: Line[];
    currency: string;
    total_minor: number;
    delivery: { method: 'pickup' | 'shipping' } | null;
    /** Comprobante (Stripe) + factura (CFDI) state. */
    invoice?: OrderInvoiceState | null;
    /** Set when rendered inside the mobile app (store/AppCheckoutConfirmation). */
    app?: AppCheckoutContext | null;
}>();

const retryHref = computed(
    () => props.app?.urls.retry ?? `/checkout/${props.order.uuid}`,
);

// In the app, a confirmed payment closes the in-app browser by itself
// (the app then re-reads the order from the API — never from this link).
let returnTimer: ReturnType<typeof setTimeout> | null = null;

function backToApp() {
    if (props.app) {
        window.location.assign(props.app.return_url);
    }
}

const state = ref<CheckoutOrderState>(props.order);
const attempts = ref(0);
const MAX_ATTEMPTS = 24; // ~1 minute at 2.5 s
let timer: ReturnType<typeof setTimeout> | null = null;

const view = computed<'confirmed' | 'processing' | 'waiting' | 'error'>(() => {
    switch (state.value.payment_state) {
        case 'paid':
            return 'confirmed';
        case 'failed':
        case 'cancelled':
        case 'refunded':
            return 'error';
        default:
            return attempts.value >= MAX_ATTEMPTS ? 'waiting' : 'processing';
    }
});

async function refresh() {
    try {
        const { data } = await getJson<{ data: CheckoutOrderState }>(
            props.app?.urls.status ?? `/checkout/${props.order.uuid}/estado`,
        );
        state.value = data;
        scheduleReturn();
    } catch {
        // Keep the last known state; the next tick retries.
    }
}

function scheduleReturn() {
    if (props.app && view.value === 'confirmed' && returnTimer === null) {
        returnTimer = setTimeout(backToApp, 1800);
    }
}

function schedule() {
    if (view.value !== 'processing') {
        return;
    }

    timer = setTimeout(async () => {
        attempts.value += 1;
        await refresh();
        schedule();
    }, 2500);
}

const page = usePage();
const channelName = computed(() => {
    const id = (page.props.auth as { user?: { id?: number } } | undefined)?.user
        ?.id;

    return id ? `App.Models.User.${id}` : null;
});

onMounted(() => {
    schedule();
    scheduleReturn();

    const echo = getEcho();

    if (echo && channelName.value) {
        echo.private(channelName.value).listen(
            '.order.updated',
            (payload: { uuid?: string }) => {
                if (payload.uuid === props.order.uuid) {
                    void refresh();
                }
            },
        );
    }
});

onBeforeUnmount(() => {
    if (timer) {
        clearTimeout(timer);
    }

    if (returnTimer) {
        clearTimeout(returnTimer);
    }

    if (channelName.value) {
        getEcho()?.leave(channelName.value);
    }
});

function checkAgain() {
    attempts.value = 0;
    void refresh().then(schedule);
}
</script>

<template>
    <Head
        :title="
            view === 'confirmed'
                ? $t('Pedido confirmado')
                : $t('Confirmando tu pago')
        "
    />

    <div class="min-h-screen bg-background">
        <div
            class="fl-container max-w-2xl"
            :class="app ? 'py-6 md:py-12' : 'py-14 md:py-20'"
        >
            <section class="fl-card p-6 text-center md:p-10" aria-live="polite">
                <template v-if="view === 'confirmed'">
                    <span
                        class="fl-pop relative mx-auto flex size-16 items-center justify-center rounded-full bg-emerald-50 text-emerald-700"
                    >
                        <span
                            class="fl-ring absolute inset-0 rounded-full border-2 border-emerald-300"
                            aria-hidden="true"
                        />
                        <CircleCheck class="size-8" />
                    </span>
                    <p class="fl-eyebrow mt-6">
                        {{
                            $t('Pedido #{number}', {
                                number: state.order_number,
                            })
                        }}
                    </p>
                    <h1 class="mt-2 font-serif text-3xl font-semibold">
                        {{ $t('¡Listo! Tu pago está confirmado.') }}
                    </h1>
                    <p class="mx-auto mt-3 max-w-md text-muted-foreground">
                        {{
                            delivery?.method === 'shipping'
                                ? $t(
                                      'Te avisaremos cuando tu pedido esté listo para enviarse.',
                                  )
                                : $t(
                                      'Te avisaremos cuando tu pedido esté listo para entregarse.',
                                  )
                        }}
                        <template v-if="items.some((i) => i.connected)">
                            {{
                                $t(
                                    'Tus productos conectados aparecerán en Mi equipo cuando los recibas.',
                                )
                            }}
                        </template>
                    </p>
                </template>

                <template v-else-if="view === 'error'">
                    <span
                        class="mx-auto flex size-16 items-center justify-center rounded-full bg-red-50 text-red-700"
                    >
                        <CircleAlert class="size-8" />
                    </span>
                    <h1 class="mt-6 font-serif text-3xl font-semibold">
                        {{
                            state.payment_state === 'cancelled'
                                ? $t('Este pedido ya no está activo.')
                                : $t('No pudimos completar el pago.')
                        }}
                    </h1>
                    <p class="mx-auto mt-3 max-w-md text-muted-foreground">
                        {{
                            state.payable
                                ? $t(
                                      'No se hizo ningún cargo. Puedes intentarlo de nuevo con otra tarjeta.',
                                  )
                                : $t(
                                      'El tiempo para pagarlo terminó y liberamos las piezas. Puedes volver a armar tu pedido.',
                                  )
                        }}
                    </p>
                    <Button
                        v-if="state.payable"
                        as-child
                        class="mt-6 h-12 rounded-full px-6"
                    >
                        <Link :href="retryHref">{{
                            $t('Intentar de nuevo')
                        }}</Link>
                    </Button>
                    <Button
                        v-else-if="!app"
                        as-child
                        class="mt-6 h-12 rounded-full px-6"
                    >
                        <Link href="/tienda">{{
                            $t('Volver a la tienda')
                        }}</Link>
                    </Button>
                </template>

                <template v-else>
                    <span
                        class="mx-auto flex size-16 items-center justify-center rounded-full bg-fl-cream text-fl-gold-ink"
                    >
                        <Spinner v-if="view === 'processing'" class="size-7" />
                        <Clock v-else class="size-7" />
                    </span>
                    <p class="fl-eyebrow mt-6">
                        {{
                            $t('Pedido #{number}', {
                                number: state.order_number,
                            })
                        }}
                    </p>
                    <h1 class="mt-2 font-serif text-3xl font-semibold">
                        {{ $t('Estamos confirmando tu pago…') }}
                    </h1>
                    <p class="mx-auto mt-3 max-w-md text-muted-foreground">
                        <template v-if="view === 'processing'">
                            {{
                                $t(
                                    'Suele tardar unos segundos. No hace falta que recargues la página.',
                                )
                            }}
                        </template>
                        <template v-else>
                            {{
                                app
                                    ? $t(
                                          'Tu banco todavía no responde. Puedes cerrar esta página: el pedido se actualizará solo en la app.',
                                      )
                                    : $t(
                                          'Tu banco todavía no responde. Puedes cerrar esta página: el pedido se actualizará solo en Mis pedidos.',
                                      )
                            }}
                        </template>
                    </p>
                    <div
                        v-if="view === 'waiting'"
                        class="mt-6 flex flex-wrap justify-center gap-3"
                    >
                        <Button
                            variant="outline"
                            class="h-11 rounded-full"
                            @click="checkAgain"
                            >{{ $t('Revisar de nuevo') }}</Button
                        >
                        <Button
                            v-if="
                                state.payable &&
                                state.payment_state === 'pending'
                            "
                            as-child
                            variant="ghost"
                            class="h-11 rounded-full"
                        >
                            <Link :href="retryHref">{{
                                $t('Volver al pago')
                            }}</Link>
                        </Button>
                    </div>
                </template>
            </section>

            <section class="fl-card mt-6 p-6">
                <ul class="space-y-3">
                    <li
                        v-for="line in items"
                        :key="line.id"
                        class="flex items-center gap-3 text-sm"
                    >
                        <div
                            class="aspect-[4/5] w-12 shrink-0 overflow-hidden rounded-lg bg-fl-cream"
                        >
                            <img
                                v-if="line.image_url"
                                :src="line.image_url"
                                :alt="line.product_name"
                                loading="lazy"
                                class="size-full object-cover"
                            />
                            <ShoppingBag
                                v-else
                                class="m-auto mt-3 size-5 text-muted-foreground/60"
                            />
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="truncate font-medium">
                                {{ line.quantity }} × {{ line.product_name }}
                            </p>
                            <p class="truncate text-muted-foreground">
                                {{
                                    [
                                        line.size
                                            ? $t('Talla {size}', {
                                                  size: line.size,
                                              })
                                            : null,
                                        line.color,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')
                                }}
                                <span
                                    v-if="line.connected"
                                    class="inline-flex items-center gap-1 text-fl-gold-ink"
                                    ><Nfc class="size-3" />
                                    {{ $t('conectado') }}</span
                                >
                            </p>
                        </div>
                        <Money
                            v-if="line.line_total_minor !== null"
                            class="legacy-numeric"
                            :minor="line.line_total_minor"
                            :currency="currency"
                        />
                    </li>
                </ul>
                <div
                    class="mt-4 flex items-baseline justify-between border-t border-border pt-4 font-semibold"
                >
                    <span>{{ $t('Total') }}</span>
                    <Money
                        class="legacy-numeric text-lg"
                        :minor="total_minor"
                        :currency="currency"
                    />
                </div>
            </section>

            <OrderInvoiceLinks
                v-if="invoice && !app"
                class="mt-6"
                :invoice="invoice"
                :paid="view === 'confirmed'"
            />

            <div
                v-if="app"
                class="mt-6 flex flex-col items-stretch gap-3 pb-[env(safe-area-inset-bottom)]"
            >
                <Button
                    class="h-12 rounded-full"
                    :variant="view === 'confirmed' ? 'default' : 'outline'"
                    @click="backToApp"
                    >{{ $t('Volver a la app') }}</Button
                >
                <p
                    v-if="view === 'confirmed'"
                    class="text-center text-xs text-muted-foreground"
                >
                    {{ $t('Te regresamos a la app en un momento…') }}
                </p>
            </div>
            <div v-else class="mt-6 flex flex-wrap justify-center gap-3">
                <Button as-child variant="outline" class="h-11 rounded-full">
                    <Link :href="`/mis-pedidos/${state.uuid}`">{{
                        $t('Ver mi pedido')
                    }}</Link>
                </Button>
                <Button as-child variant="ghost" class="h-11 rounded-full">
                    <Link href="/tienda">{{ $t('Seguir en la tienda') }}</Link>
                </Button>
            </div>
        </div>
    </div>
</template>

<style scoped>
/* Success: the check pops in and a soft ring expands once. */
@media (prefers-reduced-motion: no-preference) {
    .fl-pop {
        animation: fl-pop 520ms cubic-bezier(0.34, 1.56, 0.64, 1) both;
    }

    .fl-ring {
        animation: fl-ring 900ms ease-out 200ms both;
    }
}

@keyframes fl-pop {
    from {
        opacity: 0;
        transform: scale(0.6);
    }

    to {
        opacity: 1;
        transform: scale(1);
    }
}

@keyframes fl-ring {
    from {
        opacity: 0.8;
        transform: scale(1);
    }

    to {
        opacity: 0;
        transform: scale(1.6);
    }
}
</style>
