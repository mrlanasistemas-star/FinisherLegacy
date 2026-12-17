<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stripe credentials editable from /admin/configuracion/pagos (additive —
 * nothing existing changes). The secret key and the webhook signing
 * secret go through Laravel's `encrypted` cast (APP_KEY); only the last
 * four characters of the secret key are kept in clear for the admin hint.
 * Empty columns fall back to .env (STRIPE_KEY / STRIPE_SECRET /
 * STRIPE_WEBHOOK_SECRET).
 *
 * Also the two invoicing switches: Stripe invoice (receipt PDF) for every
 * paid Stripe order, and the "Necesito factura" (CFDI) request at checkout.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->string('stripe_publishable_key', 255)->nullable();
            $table->text('stripe_secret_key')->nullable();
            $table->string('stripe_secret_key_last4', 4)->nullable();
            $table->text('stripe_webhook_secret')->nullable();
            $table->timestamp('stripe_verified_at')->nullable();
            $table->boolean('stripe_invoices_enabled')->default(true);
            $table->boolean('invoice_requests_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->dropColumn([
                'stripe_publishable_key', 'stripe_secret_key', 'stripe_secret_key_last4',
                'stripe_webhook_secret', 'stripe_verified_at', 'stripe_invoices_enabled', 'invoice_requests_enabled',
            ]);
        });
    }
};
