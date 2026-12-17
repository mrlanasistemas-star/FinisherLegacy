<?php

namespace App\Http\Controllers\Admin\Store;

use App\Actions\Commerce\FulfillOrderItem;
use App\Actions\Commerce\ReturnOrderItem;
use App\Actions\Training\CreateCheerMessageOrder;
use App\Contracts\Commerce\CfdiIssuer;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Enums\SalesChannel;
use App\Http\Controllers\Controller;
use App\Models\InventoryLocation;
use App\Models\LegacyTag;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Portrait\PortraitDesigns;
use App\Support\Commerce\CfdiCatalog;
use App\Support\Training\CheerCards;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Order admin — list + detail (brief §39-§40). Fulfillment goes through
 * App\Actions\Commerce\FulfillOrderItem, the same Action used everywhere
 * else — this controller never mints an AthleteOwnedProduct itself.
 */
class OrderController extends Controller
{
    /**
     * Kanban board: one lane per real stage of the order lifecycle (derived
     * from status / payment_status / fulfillment_status — no new state).
     * Each lane shows its total count and its newest cards.
     */
    public function index(Request $request): Response
    {
        $search = $request->string('q')->toString();
        $channel = SalesChannel::tryFrom((string) $request->query('canal'));
        $base = fn (): Builder => Order::query()
            ->when($channel, fn ($q) => $q->where('sales_channel', $channel->value))
            ->when($search, fn ($q) => $q->where(fn ($w) => $w
                ->where('order_number', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%"))));

        $lanes = [
            'to_pay' => fn ($q) => $q->where('status', OrderStatus::Pending)->where('payment_status', '!=', OrderPaymentStatus::Paid),
            'to_prepare' => fn ($q) => $q->where('status', OrderStatus::Confirmed)->where('fulfillment_status', FulfillmentStatus::Unfulfilled),
            'in_progress' => fn ($q) => $q->where('status', OrderStatus::Confirmed)->where('fulfillment_status', FulfillmentStatus::PartiallyFulfilled),
            'done' => fn ($q) => $q->where(fn ($w) => $w->where('status', OrderStatus::Completed)
                ->orWhere(fn ($c) => $c->where('status', OrderStatus::Confirmed)->where('fulfillment_status', FulfillmentStatus::Fulfilled))),
            'cancelled' => fn ($q) => $q->where('status', OrderStatus::Cancelled),
        ];

        $board = collect($lanes)->map(function (Closure $scope, string $key) use ($base) {
            // Scopes add where() clauses to the builder in place.
            $query = $base();
            $scope($query);

            return [
                'key' => $key,
                'count' => (clone $query)->count(),
                'total_minor' => (int) (clone $query)->sum('total_minor'),
                'orders' => $query->with(['user', 'eventEdition.event', 'items', 'ally:id,name', 'inventoryLocation:id,name', 'seller:id,first_name,last_name'])
                    ->latest('id')
                    ->limit(30)
                    ->get()
                    ->map(fn (Order $order) => [
                        'id' => $order->id,
                        'uuid' => $order->uuid,
                        'order_number' => $order->order_number,
                        'customer' => data_get($order, 'user.name') ?? ($order->customer_snapshot['name'] ?? null),
                        'event' => $order->eventEdition?->event?->name,
                        'total_minor' => $order->total_minor,
                        'currency' => $order->currency,
                        'payment_status' => $order->payment_status->value,
                        'fulfillment_status' => $order->fulfillment_status->value,
                        'items_count' => (int) $order->items->sum('quantity'),
                        'items_preview' => $order->items->take(2)->pluck('name')->values(),
                        'has_photos' => $order->items->contains(fn (OrderItem $i) => $i->event_photo_id !== null),
                        'created_at' => $order->created_at->toIso8601String(),
                        // Commerce OS: channel / ally / point of sale / seller / delivery.
                        'channel' => $order->sales_channel->value,
                        'ally' => $order->ally?->name,
                        'location' => $order->inventoryLocation?->name,
                        'seller' => $order->seller?->name,
                        'delivery_method' => $order->delivery_method?->value,
                    ])
                    ->all(),
            ];
        })->values();

        return Inertia::render('admin/orders/Index', [
            'board' => $board,
            'filters' => ['q' => $search, 'canal' => $channel?->value],
            'channels' => SalesChannel::options(),
        ]);
    }

    public function show(Order $order): Response
    {
        $order->loadMissing(['items.product', 'items.ownedProduct', 'payments', 'user', 'athlete', 'eventEdition.event', 'ally:id,uuid,name', 'inventoryLocation:id,name', 'seller:id,first_name,last_name', 'legacyTags.productVariant:id,sku', 'legacyTags.owner:id,full_name']);

        return Inertia::render('admin/orders/Show', [
            'order' => [
                'id' => $order->id,
                'uuid' => $order->uuid,
                'order_number' => $order->order_number,
                'customer' => data_get($order, 'user.name') ?? ($order->customer_snapshot['name'] ?? null),
                'athlete' => $order->athlete?->full_name,
                'event' => $order->eventEdition?->event?->name,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'fulfillment_status' => $order->fulfillment_status->value,
                'subtotal_minor' => $order->subtotal_minor,
                'discount_minor' => $order->discount_minor,
                'coupon_code' => $order->coupon_code,
                // Frozen at checkout and already included in total_minor.
                'shipping_minor' => (int) ($order->shipping_minor ?? 0),
                'total_minor' => $order->total_minor,
                'currency' => $order->currency,
                'created_at' => $order->created_at->toDateTimeString(),
                // Contact + delivery the customer gave at checkout (spec §28).
                'contact' => [
                    'name' => $order->customer_snapshot['name'] ?? null,
                    'email' => $order->customer_snapshot['email'] ?? null,
                    'phone' => $order->customer_snapshot['phone'] ?? null,
                ],
                'delivery' => $order->customer_snapshot['delivery'] ?? null,
                // Commerce OS (docs/architecture/commerce-os.md §Pedidos).
                'channel' => $order->sales_channel->value,
                'ally' => $order->ally ? ['uuid' => $order->ally->uuid, 'name' => $order->ally->name] : null,
                'location' => $order->inventoryLocation?->name,
                'seller' => $order->seller?->name,
                'delivery_method' => $order->delivery_method?->value,
                'carrier' => $order->carrier,
                'tracking_number' => $order->tracking_number,
                'shipped_at' => $order->shipped_at?->toDateString(),
                'delivered_at' => $order->delivered_at?->toIso8601String(),
                'notes' => $order->notes,
                'sale_seconds' => $order->sale_started_at !== null ? (int) $order->sale_started_at->diffInSeconds($order->created_at) : null,
            ],
            // Traceability SKU → unit → order → buyer → activation.
            'units' => $order->legacyTags->map(fn (LegacyTag $tag) => [
                'uuid' => $tag->uuid,
                'serial' => $tag->serial,
                'display_code' => $tag->displayCode(),
                'sku' => $tag->productVariant?->sku,
                'order_item_id' => $tag->order_item_id,
                'status' => $tag->status->value,
                'status_label' => $tag->status->label(),
                'owner' => $tag->owner?->full_name,
                'activated_at' => $tag->activated_at?->toIso8601String(),
            ])->values(),
            // Comprobante de Stripe + factura (CFDI) requested at checkout.
            'invoice' => [
                'requested' => (bool) $order->invoice_requested,
                'billing' => is_array($order->billing_details) ? [
                    ...$order->billing_details,
                    'regime_label' => CfdiCatalog::regimes()[$order->billing_details['regime'] ?? ''] ?? null,
                    'use_label' => CfdiCatalog::uses()[$order->billing_details['use'] ?? ''] ?? null,
                ] : null,
                'cfdi_status' => $order->cfdi_status,
                'cfdi_uuid' => $order->cfdi_uuid,
                'cfdi_issued_at' => $order->cfdi_issued_at?->toIso8601String(),
                'cfdi_pdf_url' => filled($order->cfdi_pdf_path) ? route('admin.orders.invoice.download', [$order->uuid, 'pdf']) : null,
                'cfdi_xml_url' => filled($order->cfdi_xml_path) ? route('admin.orders.invoice.download', [$order->uuid, 'xml']) : null,
                'pac_available' => app(CfdiIssuer::class)->isAvailable(),
                'stripe_invoice_url' => $order->invoice_url,
                'stripe_invoice_pdf_url' => $order->invoice_pdf_url,
                'receipt_url' => $order->receipt_url,
                'stripe_paid' => $order->payments->contains(fn ($p) => $p->provider === PaymentProvider::Stripe && $p->status === PaymentStatus::Paid),
            ],
            'deliveryMethods' => DeliveryMethod::options(),
            'canManage' => request()->user()?->can('orders.manage') ?? false,
            // Manual payment only for an open order still waiting for money
            // (RegisterManualPayment enforces the same rule server-side).
            'canRecordPayment' => (request()->user()?->can('payments.record_manual') ?? false)
                && ! in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Completed], true)
                && in_array($order->payment_status, [OrderPaymentStatus::Pending, OrderPaymentStatus::Failed, OrderPaymentStatus::Authorized], true),
            'canRefund' => request()->user()?->can('payments.refund') ?? false,
            'items' => $order->items->map(fn (OrderItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'sku' => $item->sku,
                'quantity' => $item->quantity,
                'unit_price_minor' => $item->unit_price_minor,
                'line_total_minor' => $item->line_total_minor,
                'fulfilled' => $item->isFulfilled(),
                'owned_asset_code' => $item->ownedProduct?->asset_code,
                'returned_quantity' => (int) ($item->metadata['returned_quantity'] ?? 0),
                // Ordered Portarretrato personalization (frozen snapshot) for production.
                'portrait_design' => app(PortraitDesigns::class)->forAdmin($item),
                // Tarjeta de ánimo NFC: the cheer link it opens + the cards assigned at fulfillment.
                'cheer_card' => CheerCards::forAdmin($item),
                // Paid extra cheer message (guest Order): channel + pack size, never its content.
                'cheer_message' => ($item->metadata['kind'] ?? null) === CreateCheerMessageOrder::ITEM_KIND ? [
                    'channel' => $item->metadata['channel'] ?? 'link',
                    'messages' => (int) ($item->metadata['messages'] ?? 1),
                ] : null,
            ]),
            'payments' => $order->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'provider' => $payment->provider->value,
                'method' => $payment->method->value,
                'status' => $payment->status->value,
                'amount_minor' => $payment->amount_minor,
                'reference' => $payment->provider_reference,
                'paid_at' => $payment->paid_at?->toDateTimeString(),
                // A confirmed Stripe/OpenPay card charge is refunded from here
                // (full amount); partial refunds from the provider's dashboard.
                'refundable' => in_array($payment->provider, [PaymentProvider::Stripe, PaymentProvider::OpenPay], true)
                    && $payment->status === PaymentStatus::Paid
                    && filled($payment->provider_reference),
                'refund_hint' => match (true) {
                    $payment->status !== PaymentStatus::Paid => null,
                    $payment->provider === PaymentProvider::Manual => 'Pago manual: devuelve el dinero por el mismo medio.',
                    in_array($payment->provider, [PaymentProvider::AppStore, PaymentProvider::GooglePlay], true) => 'Compra dentro de la app: el reembolso lo hace la tienda.',
                    default => null,
                },
            ]),
            'inventoryLocations' => InventoryLocation::query()->orderBy('name')->get(['id', 'name']),
            // In-app purchases are recorded only by the store verification flow.
            'paymentMethods' => collect(PaymentMethod::cases())->reject(fn (PaymentMethod $case) => $case === PaymentMethod::InAppPurchase)->map(fn (PaymentMethod $case) => $case->value)->values()->all(),
        ]);
    }

    public function fulfillItem(Request $request, OrderItem $item, FulfillOrderItem $fulfill): RedirectResponse
    {
        $data = $request->validate([
            'inventory_location_id' => ['required', 'integer', 'exists:inventory_locations,id'],
        ]);

        $location = InventoryLocation::query()->whereKey($data['inventory_location_id'])->firstOrFail();
        $fulfill->handle($item, $location);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Artículo surtido.']);

        return back();
    }

    /**
     * Delivered units that came back → back on hand through
     * App\Actions\Commerce\ReturnOrderItem (inverse movement, audited).
     */
    public function returnItem(Request $request, OrderItem $item, ReturnOrderItem $return): RedirectResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $return->handle($item, (int) $data['quantity'], $request->user(), $data['notes'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Devolución registrada; el stock volvió al inventario.']);

        return back();
    }
}
