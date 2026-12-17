<script setup lang="ts">
/**
 * Comprobante de pago (Stripe invoice / receipt) and factura (CFDI) of an
 * order — confirmation page and "Mis pedidos". Links only: the Stripe
 * pages are Stripe-hosted, the CFDI files come from authorized routes.
 */
import { Download, FileText, Receipt } from '@lucide/vue';
import { computed } from 'vue';

export type OrderInvoiceState = {
    invoice_url: string | null;
    invoice_pdf_url: string | null;
    receipt_url: string | null;
    requested: boolean;
    cfdi_status: 'pending' | 'issued' | 'cancelled' | null;
    cfdi_pdf_url: string | null;
    cfdi_xml_url: string | null;
};

const props = defineProps<{
    invoice: OrderInvoiceState;
    /** Paid already: otherwise the receipt is "on its way". */
    paid: boolean;
}>();

const hasReceipt = computed(
    () =>
        !!(
            props.invoice.invoice_pdf_url ||
            props.invoice.invoice_url ||
            props.invoice.receipt_url
        ),
);

const linkClass =
    'inline-flex min-h-11 items-center gap-2 rounded-full border border-border bg-white px-4 text-sm font-medium transition hover:border-foreground/40';
</script>

<template>
    <section v-if="paid" class="fl-card p-6">
        <h2 class="flex items-center gap-2 text-base font-semibold">
            <Receipt class="size-4 text-fl-gold-ink" />
            {{ $t('Comprobante y factura') }}
        </h2>

        <div v-if="hasReceipt" class="mt-4 flex flex-wrap gap-2">
            <a
                v-if="invoice.invoice_pdf_url"
                :href="invoice.invoice_pdf_url"
                target="_blank"
                rel="noopener noreferrer"
                :class="linkClass"
            >
                <Download class="size-4" />
                {{ $t('Descargar comprobante (PDF)') }}
            </a>
            <a
                v-if="invoice.invoice_url"
                :href="invoice.invoice_url"
                target="_blank"
                rel="noopener noreferrer"
                :class="linkClass"
            >
                <FileText class="size-4" />
                {{ $t('Ver comprobante') }}
            </a>
            <a
                v-else-if="invoice.receipt_url"
                :href="invoice.receipt_url"
                target="_blank"
                rel="noopener noreferrer"
                :class="linkClass"
            >
                <FileText class="size-4" />
                {{ $t('Ver recibo de pago') }}
            </a>
        </div>
        <p v-else class="mt-2 text-sm text-muted-foreground">
            {{
                $t(
                    'Tu comprobante de pago estará aquí en unos minutos y también te llega por correo.',
                )
            }}
        </p>

        <div
            v-if="invoice.requested"
            class="mt-5 border-t border-border pt-4 text-sm"
        >
            <p class="font-medium">{{ $t('Factura (CFDI)') }}</p>
            <div
                v-if="invoice.cfdi_status === 'issued'"
                class="mt-3 flex flex-wrap gap-2"
            >
                <a
                    v-if="invoice.cfdi_pdf_url"
                    :href="invoice.cfdi_pdf_url"
                    :class="linkClass"
                >
                    <Download class="size-4" /> {{ $t('Factura PDF') }}
                </a>
                <a
                    v-if="invoice.cfdi_xml_url"
                    :href="invoice.cfdi_xml_url"
                    :class="linkClass"
                >
                    <Download class="size-4" /> {{ $t('Factura XML') }}
                </a>
                <p
                    v-if="!invoice.cfdi_pdf_url && !invoice.cfdi_xml_url"
                    class="text-muted-foreground"
                >
                    {{ $t('Tu factura fue emitida y se envió a tu correo.') }}
                </p>
            </div>
            <p
                v-else-if="invoice.cfdi_status === 'cancelled'"
                class="mt-1 text-muted-foreground"
            >
                {{ $t('La factura de este pedido fue cancelada.') }}
            </p>
            <p v-else class="mt-1 text-muted-foreground">
                {{
                    $t(
                        'Recibimos tus datos fiscales. Te enviaremos la factura en cuanto esté timbrada (normalmente en 72 horas hábiles).',
                    )
                }}
            </p>
        </div>
    </section>
</template>
