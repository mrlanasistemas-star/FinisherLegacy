<?php

namespace App\Enums;

/**
 * One row of a unit's history (legacy_tag_events) — the per-unit kardex that
 * answers "where was it, who sold it, who activated it".
 */
enum LegacyTagEventType: string
{
    case Created = 'created';
    case Received = 'received';
    case Transferred = 'transferred';
    case Reserved = 'reserved';
    case Released = 'released';
    case Sold = 'sold';
    case Delivered = 'delivered';
    case Activated = 'activated';
    case OwnershipRevoked = 'ownership_revoked';
    case Replaced = 'replaced';
    case Returned = 'returned';
    case Restocked = 'restocked';
    case Disabled = 'disabled';
    case Enabled = 'enabled';
    case Note = 'note';
    case NfcBound = 'nfc_bound';
    case ActivationFailed = 'activation_failed';
    case ReportedMissing = 'reported_missing';
    case Recovered = 'recovered';
    /** Tarjeta de ánimo bound (or re-bound) to a cheer link. */
    case CheerBound = 'cheer_bound';
    /** Tarjeta de ánimo deactivated by its owner (no link). */
    case CheerUnbound = 'cheer_unbound';
    /** Card chained to another memory or a person (Varias tarjetas para la misma medalla). */
    case Linked = 'linked';
    /** Staff moved a chained card to another memory / person. */
    case Relinked = 'relinked';
    /** Staff released a chained card (it can get its own memory again). */
    case Unlinked = 'unlinked';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Creado en lote',
            self::Received => 'Recibido en inventario',
            self::Transferred => 'Transferido',
            self::Reserved => 'Reservado',
            self::Released => 'Reserva liberada',
            self::Sold => 'Vendido',
            self::Delivered => 'Entregado',
            self::Activated => 'Activado',
            self::OwnershipRevoked => 'Propiedad revocada',
            self::Replaced => 'Reemplazado',
            self::Returned => 'Devuelto',
            self::Restocked => 'Regresó a inventario',
            self::Disabled => 'Desactivado',
            self::Enabled => 'Reactivado',
            self::Note => 'Nota',
            self::NfcBound => 'Chip NFC vinculado',
            self::ActivationFailed => 'Intento de activación fallido',
            self::ReportedMissing => 'Reportado extraviado o robado',
            self::Recovered => 'Recuperado',
            self::CheerBound => 'Tarjeta de ánimo vinculada a un enlace',
            self::CheerUnbound => 'Tarjeta de ánimo desactivada',
            self::Linked => 'Encadenada a un recuerdo',
            self::Relinked => 'Encadenamiento cambiado por soporte',
            self::Unlinked => 'Encadenamiento liberado por soporte',
        };
    }
}
