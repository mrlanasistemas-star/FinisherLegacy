<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Admin\Store\OrderInvoiceController;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /mis-pedidos/{order}/factura/{pdf|xml} — the buyer downloads the CFDI
 * staff attached to their own order (private disk, never a public URL).
 */
class OrderInvoiceDownloadController extends Controller
{
    public function __invoke(Request $request, Order $order, string $type): StreamedResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);
        abort_unless($order->cfdi_status === 'issued', 404);

        return OrderInvoiceController::stream($order, $type);
    }
}
