<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobantes y facturas (additive only — docs/STRIPE.md §Facturas):
 *
 * - Stripe: `stripe_invoice_id`, `invoice_url` (hosted page), `invoice_pdf_url`
 *   and `receipt_url` (Stripe's charge receipt) of a paid Stripe order.
 * - CFDI (Mexican tax invoice) requested at checkout: `invoice_requested`,
 *   `billing_details` (RFC, razón social, régimen fiscal, uso CFDI, CP),
 *   `cfdi_status` (pending|issued|cancelled), the stamped UUID, the PDF/XML
 *   uploaded by staff (private disk) and when it was issued.
 * - users.stripe_customer_id: one Stripe Customer per buyer, reused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('stripe_invoice_id', 100)->nullable();
            $table->text('invoice_url')->nullable();
            $table->text('invoice_pdf_url')->nullable();
            $table->text('receipt_url')->nullable();
            $table->boolean('invoice_requested')->default(false);
            $table->json('billing_details')->nullable();
            $table->string('cfdi_status', 20)->nullable()->index();
            $table->string('cfdi_uuid', 64)->nullable();
            $table->string('cfdi_pdf_path')->nullable();
            $table->string('cfdi_xml_path')->nullable();
            $table->timestamp('cfdi_issued_at')->nullable();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('stripe_customer_id', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['cfdi_status']);
            $table->dropColumn([
                'stripe_invoice_id', 'invoice_url', 'invoice_pdf_url', 'receipt_url', 'invoice_requested',
                'billing_details', 'cfdi_status', 'cfdi_uuid', 'cfdi_pdf_path', 'cfdi_xml_path', 'cfdi_issued_at',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('stripe_customer_id');
        });
    }
};
