<?php

namespace App\Actions\Commerce;

use App\Models\Order;
use App\Models\User;
use App\Support\Commerce\IssuedCfdi;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Staff attach the stamped CFDI (PDF and/or XML) to an Order that asked
 * for "factura", or record one stamped by a PAC (App\Contracts\Commerce\
 * CfdiIssuer). Files live on the private `local` disk under cfdi/{order}
 * and are only served through authorized routes (buyer and staff). The
 * CFDI UUID is read from the XML's TimbreFiscalDigital when not typed.
 */
class AttachOrderCfdi
{
    public const string DISK = 'local';

    public function handle(Order $order, User $actor, ?UploadedFile $pdf, ?UploadedFile $xml, ?string $uuid, string $status = 'issued'): Order
    {
        $changes = ['cfdi_status' => $status];

        if ($pdf !== null) {
            $changes['cfdi_pdf_path'] = $pdf->storeAs("cfdi/{$order->uuid}", "factura-{$order->order_number}.pdf", self::DISK);
        }

        if ($xml !== null) {
            $contents = (string) file_get_contents($xml->getRealPath());
            $changes['cfdi_xml_path'] = $xml->storeAs("cfdi/{$order->uuid}", "factura-{$order->order_number}.xml", self::DISK);
            $uuid = filled($uuid) ? $uuid : self::uuidFromXml($contents);
        }

        if (filled($uuid)) {
            $changes['cfdi_uuid'] = mb_strtoupper(trim((string) $uuid));
        }

        if ($status === 'issued' && $order->cfdi_issued_at === null) {
            $changes['cfdi_issued_at'] = now();
        }

        $order->update($changes);

        activity('orders')
            ->causedBy($actor)
            ->performedOn($order)
            ->event('cfdi')
            ->withProperties(['status' => $status, 'uuid' => $changes['cfdi_uuid'] ?? $order->cfdi_uuid, 'pdf' => $pdf !== null, 'xml' => $xml !== null])
            ->log('Actualizó la factura (CFDI) del pedido');

        return $order;
    }

    /**
     * Stores what a PAC returned for this Order.
     */
    public function fromIssued(Order $order, User $actor, IssuedCfdi $cfdi): Order
    {
        $changes = ['cfdi_status' => 'issued', 'cfdi_uuid' => mb_strtoupper($cfdi->uuid), 'cfdi_issued_at' => now()];

        if ($cfdi->pdf !== null) {
            $path = "cfdi/{$order->uuid}/factura-{$order->order_number}.pdf";
            Storage::disk(self::DISK)->put($path, $cfdi->pdf);
            $changes['cfdi_pdf_path'] = $path;
        }

        if ($cfdi->xml !== null) {
            $path = "cfdi/{$order->uuid}/factura-{$order->order_number}.xml";
            Storage::disk(self::DISK)->put($path, $cfdi->xml);
            $changes['cfdi_xml_path'] = $path;
        }

        $order->update($changes);

        activity('orders')->causedBy($actor)->performedOn($order)->event('cfdi')
            ->withProperties(['status' => 'issued', 'uuid' => $changes['cfdi_uuid'], 'pac' => true])
            ->log('Timbró la factura (CFDI) del pedido con el PAC');

        return $order;
    }

    public static function uuidFromXml(string $xml): ?string
    {
        return preg_match('/TimbreFiscalDigital[^>]*\sUUID="([0-9A-Fa-f\-]{36})"/', $xml, $m) === 1 ? mb_strtoupper($m[1]) : null;
    }
}
