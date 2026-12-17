<?php

namespace App\Http\Controllers\Admin\Store;

use App\Actions\Commerce\AttachOrderCfdi;
use App\Actions\Commerce\IssueStripeInvoice;
use App\Contracts\Commerce\CfdiIssuer;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Admin order → "Comprobante y factura": attach the stamped CFDI (PDF/XML)
 * or change its status, stamp it with a PAC when one is configured, and
 * (re)generate the Stripe comprobante.
 */
class OrderInvoiceController extends Controller
{
    public function update(Request $request, Order $order, AttachOrderCfdi $attach): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'issued', 'cancelled'])],
            'cfdi_uuid' => ['nullable', 'string', 'regex:/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:5120'],
            'xml' => ['nullable', 'file', 'mimes:xml', 'max:2048'],
        ], [
            'cfdi_uuid.regex' => 'El folio fiscal (UUID) tiene el formato 8-4-4-4-12 caracteres.',
            'pdf.mimes' => 'Sube el PDF de la factura.',
            'xml.mimes' => 'Sube el XML timbrado de la factura.',
        ]);

        $attach->handle($order, $request->user(), $request->file('pdf'), $request->file('xml'), $data['cfdi_uuid'] ?? null, $data['status']);

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['status'] === 'issued' ? 'Factura marcada como emitida.' : 'Factura actualizada.']);

        return back();
    }

    public function issueWithPac(Request $request, Order $order, CfdiIssuer $issuer, AttachOrderCfdi $attach): RedirectResponse
    {
        if (! $issuer->isAvailable()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'No hay un PAC configurado. Sube el PDF y XML de la factura.']);

            return back();
        }

        try {
            $attach->fromIssued($order, $request->user(), $issuer->issue($order));
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Factura timbrada.']);
        } catch (Throwable $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => 'El PAC no pudo timbrar la factura: '.$e->getMessage()]);
        }

        return back();
    }

    public function stripeInvoice(Order $order, IssueStripeInvoice $issue): RedirectResponse
    {
        try {
            $order = $issue->handle($order);
            Inertia::flash('toast', filled($order->invoice_url) || filled($order->receipt_url)
                ? ['type' => 'success', 'message' => 'Comprobante de Stripe listo.']
                : ['type' => 'error', 'message' => 'Este pedido no tiene un pago de Stripe confirmado.']);
        } catch (Throwable $e) {
            report($e);
            Inertia::flash('toast', ['type' => 'error', 'message' => 'Stripe no pudo generar el comprobante. Revisa Configuración → Pagos.']);
        }

        return back();
    }

    public function download(Order $order, string $type): StreamedResponse
    {
        return self::stream($order, $type);
    }

    public static function stream(Order $order, string $type): StreamedResponse
    {
        $path = match ($type) {
            'pdf' => $order->cfdi_pdf_path,
            'xml' => $order->cfdi_xml_path,
            default => null,
        };

        abort_if(blank($path) || ! Storage::disk(AttachOrderCfdi::DISK)->exists($path), 404);

        return Storage::disk(AttachOrderCfdi::DISK)->download($path, "factura-{$order->order_number}.{$type}");
    }
}
