<?php

use App\Actions\Commerce\AttachOrderCfdi;
use App\Actions\Commerce\CheckoutCart;
use App\Actions\Commerce\GetOrCreateCart;
use App\Actions\Commerce\IssueStripeInvoice;
use App\Enums\OrderPaymentStatus;
use App\Enums\PaymentStatus;
use App\Models\InventoryLocation;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Commerce\InventoryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\FakeStripeHttpClient;

/**
 * Comprobantes (Stripe Invoice paid out of band) and CFDI requests
 * ("Necesito factura") — docs/STRIPE.md §Facturas. Stripe is faked at the
 * HTTP layer; the real SDK runs.
 */
beforeEach(function () {
    config([
        'finisher.payments.stripe.key' => 'pk_test_abc',
        'finisher.payments.stripe.secret' => 'sk_test_abc',
        'finisher.payments.invoices.stripe_enabled' => true,
        'finisher.payments.invoices.requests_enabled' => true,
    ]);
    $this->stripe = FakeStripeHttpClient::install();
});

afterEach(fn () => FakeStripeHttpClient::uninstall());

function invCartUser(): User
{
    $user = User::factory()->create();
    $product = Product::factory()->create(['tracks_inventory' => true]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'base_price_minor' => 50000, 'currency' => 'MXN']);
    $location = InventoryLocation::create(['name' => 'Main', 'slug' => config('finisher.commerce.default_inventory_location_slug'), 'active' => true]);
    app(InventoryService::class)->receive($variant, $location, 5);
    $cart = app(GetOrCreateCart::class)->handle($user, null);
    $cart->items()->create(['product_variant_id' => $variant->id, 'quantity' => 2]);

    return $user;
}

function invPaidStripeOrder(): Order
{
    $user = invCartUser();
    $cart = app(GetOrCreateCart::class)->handle($user, null);
    $order = app(CheckoutCart::class)->handle($cart, $user, null, ['name' => 'Ana López', 'email' => 'ana@example.com']);

    Payment::create([
        'uuid' => (string) Str::uuid(), 'order_id' => $order->id, 'provider' => 'stripe', 'method' => 'online_card',
        'status' => PaymentStatus::Paid, 'amount_minor' => $order->total_minor, 'currency' => 'MXN', 'provider_reference' => 'pi_inv', 'paid_at' => now(),
    ]);
    $order->update(['payment_status' => OrderPaymentStatus::Paid]);

    return $order->fresh();
}

function invAdmin(array $permissions): User
{
    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = User::factory()->create();
    $user->givePermissionTo($permissions);

    return $user;
}

test('checkout stores the CFDI data when the customer asks for an invoice', function () {
    $user = invCartUser();

    $this->actingAs($user)->post('/checkout', [
        'name' => 'Ana', 'email' => 'ana@example.com', 'delivery_method' => 'pickup',
        'invoice_requested' => true,
        'billing_rfc' => 'lopa900101ab1',
        'billing_name' => 'Ana López Pérez',
        'billing_regime' => '612',
        'billing_use' => 'G03',
        'billing_postal_code' => '06600',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $order = Order::query()->where('user_id', $user->id)->firstOrFail();

    expect($order->invoice_requested)->toBeTrue()
        ->and($order->cfdi_status)->toBe('pending')
        ->and($order->billing_details)->toMatchArray(['rfc' => 'LOPA900101AB1', 'name' => 'ANA LÓPEZ PÉREZ', 'regime' => '612', 'use' => 'G03', 'postal_code' => '06600']);
});

test('an invalid RFC or missing fiscal data is rejected; no invoice means no CFDI data', function () {
    $user = invCartUser();

    $this->actingAs($user)->post('/checkout', [
        'name' => 'Ana', 'email' => 'ana@example.com', 'delivery_method' => 'pickup',
        'invoice_requested' => true, 'billing_rfc' => 'NOVALIDO', 'billing_postal_code' => '123',
    ])->assertSessionHasErrors(['billing_rfc', 'billing_name', 'billing_regime', 'billing_postal_code']);

    $this->actingAs($user)->post('/checkout', [
        'name' => 'Ana', 'email' => 'ana@example.com', 'delivery_method' => 'pickup', 'billing_rfc' => 'NOVALIDO',
    ])->assertSessionHasNoErrors();

    expect(Order::query()->where('user_id', $user->id)->first()->invoice_requested)->toBeFalse();
});

test('invoice requests can be switched off from the admin settings', function () {
    config(['finisher.payments.invoices.requests_enabled' => false]);
    $user = invCartUser();

    $this->actingAs($user)->post('/checkout', [
        'name' => 'Ana', 'email' => 'ana@example.com', 'delivery_method' => 'pickup',
        'invoice_requested' => true, 'billing_rfc' => 'x',
    ])->assertSessionHasNoErrors();

    expect(Order::query()->where('user_id', $user->id)->first()->invoice_requested)->toBeFalse();
});

test('a paid Stripe order gets a Stripe invoice marked paid out of band, lines adding up to the total', function () {
    $order = invPaidStripeOrder();
    $order->update(['billing_details' => ['rfc' => 'LOPA900101AB1']]);

    $this->stripe
        ->on('get', '#^/v1/payment_intents/pi_inv$#', ['id' => 'pi_inv', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $order->total_minor, 'currency' => 'mxn', 'latest_charge' => ['id' => 'ch_1', 'object' => 'charge', 'receipt_url' => 'https://pay.stripe.com/receipts/r1']])
        ->on('post', '#^/v1/customers$#', ['id' => 'cus_1', 'object' => 'customer'])
        ->on('post', '#^/v1/invoices$#', ['id' => 'in_1', 'object' => 'invoice', 'status' => 'draft'])
        ->on('post', '#^/v1/invoiceitems$#', ['id' => 'ii_1', 'object' => 'invoiceitem'])
        ->on('post', '#^/v1/invoices/in_1/finalize$#', ['id' => 'in_1', 'object' => 'invoice', 'status' => 'open'])
        ->on('post', '#^/v1/invoices/in_1/pay$#', ['id' => 'in_1', 'object' => 'invoice', 'status' => 'paid', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1', 'invoice_pdf' => 'https://pay.stripe.com/invoice/1/pdf']);

    app(IssueStripeInvoice::class)->handle($order);

    $order->refresh();
    expect($order->stripe_invoice_id)->toBe('in_1')
        ->and($order->invoice_url)->toBe('https://invoice.stripe.com/i/1')
        ->and($order->invoice_pdf_url)->toBe('https://pay.stripe.com/invoice/1/pdf')
        ->and($order->receipt_url)->toBe('https://pay.stripe.com/receipts/r1')
        ->and($order->user->fresh()->stripe_customer_id)->toBe('cus_1');

    $items = $this->stripe->requestsTo('post', '#^/v1/invoiceitems$#');
    expect(array_sum(array_map(fn ($r) => (int) $r['params']['amount'], $items)))->toBe($order->total_minor)
        ->and($this->stripe->requestsTo('post', '#^/v1/invoices/in_1/pay$#')[0]['params']['paid_out_of_band'])->toBeIn([true, 'true']);

    // Idempotent: a second run creates nothing new.
    app(IssueStripeInvoice::class)->handle($order);
    expect($this->stripe->requestsTo('post', '#^/v1/invoices$#'))->toHaveCount(1);
});

test('the customer sees comprobante links on their order page', function () {
    $order = invPaidStripeOrder();
    $order->update(['invoice_pdf_url' => 'https://pay.stripe.com/invoice/1/pdf']);

    $this->actingAs($order->user)->get("/mis-pedidos/{$order->uuid}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('invoice.invoice_pdf_url', 'https://pay.stripe.com/invoice/1/pdf'));
});

test('staff attach the stamped CFDI; the buyer downloads it and nobody else can', function () {
    Storage::fake('local');
    $order = invPaidStripeOrder();
    $order->update(['invoice_requested' => true, 'cfdi_status' => 'pending', 'billing_details' => ['rfc' => 'LOPA900101AB1', 'name' => 'ANA', 'regime' => '612', 'use' => 'G03', 'postal_code' => '06600']]);

    $xml = '<?xml version="1.0"?><cfdi:Comprobante><cfdi:Complemento><tfd:TimbreFiscalDigital Version="1.1" UUID="6f9a2b1c-1111-4222-8333-944455556666"/></cfdi:Complemento></cfdi:Comprobante>';
    $admin = invAdmin(['dashboard.admin.view', 'orders.view', 'orders.manage']);

    $this->actingAs($admin)->get("/admin/orders/{$order->uuid}")
        ->assertInertia(fn ($page) => $page->where('invoice.requested', true)->where('invoice.cfdi_status', 'pending')->where('invoice.billing.rfc', 'LOPA900101AB1'));

    $this->actingAs($admin)->post("/admin/orders/{$order->uuid}/factura", [
        'status' => 'issued',
        'pdf' => UploadedFile::fake()->create('f.pdf', 20, 'application/pdf'),
        'xml' => UploadedFile::fake()->createWithContent('f.xml', $xml),
    ])->assertSessionHasNoErrors()->assertRedirect();

    $order->refresh();
    expect($order->cfdi_status)->toBe('issued')
        ->and($order->cfdi_uuid)->toBe('6F9A2B1C-1111-4222-8333-944455556666')
        ->and($order->cfdi_issued_at)->not->toBeNull();

    $this->actingAs($order->user)->get("/mis-pedidos/{$order->uuid}/factura/xml")->assertOk();
    $this->actingAs(User::factory()->create())->get("/mis-pedidos/{$order->uuid}/factura/xml")->assertForbidden();
});

test('the XML UUID parser reads the TimbreFiscalDigital', function () {
    expect(AttachOrderCfdi::uuidFromXml('<tfd:TimbreFiscalDigital Version="1.1" UUID="abcdef01-2345-6789-abcd-ef0123456789" />'))
        ->toBe('ABCDEF01-2345-6789-ABCD-EF0123456789')
        ->and(AttachOrderCfdi::uuidFromXml('<x/>'))->toBeNull();
});
