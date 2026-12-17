<script setup lang="ts">
/**
 * Admin order → "Comprobante y factura": the Stripe comprobante (hosted
 * page / PDF / receipt) and the CFDI the customer requested at checkout —
 * fiscal data, status (pendiente / emitida / cancelada), upload of the
 * stamped PDF + XML, and "Timbrar con PAC" once a PAC is plugged in
 * (App\Contracts\Commerce\CfdiIssuer). Admin is Spanish only.
 */
import { useForm, router } from '@inertiajs/vue3';
import {
    Copy,
    Download,
    ExternalLink,
    FileText,
    Receipt,
    Stamp,
} from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

export type AdminOrderInvoice = {
    requested: boolean;
    billing: {
        rfc: string;
        name: string;
        regime: string;
        use: string;
        postal_code: string;
        email: string | null;
        regime_label: string | null;
        use_label: string | null;
    } | null;
    cfdi_status: 'pending' | 'issued' | 'cancelled' | null;
    cfdi_uuid: string | null;
    cfdi_issued_at: string | null;
    cfdi_pdf_url: string | null;
    cfdi_xml_url: string | null;
    pac_available: boolean;
    stripe_invoice_url: string | null;
    stripe_invoice_pdf_url: string | null;
    receipt_url: string | null;
    stripe_paid: boolean;
};

const props = defineProps<{
    orderUuid: string;
    invoice: AdminOrderInvoice;
    canManage: boolean;
}>();

const statusLabel: Record<string, string> = {
    pending: 'Factura pendiente',
    issued: 'Factura emitida',
    cancelled: 'Factura cancelada',
};
const statusClass: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-900',
    issued: 'bg-emerald-100 text-emerald-900',
    cancelled: 'bg-muted text-muted-foreground',
};

const form = useForm<{
    status: 'pending' | 'issued' | 'cancelled';
    cfdi_uuid: string;
    pdf: File | null;
    xml: File | null;
}>({
    status: 'issued',
    cfdi_uuid: props.invoice.cfdi_uuid ?? '',
    pdf: null,
    xml: null,
});

function submit(status: 'pending' | 'issued' | 'cancelled' = 'issued') {
    form.status = status;
    form.post(`/admin/orders/${props.orderUuid}/factura`, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => form.reset('pdf', 'xml'),
    });
}

const busy = ref<'pac' | 'stripe' | null>(null);

function post(path: string, kind: 'pac' | 'stripe') {
    busy.value = kind;
    router.post(
        `/admin/orders/${props.orderUuid}/factura/${path}`,
        {},
        { preserveScroll: true, onFinish: () => (busy.value = null) },
    );
}

const copied = ref(false);

async function copyBilling() {
    const b = props.invoice.billing;

    if (!b) {
        return;
    }

    try {
        await navigator.clipboard.writeText(
            [
                `RFC: ${b.rfc}`,
                `Razón social: ${b.name}`,
                `Régimen: ${b.regime_label ?? b.regime}`,
                `Uso CFDI: ${b.use_label ?? b.use}`,
                `CP fiscal: ${b.postal_code}`,
                b.email ? `Correo: ${b.email}` : '',
            ]
                .filter(Boolean)
                .join('\n'),
        );
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
    } catch {
        // Clipboard blocked: the data stays selectable on screen.
    }
}

const dateFormat = new Intl.DateTimeFormat('es-MX', {
    dateStyle: 'medium',
    timeStyle: 'short',
});

const linkClass =
    'inline-flex min-h-9 items-center gap-1.5 rounded-full border border-border bg-white px-3 text-xs font-medium hover:border-foreground/40';
</script>

<template>
    <section class="space-y-3">
        <h2
            class="flex items-center gap-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase"
        >
            <Receipt class="size-4" />
            Comprobante y factura
        </h2>

        <!-- Stripe comprobante -->
        <div
            class="rounded-lg border border-border bg-background/40 p-3 text-sm"
        >
            <p class="font-medium">Comprobante de Stripe</p>
            <div
                v-if="
                    invoice.stripe_invoice_pdf_url ||
                    invoice.stripe_invoice_url ||
                    invoice.receipt_url
                "
                class="mt-2 flex flex-wrap gap-2"
            >
                <a
                    v-if="invoice.stripe_invoice_pdf_url"
                    :href="invoice.stripe_invoice_pdf_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :class="linkClass"
                    ><Download class="size-3.5" /> PDF</a
                >
                <a
                    v-if="invoice.stripe_invoice_url"
                    :href="invoice.stripe_invoice_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :class="linkClass"
                    ><ExternalLink class="size-3.5" /> Página del comprobante</a
                >
                <a
                    v-if="invoice.receipt_url"
                    :href="invoice.receipt_url"
                    target="_blank"
                    rel="noopener noreferrer"
                    :class="linkClass"
                    ><FileText class="size-3.5" /> Recibo del cargo</a
                >
            </div>
            <p v-else class="mt-1 text-xs text-muted-foreground">
                {{
                    invoice.stripe_paid
                        ? 'Se genera unos minutos después del pago.'
                        : 'Disponible cuando el pedido se paga con Stripe.'
                }}
            </p>
            <Button
                v-if="
                    canManage &&
                    invoice.stripe_paid &&
                    !invoice.stripe_invoice_url
                "
                variant="outline"
                size="sm"
                class="mt-2 h-9 rounded-full"
                :disabled="busy !== null"
                @click="post('comprobante-stripe', 'stripe')"
            >
                <Spinner v-if="busy === 'stripe'" class="size-3.5" />
                Generar comprobante ahora
            </Button>
        </div>

        <!-- CFDI -->
        <div
            class="rounded-lg border border-border bg-background/40 p-3 text-sm"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="font-medium">Factura (CFDI)</p>
                <span
                    v-if="invoice.requested && invoice.cfdi_status"
                    class="rounded-full px-2.5 py-0.5 text-xs font-medium"
                    :class="statusClass[invoice.cfdi_status]"
                    >{{ statusLabel[invoice.cfdi_status] }}</span
                >
            </div>

            <p
                v-if="!invoice.requested"
                class="mt-1 text-xs text-muted-foreground"
            >
                El cliente no pidió factura en el checkout.
            </p>

            <template v-else>
                <dl
                    v-if="invoice.billing"
                    class="mt-3 grid grid-cols-1 gap-x-4 gap-y-1.5 text-xs sm:grid-cols-[auto_1fr]"
                >
                    <dt class="text-muted-foreground">RFC</dt>
                    <dd class="font-mono font-medium">
                        {{ invoice.billing.rfc }}
                    </dd>
                    <dt class="text-muted-foreground">Razón social</dt>
                    <dd>{{ invoice.billing.name }}</dd>
                    <dt class="text-muted-foreground">Régimen fiscal</dt>
                    <dd>
                        {{
                            invoice.billing.regime_label ??
                            invoice.billing.regime
                        }}
                    </dd>
                    <dt class="text-muted-foreground">Uso del CFDI</dt>
                    <dd>
                        {{ invoice.billing.use_label ?? invoice.billing.use }}
                    </dd>
                    <dt class="text-muted-foreground">CP fiscal</dt>
                    <dd>{{ invoice.billing.postal_code }}</dd>
                    <template v-if="invoice.billing.email">
                        <dt class="text-muted-foreground">Correo</dt>
                        <dd>{{ invoice.billing.email }}</dd>
                    </template>
                </dl>
                <Button
                    variant="ghost"
                    size="sm"
                    class="mt-2 h-8 rounded-full px-3 text-xs"
                    @click="copyBilling"
                >
                    <Copy class="size-3.5" />
                    {{ copied ? 'Copiado' : 'Copiar datos fiscales' }}
                </Button>

                <div
                    v-if="invoice.cfdi_status === 'issued'"
                    class="mt-3 flex flex-wrap items-center gap-2 border-t border-border pt-3"
                >
                    <a
                        v-if="invoice.cfdi_pdf_url"
                        :href="invoice.cfdi_pdf_url"
                        :class="linkClass"
                        ><Download class="size-3.5" /> PDF</a
                    >
                    <a
                        v-if="invoice.cfdi_xml_url"
                        :href="invoice.cfdi_xml_url"
                        :class="linkClass"
                        ><Download class="size-3.5" /> XML</a
                    >
                    <span
                        v-if="invoice.cfdi_uuid"
                        class="font-mono text-[11px] text-muted-foreground"
                    >
                        UUID {{ invoice.cfdi_uuid }}
                    </span>
                    <span
                        v-if="invoice.cfdi_issued_at"
                        class="text-[11px] text-muted-foreground"
                    >
                        ·
                        {{
                            dateFormat.format(new Date(invoice.cfdi_issued_at))
                        }}
                    </span>
                </div>

                <form
                    v-if="canManage"
                    class="mt-3 grid gap-3 border-t border-border pt-3"
                    @submit.prevent="submit('issued')"
                >
                    <p class="text-xs text-muted-foreground">
                        Timbra la factura con tu PAC o portal del SAT y sube
                        aquí el PDF y el XML; el cliente la descarga desde su
                        pedido.
                    </p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="cfdi-pdf" class="text-xs">PDF</Label>
                            <Input
                                id="cfdi-pdf"
                                type="file"
                                accept="application/pdf,.pdf"
                                class="h-10 text-xs"
                                @input="
                                    form.pdf =
                                        ($event.target as HTMLInputElement)
                                            .files?.[0] ?? null
                                "
                            />
                            <p
                                v-if="form.errors.pdf"
                                class="text-xs text-red-700"
                            >
                                {{ form.errors.pdf }}
                            </p>
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="cfdi-xml" class="text-xs"
                                >XML timbrado</Label
                            >
                            <Input
                                id="cfdi-xml"
                                type="file"
                                accept=".xml,text/xml,application/xml"
                                class="h-10 text-xs"
                                @input="
                                    form.xml =
                                        ($event.target as HTMLInputElement)
                                            .files?.[0] ?? null
                                "
                            />
                            <p
                                v-if="form.errors.xml"
                                class="text-xs text-red-700"
                            >
                                {{ form.errors.xml }}
                            </p>
                        </div>
                        <div class="grid gap-1.5 sm:col-span-2">
                            <Label for="cfdi-uuid" class="text-xs"
                                >Folio fiscal (UUID) — se lee del XML si lo
                                dejas vacío</Label
                            >
                            <Input
                                id="cfdi-uuid"
                                v-model="form.cfdi_uuid"
                                class="h-10 font-mono text-xs uppercase"
                                placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"
                            />
                            <p
                                v-if="form.errors.cfdi_uuid"
                                class="text-xs text-red-700"
                            >
                                {{ form.errors.cfdi_uuid }}
                            </p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            size="sm"
                            class="h-9 rounded-full"
                            :disabled="form.processing"
                        >
                            <Spinner v-if="form.processing" class="size-3.5" />
                            Guardar y marcar emitida
                        </Button>
                        <Button
                            v-if="invoice.pac_available"
                            type="button"
                            variant="outline"
                            size="sm"
                            class="h-9 rounded-full"
                            :disabled="busy !== null"
                            @click="post('timbrar', 'pac')"
                        >
                            <Spinner v-if="busy === 'pac'" class="size-3.5" />
                            <Stamp v-else class="size-3.5" />
                            Timbrar con PAC
                        </Button>
                        <Button
                            v-if="invoice.cfdi_status !== 'pending'"
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="h-9 rounded-full"
                            :disabled="form.processing"
                            @click="submit('pending')"
                        >
                            Volver a pendiente
                        </Button>
                        <Button
                            v-if="invoice.cfdi_status === 'issued'"
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="h-9 rounded-full text-red-700"
                            :disabled="form.processing"
                            @click="submit('cancelled')"
                        >
                            Marcar cancelada
                        </Button>
                    </div>
                </form>
            </template>
        </div>
    </section>
</template>
