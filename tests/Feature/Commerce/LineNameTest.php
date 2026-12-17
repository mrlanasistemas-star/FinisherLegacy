<?php

/**
 * Cart / order line naming never repeats the variant: not when the title
 * already contains it, not when it is the product's only variant. Old order
 * names are displayed as they were stored, never rewritten.
 */

use App\Actions\Commerce\AddCartItem;
use App\Actions\Commerce\GetOrCreateCart;
use App\Http\Resources\Api\V1\OrderItemResource;
use App\Mail\Support\OrderSummary;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Queries\Commerce\GetCartSummary;
use App\Support\Commerce\LineName;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

function lineNameProduct(string $name, array $variants): array
{
    $product = Product::factory()->create(['name' => $name, 'tracks_inventory' => false]);

    return [$product, array_map(fn (string $variant) => ProductVariant::factory()->create([
        'product_id' => $product->id, 'name' => $variant, 'active' => true, 'base_price_minor' => 10000, 'attributes' => [],
    ]), $variants)];
}

test('the only variant is not shown and a new order line is named after the product alone', function () {
    [$product] = lineNameProduct('Tarjeta de ánimo NFC', ['Tarjeta NFC']);

    expect(LineName::variantLabel('Tarjeta de ánimo NFC', 'Tarjeta NFC', $product))->toBeNull()
        ->and(LineName::orderItemName('Tarjeta de ánimo NFC', 'Tarjeta NFC', $product))->toBe('Tarjeta de ánimo NFC');
});

test('a real choice between variants is shown once, never next to a title that already says it', function () {
    [$product] = lineNameProduct('Trisuit', ['Talla M', 'Talla L']);

    expect(LineName::variantLabel('Trisuit', 'Talla M', $product))->toBe('Talla M')
        ->and(LineName::orderItemName('Trisuit', 'Talla M', $product))->toBe('Trisuit - Talla M')
        ->and(LineName::variantLabel('Trisuit - Talla M', 'Talla M', $product))->toBeNull()
        ->and(LineName::variantLabel('Trisuit', 'Trisuit', $product))->toBeNull()
        ->and(LineName::variantLabel('Trisuit', '  ', $product))->toBeNull();
});

test('the cart line hides a redundant variant and keeps a meaningful one', function () {
    $user = User::factory()->create();
    [, [$card]] = lineNameProduct('Tarjeta de ánimo NFC', ['Tarjeta NFC']);
    [, [$medium]] = lineNameProduct('Trisuit', ['Talla M', 'Talla L']);

    $cart = app(GetOrCreateCart::class)->handle($user, null);
    app(AddCartItem::class)->handle($cart, $card, 1);
    app(AddCartItem::class)->handle($cart, $medium, 1);

    $names = app(GetCartSummary::class)->handle($cart->fresh())->items->pluck('variantName', 'productName');

    expect($names->all())->toBe(['Tarjeta de ánimo NFC' => '', 'Trisuit' => 'Talla M']);
});

test('historical order lines keep their stored name and stop repeating the variant', function () {
    [$product, [$variant]] = lineNameProduct('Tarjeta de ánimo NFC', ['Tarjeta NFC']);
    $order = Order::factory()->create();
    $item = OrderItem::query()->create([
        'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'product_id' => $product->id, 'product_variant_id' => $variant->id,
        'name' => 'Tarjeta de ánimo NFC - Tarjeta NFC', 'sku' => 'X', 'quantity' => 1,
        'unit_price_minor' => 10000, 'line_total_minor' => 10000, 'currency' => 'MXN',
    ]);

    $row = (new OrderItemResource($item->fresh()))->toArray(Request::create('/'));
    expect($row['name'])->toBe('Tarjeta de ánimo NFC - Tarjeta NFC')
        ->and($row['variant_name'])->toBeNull()
        ->and(OrderSummary::for($order->fresh())['items'][0]['variant'])->toBeNull()
        ->and($item->fresh()->name)->toBe('Tarjeta de ánimo NFC - Tarjeta NFC');
});
