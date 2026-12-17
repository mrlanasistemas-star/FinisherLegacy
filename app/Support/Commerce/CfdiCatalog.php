<?php

namespace App\Support\Commerce;

/**
 * SAT catalogs used by "Necesito factura" (CFDI 4.0): régimen fiscal
 * (c_RegimenFiscal) and uso del CFDI (c_UsoCFDI) — only the options a
 * retail buyer realistically picks — plus the RFC format check.
 */
final class CfdiCatalog
{
    /**
     * Persona física (13) or moral (12); homoclave + check digit.
     */
    public const string RFC_PATTERN = '/^([A-ZÑ&]{3,4})(\d{2})(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])([A-Z\d]{2})([A\d])$/u';

    /** @return array<string, string> code => label */
    public static function regimes(): array
    {
        return [
            '601' => __('601 · General de Ley Personas Morales'),
            '603' => __('603 · Personas Morales con Fines no Lucrativos'),
            '605' => __('605 · Sueldos y Salarios e Ingresos Asimilados a Salarios'),
            '606' => __('606 · Arrendamiento'),
            '608' => __('608 · Demás ingresos'),
            '612' => __('612 · Personas Físicas con Actividades Empresariales y Profesionales'),
            '616' => __('616 · Sin obligaciones fiscales'),
            '621' => __('621 · Incorporación Fiscal'),
            '625' => __('625 · Actividades Empresariales con ingresos a través de Plataformas Tecnológicas'),
            '626' => __('626 · Régimen Simplificado de Confianza (RESICO)'),
        ];
    }

    /** @return array<string, string> code => label */
    public static function uses(): array
    {
        return [
            'G01' => __('G01 · Adquisición de mercancías'),
            'G03' => __('G03 · Gastos en general'),
            'S01' => __('S01 · Sin efectos fiscales'),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(array $map): array
    {
        return array_values(array_map(fn (string $code, string $label) => ['value' => $code, 'label' => $label], array_keys($map), $map));
    }

    public static function normalizeRfc(?string $rfc): string
    {
        return mb_strtoupper(preg_replace('/[\s\-]/u', '', (string) $rfc) ?? '');
    }
}
