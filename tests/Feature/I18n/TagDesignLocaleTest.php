<?php

/**
 * A Finisher Legacy Tag is printed in ONE language: the default phrase of
 * a preset and its static renders follow the visitor's locale (web locale,
 * /api/v1 X-Locale); a phrase typed by the admin is shown as typed.
 */

use App\Enums\ProductType;
use App\Models\Collection;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Support\Collections\TagDesign;
use App\Support\Collections\TagPresets;

it('translates a default phrase, stored in either language, to the locale', function () {
    $collection = Collection::factory()->create(['tag_preset' => 'carmesi', 'tag_phrase' => 'REMEMBER WHY YOU STARTED.']);

    app()->setLocale('es');
    $es = TagDesign::forCollection($collection, null, false);
    expect($es['phrase'])->toBe('RECUERDA POR QUÉ EMPEZASTE.')
        ->and($es['render_url'])->toBe('/images/collections/tag-art-v2/es/carmesi-hero-800.webp');

    app()->setLocale('en');
    $collection->update(['tag_phrase' => 'RECUERDA POR QUÉ EMPEZASTE.']);
    $en = TagDesign::forCollection($collection->fresh(), null, false);
    expect($en['phrase'])->toBe('REMEMBER WHY YOU STARTED.')
        ->and($en['render_url'])->toBe('/images/collections/tag-art-v2/en/carmesi-hero-800.webp');
});

it('keeps a custom phrase as typed', function () {
    expect(TagPresets::localizePhrase('Mi primer maratón', 'en'))->toBe('Mi primer maratón')
        ->and(TagPresets::localizePhrase('every mile has a story.', 'es'))->toBe('CADA KILÓMETRO TIENE UNA HISTORIA.');
});

it('sends the phrase in the X-Locale language in the store API', function () {
    $collection = Collection::factory()->create(['tag_preset' => 'grafito-oro', 'tag_phrase' => 'TERMINA LO QUE EMPEZASTE.']);
    $product = Product::factory()->create([
        'slug' => 'tag-signature-grafito-oro', 'type' => ProductType::LegacyTag, 'tracks_units' => true,
        'collection_id' => $collection->id, 'active' => true, 'status' => 'active',
    ]);
    ProductVariant::factory()->create(['product_id' => $product->id]);

    $this->getJson('/api/v1/store/products/tag-signature-grafito-oro')
        ->assertOk()->assertJsonPath('data.tag_design.phrase', 'TERMINA LO QUE EMPEZASTE.');
    $this->withHeaders(['X-Locale' => 'en'])->getJson('/api/v1/store/products/tag-signature-grafito-oro')
        ->assertOk()->assertJsonPath('data.tag_design.phrase', 'FINISH WHAT YOU STARTED.');
});

it('serves the published tag renders in the visitor language and leaves admin photos alone', function () {
    $product = Product::factory()->create();
    $render = ProductMedia::factory()->create(['product_id' => $product->id, 'disk' => 'public', 'path' => 'products/tags/tag-signature-carbono-forjado-back.webp']);
    $photo = ProductMedia::factory()->create(['product_id' => $product->id, 'disk' => 'public', 'path' => 'products/foto-real.webp']);

    app()->setLocale('es');
    expect($render->url())->toEndWith('/images/collections/tag-art-v2/es/carbono-forjado-back-1200.webp')
        ->and($photo->url())->toEndWith('/storage/products/foto-real.webp');

    app()->setLocale('en');
    expect($render->url())->toEndWith('/images/collections/tag-art-v2/en/carbono-forjado-back-1200.webp');
});
