<?php

namespace App\Actions\Commerce;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Services\Commerce\Payments\StripePaymentGateway;
use Stripe\StripeClient;

/**
 * Comprobante de Stripe for a paid Stripe order (docs/STRIPE.md §Facturas).
 *
 * The web/app checkouts use the Payment Element (PaymentIntent first), so
 * Stripe's Checkout-only `invoice_creation` doesn't apply. Instead, once
 * the order is paid: find-or-create the buyer's Stripe Customer, build a
 * draft Invoice with one line per order item (+ shipping, − discount),
 * finalize it and mark it paid `paid_out_of_band` (the money already moved
 * through the PaymentIntent — nothing is charged twice). Stores the hosted
 * page + PDF on the Order, plus the charge's `receipt_url`.
 *
 * Idempotent: an Order with `stripe_invoice_id` is skipped; Stripe calls
 * carry idempotency keys per order. If the lines don't add up to the paid
 * total the invoice is NOT created (the receipt_url still is) — the
 * comprobante must never disagree with the charge.
 *
 * This is a payment receipt, not a CFDI: the Mexican tax invoice is the
 * separate "Necesito factura" flow (App\Contracts\Commerce\CfdiIssuer).
 */
class IssueStripeInvoice
{
    public function __construct(private readonly StripePaymentGateway $gateway) {}

    public function handle(Order $order): Order
    {
        $order->refresh()->loadMissing(['items', 'user']);

        $payment = $order->payments()
            ->where('provider', PaymentProvider::Stripe)
            ->where('status', PaymentStatus::Paid)
            ->latest('id')
            ->first();

        if (! $payment instanceof Payment) {
            return $order;
        }

        if (blank($order->receipt_url)) {
            $receipt = $this->gateway->receiptUrl($payment);

            if ($receipt !== null) {
                $order->update(['receipt_url' => $receipt]);
            }
        }

        if (filled($order->stripe_invoice_id) || ! config('finisher.payments.invoices.stripe_enabled', true)) {
            return $order;
        }

        $lines = $this->lines($order);

        if (array_sum(array_column($lines, 'amount')) !== $order->total_minor) {
            report(new \RuntimeException("Comprobante Stripe omitido: las partidas no suman el total del pedido {$order->order_number}."));

            return $order;
        }

        $client = $this->gateway->stripe();
        $customer = $this->customerId($client, $order);
        $currency = strtolower($order->currency);
        $key = 'invoice-'.$order->uuid;

        $invoice = $client->invoices->create(array_filter([
            'customer' => $customer,
            'currency' => $currency,
            'collection_method' => 'charge_automatically',
            'auto_advance' => false,
            'pending_invoice_items_behavior' => 'exclude',
            'description' => __('Pedido :number', ['number' => $order->order_number]),
            'custom_fields' => $this->customFields($order, $payment),
            'footer' => (string) config('finisher.payments.merchant_display_name', 'Finisher Legacy'),
            'metadata' => ['order_uuid' => $order->uuid, 'order_number' => $order->order_number, 'payment_intent' => (string) $payment->provider_reference],
        ]), ['idempotency_key' => $key]);

        foreach ($lines as $i => $line) {
            $client->invoiceItems->create([
                'customer' => $customer,
                'invoice' => $invoice->id,
                'currency' => $currency,
                'amount' => $line['amount'],
                'description' => mb_substr($line['description'], 0, 250),
            ], ['idempotency_key' => "{$key}-line-{$i}"]);
        }

        $invoice = $client->invoices->finalizeInvoice($invoice->id, ['auto_advance' => false], ['idempotency_key' => "{$key}-finalize"]);

        if ($invoice->status !== 'paid') {
            $invoice = $client->invoices->pay($invoice->id, ['paid_out_of_band' => true], ['idempotency_key' => "{$key}-pay"]);
        }

        $order->update([
            'stripe_invoice_id' => $invoice->id,
            'invoice_url' => $invoice->hosted_invoice_url,
            'invoice_pdf_url' => $invoice->invoice_pdf,
        ]);

        return $order;
    }

    /**
     * @return list<array{description: string, amount: int}>
     */
    private function lines(Order $order): array
    {
        $lines = $order->items->map(fn (OrderItem $item) => [
            'description' => $item->quantity > 1 ? "{$item->quantity} × {$item->name}" : (string) $item->name,
            'amount' => (int) $item->line_total_minor,
        ])->values()->all();

        if ((int) $order->shipping_minor > 0) {
            $lines[] = ['description' => __('Envío'), 'amount' => (int) $order->shipping_minor];
        }

        if ((int) $order->tax_minor > 0) {
            $lines[] = ['description' => __('Impuestos'), 'amount' => (int) $order->tax_minor];
        }

        if ((int) $order->discount_minor > 0) {
            $lines[] = [
                'description' => $order->coupon_code ? __('Descuento (:code)', ['code' => $order->coupon_code]) : __('Descuento'),
                'amount' => -1 * (int) $order->discount_minor,
            ];
        }

        return $lines;
    }

    /**
     * @return list<array{name: string, value: string}>
     */
    private function customFields(Order $order, Payment $payment): array
    {
        $fields = [['name' => __('Pedido'), 'value' => (string) $order->order_number]];

        if (is_array($order->billing_details) && filled($order->billing_details['rfc'] ?? null)) {
            $fields[] = ['name' => 'RFC', 'value' => (string) $order->billing_details['rfc']];
        }

        return $fields;
    }

    private function customerId(StripeClient $client, Order $order): string
    {
        $user = $order->user;

        if ($user !== null && filled($user->stripe_customer_id)) {
            return (string) $user->stripe_customer_id;
        }

        $email = $order->customer_snapshot['email'] ?? $user?->email;
        $name = $order->customer_snapshot['name'] ?? $user?->name;

        $customer = $client->customers->create(array_filter([
            'email' => is_string($email) ? $email : null,
            'name' => is_string($name) ? $name : null,
            'preferred_locales' => ['es-419'],
            'metadata' => array_filter(['user_id' => $user?->id ? (string) $user->id : null, 'order_uuid' => $user === null ? $order->uuid : null]),
        ]), ['idempotency_key' => $user !== null ? "customer-user-{$user->id}" : "customer-order-{$order->uuid}"]);

        if ($user !== null) {
            $user->forceFill(['stripe_customer_id' => $customer->id])->save();
        }

        return $customer->id;
    }
}
