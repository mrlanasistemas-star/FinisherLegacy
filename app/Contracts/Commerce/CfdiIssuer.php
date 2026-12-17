<?php

namespace App\Contracts\Commerce;

use App\Models\Order;
use App\Support\Commerce\IssuedCfdi;

/**
 * Stamps a CFDI 4.0 (Mexican tax invoice) for a paid Order with the
 * buyer's `billing_details` — the seam for a PAC (Facturama, SW Sapien,
 * Facturapi, Finkok…). Bound in AppServiceProvider to
 * App\Services\Commerce\Invoicing\NullCfdiIssuer until a PAC is contracted:
 * meanwhile staff stamp the CFDI outside the app and upload the PDF/XML in
 * the admin order page (App\Actions\Commerce\AttachOrderCfdi).
 *
 * To plug a PAC: implement this interface (call its API with the order's
 * items, totals and billing_details; return the UUID + PDF/XML bytes),
 * bind it instead of the null one, and the admin "Emitir con PAC" button
 * appears automatically (isAvailable() === true). docs/STRIPE.md §CFDI.
 */
interface CfdiIssuer
{
    public function isAvailable(): bool;

    public function issue(Order $order): IssuedCfdi;
}
