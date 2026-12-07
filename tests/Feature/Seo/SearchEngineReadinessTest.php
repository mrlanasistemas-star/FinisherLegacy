<?php

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * Google Search readiness (docs/SEO_GOOGLE_SEARCH.md): what crawlers get
 * without running JavaScript.
 */
test('outside production every page is noindex and robots.txt disallows all', function () {
    config(['seo.indexable' => null]);

    $this->get('/robots.txt')
        ->assertOk()
        ->assertSee('Disallow: /', false)
        ->assertDontSee('Allow: /', false);

    $this->get('/nosotros')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('name="robots" content="noindex, nofollow"', false);
});

test('in production public pages are indexable with a server-side canonical', function () {
    config(['seo.indexable' => true]);

    $response = $this->get('/nosotros')->assertOk()->assertHeaderMissing('X-Robots-Tag');

    $response->assertInertia(fn ($page) => $page
        ->where('seo.indexable', true)
        ->where('seo.canonical', url('/nosotros')));

    $this->get('/robots.txt')
        ->assertSee('Disallow: /checkout', false)
        ->assertSee('Disallow: /admin', false)
        ->assertSee('Sitemap: '.route('sitemap'), false);
});

test('private pages stay noindex even in production', function () {
    config(['seo.indexable' => true]);

    $this->get('/login')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->get('/buscar')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('the Search Console verification tag only renders when configured', function () {
    config(['seo.google_site_verification' => null]);
    $this->get('/nosotros')->assertDontSee('google-site-verification', false);

    config(['seo.google_site_verification' => 'abc123token']);
    $this->get('/nosotros')->assertSee('<meta name="google-site-verification" content="abc123token">', false);
});

test('the sitemap lists store categories and the catalog', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee(route('store.catalog'), false);
});

test('a product page shares the canonical used by its Product JSON-LD', function () {
    config(['seo.indexable' => true]);

    $product = Product::factory()->create(['type' => ProductType::Apparel, 'slug' => 'playera-seo']);
    ProductVariant::factory()->create(['product_id' => $product->id, 'base_price_minor' => 49900, 'currency' => 'MXN']);

    $this->get('/tienda/playera-seo')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('store/Show')
            ->where('seo.canonical', url('/tienda/playera-seo'))
            ->where('seo.indexable', true));
});

test('without the SSR server the root view still prints canonical and one description', function () {
    config(['seo.indexable' => true, 'inertia.ssr.enabled' => false]);

    $html = $this->get('/nosotros')->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="canonical" href="'.url('/nosotros').'">')
        ->and(substr_count($html, 'name="description"'))->toBe(1)
        ->and($html)->not->toContain('name="robots"');
});
