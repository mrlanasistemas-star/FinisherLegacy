<?php

namespace App\Http\Controllers\Store;

use App\Actions\Athletes\EnsureAthleteForUser;
use App\Actions\Commerce\CheckoutCart;
use App\Actions\Commerce\CreateOnlinePayment;
use App\Actions\Commerce\GetOrCreateCart;
use App\Actions\Commerce\SyncOnlinePayment;
use App\Enums\PaymentStatus;
use App\Exceptions\Api\ApiException;
use App\Exceptions\PaymentDeclinedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\StoreCheckoutRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Queries\Commerce\GetCartSummary;
use App\Support\Commerce\CartSummaryItem;
use App\Support\Commerce\CfdiCatalog;
use App\Support\Commerce\LineName;
use App\Support\Commerce\OrderPaymentState;
use App\Support\Commerce\ShippingRates;
use App\Support\Commerce\WebCheckoutPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Checkout (spec §25/§28) — one page, four parts: datos, entrega, pago,
 * resumen. Same Actions the API uses, no REST round-trip from Vue.
 *
 *   GET  /checkout                     cart summary + contact/delivery form
 *   POST /checkout                     CheckoutCart → Order (server totals, stock reserved)
 *   GET  /checkout/{order}             same page, payment step (Stripe Payment Element)
 *   POST /checkout/{order}/online-payment   PaymentIntent from the Order's own amount
 *   GET  /checkout/{order}/confirmacion     Stripe's return_url — shows SERVER state only
 *   GET  /checkout/{order}/estado      lightweight status for the confirmation poll
 *
 * Nothing here ever marks an Order paid: the signed webhook does.
 */
class CheckoutController extends Controller
{
    public function show(Request $request, GetOrCreateCart $getOrCreateCart, GetCartSummary $getSummary, WebCheckoutPayment $payments): Response|RedirectResponse
    {
        $user = $request->user();
        $cart = $getOrCreateCart->handle($user, null);
        $summary = $getSummary->handle($cart);

        if ($summary->items->isEmpty()) {
            return redirect()->route('store.cart.show');
        }

        return Inertia::render('store/Checkout', [
            'step' => 'details',
            'items' => $summary->items->map(fn (CartSummaryItem $item) => $item->toPageArray())->values(),
            'subtotal_minor' => $summary->subtotalMinor,
            'discount_minor' => $summary->discountMinor,
            'total_minor' => $summary->totalMinor,
            'currency' => $summary->currency,
            'coupon' => $summary->coupon !== null ? ['code' => $summary->coupon->code] : null,
            'requires_shipping' => $summary->items->contains(fn (CartSummaryItem $item) => $item->requiresShipping),
            // Home delivery fee the order will carry (ShippingRates), shown
            // before the order exists; CheckoutCart charges the same amount.
            'shipping_fee_minor' => ShippingRates::feeFor('shipping', $summary->totalMinor),
            'shipping_minor' => 0,
            'contact' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
            ],
            'payment' => $this->paymentProps($payments),
            'order' => null,
            'invoicing' => $this->invoicingProps(),
        ]);
    }

    public function store(
        StoreCheckoutRequest $request,
        GetOrCreateCart $getOrCreateCart,
        EnsureAthleteForUser $ensureAthlete,
        CheckoutCart $checkout,
    ): RedirectResponse {
        $user = $request->user();
        $cart = $getOrCreateCart->handle($user, null);
        $athlete = $ensureAthlete->handle($user, 'store_checkout');

        try {
            $order = $checkout->handle($cart, $user, $athlete, $request->customerSnapshot());

            // "Necesito factura": CFDI data frozen on the Order, pending
            // until staff (or a PAC) issue it once the order is paid.
            if (($billing = $request->billingDetails()) !== null) {
                $order->update(['invoice_requested' => true, 'billing_details' => $billing, 'cfdi_status' => 'pending']);
            }
        } catch (Throwable $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => $e instanceof ApiException || $e instanceof \RuntimeException
                ? $e->getMessage()
                : __('No pudimos confirmar tu pedido. Intenta de nuevo.')]);

            return back();
        }

        return redirect()->route('store.checkout.pay', $order->uuid);
    }

    /**
     * The payment step of the same checkout page, for an Order that
     * already exists (its stock is reserved until it expires).
     */
    public function pay(Request $request, Order $order, WebCheckoutPayment $payments): Response|RedirectResponse
    {
        Gate::authorize('pay', $order);

        $order->loadMissing(['items.product.media', 'items.productVariant', 'latestPayment']);

        if (! OrderPaymentState::isPayable($order)) {
            return redirect()->route('store.checkout.confirmation', $order->uuid);
        }

        return Inertia::render('store/Checkout', $this->paymentPageProps($request, $order, $this->paymentProps($payments)));
    }

    /**
     * Props of the payment step — shared with the app checkout
     * (AppCheckoutController), which only swaps the payment options.
     *
     * @param  array<string, mixed>  $payment
     * @return array<string, mixed>
     */
    protected function paymentPageProps(Request $request, Order $order, array $payment): array
    {
        $order->loadMissing(['items.product.media', 'items.productVariant', 'latestPayment']);
        $snapshot = $order->customer_snapshot ?? [];

        return [
            'step' => 'payment',
            'items' => $order->items->map(fn (OrderItem $item) => $this->orderItemRow($item))->values(),
            'subtotal_minor' => $order->subtotal_minor,
            'discount_minor' => $order->discount_minor,
            'shipping_minor' => (int) $order->shipping_minor,
            'shipping_fee_minor' => (int) $order->shipping_minor,
            'total_minor' => $order->total_minor,
            'currency' => $order->currency,
            'coupon' => $order->coupon_code !== null ? ['code' => $order->coupon_code] : null,
            'requires_shipping' => ($snapshot['delivery']['method'] ?? null) === 'shipping',
            'contact' => [
                'name' => $snapshot['name'] ?? $request->user()->name,
                'email' => $snapshot['email'] ?? $request->user()->email,
                'phone' => $snapshot['phone'] ?? null,
            ],
            'delivery' => $snapshot['delivery'] ?? null,
            'payment' => $payment,
            'order' => $this->orderState($order),
        ];
    }

    /**
     * Stripe's `return_url` and OpenPay's 3D Secure `redirect_url`
     * (OpenPay appends `?id={charge_id}`). The query string is deliberately
     * ignored as a source of truth: for OpenPay the charge is re-read from
     * OpenPay's API (SyncOnlinePayment), and the page polls `estado` until
     * the state is final.
     */
    public function confirmation(Order $order, SyncOnlinePayment $sync): Response
    {
        Gate::authorize('view', $order);

        $this->syncOpenPay($order, $sync);

        return Inertia::render('store/CheckoutConfirmation', $this->confirmationPageProps($order));
    }

    /**
     * @return array<string, mixed>
     */
    protected function confirmationPageProps(Order $order): array
    {
        $order->refresh()->loadMissing(['items.product.media', 'items.productVariant', 'latestPayment']);

        return [
            'order' => $this->orderState($order),
            'items' => $order->items->map(fn (OrderItem $item) => $this->orderItemRow($item))->values(),
            'currency' => $order->currency,
            'total_minor' => $order->total_minor,
            'delivery' => $order->customer_snapshot['delivery'] ?? null,
            'invoice' => self::invoiceState($order),
        ];
    }

    public function status(Order $order, SyncOnlinePayment $sync): JsonResponse
    {
        Gate::authorize('view', $order);

        // While the attempt is still pending, re-read it from the provider
        // at most every few seconds so the page doesn't depend on the
        // webhook being configured (or delayed).
        if (Cache::add("checkout.openpay-sync.{$order->id}", true, now()->addSeconds(8))) {
            $this->syncOpenPay($order, $sync);
        }

        return response()->json(['data' => $this->orderState($order->refresh()->load('latestPayment'))]);
    }

    /**
     * Starts (or resumes) the online payment for an Order — never crashes
     * when the provider has no keys, it reports "not available".
     */
    public function onlinePayment(Request $request, Order $order, CreateOnlinePayment $createPayment, WebCheckoutPayment $payments, SyncOnlinePayment $sync): JsonResponse
    {
        Gate::authorize('pay', $order);

        return $this->chargeOnline($request, $order, $createPayment, $sync, $payments->options()['provider'] ?? null);
    }

    /**
     * Shared by the web and app checkouts. `$returnUrl` is where OpenPay
     * sends the shopper after 3D Secure (server-chosen, never the client's).
     */
    protected function chargeOnline(Request $request, Order $order, CreateOnlinePayment $createPayment, SyncOnlinePayment $sync, ?string $provider, ?string $returnUrl = null): JsonResponse
    {
        if ($provider === null) {
            return response()->json(['available' => false, 'message' => __('El pago en línea no está disponible en este momento.')]);
        }

        $paymentData = $request->only(['token_id', 'device_session_id']);

        if ($returnUrl !== null) {
            $paymentData['return_url'] = $returnUrl;
        }

        try {
            $intent = $createPayment->handle(
                $order,
                provider: $provider,
                paymentData: $paymentData,
            );
        } catch (PaymentDeclinedException $e) {
            return response()->json(['available' => true, 'declined' => true, 'message' => $e->getMessage()]);
        } catch (ApiException $e) {
            return response()->json(['available' => false, 'message' => $e->getMessage()]);
        }

        // An OpenPay card charge without 3DS is final right away — confirm
        // it now (server to server) instead of waiting for the webhook.
        if ($provider === 'openpay' && ($intent->clientPayload['redirect_url'] ?? null) === null) {
            $this->syncOpenPay($order, $sync);
        }

        return response()->json(['available' => true, 'client_payload' => $intent->clientPayload]);
    }

    /**
     * Re-reads the latest pending Stripe/OpenPay attempt from the provider's
     * API and applies it through the same path a webhook takes. Never
     * throws: the webhook (or the next poll) settles it if the provider is
     * unreachable. (Name kept: subclasses and tests call it.)
     */
    protected function syncOpenPay(Order $order, SyncOnlinePayment $sync): void
    {
        $latest = $order->latestPayment()->first();

        if ($latest === null
            || ! in_array($latest->provider->value, ['openpay', 'stripe'], true)
            || blank($latest->provider_reference)
            || ! in_array($latest->status, [PaymentStatus::Pending, PaymentStatus::Authorized], true)) {
            return;
        }

        try {
            $sync->handle($order);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * "Necesito factura" options for the details step (SAT catalogs).
     *
     * @return array{enabled: bool, regimes: list<array{value: string, label: string}>, uses: list<array{value: string, label: string}>}
     */
    protected function invoicingProps(): array
    {
        return [
            'enabled' => (bool) config('finisher.payments.invoices.requests_enabled', true),
            'regimes' => CfdiCatalog::options(CfdiCatalog::regimes()),
            'uses' => CfdiCatalog::options(CfdiCatalog::uses()),
        ];
    }

    /**
     * Receipt / invoice links + CFDI request state of an Order (customer
     * pages). File downloads go through authorized routes, never storage URLs.
     *
     * @return array<string, mixed>
     */
    public static function invoiceState(Order $order): array
    {
        return [
            'invoice_url' => $order->invoice_url,
            'invoice_pdf_url' => $order->invoice_pdf_url,
            'receipt_url' => $order->receipt_url,
            'requested' => (bool) $order->invoice_requested,
            'cfdi_status' => $order->cfdi_status,
            'cfdi_pdf_url' => filled($order->cfdi_pdf_path) ? route('store.orders.cfdi', [$order->uuid, 'pdf']) : null,
            'cfdi_xml_url' => filled($order->cfdi_xml_path) ? route('store.orders.cfdi', [$order->uuid, 'xml']) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function paymentProps(WebCheckoutPayment $payments): array
    {
        return [
            ...$payments->options(),
            'expiry_minutes' => (int) config('finisher.commerce.order_payment_expiry_minutes', 60),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderState(Order $order): array
    {
        $latest = $order->relationLoaded('latestPayment') ? $order->latestPayment : $order->latestPayment()->first();

        return [
            'uuid' => $order->uuid,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            'payment_status' => $order->payment_status->value,
            'fulfillment_status' => $order->fulfillment_status->value,
            'payment_state' => OrderPaymentState::for($order, $latest),
            'payable' => OrderPaymentState::isPayable($order),
            'expires_at' => OrderPaymentState::expiresAt($order)?->toIso8601String(),
            'total_minor' => $order->total_minor,
            'currency' => $order->currency,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderItemRow(OrderItem $item): array
    {
        $variant = $item->productVariant;

        return [
            'id' => $item->id,
            'quantity' => $item->quantity,
            'product_name' => $item->product->name ?? $item->name,
            'product_slug' => $item->product?->slug,
            'variant_name' => LineName::variantLabel((string) ($item->product->name ?? $item->name), $variant?->name, $item->product) ?? '',
            ...($variant?->sizeAndColor() ?? ['size' => null, 'color' => null]),
            'unit_price_minor' => $item->unit_price_minor,
            'line_total_minor' => $item->line_total_minor,
            'currency' => $item->currency,
            'price_available' => true,
            'image_url' => $item->product?->primaryImageUrl(),
            'in_stock' => true,
            'low_stock' => false,
            'max_quantity' => $item->quantity,
            'event_edition_name' => null,
            'connected' => (bool) $item->product?->qr_capable,
            'product_type' => $item->product?->type->value,
            'requires_shipping' => (bool) $item->product?->requires_shipping,
        ];
    }
}
