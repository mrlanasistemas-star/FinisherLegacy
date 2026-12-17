<?php

namespace App\Services\Commerce\Invoicing;

use App\Contracts\Commerce\CfdiIssuer;
use App\Models\Order;
use App\Support\Commerce\IssuedCfdi;
use RuntimeException;

/**
 * No PAC contracted yet: CFDIs are stamped outside the app and uploaded by
 * staff from the admin order page. See App\Contracts\Commerce\CfdiIssuer.
 */
class NullCfdiIssuer implements CfdiIssuer
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function issue(Order $order): IssuedCfdi
    {
        throw new RuntimeException('No hay un PAC configurado para timbrar CFDI. Sube el PDF y XML desde el pedido.');
    }
}
