/**
 * Stripe.js errors → clear Spanish copy (i18n keys; English in lang/en).
 * Stripe already localizes `error.message` (locale es-419), but decline
 * codes get our own wording so every message tells the shopper what to do
 * next. Unknown codes fall back to Stripe's localized message.
 */
import type { StripeError } from '@stripe/stripe-js';

type Translate = (key: string) => string;

// Written as t('…') calls so `php artisan i18n:sync` extracts them.
const declineMessages = (t: Translate): Record<string, string> => ({
    insufficient_funds: t(
        'Tu tarjeta no tiene fondos suficientes. Prueba con otra tarjeta.',
    ),
    lost_card: t(
        'Tu banco rechazó la tarjeta porque está reportada. Usa otra tarjeta.',
    ),
    stolen_card: t(
        'Tu banco rechazó la tarjeta porque está reportada. Usa otra tarjeta.',
    ),
    expired_card: t('La tarjeta está vencida. Usa otra tarjeta.'),
    incorrect_cvc: t('El código de seguridad (CVC) es incorrecto.'),
    invalid_cvc: t('El código de seguridad (CVC) es incorrecto.'),
    incorrect_number: t('El número de tarjeta no es válido.'),
    invalid_number: t('El número de tarjeta no es válido.'),
    invalid_expiry_month: t('La fecha de vencimiento no es válida.'),
    invalid_expiry_year: t('La fecha de vencimiento no es válida.'),
    incorrect_zip: t('El código postal no coincide con el de tu tarjeta.'),
    processing_error: t(
        'Hubo un error al procesar tu tarjeta. No se hizo ningún cargo; inténtalo de nuevo.',
    ),
    authentication_required: t(
        'Tu banco pidió una verificación que no se completó. Inténtalo de nuevo.',
    ),
    payment_intent_authentication_failure: t(
        'No se completó la verificación de tu banco (3D Secure). No se hizo ningún cargo; inténtalo de nuevo.',
    ),
    card_not_supported: t(
        'Esta tarjeta no acepta este tipo de compra. Usa otra tarjeta.',
    ),
    currency_not_supported: t(
        'Esta tarjeta no acepta pagos en pesos mexicanos. Usa otra tarjeta.',
    ),
    card_velocity_exceeded: t(
        'Superaste el límite de intentos de tu tarjeta. Usa otra o espera un momento.',
    ),
    try_again_later: t(
        'Tu banco no pudo procesar el pago en este momento. Inténtalo en unos minutos.',
    ),
    approve_with_id: t(
        'Tu banco no pudo autorizar el pago. Inténtalo de nuevo o llama a tu banco.',
    ),
    call_issuer: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
    do_not_honor: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
    generic_decline: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
    fraudulent: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
    pickup_card: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
    restricted_card: t(
        'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
    ),
});

export function stripeErrorMessage(error: StripeError, t: Translate): string {
    const code = error.decline_code ?? error.code ?? '';
    const known = declineMessages(t)[code];

    if (known) {
        return known;
    }

    if (error.type === 'card_error' && error.code === 'card_declined') {
        return t(
            'Tu banco rechazó el pago. Comunícate con tu banco o usa otra tarjeta.',
        );
    }

    if (error.type === 'validation_error') {
        return error.message ?? t('Revisa los datos de tu tarjeta.');
    }

    if (error.type === 'card_error') {
        return error.message ?? t('Tu tarjeta fue rechazada.');
    }

    if (error.type === 'rate_limit_error') {
        return t(
            'Demasiados intentos seguidos. Espera un momento y reintenta.',
        );
    }

    return t(
        'Algo falló al procesar el pago. No se hizo ningún cargo; inténtalo de nuevo.',
    );
}
