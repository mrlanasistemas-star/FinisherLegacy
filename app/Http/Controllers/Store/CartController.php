<?php

namespace App\Http\Controllers\Store;

use App\Actions\Commerce\AddCartItem;
use App\Actions\Commerce\ApplyCouponToCart;
use App\Actions\Commerce\GetOrCreateCart;
use App\Actions\Commerce\RemoveCartItem;
use App\Actions\Commerce\RemoveCouponFromCart;
use App\Actions\Commerce\UpdateCartItem;
use App\Enums\DeliveryMethod;
use App\Exceptions\Api\ApiException;
use App\Http\Controllers\Controller;
use App\Models\CartItem;
use App\Models\CheerLink;
use App\Models\EventEdition;
use App\Models\PortraitDesign;
use App\Models\ProductVariant;
use App\Queries\Commerce\GetCartSummary;
use App\Services\Portrait\PortraitDesigns;
use App\Support\Commerce\CartSummaryItem;
use App\Support\Commerce\ShippingRates;
use App\Support\Training\CheerCards;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Cart — Web Controller → Action, no REST call from Vue (brief §62/§88-
 * §89): the exact same App\Actions\Commerce\* the API uses. Authenticated
 * only for Phase 1 (brief §32/§198).
 */
class CartController extends Controller
{
    public function show(Request $request, GetOrCreateCart $getOrCreateCart, GetCartSummary $getSummary): Response
    {
        $cart = $getOrCreateCart->handle($request->user(), null);
        $summary = $getSummary->handle($cart);
        // The saved Portarretrato design each line prints (null for the rest).
        $metadata = $cart->items()->pluck('metadata', 'id');
        $designs = app(PortraitDesigns::class);

        return Inertia::render('store/Cart', [
            'items' => $summary->items->map(fn (CartSummaryItem $item) => [
                ...$item->toPageArray(),
                'portrait_design' => $designs->summary(is_array($m = $metadata->get($item->cartItemId)) ? $m : null),
                // Tarjeta de ánimo NFC: the cheer link this card will open.
                'cheer_link' => CheerCards::summary(is_array($m) ? $m : null),
            ])->values(),
            'currency' => $summary->currency,
            'subtotal_minor' => $summary->subtotalMinor,
            'discount_minor' => $summary->discountMinor,
            'total_minor' => $summary->totalMinor,
            'coupon' => $summary->coupon !== null ? [
                'code' => $summary->coupon->code,
                'name' => $summary->coupon->name,
            ] : null,
            // Shipping estimate (same ShippingRates the checkout charges):
            // home delivery fee for this subtotal and the free-shipping threshold.
            'shipping' => [
                'base_fee_minor' => max(0, (int) config('finisher.commerce.shipping.fee_minor', 0)),
                'fee_minor' => ShippingRates::feeFor(DeliveryMethod::Shipping, max(0, $summary->subtotalMinor - $summary->discountMinor)),
                'free_over_minor' => ShippingRates::freeOverMinor(),
            ],
        ]);
    }

    public function applyCoupon(Request $request, GetOrCreateCart $getOrCreateCart, ApplyCouponToCart $applyCoupon): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:50']]);
        $cart = $getOrCreateCart->handle($request->user(), null);

        try {
            $applyCoupon->handle($cart, $data['code'], $request->user());
        } catch (ApiException $e) {
            // Shown inline under the coupon field (and the code is kept).
            return back()->withErrors(['code' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['code' => __('No pudimos aplicar el cupón. Intenta de nuevo.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cupón aplicado.')]);

        return back();
    }

    public function removeCoupon(Request $request, GetOrCreateCart $getOrCreateCart, RemoveCouponFromCart $removeCoupon): RedirectResponse
    {
        $cart = $getOrCreateCart->handle($request->user(), null);
        $removeCoupon->handle($cart);

        return back();
    }

    public function addItem(Request $request, GetOrCreateCart $getOrCreateCart, AddCartItem $addItem): RedirectResponse
    {
        $data = $request->validate([
            'product_variant_id' => ['required', 'integer', 'exists:product_variants,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:20'],
            'event_edition_id' => ['nullable', 'integer', 'exists:event_editions,id'],
            'legacy_plate_model_id' => ['nullable', 'integer', 'exists:legacy_plate_models,id'],
            'portrait_design_id' => ['nullable', 'integer', 'exists:portrait_designs,id'],
            'cheer_link_uuid' => ['nullable', 'uuid'],
        ]);

        $variant = ProductVariant::query()->whereKey($data['product_variant_id'])->firstOrFail();
        $edition = isset($data['event_edition_id']) ? EventEdition::query()->whereKey($data['event_edition_id'])->first() : null;
        $metadata = isset($data['legacy_plate_model_id']) ? ['legacy_plate_model_id' => $data['legacy_plate_model_id']] : [];
        // "Pedir este portarretrato" from the builder: the saved design travels with the line.
        $metadata += PortraitDesigns::cartMetadata($request->user(), isset($data['portrait_design_id']) ? PortraitDesign::query()->whereKey($data['portrait_design_id'])->first() : null, $variant);
        // "Pedir tarjeta para este enlace": the card arrives bound to it.
        $metadata += CheerCards::cartMetadata($request->user(), isset($data['cheer_link_uuid']) ? CheerLink::query()->where('uuid', $data['cheer_link_uuid'])->first() ?? new CheerLink : null, $variant);

        $cart = $getOrCreateCart->handle($request->user(), null);

        try {
            $addItem->handle($cart, $variant, $data['quantity'], $edition, $metadata);
        } catch (Throwable $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Producto agregado al carrito.')]);

        return redirect()->route('store.cart.show');
    }

    public function updateItem(Request $request, CartItem $item, UpdateCartItem $updateItem): RedirectResponse
    {
        abort_unless($item->cart->user_id === $request->user()->id, 403);

        $data = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:20']]);

        try {
            $updateItem->handle($item, $data['quantity']);
        } catch (ApiException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }

        return back();
    }

    public function removeItem(Request $request, CartItem $item, RemoveCartItem $removeItem): RedirectResponse
    {
        abort_unless($item->cart->user_id === $request->user()->id, 403);

        $removeItem->handle($item);

        return back();
    }
}
