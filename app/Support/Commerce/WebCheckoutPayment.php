<?php

namespace App\Support\Commerce;

use App\Services\Commerce\Payments\StripePaymentGateway;

/**
 * Which online method a web payment page shows (spec §24-§26): the
 * configured `default_gateway` (Stripe by default) when it has keys,
 * otherwise whichever of Stripe / OpenPay is ready. Every web payment
 * page uses it — the store checkout, the mobile app's one-time checkout
 * (`/pago/app/{token}`), cheer messages, photos and space expansions —
 * so switching the gateway in /admin/configuracion/pagos moves all of
 * them at once. Only public, client-side values ever leave this class —
 * never a secret key.
 */
final class WebCheckoutPayment
{
    public function __construct(private readonly StripePaymentGateway $stripe) {}

    /**
     * @return array{provider: 'stripe'|'openpay'|null, publishable_key: string|null, openpay: array{merchant_id: string, public_key: string, sandbox: bool}|null, test_mode: bool}
     */
    public function options(): array
    {
        $stripeReady = $this->stripe->isReadyForCheckout();
        $openpay = $this->openpayConfig();
        $preferred = (string) config('finisher.payments.default_gateway', 'stripe');

        $provider = match (true) {
            $preferred === 'stripe' && $stripeReady => 'stripe',
            $preferred === 'openpay' && $openpay !== null => 'openpay',
            $stripeReady => 'stripe',
            $openpay !== null => 'openpay',
            default => null,
        };

        $publishable = (string) config('finisher.payments.stripe.key');

        return [
            'provider' => $provider,
            'publishable_key' => $provider === 'stripe' ? $publishable : null,
            'openpay' => $provider === 'openpay' ? $openpay : null,
            // "Modo de prueba" ribbon on the payment pages.
            'test_mode' => match ($provider) {
                'stripe' => ! str_starts_with($publishable, 'pk_live_'),
                'openpay' => (bool) ($openpay['sandbox'] ?? true),
                default => false,
            },
        ];
    }

    /**
     * Hosted payment pages outside the store checkout (the app's one-time
     * checkout, cheer messages). Same choice as the web checkout — kept as
     * its own name so callers read clearly.
     *
     * @return array{provider: 'stripe'|'openpay'|null, publishable_key: string|null, openpay: array{merchant_id: string, public_key: string, sandbox: bool}|null, test_mode: bool}
     */
    public function hosted(): array
    {
        return $this->options();
    }

    /**
     * @return array{merchant_id: string, public_key: string, sandbox: bool}|null
     */
    private function openpayConfig(): ?array
    {
        $merchantId = config('finisher.payments.openpay.merchant_id');
        $publicKey = config('finisher.payments.openpay.public_key');

        if (blank($merchantId) || blank($publicKey) || blank(config('finisher.payments.openpay.private_key'))) {
            return null;
        }

        return [
            'merchant_id' => (string) $merchantId,
            'public_key' => (string) $publicKey,
            'sandbox' => ! (bool) config('finisher.payments.openpay.production_mode'),
        ];
    }
}
