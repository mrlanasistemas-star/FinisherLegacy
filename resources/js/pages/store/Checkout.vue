<script setup lang="ts">
/**
 * Checkout (spec §28): one clean page — 1 Tus datos, 2 Entrega, 3 Pago —
 * with the order summary always visible. Step "details" creates the Order
 * (server totals, stock reserved); step "payment" is the same page for that
 * Order with the Payment Element. Explicit states: loading, processing,
 * confirmed (on the confirmation page, from server state) and error.
 */
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Check,
    Clock,
    Lock,
    MapPin,
    Nfc,
    ShoppingBag,
    Store,
    Truck,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import OpenPayCardForm from '@/components/commerce/OpenPayCardForm.vue';
import StripePaymentElement from '@/components/commerce/StripePaymentElement.vue';
import InputError from '@/components/InputError.vue';
import Money from '@/components/shared/Money.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useI18n } from '@/i18n';
import type { AppCheckoutContext, CheckoutOrderState } from '@/lib/commerce';

type Line = {
    id: number;
    quantity: number;
    product_name: string;
    variant_name: string;
    size: string | null;
    color: string | null;
    line_total_minor: number | null;
    currency: string;
    price_available: boolean;
    in_stock: boolean;
    image_url: string | null;
    event_edition_name: string | null;
    connected: boolean;
};

const props = defineProps<{
    step: 'details' | 'payment';
    items: Line[];
    subtotal_minor: number;
    discount_minor: number;
    total_minor: number;
    currency: string;
    coupon: { code: string } | null;
    requires_shipping: boolean;
    /** Home delivery fee (server ShippingRates); 0 = no charge. */
    shipping_fee_minor?: number;
    /** Shipping already frozen on the order (payment step). */
    shipping_minor?: number;
    contact: {
        name: string | null;
        email: string | null;
        phone: string | null;
    };
    delivery?: {
        method: 'pickup' | 'shipping';
        address: Record<string, string | null> | null;
    } | null;
    payment: {
        provider: 'stripe' | 'openpay' | null;
        publishable_key: string | null;
        openpay: {
            merchant_id: string;
            public_key: string;
            sandbox: boolean;
        } | null;
        expiry_minutes: number;
        /** pk_test_/sandbox keys: payment pages show a test-mode hint. */
        test_mode?: boolean;
    };
    order: CheckoutOrderState | null;
    /** "Necesito factura" (CFDI) options — details step only. */
    invoicing?: {
        enabled: boolean;
        regimes: { value: string; label: string }[];
        uses: { value: string; label: string }[];
    } | null;
    /** Set when rendered inside the mobile app (store/AppCheckout). */
    app?: AppCheckoutContext | null;
}>();

const { t, regional } = useI18n();

const blocked = computed(() =>
    props.items.some((item) => !item.price_available || !item.in_stock),
);

const itemCount = computed(() =>
    props.items.reduce((sum, item) => sum + item.quantity, 0),
);

const amountLabel = computed(() =>
    new Intl.NumberFormat(regional.value, {
        style: 'currency',
        currency: props.currency,
    }).format(props.total_minor / 100),
);

// --- Step 1 + 2: datos y entrega --------------------------------------------

const form = useForm({
    name: props.contact.name ?? '',
    email: props.contact.email ?? '',
    phone: props.contact.phone ?? '',
    delivery_method: (props.requires_shipping ? 'shipping' : 'pickup') as
        'pickup' | 'shipping',
    address_line: '',
    address_neighborhood: '',
    address_city: '',
    address_state: '',
    address_postal_code: '',
    notes: '',
    // "Necesito factura" (CFDI 4.0) — validated server-side (RFC regex,
    // SAT catalogs, 5-digit fiscal postal code).
    invoice_requested: false,
    billing_rfc: '',
    billing_name: '',
    billing_regime: '',
    billing_use: 'G03',
    billing_postal_code: '',
    billing_email: '',
});

// Same check as the server (persona física 13 / moral 12 characters).
const RFC_PATTERN =
    /^([A-ZÑ&]{3,4})(\d{2})(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])([A-Z\d]{2})([A\d])$/;
const rfcLooksValid = computed(
    () =>
        !form.billing_rfc ||
        RFC_PATTERN.test(form.billing_rfc.replace(/[\s-]/g, '').toUpperCase()),
);
const selectClass =
    'h-11 w-full rounded-control border border-input bg-white px-3 text-sm focus-visible:border-foreground focus-visible:ring-[3px] focus-visible:ring-fl-gold/25 focus-visible:outline-none';

// Shipping shown in the summary: before the order exists it follows the
// delivery choice; once the order exists it is the amount frozen on it
// (already inside total_minor).
const shippingShown = computed(() =>
    props.step === 'payment'
        ? (props.shipping_minor ?? 0)
        : form.delivery_method === 'shipping'
          ? (props.shipping_fee_minor ?? 0)
          : 0,
);
const totalShown = computed(() =>
    props.step === 'payment'
        ? props.total_minor
        : props.total_minor + shippingShown.value,
);
const showShippingRow = computed(() =>
    props.step === 'payment'
        ? props.delivery?.method === 'shipping'
        : form.delivery_method === 'shipping',
);

function placeOrder() {
    form.post('/checkout', { preserveScroll: true });
}

// --- Step 3: pago ----------------------------------------------------------

const paymentState = ref<
    'loading' | 'ready' | 'processing' | 'error' | 'unavailable'
>('loading');
// Where Stripe sends the shopper back after a bank (3DS) page: the
// confirmation of THIS checkout (web or in-app browser).
const returnUrl = computed(() =>
    typeof window === 'undefined' || !props.order
        ? ''
        : `${window.location.origin}${
              props.app?.urls.confirmation ??
              `/checkout/${props.order.uuid}/confirmacion`
          }`,
);

function goToConfirmation() {
    if (props.order) {
        router.visit(
            props.app?.urls.confirmation ??
                `/checkout/${props.order.uuid}/confirmacion`,
        );
    }
}

// Reservation countdown ("apartamos tus piezas").
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | null = null;

onMounted(() => {
    timer = setInterval(() => (now.value = Date.now()), 30_000);
});
onBeforeUnmount(() => timer && clearInterval(timer));

const minutesLeft = computed(() =>
    props.order?.expires_at
        ? Math.max(
              0,
              Math.round(
                  (new Date(props.order.expires_at).getTime() - now.value) /
                      60_000,
              ),
          )
        : null,
);

const deliveryText = computed(() => {
    if (!props.delivery) {
        return null;
    }

    if (props.delivery.method === 'pickup') {
        return t('Entrega en mano / recoger');
    }

    return Object.values(props.delivery.address ?? {})
        .filter(Boolean)
        .join(', ');
});

const lineDetails = (line: Line) =>
    [line.size ? t('Talla {size}', { size: line.size }) : null, line.color]
        .filter(Boolean)
        .join(' · ') ||
    (line.variant_name !== line.product_name ? line.variant_name : '');
</script>

<template>
    <Head :title="$t('Checkout')" />

    <div class="min-h-screen bg-background">
        <div
            class="fl-container"
            :class="app ? 'py-5 md:py-10' : 'py-10 md:py-14'"
        >
            <header :class="app ? 'mb-6' : 'mb-8'">
                <Link
                    v-if="step === 'details'"
                    href="/carrito"
                    class="mb-4 inline-flex min-h-11 items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
                >
                    <ArrowLeft class="size-4" /> {{ $t('Volver al carrito') }}
                </Link>
                <p class="fl-eyebrow">{{ $t('Checkout seguro') }}</p>
                <h1 class="mt-2 font-serif text-3xl font-semibold md:text-4xl">
                    {{
                        step === 'details'
                            ? $t('Confirma tu pedido')
                            : $t('Último paso: el pago')
                    }}
                </h1>

                <!-- Progress: datos → entrega → pago -->
                <ol
                    class="mt-6 flex items-center gap-2 text-xs font-medium sm:text-sm"
                    :aria-label="$t('Pasos del checkout')"
                >
                    <li
                        v-for="(label, i) in [
                            $t('Tus datos'),
                            $t('Entrega'),
                            $t('Pago'),
                        ]"
                        :key="label"
                        class="flex items-center gap-2"
                        :aria-current="
                            (step === 'details' && i === 0) ||
                            (step === 'payment' && i === 2)
                                ? 'step'
                                : undefined
                        "
                    >
                        <span
                            class="flex size-6 items-center justify-center rounded-full text-[11px]"
                            :class="
                                step === 'payment' && i < 2
                                    ? 'bg-emerald-600 text-white'
                                    : (step === 'details' && i < 2) ||
                                        (step === 'payment' && i === 2)
                                      ? 'bg-foreground text-background'
                                      : 'bg-muted text-muted-foreground'
                            "
                        >
                            <Check
                                v-if="step === 'payment' && i < 2"
                                class="size-3.5"
                            />
                            <template v-else>{{ i + 1 }}</template>
                        </span>
                        <span
                            :class="
                                (step === 'details' && i === 2) ||
                                (step === 'payment' && i < 2)
                                    ? 'text-muted-foreground'
                                    : 'text-foreground'
                            "
                            >{{ label }}</span
                        >
                        <span
                            v-if="i < 2"
                            class="mx-1 h-px w-6 bg-border sm:w-10"
                            aria-hidden="true"
                        />
                    </li>
                </ol>

                <p
                    v-if="order && minutesLeft !== null"
                    class="mt-4 inline-flex items-center gap-1.5 rounded-full bg-fl-cream px-3 py-1.5 text-sm text-foreground/80"
                >
                    <Clock class="size-4 text-fl-gold-ink" />
                    {{
                        minutesLeft > 0
                            ? $t(
                                  'Pedido #{number} · apartamos tus piezas {minutes} min más',
                                  {
                                      number: order.order_number,
                                      minutes: minutesLeft,
                                  },
                              )
                            : $t(
                                  'Pedido #{number} · apartamos tus piezas unos minutos más',
                                  { number: order.order_number },
                              )
                    }}
                </p>

                <!-- Mobile: the total is always visible before the forms. -->
                <div
                    class="mt-5 flex items-center justify-between rounded-2xl border border-border bg-white px-4 py-3 lg:hidden"
                >
                    <span class="text-sm text-muted-foreground">{{
                        $tc('{count} producto|{count} productos', itemCount)
                    }}</span>
                    <span class="legacy-numeric text-base font-semibold">{{
                        $t('Total {amount}', { amount: amountLabel })
                    }}</span>
                </div>
            </header>

            <div
                class="grid grid-cols-[minmax(0,1fr)] gap-8 lg:grid-cols-[minmax(0,1fr)_400px] lg:gap-12"
            >
                <div class="space-y-6">
                    <!-- 1 · Datos -->
                    <section class="fl-card p-5 md:p-7">
                        <h2
                            class="mb-5 flex items-center gap-3 text-lg font-semibold"
                        >
                            <span
                                class="flex size-7 items-center justify-center rounded-full text-sm"
                                :class="
                                    step === 'payment'
                                        ? 'bg-emerald-600 text-white'
                                        : 'bg-foreground text-background'
                                "
                            >
                                <Check
                                    v-if="step === 'payment'"
                                    class="size-4"
                                />
                                <template v-else>1</template>
                            </span>
                            {{ $t('Tus datos') }}
                        </h2>

                        <div
                            v-if="step === 'payment'"
                            class="text-sm text-muted-foreground"
                        >
                            <p class="text-foreground">{{ contact.name }}</p>
                            <p>
                                {{ contact.email
                                }}{{
                                    contact.phone ? ` · ${contact.phone}` : ''
                                }}
                            </p>
                        </div>

                        <div
                            v-else
                            class="grid grid-cols-1 gap-4 sm:grid-cols-2"
                        >
                            <div class="grid gap-1.5 sm:col-span-2">
                                <Label for="co-name">{{
                                    $t('Nombre completo')
                                }}</Label>
                                <Input
                                    id="co-name"
                                    v-model="form.name"
                                    autocomplete="name"
                                    class="h-11"
                                    required
                                />
                                <InputError :message="form.errors.name" />
                            </div>
                            <div class="grid gap-1.5">
                                <Label for="co-email">{{ $t('Correo') }}</Label>
                                <Input
                                    id="co-email"
                                    v-model="form.email"
                                    type="email"
                                    autocomplete="email"
                                    class="h-11"
                                    required
                                />
                                <InputError :message="form.errors.email" />
                            </div>
                            <div class="grid gap-1.5">
                                <Label for="co-phone">
                                    {{ $t('Teléfono') }}
                                    <span
                                        v-if="
                                            form.delivery_method !== 'shipping'
                                        "
                                        class="font-normal text-muted-foreground"
                                        >{{ $t('(opcional)') }}</span
                                    >
                                </Label>
                                <Input
                                    id="co-phone"
                                    v-model="form.phone"
                                    type="tel"
                                    autocomplete="tel"
                                    class="h-11"
                                />
                                <InputError :message="form.errors.phone" />
                            </div>

                            <!-- Necesito factura (CFDI) -->
                            <div
                                v-if="invoicing?.enabled"
                                class="sm:col-span-2"
                            >
                                <label
                                    class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control border border-border px-4 py-3 transition hover:border-foreground/40"
                                    :class="
                                        form.invoice_requested
                                            ? 'border-foreground ring-1 ring-foreground'
                                            : ''
                                    "
                                >
                                    <input
                                        v-model="form.invoice_requested"
                                        type="checkbox"
                                        class="size-4 accent-foreground"
                                    />
                                    <span class="text-sm">
                                        <span class="block font-medium">{{
                                            $t('Necesito factura')
                                        }}</span>
                                        <span class="text-muted-foreground">{{
                                            $t(
                                                'CFDI 4.0 con tus datos fiscales. Te la enviamos por correo después del pago.',
                                            )
                                        }}</span>
                                    </span>
                                </label>

                                <Transition
                                    enter-active-class="transition duration-200 ease-out"
                                    enter-from-class="-translate-y-1 opacity-0"
                                    leave-active-class="transition duration-150 ease-in"
                                    leave-to-class="opacity-0"
                                >
                                    <div
                                        v-if="form.invoice_requested"
                                        class="mt-4 grid grid-cols-1 gap-4 rounded-control bg-fl-cream/50 p-4 sm:grid-cols-2"
                                    >
                                        <div class="grid gap-1.5">
                                            <Label for="co-rfc">{{
                                                $t('RFC')
                                            }}</Label>
                                            <Input
                                                id="co-rfc"
                                                v-model="form.billing_rfc"
                                                autocomplete="off"
                                                autocapitalize="characters"
                                                maxlength="13"
                                                class="h-11 font-mono uppercase"
                                                placeholder="XAXX010101000"
                                            />
                                            <p
                                                v-if="!rfcLooksValid"
                                                class="text-xs text-amber-800"
                                            >
                                                {{
                                                    $t(
                                                        'Revisa el RFC: 12 caracteres (empresa) o 13 (persona física), con homoclave.',
                                                    )
                                                }}
                                            </p>
                                            <InputError
                                                :message="
                                                    form.errors.billing_rfc
                                                "
                                            />
                                        </div>
                                        <div class="grid gap-1.5">
                                            <Label for="co-fiscal-cp">{{
                                                $t('Código postal fiscal')
                                            }}</Label>
                                            <Input
                                                id="co-fiscal-cp"
                                                v-model="
                                                    form.billing_postal_code
                                                "
                                                inputmode="numeric"
                                                maxlength="5"
                                                class="h-11"
                                            />
                                            <InputError
                                                :message="
                                                    form.errors
                                                        .billing_postal_code
                                                "
                                            />
                                        </div>
                                        <div class="grid gap-1.5 sm:col-span-2">
                                            <Label for="co-razon">{{
                                                $t(
                                                    'Nombre o razón social (como en tu constancia)',
                                                )
                                            }}</Label>
                                            <Input
                                                id="co-razon"
                                                v-model="form.billing_name"
                                                autocomplete="organization"
                                                class="h-11 uppercase"
                                            />
                                            <InputError
                                                :message="
                                                    form.errors.billing_name
                                                "
                                            />
                                        </div>
                                        <div class="grid gap-1.5">
                                            <Label for="co-regime">{{
                                                $t('Régimen fiscal')
                                            }}</Label>
                                            <select
                                                id="co-regime"
                                                v-model="form.billing_regime"
                                                :class="selectClass"
                                            >
                                                <option value="" disabled>
                                                    {{ $t('Elige tu régimen') }}
                                                </option>
                                                <option
                                                    v-for="regime in invoicing.regimes"
                                                    :key="regime.value"
                                                    :value="regime.value"
                                                >
                                                    {{ regime.label }}
                                                </option>
                                            </select>
                                            <InputError
                                                :message="
                                                    form.errors.billing_regime
                                                "
                                            />
                                        </div>
                                        <div class="grid gap-1.5">
                                            <Label for="co-use">{{
                                                $t('Uso del CFDI')
                                            }}</Label>
                                            <select
                                                id="co-use"
                                                v-model="form.billing_use"
                                                :class="selectClass"
                                            >
                                                <option
                                                    v-for="use in invoicing.uses"
                                                    :key="use.value"
                                                    :value="use.value"
                                                >
                                                    {{ use.label }}
                                                </option>
                                            </select>
                                            <InputError
                                                :message="
                                                    form.errors.billing_use
                                                "
                                            />
                                        </div>
                                        <div class="grid gap-1.5 sm:col-span-2">
                                            <Label for="co-billing-email"
                                                >{{
                                                    $t('Correo para la factura')
                                                }}
                                                <span
                                                    class="font-normal text-muted-foreground"
                                                    >{{
                                                        $t('(opcional)')
                                                    }}</span
                                                ></Label
                                            >
                                            <Input
                                                id="co-billing-email"
                                                v-model="form.billing_email"
                                                type="email"
                                                class="h-11"
                                                :placeholder="form.email"
                                            />
                                            <InputError
                                                :message="
                                                    form.errors.billing_email
                                                "
                                            />
                                        </div>
                                    </div>
                                </Transition>
                            </div>
                        </div>
                    </section>

                    <!-- 2 · Entrega -->
                    <section class="fl-card p-5 md:p-7">
                        <h2
                            class="mb-5 flex items-center gap-3 text-lg font-semibold"
                        >
                            <span
                                class="flex size-7 items-center justify-center rounded-full text-sm"
                                :class="
                                    step === 'payment'
                                        ? 'bg-emerald-600 text-white'
                                        : 'bg-foreground text-background'
                                "
                            >
                                <Check
                                    v-if="step === 'payment'"
                                    class="size-4"
                                />
                                <template v-else>2</template>
                            </span>
                            {{ $t('Entrega') }}
                        </h2>

                        <p
                            v-if="step === 'payment'"
                            class="flex items-start gap-2 text-sm text-muted-foreground"
                        >
                            <MapPin class="mt-0.5 size-4 shrink-0" />
                            {{
                                deliveryText ?? $t('Entrega en mano / recoger')
                            }}
                        </p>

                        <template v-else>
                            <div
                                class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                                role="radiogroup"
                                :aria-label="$t('Método de entrega')"
                            >
                                <button
                                    type="button"
                                    role="radio"
                                    :aria-checked="
                                        form.delivery_method === 'pickup'
                                    "
                                    class="flex min-h-20 items-start gap-3 rounded-control border p-4 text-left transition"
                                    :class="
                                        form.delivery_method === 'pickup'
                                            ? 'border-foreground ring-1 ring-foreground'
                                            : 'border-border hover:border-foreground/40'
                                    "
                                    @click="form.delivery_method = 'pickup'"
                                >
                                    <Store class="mt-0.5 size-5 shrink-0" />
                                    <span>
                                        <span class="block font-medium">{{
                                            $t('Recoger / entrega en mano')
                                        }}</span>
                                        <span
                                            class="text-sm text-muted-foreground"
                                            >{{
                                                $t(
                                                    'En tu evento o punto de entrega. Sin costo.',
                                                )
                                            }}</span
                                        >
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    role="radio"
                                    :aria-checked="
                                        form.delivery_method === 'shipping'
                                    "
                                    class="flex min-h-20 items-start gap-3 rounded-control border p-4 text-left transition"
                                    :class="
                                        form.delivery_method === 'shipping'
                                            ? 'border-foreground ring-1 ring-foreground'
                                            : 'border-border hover:border-foreground/40'
                                    "
                                    @click="form.delivery_method = 'shipping'"
                                >
                                    <Truck class="mt-0.5 size-5 shrink-0" />
                                    <span>
                                        <span class="block font-medium">{{
                                            $t('Envío a domicilio')
                                        }}</span>
                                        <span
                                            class="text-sm text-muted-foreground"
                                            >{{
                                                (shipping_fee_minor ?? 0) > 0
                                                    ? $t(
                                                          'Te contactamos para coordinar la paquetería.',
                                                      )
                                                    : $t(
                                                          'Sin costo de envío. Te contactamos para coordinar la paquetería.',
                                                      )
                                            }}</span
                                        >
                                        <span
                                            v-if="(shipping_fee_minor ?? 0) > 0"
                                            class="mt-1 block text-sm font-medium"
                                            ><Money
                                                :minor="shipping_fee_minor ?? 0"
                                                :currency="currency"
                                        /></span>
                                    </span>
                                </button>
                            </div>

                            <div
                                v-if="form.delivery_method === 'shipping'"
                                class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2"
                            >
                                <div class="grid gap-1.5 sm:col-span-2">
                                    <Label for="co-line">{{
                                        $t('Calle y número')
                                    }}</Label>
                                    <Input
                                        id="co-line"
                                        v-model="form.address_line"
                                        autocomplete="address-line1"
                                        class="h-11"
                                    />
                                    <InputError
                                        :message="form.errors.address_line"
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label for="co-col">{{
                                        $t('Colonia')
                                    }}</Label>
                                    <Input
                                        id="co-col"
                                        v-model="form.address_neighborhood"
                                        autocomplete="address-line2"
                                        class="h-11"
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label for="co-cp">{{
                                        $t('Código postal')
                                    }}</Label>
                                    <Input
                                        id="co-cp"
                                        v-model="form.address_postal_code"
                                        inputmode="numeric"
                                        maxlength="5"
                                        autocomplete="postal-code"
                                        class="h-11"
                                    />
                                    <InputError
                                        :message="
                                            form.errors.address_postal_code
                                        "
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label for="co-city">{{
                                        $t('Ciudad')
                                    }}</Label>
                                    <Input
                                        id="co-city"
                                        v-model="form.address_city"
                                        autocomplete="address-level2"
                                        class="h-11"
                                    />
                                    <InputError
                                        :message="form.errors.address_city"
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label for="co-state">{{
                                        $t('Estado')
                                    }}</Label>
                                    <Input
                                        id="co-state"
                                        v-model="form.address_state"
                                        autocomplete="address-level1"
                                        class="h-11"
                                    />
                                    <InputError
                                        :message="form.errors.address_state"
                                    />
                                </div>
                            </div>

                            <div class="mt-5 grid gap-1.5">
                                <Label for="co-notes"
                                    >{{ $t('Notas para la entrega') }}
                                    <span
                                        class="font-normal text-muted-foreground"
                                        >{{ $t('(opcional)') }}</span
                                    ></Label
                                >
                                <Textarea
                                    id="co-notes"
                                    v-model="form.notes"
                                    rows="2"
                                    maxlength="300"
                                />
                            </div>
                        </template>
                    </section>

                    <!-- 3 · Pago -->
                    <section class="fl-card p-5 md:p-7">
                        <h2
                            class="mb-5 flex items-center gap-3 text-lg font-semibold"
                        >
                            <span
                                class="flex size-7 items-center justify-center rounded-full text-sm"
                                :class="
                                    step === 'payment'
                                        ? 'bg-foreground text-background'
                                        : 'bg-muted text-muted-foreground'
                                "
                                >3</span
                            >
                            {{ $t('Pago') }}
                        </h2>

                        <template v-if="step === 'details'">
                            <p class="mb-5 text-sm text-muted-foreground">
                                {{
                                    $t(
                                        'Al continuar apartamos tus piezas y abrimos el pago seguro con tarjeta. El total lo calcula nuestro servidor.',
                                    )
                                }}
                            </p>
                            <Button
                                class="h-12 w-full rounded-full text-base"
                                :disabled="
                                    form.processing || blocked || !items.length
                                "
                                @click="placeOrder"
                            >
                                <Spinner
                                    v-if="form.processing"
                                    class="size-4"
                                />
                                {{
                                    form.processing
                                        ? $t('Apartando tus piezas…')
                                        : $t('Continuar al pago')
                                }}
                            </Button>
                            <p
                                v-if="blocked"
                                class="mt-3 text-sm text-amber-800"
                            >
                                {{
                                    $t(
                                        'Hay productos sin precio o sin existencias.',
                                    )
                                }}
                                <Link href="/carrito" class="underline">{{
                                    $t('Revisa tu carrito')
                                }}</Link
                                >.
                            </p>
                        </template>

                        <template v-else-if="order">
                            <StripePaymentElement
                                v-if="
                                    payment.provider === 'stripe' &&
                                    payment.publishable_key
                                "
                                :order-uuid="order.uuid"
                                :publishable-key="payment.publishable_key"
                                :return-url="returnUrl"
                                :amount-label="amountLabel"
                                :email="contact.email"
                                :name="contact.name"
                                :payment-url="app?.urls.online_payment"
                                :test-mode="payment.test_mode"
                                @state="(s) => (paymentState = s)"
                                @succeeded="goToConfirmation"
                            />
                            <OpenPayCardForm
                                v-else-if="
                                    payment.provider === 'openpay' &&
                                    payment.openpay
                                "
                                :order-uuid="order.uuid"
                                :config="payment.openpay"
                                :amount-label="amountLabel"
                                :holder-name="contact.name"
                                :payment-url="app?.urls.online_payment"
                                @state="(s) => (paymentState = s)"
                                @succeeded="goToConfirmation"
                            />
                            <div
                                v-else
                                class="rounded-control border border-border bg-muted/40 p-4 text-sm text-muted-foreground"
                            >
                                {{
                                    $t(
                                        'El pago en línea no está disponible por ahora. Tu pedido quedó registrado; puedes pagarlo en tu evento o te contactaremos.',
                                    )
                                }}
                                <a
                                    v-if="app"
                                    :href="app.return_url"
                                    class="mt-2 block font-medium text-foreground underline-offset-4 hover:underline"
                                    >{{ $t('Volver a la app') }}</a
                                >
                                <Link
                                    v-else
                                    :href="`/mis-pedidos/${order.uuid}`"
                                    class="mt-2 block font-medium text-foreground underline-offset-4 hover:underline"
                                    >{{ $t('Ver mi pedido') }}</Link
                                >
                            </div>
                            <p
                                class="mt-4 flex items-center gap-1.5 text-xs text-muted-foreground"
                            >
                                <Lock class="size-3" />
                                {{
                                    $t(
                                        'Los datos de tu tarjeta van directo al procesador de pagos; nunca pasan por Finisher Legacy.',
                                    )
                                }}
                            </p>
                        </template>
                    </section>
                </div>

                <!-- Summary -->
                <aside class="lg:sticky lg:top-24 lg:self-start">
                    <div class="fl-card p-6">
                        <h2 class="mb-4 font-serif text-xl font-semibold">
                            {{ $t('Tu pedido') }}
                        </h2>
                        <ul class="space-y-4">
                            <li
                                v-for="line in items"
                                :key="line.id"
                                class="flex gap-3"
                            >
                                <div
                                    class="relative aspect-[4/5] w-14 shrink-0 overflow-hidden rounded-control bg-fl-cream"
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
                                        class="m-auto mt-4 size-5 text-muted-foreground/60"
                                    />
                                    <span
                                        class="absolute -top-0 -right-0 flex size-5 items-center justify-center rounded-bl-lg bg-foreground text-[10px] font-semibold text-background"
                                        >{{ line.quantity }}</span
                                    >
                                </div>
                                <div class="min-w-0 flex-1 text-sm">
                                    <p class="truncate font-medium">
                                        {{ line.product_name }}
                                    </p>
                                    <p
                                        v-if="lineDetails(line)"
                                        class="truncate text-muted-foreground"
                                    >
                                        {{ lineDetails(line) }}
                                    </p>
                                    <p
                                        v-if="line.connected"
                                        class="mt-0.5 inline-flex items-center gap-1 text-xs text-fl-gold-ink"
                                    >
                                        <Nfc class="size-3" />
                                        {{ $t('Producto conectado') }}
                                    </p>
                                </div>
                                <p class="legacy-numeric shrink-0 text-sm">
                                    <Money
                                        v-if="line.line_total_minor !== null"
                                        :minor="line.line_total_minor"
                                        :currency="currency"
                                    />
                                </p>
                            </li>
                        </ul>
                        <dl
                            class="mt-5 space-y-2 border-t border-border pt-4 text-sm"
                        >
                            <div
                                class="flex justify-between text-muted-foreground"
                            >
                                <dt>{{ $t('Subtotal') }}</dt>
                                <dd class="legacy-numeric">
                                    <Money
                                        :minor="subtotal_minor"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <div
                                v-if="discount_minor > 0"
                                class="flex justify-between text-emerald-700"
                            >
                                <dt>
                                    {{
                                        coupon
                                            ? $t('Descuento ({code})', {
                                                  code: coupon.code,
                                              })
                                            : $t('Descuento')
                                    }}
                                </dt>
                                <dd class="legacy-numeric">
                                    −<Money
                                        :minor="discount_minor"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                            <div
                                v-if="showShippingRow"
                                class="flex justify-between text-muted-foreground"
                            >
                                <dt>{{ $t('Envío') }}</dt>
                                <dd class="legacy-numeric">
                                    <Money
                                        v-if="shippingShown > 0"
                                        :minor="shippingShown"
                                        :currency="currency"
                                    />
                                    <template v-else>{{
                                        $t('Sin costo')
                                    }}</template>
                                </dd>
                            </div>
                            <div
                                class="flex items-baseline justify-between border-t border-border pt-3 text-base font-semibold"
                            >
                                <dt>{{ $t('Total') }}</dt>
                                <dd class="legacy-numeric text-xl">
                                    <Money
                                        :minor="totalShown"
                                        :currency="currency"
                                    />
                                </dd>
                            </div>
                        </dl>
                        <Link
                            v-if="step === 'details'"
                            href="/carrito"
                            class="mt-4 inline-flex min-h-11 items-center text-sm font-medium text-muted-foreground hover:text-foreground"
                            >← {{ $t('Editar carrito') }}</Link
                        >
                        <p
                            v-if="paymentState === 'processing'"
                            class="mt-4 text-xs text-muted-foreground"
                            role="status"
                        >
                            {{
                                $t(
                                    'No cierres esta ventana mientras confirmamos tu pago.',
                                )
                            }}
                        </p>
                    </div>
                </aside>
            </div>
        </div>
    </div>
</template>
