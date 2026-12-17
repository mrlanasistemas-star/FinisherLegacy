<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { ExternalLink, Settings, Smartphone } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { update as updateAppLinks } from '@/routes/admin/settings/app-links';

const page = usePage();
const isSuperAdmin = computed(() => page.props.auth?.isSuperAdmin === true);

type AppLinkValues = {
    play_store_url: string | null;
    app_store_url: string | null;
    android_package: string | null;
};

const props = defineProps<{
    commerce: {
        default_currency: string;
        default_inventory_location_slug: string;
        order_payment_expiry_minutes: number;
        coupon_reservation_minutes: number;
    };
    media: {
        free_images_per_participation: number;
        free_videos_per_participation: number;
        max_image_bytes: number;
        max_video_bytes: number;
    };
    payments: { stripe_configured: boolean };
    apiVersion: string;
    appLinks: {
        stored: AppLinkValues;
        effective: AppLinkValues & {
            fallback_url: string;
            android_published: boolean;
            ios_published: boolean;
        };
        env: AppLinkValues;
        can_edit: boolean;
    };
}>();

// Store links of the mobile app: shown to whoever taps a Tag without the
// app (banner on /t/{code}). Empty = .env value, then the /app landing.
const appForm = useForm({
    play_store_url: props.appLinks.stored.play_store_url ?? '',
    app_store_url: props.appLinks.stored.app_store_url ?? '',
    android_package: props.appLinks.stored.android_package ?? '',
});

function saveAppLinks() {
    appForm.submit(updateAppLinks(), { preserveScroll: true });
}

function mb(bytes: number): string {
    return `${Math.round(bytes / 1024 / 1024)} MB`;
}
</script>

<template>
    <Head title="Configuración" />

    <div class="w-full px-4 py-6 md:px-6 md:py-8 xl:px-8">
        <h1
            class="mb-1 flex items-center gap-2 text-xl font-bold text-foreground"
        >
            <Settings class="size-5 text-fl-gold-ink" />
            Ajustes
        </h1>
        <p class="mb-6 text-sm text-muted-foreground">
            Solo lectura (salvo los enlaces de la app móvil) — estos valores se
            cambian en la configuración del servidor.
        </p>

        <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
            <section class="rounded-xl border border-border bg-card/30 p-5">
                <h2
                    class="mb-3 text-sm font-semibold text-muted-foreground uppercase"
                >
                    Comercio
                </h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Moneda por defecto
                        </dt>
                        <dd class="text-foreground">
                            {{ commerce.default_currency }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Ubicación de inventario
                        </dt>
                        <dd class="text-foreground">
                            {{ commerce.default_inventory_location_slug }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Expiración de pago
                        </dt>
                        <dd class="text-foreground">
                            {{ commerce.order_payment_expiry_minutes }} min
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">Reserva de cupón</dt>
                        <dd class="text-foreground">
                            {{ commerce.coupon_reservation_minutes }} min
                        </dd>
                    </div>
                </dl>
            </section>

            <section class="rounded-xl border border-border bg-card/30 p-5">
                <h2
                    class="mb-3 text-sm font-semibold text-muted-foreground uppercase"
                >
                    Media de evento
                </h2>
                <dl class="space-y-2 text-sm">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Fotos gratis por participación
                        </dt>
                        <dd class="text-foreground">
                            {{ media.free_images_per_participation }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Video gratis por participación
                        </dt>
                        <dd class="text-foreground">
                            {{ media.free_videos_per_participation }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Tamaño máx. de imagen
                        </dt>
                        <dd class="text-foreground">
                            {{ mb(media.max_image_bytes) }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            Tamaño máx. de video
                        </dt>
                        <dd class="text-foreground">
                            {{ mb(media.max_video_bytes) }}
                        </dd>
                    </div>
                </dl>
            </section>

            <section class="rounded-xl border border-border bg-card/30 p-5">
                <h2
                    class="mb-3 text-sm font-semibold text-muted-foreground uppercase"
                >
                    Pagos
                </h2>
                <div class="flex items-center justify-between text-sm">
                    <span class="text-muted-foreground">Stripe</span>
                    <Badge
                        variant="outline"
                        :class="
                            payments.stripe_configured
                                ? 'border-emerald-500/30 text-emerald-700'
                                : 'border-amber-500/30 text-amber-700'
                        "
                    >
                        {{
                            payments.stripe_configured
                                ? 'Configurado'
                                : 'Sin configurar'
                        }}
                    </Badge>
                </div>
                <p
                    v-if="!payments.stripe_configured"
                    class="mt-2 text-xs text-muted-foreground/80"
                >
                    El pago en línea se comportará de forma segura mostrando "no
                    disponible" hasta que existan llaves reales de Stripe.
                </p>
            </section>

            <section class="rounded-xl border border-border bg-card/30 p-5">
                <h2
                    class="mb-3 text-sm font-semibold text-muted-foreground uppercase"
                >
                    Técnico
                </h2>
                <div class="flex justify-between text-sm">
                    <span class="text-muted-foreground"
                        >Versión para la app móvil</span
                    ><span class="text-foreground">{{ apiVersion }}</span>
                </div>
                <!-- cross-agent: /horizon is configured by A1 (queue dashboard). -->
                <a
                    v-if="isSuperAdmin"
                    href="/horizon"
                    target="_blank"
                    rel="noopener"
                    class="mt-3 inline-flex min-h-9 items-center gap-1.5 text-sm font-medium text-fl-gold-ink hover:underline"
                >
                    Estado de las colas de trabajo
                    <ExternalLink class="size-3.5" />
                </a>
            </section>
            <section
                class="rounded-xl border border-border bg-card/30 p-5 md:col-span-2"
            >
                <h2
                    class="mb-1 flex items-center gap-2 text-sm font-semibold text-muted-foreground uppercase"
                >
                    <Smartphone class="size-4" /> App móvil
                </h2>
                <p class="mb-4 text-sm text-muted-foreground">
                    Si alguien toca un Tag y no tiene la app, la página le
                    ofrece descargarla (Android → Google Play, iPhone → App
                    Store). Mientras un enlace esté vacío, el botón lleva a
                    <a
                        :href="appLinks.effective.fallback_url"
                        target="_blank"
                        rel="noopener"
                        class="font-medium text-fl-gold-ink hover:underline"
                        >la página de la app</a
                    >. La app también los lee de
                    <code class="text-xs">/api/v1/app/links</code>.
                </p>

                <div class="mb-4 flex flex-wrap gap-2 text-xs">
                    <Badge
                        variant="outline"
                        :class="
                            appLinks.effective.android_published
                                ? 'border-emerald-500/30 text-emerald-700'
                                : 'border-amber-500/30 text-amber-700'
                        "
                    >
                        Google Play:
                        {{
                            appLinks.effective.android_published
                                ? 'publicada'
                                : 'aún no (lleva a /app)'
                        }}
                    </Badge>
                    <Badge
                        variant="outline"
                        :class="
                            appLinks.effective.ios_published
                                ? 'border-emerald-500/30 text-emerald-700'
                                : 'border-amber-500/30 text-amber-700'
                        "
                    >
                        App Store:
                        {{
                            appLinks.effective.ios_published
                                ? 'publicada'
                                : 'aún no (lleva a /app)'
                        }}
                    </Badge>
                </div>

                <form
                    class="grid grid-cols-1 gap-4 md:grid-cols-3"
                    @submit.prevent="saveAppLinks"
                >
                    <div class="grid gap-2">
                        <Label for="play_store_url"
                            >Enlace de Google Play</Label
                        >
                        <Input
                            id="play_store_url"
                            v-model="appForm.play_store_url"
                            type="url"
                            inputmode="url"
                            :disabled="!appLinks.can_edit"
                            :placeholder="
                                appLinks.env.play_store_url ??
                                'https://play.google.com/store/apps/details?id=com.finisherlegacy.app'
                            "
                        />
                        <InputError :message="appForm.errors.play_store_url" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="app_store_url">Enlace de App Store</Label>
                        <Input
                            id="app_store_url"
                            v-model="appForm.app_store_url"
                            type="url"
                            inputmode="url"
                            :disabled="!appLinks.can_edit"
                            :placeholder="
                                appLinks.env.app_store_url ??
                                'https://apps.apple.com/mx/app/finisher-legacy/id…'
                            "
                        />
                        <InputError :message="appForm.errors.app_store_url" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="android_package">Paquete de Android</Label>
                        <Input
                            id="android_package"
                            v-model="appForm.android_package"
                            :disabled="!appLinks.can_edit"
                            :placeholder="
                                appLinks.env.android_package ??
                                'com.finisherlegacy.app'
                            "
                        />
                        <InputError :message="appForm.errors.android_package" />
                    </div>
                    <div
                        v-if="appLinks.can_edit"
                        class="flex flex-col gap-2 sm:flex-row sm:items-center md:col-span-3"
                    >
                        <Button
                            type="submit"
                            class="h-10"
                            :disabled="appForm.processing"
                        >
                            <Spinner v-if="appForm.processing" /> Guardar
                            enlaces
                        </Button>
                        <p class="text-xs text-muted-foreground">
                            Vacío = se usa el valor del servidor
                            (FINISHER_PLAY_STORE_URL / FINISHER_APP_STORE_URL).
                        </p>
                    </div>
                </form>
            </section>
        </div>
    </div>
</template>
