<?php

namespace App\Support\Commerce;

/**
 * What a PAC returns for a stamped CFDI (App\Contracts\Commerce\CfdiIssuer).
 */
final readonly class IssuedCfdi
{
    public function __construct(
        public string $uuid,
        public ?string $pdf = null,
        public ?string $xml = null,
    ) {}
}
