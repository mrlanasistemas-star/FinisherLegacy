<script setup lang="ts">
/**
 * Stripe Payment Element (spec §24-§25), per Stripe's intent-first guide:
 * the server creates the PaymentIntent from the Order's own amount/currency
 * (POST `paymentUrl` → client_secret; amount never comes from here),
 * Stripe.js is loaded lazily — only here, only on payment pages — and
 * mounts the Payment Element; confirmPayment() sends card data straight to
 * Stripe (never to Laravel). 3D Secure is handled by Stripe (modal, or a
 * redirect back to `returnUrl`). Success here only means "Stripe accepted
 * the attempt": the page then goes to the confirmation screen, which shows
 * the SERVER's state; the signed webhook / server re-read marks it paid.
 *
 * Single payment only: installments ("meses sin intereses") are disabled
 * server-side on the PaymentIntent, so the Element never offers them.
 *
 * Used by the web checkout, the app's in-app browser checkout
 * (/pago/app/…) and cheer-message payments — only `paymentUrl` and
 * `returnUrl` change.
 */
import { CircleCheck, FlaskConical, Lock, ShieldCheck } from '@lucide/vue';
import type {
    Stripe,
    StripeElements,
    StripeElementLocale,
    StripePaymentElement,
} from '@stripe/stripe-js';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/i18n';
import { postJson } from '@/lib/commerce';
import { stripeErrorMessage } from '@/lib/stripe-errors';

const props = defineProps<{
    orderUuid: string;
    publishableKey: string;
    returnUrl: string;
    amountLabel: string;
    email?: string | null;
    name?: string | null;
    /** Where the PaymentIntent is created; defaults to the web checkout. */
    paymentUrl?: string | null;
    /** pk_test_ key: show the "modo de prueba" hint with test cards. */
    testMode?: boolean;
}>();

const emit = defineEmits<{
    succeeded: [];
    state: [
        state: 'loading' | 'ready' | 'processing' | 'error' | 'unavailable',
    ];
}>();

const { t, locale } = useI18n();

const container = ref<HTMLDivElement | null>(null);
const status = ref<
    'loading' | 'ready' | 'processing' | 'error' | 'unavailable'
>('loading');
const message = ref<string | null>(null);
const complete = ref(false);
// Stripe accepted the attempt: keep the overlay until the page changes.
const confirming = ref(false);

let stripe: Stripe | null = null;
let elements: StripeElements | null = null;
let paymentElement: StripePaymentElement | null = null;

function setStatus(next: typeof status.value) {
    status.value = next;
    emit('state', next);
}

async function init() {
    setStatus('loading');
    message.value = null;
    paymentElement?.destroy();
    paymentElement = null;

    try {
        const data = await postJson<{
            available: boolean;
            message?: string;
            client_payload?: { client_secret?: string };
        }>(props.paymentUrl ?? `/checkout/${props.orderUuid}/online-payment`);

        const clientSecret = data.client_payload?.client_secret;

        if (!data.available || !clientSecret) {
            message.value =
                data.message ??
                t('El pago con tarjeta no está disponible en este momento.');
            setStatus('unavailable');

            return;
        }

        const { loadStripe } = await import('@stripe/stripe-js');
        stripe = await loadStripe(props.publishableKey, {
            locale: (locale.value === 'es'
                ? 'es-419'
                : locale.value) as StripeElementLocale,
        });

        if (!stripe || !container.value) {
            throw new Error('Stripe.js no cargó');
        }

        elements = stripe.elements({
            clientSecret,
            appearance: {
                theme: 'stripe',
                variables: {
                    colorPrimary: '#171714',
                    colorBackground: '#ffffff',
                    colorText: '#171714',
                    colorTextSecondary: '#5f5e58',
                    colorDanger: '#b3261e',
                    borderRadius: '12px',
                    fontFamily:
                        '"Instrument Sans", ui-sans-serif, system-ui, sans-serif',
                    spacingUnit: '4px',
                },
                rules: {
                    '.Input': { boxShadow: 'none', borderColor: '#e4e1d8' },
                    '.Input:focus': {
                        borderColor: '#171714',
                        boxShadow: '0 0 0 3px rgba(201, 164, 92, 0.25)',
                    },
                    '.Tab': { borderColor: '#e4e1d8', boxShadow: 'none' },
                    '.Tab--selected': {
                        borderColor: '#171714',
                        boxShadow: '0 0 0 1px #171714',
                    },
                },
            },
        });

        paymentElement = elements.create('payment', {
            layout: { type: 'tabs', defaultCollapsed: false },
            defaultValues: {
                billingDetails: {
                    email: props.email ?? undefined,
                    name: props.name ?? undefined,
                },
            },
        });
        paymentElement.on('change', (event) => {
            complete.value = event.complete;
        });
        paymentElement.on('ready', () => setStatus('ready'));
        paymentElement.on('loaderror', () => {
            message.value = t(
                'No pudimos cargar el formulario de pago. Revisa tu conexión e inténtalo de nuevo.',
            );
            setStatus('error');
        });
        paymentElement.mount(container.value);
    } catch {
        message.value = t(
            'No pudimos cargar el formulario de pago. Revisa tu conexión e inténtalo de nuevo.',
        );
        setStatus('error');
    }
}

async function pay() {
    if (!stripe || !elements || status.value === 'processing') {
        return;
    }

    setStatus('processing');
    message.value = null;

    try {
        const { error } = await stripe.confirmPayment({
            elements,
            confirmParams: { return_url: props.returnUrl },
            // Cards without 3DS finish here; anything needing a bank page
            // redirects to return_url and comes back to the confirmation.
            redirect: 'if_required',
        });

        if (error) {
            message.value = stripeErrorMessage(error, t);
            setStatus('ready');

            return;
        }
    } catch {
        message.value = t(
            'Algo falló al procesar el pago. No se hizo ningún cargo; inténtalo de nuevo.',
        );
        setStatus('ready');

        return;
    }

    confirming.value = true;
    emit('succeeded');
}

onMounted(() => {
    if (!import.meta.env.SSR) {
        void init();
    }
});

onBeforeUnmount(() => {
    paymentElement?.destroy();
});
</script>

<template>
    <div class="relative">
        <p
            v-if="testMode"
            class="mb-4 flex items-start gap-2 rounded-xl border border-violet-200 bg-violet-50 px-3.5 py-2.5 text-xs text-violet-900"
        >
            <FlaskConical class="mt-0.5 size-3.5 shrink-0" />
            <span>
                {{ $t('Modo de prueba: no se cobra nada real.') }}
                {{
                    $t(
                        'Usa la tarjeta 4242 4242 4242 4242, cualquier fecha futura y cualquier CVC.',
                    )
                }}
            </span>
        </p>

        <!-- Skeleton while Stripe.js and the Element load. -->
        <div
            v-if="status === 'loading'"
            class="space-y-3"
            role="status"
            :aria-label="$t('Preparando el pago seguro…')"
        >
            <div class="grid grid-cols-3 gap-2">
                <div
                    v-for="n in 3"
                    :key="n"
                    class="h-16 animate-pulse rounded-xl bg-muted"
                />
            </div>
            <div class="h-11 animate-pulse rounded-xl bg-muted" />
            <div class="grid grid-cols-2 gap-3">
                <div class="h-11 animate-pulse rounded-xl bg-muted" />
                <div class="h-11 animate-pulse rounded-xl bg-muted" />
            </div>
            <p
                class="flex items-center gap-2 pt-1 text-sm text-muted-foreground"
            >
                <Spinner class="size-4" />
                {{ $t('Preparando el pago seguro…') }}
            </p>
        </div>

        <!-- Always in the DOM so Stripe can measure it while it mounts. -->
        <div
            ref="container"
            class="transition-opacity duration-300"
            :class="
                status === 'ready' || status === 'processing'
                    ? 'min-h-24 opacity-100'
                    : 'pointer-events-none absolute inset-x-0 top-0 h-0 overflow-hidden opacity-0'
            "
        />

        <Transition
            enter-active-class="transition duration-200 ease-out"
            enter-from-class="-translate-y-1 opacity-0"
        >
            <p
                v-if="message"
                class="mt-4 rounded-xl border px-4 py-3 text-sm"
                :class="
                    status === 'unavailable'
                        ? 'border-border bg-muted/50 text-muted-foreground'
                        : 'border-red-200 bg-red-50 text-red-800'
                "
                role="alert"
            >
                {{ message }}
            </p>
        </Transition>

        <Button
            v-if="status === 'error'"
            variant="outline"
            class="mt-4 h-11 rounded-full"
            @click="init"
            >{{ $t('Reintentar') }}</Button
        >

        <template v-if="status === 'ready' || status === 'processing'">
            <Button
                class="mt-6 h-12 w-full rounded-full text-base"
                :disabled="status === 'processing' || !complete"
                @click="pay"
            >
                <Spinner v-if="status === 'processing'" class="size-4" />
                <Lock v-else class="size-4" />
                {{
                    status === 'processing'
                        ? $t('Procesando pago…')
                        : $t('Pagar {amount}', { amount: amountLabel })
                }}
            </Button>
            <p
                class="mt-3 flex items-center justify-center gap-1.5 text-xs text-muted-foreground"
            >
                <ShieldCheck class="size-3.5" />
                {{ $t('Pago en una sola exhibición, cifrado por Stripe.') }}
            </p>
        </template>

        <!-- Processing overlay: nothing else can be clicked meanwhile. -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="opacity-0"
                leave-active-class="transition duration-150 ease-in"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="status === 'processing' || confirming"
                    class="fixed inset-0 z-[80] flex items-center justify-center bg-background/80 px-6 backdrop-blur-sm"
                    role="status"
                    aria-live="polite"
                >
                    <div
                        class="w-full max-w-xs rounded-3xl border border-border bg-white p-6 text-center shadow-xl"
                    >
                        <div
                            class="mx-auto flex size-12 items-center justify-center rounded-full"
                            :class="
                                confirming
                                    ? 'bg-emerald-50 text-emerald-700'
                                    : 'bg-fl-cream text-fl-gold-ink'
                            "
                        >
                            <CircleCheck v-if="confirming" class="size-6" />
                            <Spinner v-else class="size-6" />
                        </div>
                        <p class="mt-4 font-serif text-lg font-semibold">
                            {{
                                confirming
                                    ? $t('Pago enviado')
                                    : $t('Procesando tu pago…')
                            }}
                        </p>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{
                                confirming
                                    ? $t('Confirmando tu pedido…')
                                    : $t(
                                          'No cierres esta ventana; tu banco puede pedirte una verificación.',
                                      )
                            }}
                        </p>
                    </div>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>
