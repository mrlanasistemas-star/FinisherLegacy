<?php

use App\Console\Commands\PublishCheerCard;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Support\Training\CheerCards;
use Illuminate\Support\Facades\Storage;

/*
| `catalog:publish-cheer-card` gives the card its studio renders
| (tools/renders/hardgoods3d) and never touches an admin-uploaded photo.
*/

beforeEach(fn () => Storage::fake('public'));

test('the cheer card is created with its studio renders, the hero first', function () {
    $this->artisan('catalog:publish-cheer-card')->assertSuccessful();

    $product = Product::query()->where('slug', CheerCards::PRODUCT_SLUG)->firstOrFail();
    $media = ProductMedia::query()->where('product_id', $product->id)->orderBy('sort_order')->get();

    expect($media)->toHaveCount(count(PublishCheerCard::RENDERS))
        ->and($media->first()->path)->toBe('products/tarjeta-animo/tarjeta-animo-hero-1200.webp')
        ->and((bool) $media->first()->is_primary)->toBeTrue()
        ->and($media->where('is_primary', true))->toHaveCount(1);
    Storage::disk('public')->assertExists($media->first()->path);

    // idempotent
    $this->artisan('catalog:publish-cheer-card')->assertSuccessful();
    expect(ProductMedia::query()->where('product_id', $product->id)->count())->toBe(count(PublishCheerCard::RENDERS));
});

test('an existing card with an admin photo keeps only that photo', function () {
    $this->artisan('catalog:publish-cheer-card')->assertSuccessful();
    $product = Product::query()->where('slug', CheerCards::PRODUCT_SLUG)->firstOrFail();
    ProductMedia::query()->where('product_id', $product->id)->delete();
    ProductMedia::query()->create([
        'product_id' => $product->id, 'type' => 'image', 'disk' => 'public',
        'path' => 'products/fotos/tarjeta-real.jpg', 'mime' => 'image/jpeg',
        'sort_order' => 0, 'is_primary' => true, 'alt_text' => 'foto real',
    ]);

    $this->artisan('catalog:publish-cheer-card')->assertSuccessful();

    expect(ProductMedia::query()->where('product_id', $product->id)->pluck('path')->all())
        ->toBe(['products/fotos/tarjeta-real.jpg']);
});
