<?php

namespace App\Actions\Commerce;

use App\Actions\LegacyPlates\CreateLegacyPlateEntitlement;
use App\Enums\CouponRedemptionStatus;
use App\Enums\DeliveryMethod;
use App\Enums\FulfillmentStatus;
use App\Enums\LegacyPlateEntitlementStatus;
use App\Enums\OrderPaymentStatus;
use App\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Exceptions\AthleteRequiredException;
use App\Exceptions\CartEventMismatchException;
use App\Exceptions\LegacyPlateEventRequiredException;
use App\Exceptions\LegacyPlateModelRequiredException;
use App\Exceptions\LegacyPlateModelUnavailableException;
use App\Exceptions\LegacyPlatePresaleDuplicateException;
use App\Exceptions\PriceCurrencyMismatchException;
use App\Exceptions\ProductUnavailableException;
use App\Models\Athlete;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\EventEdition;
use App\Models\InventoryLocation;
use App\Models\LegacyPlateEntitlement;
use App\Models\LegacyPlateModel;
use App\Models\Order;
use App\Models\User;
use App\Services\Commerce\InventoryService;
use App\Services\Portrait\PortraitDesigns;
use App\Support\CodeGenerator;
use App\Support\Commerce\LineName;
use App\Support\Commerce\ShippingRates;
use App\Support\Training\CheerCards;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The only place an Order/OrderItem is created from a Cart (brief §59) —
 * everything (price, stock, totals) is recalculated server-side inside one
 * transaction; the Cart is never trusted as-is (brief §56). A Legacy Plate
 * line also creates its LegacyPlateEntitlement in the same transaction, so
 * the two are never out of sync (brief §162).
 */
class CheckoutCart
{
    public function __construct(
        private readonly ResolveProductPrice $resolvePrice,
        private readonly InventoryService $inventory,
        private readonly CreateLegacyPlateEntitlement $createEntitlement,
        private readonly ValidateCoupon $validateCoupon,
        private readonly ResolveCartDiscount $resolveDiscount,
    ) {}

    /**
     * @param  array<string, mixed>  $customerSnapshot
     */
    public function handle(Cart $cart, ?User $user, ?Athlete $athlete, array $customerSnapshot = []): Order
    {
        $cart->loadMissing('items.productVariant.product');
        $items = $cart->items;

        if ($items->isEmpty()) {
            throw new RuntimeException(__('El carrito está vacío.'));
        }

        // One Order has exactly one event_edition_id (or none) — never
        // ambiguous between two different events' lines (consolidation
        // brief §6-§8). Checked here too, not just in AddCartItem: a cart
        // built before this guard existed, or altered directly, must
        // still never check out mixed.
        if ($items->pluck('event_edition_id')->filter()->unique()->count() > 1) {
            throw new CartEventMismatchException;
        }

        $location = $this->defaultLocation();

        return DB::transaction(function () use ($cart, $user, $athlete, $customerSnapshot, $items, $location) {
            $eventEditionId = $items->first(fn ($i) => $i->event_edition_id !== null)?->event_edition_id;
            $subtotal = 0;
            $lineTotalsByProduct = [];
            $lines = [];

            foreach ($items as $item) {
                $variant = $item->productVariant;
                $product = $variant->product;

                // Time may have passed since this line was added to the
                // cart — re-checked here too, not just at add-to-cart time
                // (brief item 34: never trust the frontend/cart state).
                if (! $variant->active || ! $product->isPurchasable()) {
                    throw new ProductUnavailableException;
                }

                if (($product->qr_capable || $product->type === ProductType::LegacyPlate) && $athlete === null) {
                    throw new AthleteRequiredException;
                }

                $eventEdition = $item->event_edition_id !== null ? EventEdition::find($item->event_edition_id) : null;
                $legacyPlateModel = null;

                if ($product->type === ProductType::LegacyPlate) {
                    $legacyPlateModel = $this->validateLegacyPlateLine($item, $eventEdition);

                    if ($athlete !== null) {
                        $this->guardAgainstDuplicatePresale($athlete, $eventEdition);
                    }
                }

                $price = $this->resolvePrice->handle($product, $variant, $eventEdition);

                // A cart is one currency end to end — never silently sum
                // two different currencies into one subtotal (consolidation
                // brief §12-§13).
                if ($price->currency !== $cart->currency) {
                    throw new PriceCurrencyMismatchException;
                }

                $this->inventory->reserve($variant, $location, $item->quantity, Cart::class, $cart->id, $user);

                $lineTotal = $price->amountMinor * $item->quantity;
                $subtotal += $lineTotal;
                $lineTotalsByProduct[$product->id] = ($lineTotalsByProduct[$product->id] ?? 0) + $lineTotal;

                $lines[] = [
                    'product' => $product,
                    'variant' => $variant,
                    'quantity' => $item->quantity,
                    'unit_price_minor' => $price->amountMinor,
                    'line_total_minor' => $lineTotal,
                    'currency' => $price->currency,
                    'price_type' => $price->priceType->value,
                    'event_edition' => $eventEdition,
                    'legacy_plate_model' => $legacyPlateModel,
                    // Portarretrato personalization: frozen copy for production (PortraitDesigns::snapshot).
                    'portrait_design' => PortraitDesigns::snapshotForCartItem($item),
                    // Tarjeta de ánimo NFC: the cheer link it opens (CheerCards).
                    'cheer_link' => CheerCards::snapshotForCartItem($item),
                ];
            }

            // Locked here (not just re-fetched) so a second concurrent
            // checkout using the same coupon blocks until this transaction
            // commits, then re-validates against the now-current
            // redemption count — the only way "1 use left, two checkouts
            // at once" resolves to exactly one winner (brief §39).
            $coupon = $cart->coupon_id !== null
                ? Coupon::query()->whereKey($cart->coupon_id)->lockForUpdate()->first()
                : null;

            if ($coupon !== null) {
                $eligible = $coupon->eligibleSubtotal($lineTotalsByProduct);
                $this->validateCoupon->handle($coupon, $cart->currency, $subtotal, $user, $eligible);
            }

            $discount = $this->resolveDiscount->handle($coupon, $subtotal, $coupon?->eligibleSubtotal($lineTotalsByProduct));

            // Delivery comes from what the buyer chose (web form or app
            // body); shipping is priced here, server-side, and frozen on
            // the Order — the amount OpenPay charges is always total_minor.
            $deliveryMethod = DeliveryMethod::tryFrom((string) data_get($customerSnapshot, 'delivery.method'));
            $shippingAddress = $deliveryMethod === DeliveryMethod::Shipping ? data_get($customerSnapshot, 'delivery.address') : null;
            $shipping = ShippingRates::feeFor($deliveryMethod, max($subtotal - $discount, 0));
            $total = max($subtotal - $discount, 0) + $shipping;

            $order = Order::create([
                'uuid' => (string) Str::uuid(),
                'order_number' => CodeGenerator::unique('FL', fn (string $c) => Order::query()->where('order_number', $c)->exists(), 8),
                'user_id' => $user?->id,
                'athlete_id' => $athlete?->id,
                'event_edition_id' => $eventEditionId,
                'status' => OrderStatus::Pending,
                'payment_status' => OrderPaymentStatus::Pending,
                'fulfillment_status' => FulfillmentStatus::Unfulfilled,
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'tax_minor' => 0,
                'shipping_minor' => $shipping,
                'total_minor' => $total,
                'delivery_method' => $deliveryMethod,
                'shipping_address' => is_array($shippingAddress) ? $shippingAddress : null,
                'currency' => $cart->currency,
                'coupon_id' => $coupon?->id,
                'coupon_code' => $coupon?->code,
                'coupon_name' => $coupon?->name,
                // The language the buyer checked out in travels with the order:
                // its emails are written in it (OrderSummary::locale), also for
                // a buyer with no saved language.
                'customer_snapshot' => $customerSnapshot === [] ? null : ['locale' => app()->getLocale(), ...$customerSnapshot],
            ]);

            if ($coupon !== null) {
                // `reserved`, not `redeemed` — this Order isn't paid yet
                // (brief §32-§34). App\Actions\Commerce\MarkOrderPaid
                // promotes it to `redeemed` once payment actually clears;
                // an abandoned/cancelled Order never permanently consumes
                // the coupon (brief §36-§37).
                CouponRedemption::create([
                    'uuid' => (string) Str::uuid(),
                    'coupon_id' => $coupon->id,
                    'user_id' => $user?->id,
                    'order_id' => $order->id,
                    'code' => $coupon->code,
                    'discount_minor' => $discount,
                    'status' => CouponRedemptionStatus::Reserved,
                    'expires_at' => now()->addMinutes((int) config('finisher.commerce.coupon_reservation_minutes', 60)),
                ]);
            }

            foreach ($lines as $line) {
                $variantName = $line['variant']->name;
                $productName = $line['product']->name;

                $orderItem = $order->items()->create([
                    'uuid' => (string) Str::uuid(),
                    'product_id' => $line['product']->id,
                    'product_variant_id' => $line['variant']->id,
                    'name' => LineName::orderItemName($productName, $variantName, $line['product']),
                    'sku' => $line['variant']->sku,
                    'quantity' => $line['quantity'],
                    'unit_price_minor' => $line['unit_price_minor'],
                    'line_total_minor' => $line['line_total_minor'],
                    'currency' => $line['currency'],
                    'metadata' => [
                        'price_type' => $line['price_type'],
                        ...($line['portrait_design'] !== null ? ['portrait_design' => $line['portrait_design']] : []),
                        ...($line['cheer_link'] !== null ? ['cheer_link' => $line['cheer_link']] : []),
                    ],
                ]);

                // Already validated (event, model, active) in the loop
                // above — a Legacy Plate OrderItem is never created without
                // its LegacyPlateEntitlement in the same transaction, so an
                // exception here rolls back the entire Order, never leaves
                // a partial one (consolidation brief §4).
                if ($line['legacy_plate_model'] !== null) {
                    $this->createEntitlement->handle([
                        'athlete_id' => $athlete?->id,
                        'event_edition_id' => $line['event_edition']->id,
                        'legacy_plate_model_id' => $line['legacy_plate_model']->id,
                        'order_item_id' => $orderItem->id,
                        'price_type' => $line['price_type'],
                    ]);
                }
            }

            $cart->items()->delete();
            $cart->update(['coupon_id' => null]);

            return $order->fresh('items');
        });
    }

    /**
     * Authoritative re-check (consolidation brief §2-§4) — AddCartItem
     * already enforces this at add-to-cart time, but a cart can be older
     * than that guard, or a model can be deactivated after it was added.
     * Never soft-skip a Legacy Plate line into an OrderItem with no
     * entitlement: every failure here throws, which rolls back the whole
     * checkout transaction.
     */
    private function validateLegacyPlateLine(CartItem $item, ?EventEdition $eventEdition): LegacyPlateModel
    {
        if ($eventEdition === null) {
            throw new LegacyPlateEventRequiredException;
        }

        $modelId = $item->metadata['legacy_plate_model_id'] ?? null;

        if ($modelId === null) {
            throw new LegacyPlateModelRequiredException;
        }

        $model = LegacyPlateModel::query()->find((int) $modelId);

        if ($model === null || ! $model->active) {
            throw new LegacyPlateModelUnavailableException;
        }

        return $model;
    }

    /**
     * The same Athlete buying a second Legacy Plate for the same event is
     * almost always an accidental double-click, not intent (brief §11) —
     * blocked here, the one place every Legacy Plate line item passes
     * through, regardless of which model was picked. A deliberate second
     * purchase is an explicit admin action, not a second checkout.
     */
    private function guardAgainstDuplicatePresale(Athlete $athlete, EventEdition $eventEdition): void
    {
        $exists = LegacyPlateEntitlement::query()
            ->where('athlete_id', $athlete->id)
            ->where('event_edition_id', $eventEdition->id)
            ->where('status', '!=', LegacyPlateEntitlementStatus::Cancelled)
            ->exists();

        if ($exists) {
            throw new LegacyPlatePresaleDuplicateException;
        }
    }

    private function defaultLocation(): InventoryLocation
    {
        return $this->inventory->defaultLocation();
    }
}
