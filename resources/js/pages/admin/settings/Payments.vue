<script setup lang="ts">
/**
 * /admin/configuracion/pagos — active gateway, Stripe (primary) and
 * OpenPay (secondary) credentials, invoicing switches. Secret keys are
 * write-only: the server stores them encrypted and this page only ever
 * receives a masked hint ("••••1234"). Leaving a field empty keeps the
 * value already saved.
 */
import { Head, useForm } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    Copy,
    CreditCard,
    ExternalLink,
    FileText,
    FlaskConical,
    Radio,
    KeyRound,
    PlugZap,
    ShieldCheck,
    Webhook,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { postJson } from '@/lib/commerce';
import { test as testRoute, update } from '@/routes/admin/settings/payments';

type Settings = {
    default_gateway: 'openpay' | 'stripe' | string;
    api_gateway: string;
    openpay: {
        merchant_id: string | null;
        public_key: string | null;
        private_key_hint: string | null;
        private_key_source: 'panel' | 'env' | null;
        country: string;
        production_mode: boolean;
        use_3d_secure: boolean;
        configured: boolean;
        missing: string[];
        verified_at: string | null;
        webhook_url: string;
        webhook_verification: { code: string; received_at: string } | null;
        webhook_auth: {
            configured: boolean;
            user: string | null;
            source: 'panel' | 'env' | null;
        };
        webhook_last_received_at: string | null;
        checklist: { key: string; label: string; done: boolean }[];
        dashboard_url: string;
    };
    stripe: {
        publishable_key: string | null;
        publishable_key_source: 'panel' | 'env' | null;
        secret_key_hint: string | null;
        secret_key_source: 'panel' | 'env' | null;
        webhook_secret_configured: boolean;
        webhook_secret_source: 'panel' | 'env' | null;
        mode: 'test' | 'live' | null;
        mode_mismatch: boolean;
        configured: boolean;
        webhook_configured: boolean;
        missing: string[];
        verified_at: string | null;
        webhook_url: string;
        webhook_events: string[];
        webhook_last_received_at: string | null;
        dashboard_url: string;
        checklist: { key: string; label: string; done: boolean }[];
    };
    invoices: {
        stripe_enabled: boolean;
        requests_enabled: boolean;
    };
    updated_at: string | null;
};

const props = defineProps<{ settings: Settings }>();

const form = useForm({
    default_gateway: props.settings.default_gateway,
    openpay_merchant_id: props.settings.openpay.merchant_id ?? '',
    openpay_public_key: props.settings.openpay.public_key ?? '',
    openpay_private_key: '',
    openpay_country: props.settings.openpay.country || 'MX',
    openpay_production_mode: props.settings.openpay.production_mode,
    openpay_use_3d_secure: props.settings.openpay.use_3d_secure,
    openpay_webhook_user: props.settings.openpay.webhook_auth.user ?? '',
    openpay_webhook_password: '',
    openpay_webhook_clear: false,
    stripe_publishable_key:
        props.settings.stripe.publishable_key_source === 'panel'
            ? (props.settings.stripe.publishable_key ?? '')
            : '',
    stripe_secret_key: '',
    stripe_webhook_secret: '',
    stripe_clear_secrets: false,
    stripe_invoices_enabled: props.settings.invoices.stripe_enabled,
    invoice_requests_enabled: props.settings.invoices.requests_enabled,
});

function save() {
    form.put(update().url, {
        preserveScroll: true,
        onSuccess: () =>
            form.reset(
                'openpay_private_key',
                'openpay_webhook_password',
                'openpay_webhook_clear',
                'stripe_secret_key',
                'stripe_webhook_secret',
                'stripe_clear_secrets',
            ),
    });
}

const checklistDone = computed(
    () => props.settings.openpay.checklist.filter((item) => item.done).length,
);

const lastWebhookLabel = computed(() =>
    props.settings.openpay.webhook_last_received_at
        ? dateFormat.format(
              new Date(props.settings.openpay.webhook_last_received_at),
          )
        : null,
);

const stripeChecklistDone = computed(
    () => props.settings.stripe.checklist.filter((item) => item.done).length,
);

const stripeLastWebhookLabel = computed(() =>
    props.settings.stripe.webhook_last_received_at
        ? dateFormat.format(
              new Date(props.settings.stripe.webhook_last_received_at),
          )
        : null,
);

const stripeVerifiedLabel = computed(() =>
    props.settings.stripe.verified_at
        ? dateFormat.format(new Date(props.settings.stripe.verified_at))
        : null,
);

// Mode shown live while typing a new key (prefix pk_test_ / pk_live_).
const stripeMode = computed<'test' | 'live' | null>(() => {
    const key = form.stripe_publishable_key || '';

    if (key.startsWith('pk_live_')) {
        return 'live';
    }

    if (key.startsWith('pk_test_')) {
        return 'test';
    }

    return props.settings.stripe.mode;
});

type TestResult = { ok: boolean; message: string };

const testing = ref<'stripe' | 'openpay' | null>(null);
const testResult = ref<TestResult | null>(null);
const stripeTestResult = ref<TestResult | null>(null);

async function testConnection(provider: 'stripe' | 'openpay' = 'openpay') {
    testing.value = provider;

    if (provider === 'stripe') {
        stripeTestResult.value = null;
    } else {
        testResult.value = null;
    }

    let result: TestResult;

    try {
        result = await postJson<TestResult>(testRoute().url, { provider });
    } catch {
        result = {
            ok: false,
            message: 'No pudimos ejecutar la prueba. Intenta de nuevo.',
        };
    } finally {
        testing.value = null;
    }

    if (provider === 'stripe') {
        stripeTestResult.value = result;
    } else {
        testResult.value = result;
    }
}

const openpayOpen = ref(props.settings.default_gateway === 'openpay');

const copied = ref<string | null>(null);

async function copy(value: string) {
    try {
        await navigator.clipboard.writeText(value);
        copied.value = value;
        setTimeout(() => (copied.value = null), 2000);
    } catch {
        // Clipboard blocked — the URL stays selectable on screen.
    }
}

const dateFormat = new Intl.DateTimeFormat('es-MX', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

const verifiedLabel = computed(() =>
    props.settings.openpay.verified_at
        ? dateFormat.format(new Date(props.settings.openpay.verified_at))
        : null,
);

const gateways = [
    {
        value: 'stripe',
        title: 'Stripe',
        badge: 'Recomendada',
        body: 'Payment Element de Stripe: tarjetas de crédito y débito, Apple Pay y Google Pay en MXN, 3D Secure automático, comprobantes en PDF. Sin meses sin intereses.',
    },
    {
        value: 'openpay',
        title: 'OpenPay',
        badge: 'Secundaria',
        body: 'Formulario de tarjeta de OpenPay (BBVA). Visa, Mastercard, American Express y Carnet en MXN.',
    },
] as const;
</script>

<template>
    <Head title="Pagos" />

    <div class="w-full px-4 py-6 md:px-6 md:py-8 xl:px-8">
        <header
            class="mb-8 flex flex-col gap-4 md:flex-row md:items-end md:justify-between"
        >
            <div>
                <p class="fl-eyebrow">Configuración</p>
                <h1
                    class="mt-1 flex items-center gap-2 font-serif text-3xl font-semibold text-foreground"
                >
                    <CreditCard class="size-6 text-fl-gold-ink" />
                    Pagos
                </h1>
                <p class="mt-2 max-w-2xl text-sm text-muted-foreground">
                    Elige con qué pasarela se cobra todo lo que se compra en el
                    sitio web (tienda, pagos abiertos desde la app, fotos,
                    mensajes de ánimo y ampliaciones de espacio) y captura sus
                    llaves. Lo que guardes aquí tiene prioridad sobre la
                    configuración del servidor (.env) y aplica de inmediato,
                    también a la app.
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Badge
                    class="rounded-full px-3 py-1"
                    :class="
                        settings.stripe.configured
                            ? 'bg-emerald-600 text-white hover:bg-emerald-600'
                            : 'bg-amber-100 text-amber-900 hover:bg-amber-100'
                    "
                >
                    Stripe:
                    {{
                        settings.stripe.configured
                            ? 'configurada'
                            : 'incompleta'
                    }}
                </Badge>
                <Badge
                    v-if="settings.stripe.mode"
                    variant="secondary"
                    class="rounded-full px-3 py-1"
                    :class="
                        settings.stripe.mode === 'live'
                            ? 'bg-foreground text-background hover:bg-foreground'
                            : 'bg-violet-100 text-violet-900 hover:bg-violet-100'
                    "
                >
                    {{
                        settings.stripe.mode === 'live'
                            ? 'Stripe en producción'
                            : 'Stripe en modo prueba'
                    }}
                </Badge>
                <Badge variant="secondary" class="rounded-full px-3 py-1">
                    OpenPay:
                    {{
                        settings.openpay.configured
                            ? 'configurada'
                            : 'sin configurar'
                    }}
                </Badge>
            </div>
        </header>

        <form
            class="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1fr)_420px]"
            @submit.prevent="save"
        >
            <div class="min-w-0 space-y-6">
                <!-- Active gateway -->
                <section class="fl-card p-6">
                    <h2 class="text-base font-semibold">Pasarela activa</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Cobra el checkout de la tienda, el pago que abre la app
                        en su navegador seguro (productos físicos), las fotos,
                        los mensajes de ánimo y las ampliaciones de espacio
                        compradas en la web. Las compras digitales dentro de la
                        app siguen yendo por App Store / Google Play.
                    </p>
                    <div
                        class="mt-5 grid grid-cols-1 gap-3 md:grid-cols-2"
                        role="radiogroup"
                        aria-label="Pasarela activa"
                    >
                        <button
                            v-for="gateway in gateways"
                            :key="gateway.value"
                            type="button"
                            role="radio"
                            :aria-checked="
                                form.default_gateway === gateway.value
                            "
                            class="flex min-h-24 flex-col items-start gap-1 rounded-2xl border p-4 text-left transition"
                            :class="
                                form.default_gateway === gateway.value
                                    ? 'border-foreground bg-white ring-1 ring-foreground'
                                    : 'border-border bg-white hover:border-foreground/40'
                            "
                            @click="form.default_gateway = gateway.value"
                        >
                            <span
                                class="flex w-full items-center justify-between gap-2 font-medium"
                            >
                                <span class="flex items-center gap-2">
                                    {{ gateway.title }}
                                    <span
                                        class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                        :class="
                                            gateway.value === 'stripe'
                                                ? 'bg-fl-cream text-fl-gold-ink'
                                                : 'bg-muted text-muted-foreground'
                                        "
                                        >{{ gateway.badge }}</span
                                    >
                                </span>
                                <CircleCheck
                                    v-if="
                                        form.default_gateway === gateway.value
                                    "
                                    class="size-5 text-foreground"
                                />
                            </span>
                            <span class="text-sm text-muted-foreground">{{
                                gateway.body
                            }}</span>
                            <span
                                v-if="
                                    gateway.value === 'stripe' &&
                                    !settings.stripe.configured
                                "
                                class="mt-1 text-xs font-medium text-amber-800"
                                >Faltan llaves de Stripe (abajo).</span
                            >
                            <span
                                v-if="
                                    gateway.value === 'openpay' &&
                                    !settings.openpay.configured
                                "
                                class="mt-1 text-xs font-medium text-amber-800"
                                >Faltan llaves de OpenPay.</span
                            >
                        </button>
                    </div>
                    <InputError
                        class="mt-2"
                        :message="form.errors.default_gateway"
                    />
                </section>

                <!-- Stripe credentials -->
                <section class="fl-card p-6">
                    <div
                        class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between"
                    >
                        <div>
                            <h2
                                class="flex items-center gap-2 text-base font-semibold"
                            >
                                <KeyRound class="size-4 text-fl-gold-ink" />
                                Credenciales de Stripe
                            </h2>
                            <p class="mt-1 text-sm text-muted-foreground">
                                En Stripe: Developers → API keys. Usa las de
                                prueba (pk_test_ / sk_test_) hasta que quieras
                                cobrar de verdad.
                            </p>
                        </div>
                        <div class="flex shrink-0 items-center gap-3">
                            <span
                                v-if="stripeMode"
                                class="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium"
                                :class="
                                    stripeMode === 'live'
                                        ? 'bg-foreground text-background'
                                        : 'bg-violet-100 text-violet-900'
                                "
                            >
                                <Radio
                                    v-if="stripeMode === 'live'"
                                    class="size-3"
                                />
                                <FlaskConical v-else class="size-3" />
                                {{
                                    stripeMode === 'live'
                                        ? 'Producción'
                                        : 'Modo prueba'
                                }}
                            </span>
                            <a
                                :href="settings.stripe.dashboard_url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1 text-sm font-medium text-fl-gold-ink hover:underline"
                            >
                                Abrir Stripe <ExternalLink class="size-3.5" />
                            </a>
                        </div>
                    </div>

                    <div class="mt-6 grid grid-cols-1 gap-5">
                        <div class="grid gap-1.5">
                            <Label for="st-publishable">Llave publicable</Label>
                            <Input
                                id="st-publishable"
                                v-model="form.stripe_publishable_key"
                                autocomplete="off"
                                spellcheck="false"
                                class="h-11 font-mono"
                                :placeholder="
                                    settings.stripe.publishable_key_source ===
                                    'env'
                                        ? `${settings.stripe.publishable_key} (desde el servidor)`
                                        : 'pk_test_… o pk_live_…'
                                "
                            />
                            <p class="text-xs text-muted-foreground">
                                Se usa en el navegador para mostrar el
                                formulario de pago; es pública por diseño.
                            </p>
                            <InputError
                                :message="form.errors.stripe_publishable_key"
                            />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="st-secret">Llave secreta</Label>
                            <Input
                                id="st-secret"
                                v-model="form.stripe_secret_key"
                                type="password"
                                autocomplete="new-password"
                                spellcheck="false"
                                class="h-11 font-mono"
                                :placeholder="
                                    settings.stripe.secret_key_hint
                                        ? 'Déjala vacía para conservar la actual'
                                        : 'sk_test_… o sk_live_…'
                                "
                            />
                            <p
                                v-if="settings.stripe.secret_key_hint"
                                class="flex items-center gap-1.5 text-xs text-emerald-700"
                            >
                                <ShieldCheck class="size-3.5" />
                                {{
                                    settings.stripe.secret_key_hint
                                }}
                                configurada
                                {{
                                    settings.stripe.secret_key_source === 'env'
                                        ? '(desde el servidor)'
                                        : '(guardada cifrada)'
                                }}
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                Se guarda cifrada y nunca se vuelve a mostrar.
                            </p>
                            <InputError
                                :message="form.errors.stripe_secret_key"
                            />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="st-webhook"
                                >Secreto de firma del webhook</Label
                            >
                            <Input
                                id="st-webhook"
                                v-model="form.stripe_webhook_secret"
                                type="password"
                                autocomplete="new-password"
                                spellcheck="false"
                                class="h-11 font-mono"
                                :placeholder="
                                    settings.stripe.webhook_secret_configured
                                        ? 'Déjalo vacío para conservar el actual'
                                        : 'whsec_…'
                                "
                            />
                            <p
                                v-if="settings.stripe.webhook_secret_configured"
                                class="flex items-center gap-1.5 text-xs text-emerald-700"
                            >
                                <ShieldCheck class="size-3.5" />
                                Configurado
                                {{
                                    settings.stripe.webhook_secret_source ===
                                    'env'
                                        ? '(desde el servidor)'
                                        : '(guardado cifrado)'
                                }}
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                Aparece en Stripe al crear el webhook («Webhook
                                de Stripe» → «Signing secret»).
                            </p>
                            <InputError
                                :message="form.errors.stripe_webhook_secret"
                            />
                        </div>
                    </div>

                    <p
                        v-if="settings.stripe.mode_mismatch"
                        class="mt-4 flex items-start gap-2 rounded-xl bg-red-50 p-3 text-sm text-red-800"
                    >
                        <CircleAlert class="mt-0.5 size-4 shrink-0" />
                        La llave publicable y la secreta son de modos distintos
                        (prueba vs producción). Los pagos fallarán hasta que las
                        dos sean del mismo modo.
                    </p>

                    <label
                        v-if="
                            settings.stripe.secret_key_source === 'panel' ||
                            settings.stripe.webhook_secret_source === 'panel'
                        "
                        class="mt-4 flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"
                    >
                        <Checkbox v-model="form.stripe_clear_secrets" />
                        Borrar la llave secreta y el secreto del webhook
                        guardados aquí (se usarán los del servidor, si hay)
                    </label>

                    <p
                        class="mt-5 flex items-start gap-2 rounded-xl bg-fl-cream/60 p-3 text-xs text-foreground/80"
                    >
                        <CreditCard
                            class="mt-0.5 size-3.5 shrink-0 text-fl-gold-ink"
                        />
                        Cobro en una sola exhibición: los meses sin intereses
                        están desactivados en cada pago. Solo tarjeta (incluye
                        Apple Pay y Google Pay); 3D Secure lo pide Stripe cuando
                        el banco lo requiere.
                    </p>
                </section>

                <!-- Invoicing -->
                <section class="fl-card p-6">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <FileText class="size-4 text-fl-gold-ink" />
                        Comprobantes y facturas
                    </h2>
                    <div class="mt-4 grid gap-3">
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-xl p-2 hover:bg-muted/40"
                        >
                            <Checkbox
                                v-model="form.stripe_invoices_enabled"
                                class="mt-0.5"
                            />
                            <span>
                                <span class="block text-sm font-medium"
                                    >Comprobante de Stripe en cada pedido
                                    pagado</span
                                >
                                <span class="text-sm text-muted-foreground"
                                    >Al confirmarse el pago se genera una
                                    factura de Stripe pagada (página y PDF). El
                                    cliente la descarga desde su pedido y sus
                                    correos. Stripe puede cobrar una comisión
                                    por factura (Stripe Invoicing).</span
                                >
                            </span>
                        </label>
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-xl p-2 hover:bg-muted/40"
                        >
                            <Checkbox
                                v-model="form.invoice_requests_enabled"
                                class="mt-0.5"
                            />
                            <span>
                                <span class="block text-sm font-medium"
                                    >Permitir solicitar factura (CFDI)</span
                                >
                                <span class="text-sm text-muted-foreground"
                                    >El checkout muestra «Necesito factura» para
                                    capturar RFC, razón social, régimen fiscal,
                                    uso de CFDI y código postal. Las solicitudes
                                    aparecen en cada pedido para subir el PDF y
                                    XML timbrados.</span
                                >
                            </span>
                        </label>
                    </div>
                </section>

                <button
                    type="button"
                    class="flex w-full items-center justify-between rounded-2xl border border-dashed border-border px-5 py-4 text-left text-sm font-medium text-muted-foreground transition hover:border-foreground/40 hover:text-foreground"
                    :aria-expanded="openpayOpen"
                    @click="openpayOpen = !openpayOpen"
                >
                    <span class="flex items-center gap-2">
                        <KeyRound class="size-4" />
                        OpenPay (pasarela secundaria)
                    </span>
                    <span>{{ openpayOpen ? 'Ocultar' : 'Mostrar' }}</span>
                </button>

                <!-- OpenPay credentials (secondary gateway) -->
                <section v-show="openpayOpen" class="fl-card p-6">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2
                                class="flex items-center gap-2 text-base font-semibold"
                            >
                                <KeyRound class="size-4 text-fl-gold-ink" />
                                Credenciales de OpenPay
                            </h2>
                            <p class="mt-1 text-sm text-muted-foreground">
                                En el panel de OpenPay: Configuración → Llaves
                                de API. Usa las de sandbox mientras pruebas.
                            </p>
                        </div>
                        <a
                            :href="settings.openpay.dashboard_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex shrink-0 items-center gap-1 text-sm font-medium text-fl-gold-ink hover:underline"
                        >
                            Abrir panel <ExternalLink class="size-3.5" />
                        </a>
                    </div>

                    <div class="mt-6 grid grid-cols-1 gap-5 md:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="op-merchant">Merchant ID</Label>
                            <Input
                                id="op-merchant"
                                v-model="form.openpay_merchant_id"
                                autocomplete="off"
                                spellcheck="false"
                                class="h-11 font-mono"
                                placeholder="mzdtln0bmtms6o3kck8f"
                            />
                            <InputError
                                :message="form.errors.openpay_merchant_id"
                            />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="op-country">País</Label>
                            <Input
                                id="op-country"
                                :model-value="'México (MX)'"
                                class="h-11"
                                disabled
                            />
                            <InputError
                                :message="form.errors.openpay_country"
                            />
                        </div>
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="op-public">Llave pública</Label>
                            <Input
                                id="op-public"
                                v-model="form.openpay_public_key"
                                autocomplete="off"
                                spellcheck="false"
                                class="h-11 font-mono"
                                placeholder="pk_…"
                            />
                            <p class="text-xs text-muted-foreground">
                                Se usa en el navegador para tokenizar la
                                tarjeta; es pública por diseño.
                            </p>
                            <InputError
                                :message="form.errors.openpay_public_key"
                            />
                        </div>
                        <div class="grid gap-1.5 md:col-span-2">
                            <Label for="op-private">Llave privada</Label>
                            <Input
                                id="op-private"
                                v-model="form.openpay_private_key"
                                type="password"
                                autocomplete="new-password"
                                spellcheck="false"
                                class="h-11 font-mono"
                                :placeholder="
                                    settings.openpay.private_key_hint
                                        ? 'Déjala vacía para conservar la actual'
                                        : 'sk_…'
                                "
                            />
                            <p
                                v-if="settings.openpay.private_key_hint"
                                class="flex items-center gap-1.5 text-xs text-emerald-700"
                            >
                                <ShieldCheck class="size-3.5" />
                                {{ settings.openpay.private_key_hint }}
                                configurada
                                {{
                                    settings.openpay.private_key_source ===
                                    'env'
                                        ? '(desde el servidor)'
                                        : '(guardada cifrada)'
                                }}
                            </p>
                            <p v-else class="text-xs text-muted-foreground">
                                Se guarda cifrada y nunca se vuelve a mostrar.
                            </p>
                            <InputError
                                :message="form.errors.openpay_private_key"
                            />
                        </div>
                    </div>

                    <div class="mt-6 grid gap-3 border-t border-border pt-5">
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-xl p-2 hover:bg-muted/40"
                        >
                            <Checkbox
                                v-model="form.openpay_production_mode"
                                class="mt-0.5"
                            />
                            <span>
                                <span class="block text-sm font-medium"
                                    >Modo producción</span
                                >
                                <span class="text-sm text-muted-foreground"
                                    >Cobros reales. Desactivado = sandbox, con
                                    tarjetas de prueba y sin cargos.</span
                                >
                            </span>
                        </label>
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-xl p-2 hover:bg-muted/40"
                        >
                            <Checkbox
                                v-model="form.openpay_use_3d_secure"
                                class="mt-0.5"
                            />
                            <span>
                                <span class="block text-sm font-medium"
                                    >Usar 3D Secure en todos los cobros</span
                                >
                                <span class="text-sm text-muted-foreground"
                                    >El banco pide verificación al cliente.
                                    Desactivado, solo se usa cuando el
                                    antifraude de OpenPay rechaza un
                                    cobro.</span
                                >
                            </span>
                        </label>
                    </div>
                </section>

                <div
                    class="sticky bottom-0 z-10 -mx-4 flex flex-wrap items-center justify-end gap-3 border-t border-border bg-background/95 px-4 py-4 backdrop-blur md:static md:mx-0 md:border-0 md:bg-transparent md:p-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-sm text-emerald-700"
                    >
                        Guardado.
                    </p>
                    <Button
                        type="submit"
                        class="h-11 rounded-full px-6"
                        :disabled="form.processing"
                    >
                        <Spinner v-if="form.processing" class="size-4" />
                        Guardar configuración
                    </Button>
                </div>
            </div>

            <aside class="min-w-0 space-y-6">
                <!-- Stripe checklist -->
                <section class="fl-card p-6">
                    <h2
                        class="flex items-center justify-between gap-2 text-base font-semibold"
                    >
                        Para habilitar Stripe
                        <span class="text-sm font-medium text-muted-foreground"
                            >{{ stripeChecklistDone }}/{{
                                settings.stripe.checklist.length
                            }}</span
                        >
                    </h2>
                    <ol class="mt-4 space-y-2.5 text-sm">
                        <li
                            v-for="item in settings.stripe.checklist"
                            :key="item.key"
                            class="flex items-start gap-2"
                        >
                            <CircleCheck
                                v-if="item.done"
                                class="mt-0.5 size-4 shrink-0 text-emerald-600"
                            />
                            <CircleAlert
                                v-else
                                class="mt-0.5 size-4 shrink-0 text-amber-600"
                            />
                            <span
                                :class="
                                    item.done
                                        ? 'text-foreground'
                                        : 'text-muted-foreground'
                                "
                                >{{ item.label }}</span
                            >
                        </li>
                    </ol>
                    <p class="mt-4 text-xs text-muted-foreground">
                        Prueba con la tarjeta 4242 4242 4242 4242 (cualquier
                        fecha futura y CVC) en modo prueba. Para cobrar de
                        verdad, cambia a las llaves pk_live_ / sk_live_ y crea
                        el webhook también en modo producción.
                    </p>
                </section>

                <!-- Stripe status + test -->
                <section class="fl-card p-6">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <PlugZap class="size-4 text-fl-gold-ink" />
                        Estado de Stripe
                    </h2>
                    <div
                        v-if="settings.stripe.configured"
                        class="mt-4 flex items-start gap-2 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-900"
                    >
                        <CircleCheck class="mt-0.5 size-4 shrink-0" />
                        <span>
                            Credenciales completas.
                            <template v-if="stripeVerifiedLabel">
                                Conexión verificada el
                                {{ stripeVerifiedLabel }}.
                            </template>
                            <template v-else>
                                Aún sin probar la conexión.
                            </template>
                        </span>
                    </div>
                    <div
                        v-else
                        class="mt-4 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                    >
                        <CircleAlert class="mt-0.5 size-4 shrink-0" />
                        <span
                            >Incompleta — falta:
                            {{ settings.stripe.missing.join(', ') }}.</span
                        >
                    </div>

                    <Button
                        type="button"
                        variant="outline"
                        class="mt-4 h-11 w-full rounded-full"
                        :disabled="
                            testing !== null || !settings.stripe.secret_key_hint
                        "
                        @click="testConnection('stripe')"
                    >
                        <Spinner v-if="testing === 'stripe'" class="size-4" />
                        Probar conexión
                    </Button>
                    <p class="mt-2 text-xs text-muted-foreground">
                        Consulta la cuenta de Stripe con la llave secreta
                        guardada. No genera ningún cargo. Guarda antes de probar
                        llaves nuevas.
                    </p>
                    <p
                        v-if="stripeTestResult"
                        class="mt-3 rounded-xl px-3 py-2 text-sm"
                        :class="
                            stripeTestResult.ok
                                ? 'bg-emerald-50 text-emerald-900'
                                : 'bg-red-50 text-red-800'
                        "
                        role="status"
                    >
                        {{ stripeTestResult.message }}
                    </p>
                </section>

                <!-- Stripe webhook -->
                <section class="fl-card p-6">
                    <h2 class="flex items-center gap-2 text-base font-semibold">
                        <Webhook class="size-4 text-fl-gold-ink" />
                        Webhook de Stripe
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        En Stripe: Developers → Webhooks → «Add endpoint». Pega
                        esta URL, elige los eventos de abajo y copia el «Signing
                        secret» (whsec_…) en «Secreto de firma del webhook».
                    </p>
                    <div
                        class="mt-4 flex items-center gap-2 rounded-xl border border-border bg-muted/30 p-2 pl-3"
                    >
                        <code class="min-w-0 flex-1 truncate text-xs">{{
                            settings.stripe.webhook_url
                        }}</code>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="h-9 shrink-0 rounded-full"
                            @click="copy(settings.stripe.webhook_url)"
                        >
                            <Copy class="size-3.5" />
                            {{
                                copied === settings.stripe.webhook_url
                                    ? 'Copiado'
                                    : 'Copiar'
                            }}
                        </Button>
                    </div>
                    <p class="mt-4 text-xs font-medium text-foreground">
                        Eventos a suscribir
                    </p>
                    <ul class="mt-2 flex flex-wrap gap-1.5">
                        <li
                            v-for="event in settings.stripe.webhook_events"
                            :key="event"
                        >
                            <code
                                class="inline-block rounded-md bg-muted px-2 py-1 text-[11px]"
                                >{{ event }}</code
                            >
                        </li>
                    </ul>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="mt-2 h-9 rounded-full px-3"
                        @click="copy(settings.stripe.webhook_events.join(', '))"
                    >
                        <Copy class="size-3.5" />
                        {{
                            copied === settings.stripe.webhook_events.join(', ')
                                ? 'Copiados'
                                : 'Copiar eventos'
                        }}
                    </Button>
                    <p
                        class="mt-4 rounded-xl px-3 py-2 text-xs"
                        :class="
                            stripeLastWebhookLabel
                                ? 'bg-emerald-50 text-emerald-900'
                                : 'bg-muted/40 text-muted-foreground'
                        "
                    >
                        {{
                            stripeLastWebhookLabel
                                ? `Última notificación firmada de Stripe: ${stripeLastWebhookLabel}.`
                                : 'Todavía no llega ninguna notificación de Stripe.'
                        }}
                    </p>
                    <p class="mt-3 text-xs text-muted-foreground">
                        Aunque el webhook tarde, la confirmación del pedido
                        consulta el pago directamente en Stripe; el webhook es
                        indispensable para reembolsos y movimientos hechos desde
                        el panel de Stripe.
                    </p>
                </section>

                <template v-if="openpayOpen">
                    <!-- Checklist: "Para habilitar OpenPay" (docs/renovacion/pagos.md) -->
                    <section class="fl-card p-6">
                        <h2
                            class="flex items-center justify-between gap-2 text-base font-semibold"
                        >
                            Para habilitar OpenPay
                            <span
                                class="text-sm font-medium text-muted-foreground"
                                >{{ checklistDone }}/{{
                                    settings.openpay.checklist.length
                                }}</span
                            >
                        </h2>
                        <ol class="mt-4 space-y-2.5 text-sm">
                            <li
                                v-for="item in settings.openpay.checklist"
                                :key="item.key"
                                class="flex items-start gap-2"
                            >
                                <CircleCheck
                                    v-if="item.done"
                                    class="mt-0.5 size-4 shrink-0 text-emerald-600"
                                />
                                <CircleAlert
                                    v-else
                                    class="mt-0.5 size-4 shrink-0 text-amber-600"
                                />
                                <span
                                    :class="
                                        item.done
                                            ? 'text-foreground'
                                            : 'text-muted-foreground'
                                    "
                                    >{{ item.label }}</span
                                >
                            </li>
                        </ol>
                        <p class="mt-4 text-xs text-muted-foreground">
                            Prueba primero en sandbox con las tarjetas de prueba
                            de OpenPay; activa "Modo producción" solo cuando
                            OpenPay haya aprobado tu cuenta y tengas las llaves
                            de producción.
                        </p>
                    </section>

                    <!-- Status + test -->
                    <section class="fl-card p-6">
                        <h2
                            class="flex items-center gap-2 text-base font-semibold"
                        >
                            <PlugZap class="size-4 text-fl-gold-ink" />
                            Estado de OpenPay
                        </h2>
                        <div
                            v-if="settings.openpay.configured"
                            class="mt-4 flex items-start gap-2 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-900"
                        >
                            <CircleCheck class="mt-0.5 size-4 shrink-0" />
                            <span>
                                Credenciales completas.
                                <template v-if="verifiedLabel">
                                    Conexión verificada el {{ verifiedLabel }}.
                                </template>
                                <template v-else>
                                    Aún sin probar la conexión.
                                </template>
                            </span>
                        </div>
                        <div
                            v-else
                            class="mt-4 flex items-start gap-2 rounded-xl bg-amber-50 p-3 text-sm text-amber-900"
                        >
                            <CircleAlert class="mt-0.5 size-4 shrink-0" />
                            <span
                                >Incompleta — falta:
                                {{ settings.openpay.missing.join(', ') }}.</span
                            >
                        </div>

                        <Button
                            type="button"
                            variant="outline"
                            class="mt-4 h-11 w-full rounded-full"
                            :disabled="
                                testing !== null || !settings.openpay.configured
                            "
                            @click="testConnection('openpay')"
                        >
                            <Spinner
                                v-if="testing === 'openpay'"
                                class="size-4"
                            />
                            Probar conexión
                        </Button>
                        <p class="mt-2 text-xs text-muted-foreground">
                            Consulta los datos del comercio en OpenPay con las
                            llaves guardadas. No genera ningún cargo. Guarda
                            antes de probar llaves nuevas.
                        </p>
                        <p
                            v-if="testResult"
                            class="mt-3 rounded-xl px-3 py-2 text-sm"
                            :class="
                                testResult.ok
                                    ? 'bg-emerald-50 text-emerald-900'
                                    : 'bg-red-50 text-red-800'
                            "
                            role="status"
                        >
                            {{ testResult.message }}
                        </p>
                    </section>

                    <!-- Webhook -->
                    <section class="fl-card p-6">
                        <h2
                            class="flex items-center gap-2 text-base font-semibold"
                        >
                            <Webhook class="size-4 text-fl-gold-ink" />
                            Webhook de OpenPay
                        </h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Pégalo en el panel de OpenPay → Configuración →
                            Webhooks. Al guardarlo, OpenPay envía un código de
                            verificación que aparecerá aquí (recarga la página)
                            para que lo captures en su panel.
                        </p>
                        <div
                            class="mt-4 flex items-center gap-2 rounded-xl border border-border bg-muted/30 p-2 pl-3"
                        >
                            <code class="min-w-0 flex-1 truncate text-xs">{{
                                settings.openpay.webhook_url
                            }}</code>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                class="h-9 shrink-0 rounded-full"
                                @click="copy(settings.openpay.webhook_url)"
                            >
                                <Copy class="size-3.5" />
                                {{
                                    copied === settings.openpay.webhook_url
                                        ? 'Copiado'
                                        : 'Copiar'
                                }}
                            </Button>
                        </div>
                        <div
                            v-if="settings.openpay.webhook_verification"
                            class="mt-4 rounded-xl border border-fl-gold/40 bg-fl-cream/60 p-3"
                        >
                            <p class="text-xs text-muted-foreground">
                                Código de verificación recibido
                            </p>
                            <div
                                class="mt-1 flex items-center justify-between gap-2"
                            >
                                <code
                                    class="legacy-numeric text-base font-semibold"
                                    >{{
                                        settings.openpay.webhook_verification
                                            .code
                                    }}</code
                                >
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="h-9 rounded-full"
                                    @click="
                                        copy(
                                            settings.openpay
                                                .webhook_verification.code,
                                        )
                                    "
                                >
                                    <Copy class="size-3.5" />
                                    {{
                                        copied ===
                                        settings.openpay.webhook_verification
                                            .code
                                            ? 'Copiado'
                                            : 'Copiar'
                                    }}
                                </Button>
                            </div>
                        </div>
                        <!-- HTTP Basic credentials (OpenPay's only webhook auth) -->
                        <div
                            class="mt-5 grid gap-3 border-t border-border pt-5"
                        >
                            <p class="text-sm font-medium">
                                Usuario y contraseña del webhook
                            </p>
                            <p class="text-xs text-muted-foreground">
                                Al crear el webhook en OpenPay, activa la
                                autenticación básica y escribe exactamente los
                                mismos datos. Las notificaciones sin ellos se
                                rechazan (401).
                            </p>
                            <div class="grid gap-1.5">
                                <Label for="op-wh-user">Usuario</Label>
                                <Input
                                    id="op-wh-user"
                                    v-model="form.openpay_webhook_user"
                                    autocomplete="off"
                                    spellcheck="false"
                                    class="h-11 font-mono"
                                    placeholder="openpay-webhook"
                                />
                                <InputError
                                    :message="form.errors.openpay_webhook_user"
                                />
                            </div>
                            <div class="grid gap-1.5">
                                <Label for="op-wh-pass">Contraseña</Label>
                                <Input
                                    id="op-wh-pass"
                                    v-model="form.openpay_webhook_password"
                                    type="password"
                                    autocomplete="new-password"
                                    spellcheck="false"
                                    class="h-11 font-mono"
                                    :placeholder="
                                        settings.openpay.webhook_auth.configured
                                            ? 'Déjala vacía para conservar la actual'
                                            : 'Mínimo 12 caracteres'
                                    "
                                />
                                <InputError
                                    :message="
                                        form.errors.openpay_webhook_password
                                    "
                                />
                            </div>
                            <p
                                v-if="settings.openpay.webhook_auth.configured"
                                class="flex items-center gap-1.5 text-xs text-emerald-700"
                            >
                                <ShieldCheck class="size-3.5" />
                                Autenticación activa
                                {{
                                    settings.openpay.webhook_auth.source ===
                                    'env'
                                        ? '(desde el servidor)'
                                        : '(contraseña guardada cifrada)'
                                }}
                            </p>
                            <p v-else class="text-xs text-amber-800">
                                Sin autenticación: recomendado configurarla.
                            </p>
                            <label
                                v-if="
                                    settings.openpay.webhook_auth.source ===
                                    'panel'
                                "
                                class="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground"
                            >
                                <Checkbox
                                    v-model="form.openpay_webhook_clear"
                                />
                                Quitar usuario y contraseña al guardar
                            </label>
                        </div>

                        <p
                            class="mt-4 rounded-xl px-3 py-2 text-xs"
                            :class="
                                lastWebhookLabel
                                    ? 'bg-emerald-50 text-emerald-900'
                                    : 'bg-muted/40 text-muted-foreground'
                            "
                        >
                            {{
                                lastWebhookLabel
                                    ? `Última notificación de OpenPay: ${lastWebhookLabel}.`
                                    : 'Todavía no llega ninguna notificación de OpenPay.'
                            }}
                        </p>
                        <p class="mt-3 text-xs text-muted-foreground">
                            Aunque el webhook no esté activo, la tienda confirma
                            cada pago consultando el cargo directamente en
                            OpenPay.
                        </p>
                    </section>
                </template>
            </aside>
        </form>
    </div>
</template>
