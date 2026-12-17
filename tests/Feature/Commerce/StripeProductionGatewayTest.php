<?php

use App\Actions\Commerce\CheckoutCart;
use App\Actions\Commerce\CreateOnlinePayment;
use App\Actions\Commerce\GetOrCreateCart;
use App\Enums\OrderPaymentStatus;
use App\Enums\PaymentStatus;
use App\Models\InventoryLocation;
use App\Models\Payment;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Commerce\InventoryService;
use App\Services\Commerce\Payments\PaymentSettings;
use App\Support\Commerce\WebCheckoutPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\FakeStripeHttpClient;

/**
 * Stripe as the production gateway: the real stripe-php SDK runs against
 * FakeStripeHttpClient (no network, no real keys).
 */
beforeEach(function () {
    config([
        'finisher.payments.default_gateway' => 'stripe',
        'finisher.payments.stripe.key' => 'pk_test_abc123',
        'finisher.payments.stripe.secret' => 'sk_test_secret987',
        'finisher.payments.stripe.webhook_secret' => 'whsec_test_1',
        'finisher.payments.openpay.merchant_id' => null,
    ]);
    $this->stripe = FakeStripeHttpClient::install();
});

afterEach(fn () => FakeStripeHttpClient::uninstall());

function stxOrder(): array
{
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $product = Product::factory()->create(['tracks_inventory' => true]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'base_price_minor' => 50000, 'currency' => 'MXN']);
    $location = InventoryLocation::create(['name' => 'Main', 'slug' => config('finisher.commerce.default_inventory_location_slug'), 'active' => true]);
    app(InventoryService::class)->receive($variant, $location, 5);

    $cart = app(GetOrCreateCart::class)->handle($user, null);
    $cart->items()->create(['product_variant_id' => $variant->id, 'quantity' => 1]);
    $order = app(CheckoutCart::class)->handle($cart->fresh(), $user, null, ['name' => 'Ana', 'email' => 'ana@example.com']);

    return [$user, $order];
}

function stxIntent(string $id, int $amount, string $status = 'requires_payment_method', array $extra = []): array
{
    return ['id' => $id, 'object' => 'payment_intent', 'amount' => $amount, 'amount_received' => $status === 'succeeded' ? $amount : 0, 'currency' => 'mxn', 'status' => $status, 'client_secret' => "{$id}_secret_x", 'metadata' => [], ...$extra];
}

function stxAdmin(array $permissions): User
{
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

test('the web checkout uses Stripe by default and only exposes the publishable key', function () {
    $options = app(WebCheckoutPayment::class)->options();

    expect($options['provider'])->toBe('stripe')
        ->and($options['publishable_key'])->toBe('pk_test_abc123')
        ->and($options['test_mode'])->toBeTrue()
        ->and(json_encode($options))->not->toContain('sk_test');
});

test('the PaymentIntent uses the order total, card only, and installments (MSI) disabled', function () {
    [$user, $order] = stxOrder();
    $this->stripe->on('post', '#^/v1/payment_intents$#', stxIntent('pi_new', $order->total_minor));

    $this->actingAs($user)
        ->postJson("/checkout/{$order->uuid}/online-payment", ['amount' => 1])
        ->assertOk()
        ->assertJsonPath('client_payload.client_secret', 'pi_new_secret_x')
        ->assertJsonMissingPath('client_payload.secret');

    $params = $this->stripe->requestsTo('post', '#^/v1/payment_intents$#')[0]['params'];

    expect($params['amount'])->toBe($order->total_minor)
        ->and($params['currency'])->toBe('mxn')
        ->and($params['payment_method_types'])->toBe(['card'])
        ->and($params['payment_method_options']['card']['installments']['enabled'])->toBeIn([false, 'false'])
        ->and($params['receipt_email'])->toBe('ana@example.com')
        ->and($params['metadata']['order_uuid'])->toBe($order->uuid)
        ->and(Payment::query()->where('order_id', $order->id)->first()->provider_reference)->toBe('pi_new');
});

test('the confirmation page re-reads a pending Stripe attempt server to server and marks it paid', function () {
    [$user, $order] = stxOrder();
    $this->stripe->on('post', '#^/v1/payment_intents$#', stxIntent('pi_sync', $order->total_minor));
    app(CreateOnlinePayment::class)->handle($order, 'stripe');

    $this->stripe->on('get', '#^/v1/payment_intents/pi_sync$#', stxIntent('pi_sync', $order->total_minor, 'succeeded'));

    $this->actingAs($user)->get("/checkout/{$order->uuid}/confirmacion")->assertOk();

    expect($order->fresh()->payment_status)->toBe(OrderPaymentStatus::Paid);
});

test('an admin saves Stripe keys: secrets encrypted at rest and never sent back to the page', function () {
    $admin = stxAdmin(['dashboard.admin.view', 'payments.configure']);

    $this->actingAs($admin)->put('/admin/configuracion/pagos', [
        'default_gateway' => 'stripe',
        'openpay_country' => 'MX',
        'stripe_publishable_key' => 'pk_live_panelKey1',
        'stripe_secret_key' => 'sk_live_panelSecret4321',
        'stripe_webhook_secret' => 'whsec_panel_abc',
        'stripe_invoices_enabled' => true,
        'invoice_requests_enabled' => false,
    ])->assertSessionHasNoErrors();

    $raw = DB::table('payment_settings')->first();
    expect($raw->stripe_secret_key)->not->toContain('sk_live')
        ->and($raw->stripe_webhook_secret)->not->toContain('whsec_')
        ->and(PaymentSetting::query()->first()->stripe_secret_key)->toBe('sk_live_panelSecret4321')
        ->and(config('finisher.payments.stripe.secret'))->toBe('sk_live_panelSecret4321')
        ->and(config('finisher.payments.invoices.requests_enabled'))->toBeFalse();

    $page = $this->actingAs($admin)->get('/admin/configuracion/pagos')->assertOk();
    $html = $page->getContent();

    expect($html)->not->toContain('sk_live_panelSecret4321')
        ->and($html)->not->toContain('whsec_panel_abc')
        ->and($html)->toContain('4321');

    $summary = app(PaymentSettings::class)->adminSummary()['stripe'];
    expect($summary['mode'])->toBe('live')
        ->and($summary['webhook_events'])->toContain('payment_intent.succeeded', 'charge.refunded')
        ->and($summary['webhook_url'])->toEndWith('/api/webhooks/stripe');

    // Blank secret keeps the saved one.
    $this->actingAs($admin)->put('/admin/configuracion/pagos', [
        'default_gateway' => 'stripe', 'openpay_country' => 'MX',
        'stripe_publishable_key' => 'pk_live_panelKey1', 'stripe_secret_key' => '',
    ])->assertSessionHasNoErrors();

    expect(PaymentSetting::query()->first()->stripe_secret_key)->toBe('sk_live_panelSecret4321');
});

test('test and live Stripe keys cannot be mixed', function () {
    $admin = stxAdmin(['dashboard.admin.view', 'payments.configure']);

    $this->actingAs($admin)->put('/admin/configuracion/pagos', [
        'default_gateway' => 'stripe', 'openpay_country' => 'MX',
        'stripe_publishable_key' => 'pk_test_abc', 'stripe_secret_key' => 'sk_live_xyz',
    ])->assertSessionHasErrors('stripe_secret_key');
});

test('Probar conexión reads the Stripe account and reports the mode', function () {
    $admin = stxAdmin(['dashboard.admin.view', 'payments.configure']);
    $this->stripe->on('get', '#^/v1/account$#', ['id' => 'acct_1', 'object' => 'account', 'charges_enabled' => true, 'settings' => ['dashboard' => ['display_name' => 'Finisher Legacy']]]);

    $this->actingAs($admin)->postJson('/admin/configuracion/pagos/probar', ['provider' => 'stripe'])
        ->assertOk()
        ->assertJson(['ok' => true])
        ->assertJsonPath('message', 'Conexión correcta con Stripe (Finisher Legacy, modo prueba).');

    $this->stripe->on('get', '#^/v1/account$#', ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key']], 401);

    $this->actingAs($admin)->postJson('/admin/configuracion/pagos/probar', ['provider' => 'stripe'])
        ->assertOk()
        ->assertJson(['ok' => false]);
});

test('an admin refunds a paid Stripe payment; the order is refunded only after Stripe confirms it', function () {
    [, $order] = stxOrder();
    $payment = Payment::create([
        'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'provider' => 'stripe', 'method' => 'online_card',
        'status' => PaymentStatus::Paid, 'amount_minor' => $order->total_minor, 'currency' => 'MXN', 'provider_reference' => 'pi_paid', 'paid_at' => now(),
    ]);
    $order->update(['payment_status' => OrderPaymentStatus::Paid]);

    $charge = ['id' => 'ch_1', 'object' => 'charge', 'amount' => $order->total_minor, 'amount_refunded' => 0, 'refunded' => false, 'currency' => 'mxn', 'payment_intent' => 'pi_paid'];
    $this->stripe->on('get', '#^/v1/payment_intents/pi_paid$#', stxIntent('pi_paid', $order->total_minor, 'succeeded', ['latest_charge' => $charge]));
    $this->stripe->on('post', '#^/v1/refunds$#', ['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => $order->total_minor]);
    $this->stripe->on('get', '#^/v1/charges/ch_1$#', [...$charge, 'amount_refunded' => $order->total_minor, 'refunded' => true]);

    $admin = stxAdmin(['dashboard.admin.view', 'payments.refund']);

    $this->actingAs($admin)
        ->post("/admin/orders/{$order->uuid}/payments/{$payment->id}/refund", ['reason' => 'Cliente canceló'])
        ->assertRedirect();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($order->fresh()->payment_status)->toBe(OrderPaymentStatus::Refunded)
        ->and($this->stripe->requestsTo('post', '#^/v1/refunds$#')[0]['params']['payment_intent'])->toBe('pi_paid');
});

test('a signed Stripe webhook ticks the admin checklist', function () {
    $payload = json_encode(['id' => 'evt_x', 'object' => 'event', 'type' => 'customer.created', 'data' => ['object' => ['id' => 'cus_1', 'object' => 'customer']]]);
    $ts = time();

    $this->call('POST', '/api/webhooks/stripe', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => "t={$ts},v1=".hash_hmac('sha256', "{$ts}.{$payload}", 'whsec_test_1'),
        'CONTENT_TYPE' => 'application/json',
    ], $payload)->assertOk();

    expect(app(PaymentSettings::class)->adminSummary()['stripe']['webhook_last_received_at'])->not->toBeNull();
});
