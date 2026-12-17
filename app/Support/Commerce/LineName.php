<?php

namespace App\Support\Commerce;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * How a cart / order line is named, so the variant never repeats what the
 * title already says ("Tarjeta de ánimo NFC - Tarjeta NFC" + "Tarjeta NFC").
 * The variant is shown only when it adds something: it is not blank, the
 * title does not already contain it, and the product really has more than
 * one variant to choose from. Historical order names are never rewritten —
 * only what is displayed next to them.
 */
final class LineName
{
    /**
     * Active variant counts per Product instance — kept off the model's
     * attributes so a later save() never tries to write a fake column.
     *
     * @var \WeakMap<Product, int>|null
     */
    private static ?\WeakMap $counts = null;

    /** The variant to show under `$title`, or null when it would be redundant. */
    public static function variantLabel(string $title, ?string $variant, ?Product $product = null): ?string
    {
        $variant = trim((string) $variant);

        if ($variant === '' || self::contains($title, $variant)) {
            return null;
        }

        return $product !== null && self::variantCount($product) <= 1 ? null : $variant;
    }

    /** The name snapshotted on a new OrderItem: "Product - Variant" only when the variant says something. */
    public static function orderItemName(string $productName, ?string $variantName, ?Product $product = null): string
    {
        $variant = self::variantLabel($productName, $variantName, $product);

        return $variant === null ? $productName : "{$productName} - {$variant}";
    }

    /** The variant to show next to an order line's (snapshot) name. */
    public static function forOrderItem(OrderItem $item): ?string
    {
        return self::variantLabel((string) $item->name, $item->productVariant?->name, $item->product);
    }

    /**
     * One query for the variant counts of many products (cart / order lists).
     *
     * @param  iterable<Product|null>  $products
     */
    public static function preload(iterable $products): void
    {
        $pending = collect($products)
            ->filter(fn ($product) => $product instanceof Product && ! isset(self::counts()[$product]))
            ->values();

        if ($pending->isEmpty()) {
            return;
        }

        $counts = ProductVariant::query()
            ->whereIn('product_id', $pending->map->getKey()->unique()->values())
            ->where('active', true)
            ->selectRaw('product_id, count(*) as aggregate')
            ->groupBy('product_id')
            ->pluck('aggregate', 'product_id');

        // Every instance (the same product can be loaded once per line).
        $map = self::counts();
        foreach ($pending as $product) {
            $map[$product] = (int) ($counts[$product->getKey()] ?? 0);
        }
    }

    private static function variantCount(Product $product): int
    {
        if (! isset(self::counts()[$product])) {
            self::preload([$product]);
        }

        return self::counts()[$product] ?? 0;
    }

    /** @return \WeakMap<Product, int> */
    private static function counts(): \WeakMap
    {
        return self::$counts ??= new \WeakMap;
    }

    private static function contains(string $title, string $variant): bool
    {
        return Str::contains(Str::lower(Str::ascii($title)), Str::lower(Str::ascii($variant)));
    }
}
