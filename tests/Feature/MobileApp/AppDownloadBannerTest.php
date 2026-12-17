<?php

use App\Support\MobileApp\AppStoreLinks;
use Database\Seeders\RolePermissionSeeder;

require_once __DIR__.'/../LegacyTags/helpers.php';
require_once __DIR__.'/../LegacyTags/story-helpers.php';

const ANDROID_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
const IPHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

beforeEach(function () {
    config([
        'legacy_tags.app.android_url' => null,
        'legacy_tags.app.ios_url' => null,
        'nfc.app.android_package' => 'com.finisherlegacy.app',
    ]);
});

test('without store links the tag page banner points to the /app landing', function () {
    $this->seed(RolePermissionSeeder::class);
    $code = deliveredTag()->public_code;

    $this->withHeader('User-Agent', ANDROID_UA)
        ->get(route('activate.show', ['code' => $code, 'src' => 'nfc']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('activate/Show')
            ->where('appBanner.platform', 'android')
            ->where('appBanner.published', false)
            ->where('appBanner.store_url', route('landing.app'))
            ->where('appBanner.open_in_app_url', null));
});

test('the .env store links are used per platform, with an Android intent to open the app', function () {
    $this->seed(RolePermissionSeeder::class);
    config([
        'legacy_tags.app.android_url' => 'https://play.google.com/store/apps/details?id=com.finisherlegacy.app',
        'legacy_tags.app.ios_url' => 'https://apps.apple.com/mx/app/finisher-legacy/id123',
    ]);
    $code = deliveredTag()->public_code;
    $url = route('activate.show', ['code' => $code]);

    $this->withHeader('User-Agent', ANDROID_UA)->get($url)
        ->assertInertia(fn ($page) => $page
            ->where('appBanner.store_url', 'https://play.google.com/store/apps/details?id=com.finisherlegacy.app')
            ->where('appBanner.published', true)
            ->where('appBanner.open_in_app_url', fn (string $intent) => str_starts_with($intent, 'intent://')
                && str_contains($intent, ';package=com.finisherlegacy.app;')
                && str_contains($intent, 'S.browser_fallback_url='.rawurlencode('https://play.google.com/store/apps/details?id=com.finisherlegacy.app'))));

    $this->withHeader('User-Agent', IPHONE_UA)->get($url)
        ->assertInertia(fn ($page) => $page
            ->where('appBanner.platform', 'ios')
            ->where('appBanner.store_url', 'https://apps.apple.com/mx/app/finisher-legacy/id123')
            ->where('appBanner.open_in_app_url', null));
});

test('admin settings override .env and are exposed by the public API', function () {
    $this->seed(RolePermissionSeeder::class);
    config(['legacy_tags.app.android_url' => 'https://play.google.com/store/apps/details?id=env.value']);
    $admin = tagStaff();

    $this->actingAs($admin)->put(route('admin.settings.app-links.update'), [
        'play_store_url' => 'https://play.google.com/store/apps/details?id=com.finisherlegacy.app',
        'app_store_url' => '',
        'android_package' => 'com.finisherlegacy.app',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(AppStoreLinks::resolve())
        ->play_store_url->toBe('https://play.google.com/store/apps/details?id=com.finisherlegacy.app')
        ->app_store_url->toBeNull()
        ->ios_published->toBeFalse();

    $this->getJson('/api/v1/app/links')
        ->assertOk()
        ->assertJsonPath('data.play_store_url', 'https://play.google.com/store/apps/details?id=com.finisherlegacy.app')
        ->assertJsonPath('data.app_store_url', null)
        ->assertJsonPath('data.fallback_url', route('landing.app'));

    $this->actingAs($admin)->put(route('admin.settings.app-links.update'), [
        'play_store_url' => 'http://not-https.example',
        'android_package' => 'not a package',
    ])->assertSessionHasErrors(['play_store_url', 'android_package']);
});

test('the app link files stay 404 until the identifiers are configured', function () {
    config(['nfc.app.apple_team_id' => null, 'nfc.app.android_sha256' => []]);
    $this->get('/.well-known/assetlinks.json')->assertNotFound();
    $this->get('/.well-known/apple-app-site-association')->assertNotFound();

    config(['nfc.app.apple_team_id' => 'ABCDE12345', 'nfc.app.android_sha256' => ['AA:BB']]);
    $this->get('/.well-known/assetlinks.json')->assertOk()->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('0.target.package_name', 'com.finisherlegacy.app');
    $this->get('/.well-known/apple-app-site-association')->assertOk()->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('applinks.details.0.appID', 'ABCDE12345.com.finisherlegacy.app');
});
