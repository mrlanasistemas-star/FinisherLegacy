<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\DeliveryMethod;
use App\Models\Cart;
use App\Models\LegacyPlateModel;
use App\Models\Order;
use App\Models\Product;
use App\Queries\Commerce\GetCartSummary;
use App\Services\Portrait\PortraitDesigns;
use App\Support\Collections\TagDesign;
use App\Support\Commerce\CartSummaryItem;
use App\Support\Commerce\ShippingRates;
use App\Support\Training\CheerCards;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Cart
 */
class CartResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $summary = app(GetCartSummary::class)->handle($this->resource);
        // One query for every line: product type + tag design, so the
        // mobile cart draws each tag without a product request per item.
        $products = Product::query()->with(['collection', 'design'])
            ->whereIn('slug', $summary->items->map(fn (CartSummaryItem $item) => $item->productSlug)->filter()->unique()->values())
            ->get()
            ->keyBy('slug');
        // Cart line metadata (Portarretrato personalization) by line id.
        $metadata = $this->resource->items()->pluck('metadata', 'id');
        // Lines already loaded by GetCartSummary (variant uuid for re-adding).
        $lines = $this->resource->items->keyBy('id');
        $plateModels = LegacyPlateModel::query()
            ->whereIn('id', $metadata->map(fn ($meta) => self::meta($meta)['legacy_plate_model_id'] ?? null)->filter()->unique()->values())
            ->pluck('uuid', 'id');
        $designs = app(PortraitDesigns::class);

        return [
            'uuid' => $this->uuid,
            'currency' => $summary->currency,
            'items' => $summary->items->map(fn (CartSummaryItem $item) => [
                'id' => $item->cartItemId,
                // Additive: everything POST cart/items needs to put a removed line back ("Deshacer").
                'product_variant_uuid' => $lines->get($item->cartItemId)?->productVariant?->uuid,
                'event_edition_id' => $lines->get($item->cartItemId)?->event_edition_id,
                'legacy_plate_model_id' => ($plateModel = self::meta($metadata->get($item->cartItemId))['legacy_plate_model_id'] ?? null) !== null ? (int) $plateModel : null,
                'legacy_plate_model_uuid' => $plateModel !== null ? $plateModels->get((int) $plateModel) : null,
                'quantity' => $item->quantity,
                'product_name' => $item->productName,
                'product_slug' => $item->productSlug,
                'variant_name' => $item->variantName,
                'unit_price_minor' => $item->unitPriceMinor,
                'line_total_minor' => $item->lineTotalMinor,
                'currency' => $item->currency,
                'price_type' => $item->priceType,
                'price_available' => $item->priceAvailable,
                'in_stock' => $item->inStock,
                'image_url' => $item->imageUrl,
                'event_edition_name' => $item->eventEditionName,
                // Additive (mobile store).
                'max_quantity' => $item->maxQuantity,
                'size' => $item->size,
                'color' => $item->color,
                'nfc_enabled' => $item->connected,
                'low_stock' => $item->lowStock,
                'product_type' => $products->get($item->productSlug)?->type->value,
                'tag_design' => ($product = $products->get($item->productSlug)) !== null ? TagDesign::forProduct($product) : null,
                // Additive: the saved Portarretrato design this line will print (or null).
                'portrait_design' => $designs->summary(self::meta($metadata->get($item->cartItemId))),
                // Additive: the cheer link a Tarjeta de ánimo line will open, {uuid, title} or null.
                'cheer_link' => CheerCards::summary(self::meta($metadata->get($item->cartItemId))),
            ])->values(),
            'subtotal_minor' => $summary->subtotalMinor,
            'discount_minor' => $summary->discountMinor,
            'total_minor' => $summary->totalMinor,
            'coupon' => $summary->coupon !== null ? ['code' => $summary->coupon->code, 'name' => $summary->coupon->name] : null,
            // Checkout (app): delivery choices priced by the server — the
            // same ShippingRates CheckoutCart charges — plus the buyer's last
            // shipping address to prefill the form. Additive fields.
            'requires_shipping' => $summary->items->contains(fn (CartSummaryItem $item) => $item->requiresShipping),
            'delivery_options' => ShippingRates::options($summary->totalMinor),
            'last_shipping_address' => $this->lastShippingAddress(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function meta(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }

    /**
     * The address of the cart owner's most recent home-delivery order, so a
     * repeat buyer doesn't retype it. Never another person's data: scoped
     * to the cart's own user.
     *
     * @return array<string, string|null>|null
     */
    private function lastShippingAddress(): ?array
    {
        if ($this->user_id === null) {
            return null;
        }

        $address = Order::query()
            ->where('user_id', $this->user_id)
            ->where('delivery_method', DeliveryMethod::Shipping)
            ->whereNotNull('shipping_address')
            ->latest('id')
            ->value('shipping_address');

        $address = is_string($address) ? json_decode($address, true) : $address;

        if (! is_array($address)) {
            return null;
        }

        return collect(['line', 'neighborhood', 'city', 'state', 'postal_code'])
            ->mapWithKeys(fn (string $key) => [$key => isset($address[$key]) ? (string) $address[$key] : null])
            ->all();
    }
}
