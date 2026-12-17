<?php

namespace App\Services\Commerce\Payments;

use App\Contracts\Commerce\ResumablePaymentGateway;
use App\Enums\PaymentStatus;
use App\Exceptions\InvalidPaymentWebhookSignatureException;
use App\Exceptions\PaymentGatewayNotConfiguredException;
use App\Exceptions\PaymentRefundException;
use App\Exceptions\UnhandledPaymentWebhookEventException;
use App\Models\Order;
use App\Models\Payment;
use App\Support\Commerce\OnlinePaymentIntent;
use App\Support\Commerce\PaymentWebhookOutcome;
use Illuminate\Http\Request;
use Stripe\Charge;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Webhook;
use UnexpectedValueException;

/**
 * Real implementation using the official `stripe/stripe-php` SDK (brief
 * §22/§67/§93). Amount always comes from the already-computed `Order` —
 * never a frontend-supplied value. Throws PaymentGatewayNotConfiguredException
 * when `config('finisher.payments.stripe')` has no secret set — that's the
 * expected path in dev/test/CI without real keys; the SDK calls themselves
 * are real and ready the moment keys are set via env.
 *
 * Primary gateway of every web purchase (Payment Element on /checkout,
 * /pago/app/{token}, photos, cheer messages, space expansions); the
 * returned `client_secret` can also feed a native PaymentSheet. Card data
 * goes straight from the browser/device to Stripe and never touches
 * Laravel. The Order is only ever marked paid by the signed webhook or by
 * fetchOutcome()'s server-to-server read — never by the client's own claim.
 *
 * NO "meses sin intereses": card installments are explicitly disabled on
 * every PaymentIntent (`payment_method_options.card.installments.enabled =
 * false`) — the business charges in a single payment only. Only `card` is
 * offered (Apple Pay / Google Pay ride on it): asynchronous methods like
 * OXXO would settle days after the order's stock reservation expires.
 */
class StripePaymentGateway implements ResumablePaymentGateway
{
    /**
     * PaymentIntent statuses where the same intent can still be confirmed
     * by the client (after a decline, Stripe returns the intent to
     * `requires_payment_method` — retrying reuses it, no second charge).
     */
    private const RESUMABLE_STATUSES = ['requires_payment_method', 'requires_confirmation', 'requires_action'];

    public function key(): string
    {
        return 'stripe';
    }

    public function createPayment(Order $order, array $paymentData = []): OnlinePaymentIntent
    {
        $email = $order->customer_snapshot['email'] ?? $order->user?->email;

        $intent = $this->client()->paymentIntents->create(array_filter([
            // Always the Order's own server-computed total — never a value
            // from the browser.
            'amount' => $order->total_minor,
            'currency' => strtolower($order->currency),
            'description' => mb_substr(config('finisher.payments.merchant_display_name', 'Finisher Legacy')." · Pedido {$order->order_number}", 0, 250),
            'metadata' => [
                'order_uuid' => $order->uuid,
                'order_number' => $order->order_number,
                'payment_uuid' => (string) ($paymentData['payment_uuid'] ?? ''),
            ],
            // Card only (wallets included). See the class doc: no OXXO /
            // delayed methods while orders hold a short stock reservation.
            'payment_method_types' => ['card'],
            'payment_method_options' => [
                'card' => [
                    // Sin meses sin intereses: single payment only.
                    'installments' => ['enabled' => false],
                    // 3D Secure is requested by Stripe/the bank when needed.
                    'request_three_d_secure' => 'automatic',
                ],
            ],
            // Stripe emails its own receipt when enabled in the dashboard.
            'receipt_email' => is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
        ], fn ($value) => $value !== null), [
            // Stripe-side idempotency on top of our own Payment reservation:
            // a retried create for the same local Payment row never makes a
            // second intent.
            'idempotency_key' => 'payment-'.($paymentData['payment_uuid'] ?? $order->uuid),
        ]);

        return $this->intentPayload($intent);
    }

    public function resumePayment(Payment $payment): ?OnlinePaymentIntent
    {
        if (blank($payment->provider_reference)) {
            return null;
        }

        $intent = $this->client()->paymentIntents->retrieve((string) $payment->provider_reference);

        if (! in_array($intent->status, self::RESUMABLE_STATUSES, true)) {
            return null;
        }

        return $this->intentPayload($intent);
    }

    public function fetchOutcome(Payment $payment): PaymentWebhookOutcome
    {
        $intent = $this->client()->paymentIntents->retrieve((string) $payment->provider_reference);

        return $this->outcomeFromIntent($intent, "sync:{$intent->id}:{$intent->status}");
    }

    public function handleWebhook(Request $request): PaymentWebhookOutcome
    {
        $webhookSecret = $this->webhookSecret();
        $signature = (string) $request->header('Stripe-Signature');

        try {
            $event = Webhook::constructEvent($request->getContent(), $signature, $webhookSecret);
        } catch (UnexpectedValueException|SignatureVerificationException) {
            throw new InvalidPaymentWebhookSignatureException;
        }

        return $this->mapEvent($event);
    }

    public function isConfigured(): bool
    {
        return filled(config('finisher.payments.stripe.secret'))
            && filled(config('finisher.payments.stripe.webhook_secret'));
    }

    /**
     * Full refund of a paid Stripe payment (admin "Reembolsar"). Stripe is
     * asked to refund (idempotent per Payment), then the charge is re-read
     * and THAT state is returned — RefundOnlinePayment applies it through
     * ProcessPaymentWebhook, the same path as the `charge.refunded` webhook.
     */
    public function refundPayment(Payment $payment, string $reason): PaymentWebhookOutcome
    {
        $client = $this->client();
        $intent = $client->paymentIntents->retrieve((string) $payment->provider_reference, ['expand' => ['latest_charge']]);
        $charge = $intent->latest_charge;

        if (! $charge instanceof Charge) {
            throw new PaymentRefundException(__('Stripe no tiene un cargo cobrado para este pago.'));
        }

        if (! $charge->refunded) {
            try {
                $client->refunds->create([
                    'payment_intent' => $intent->id,
                    'reason' => 'requested_by_customer',
                    'metadata' => [
                        'order_uuid' => (string) $payment->order?->uuid,
                        'reason' => mb_substr($reason, 0, 450),
                    ],
                ], ['idempotency_key' => 'refund-'.$payment->uuid]);
            } catch (ApiErrorException $e) {
                throw new PaymentRefundException(__('Stripe rechazó el reembolso: :reason', ['reason' => $e->getMessage()]));
            }

            $charge = $client->charges->retrieve($charge->id);
        }

        return new PaymentWebhookOutcome(
            provider: 'stripe',
            eventId: "refund:{$charge->id}:{$charge->amount_refunded}",
            providerReference: $intent->id,
            status: $charge->refunded ? PaymentStatus::Refunded : ($charge->amount_refunded > 0 ? PaymentStatus::PartiallyRefunded : PaymentStatus::Paid),
            amountMinor: (int) $charge->amount,
            currency: strtoupper($charge->currency),
            rawPayload: ['provider_status' => $charge->refunded ? 'refunded' : 'refund_pending'],
            providerStatus: $charge->refunded ? 'refunded' : 'refund_pending',
            orderUuid: $this->orderUuidFrom($intent),
            refundedMinor: (int) $charge->amount_refunded,
        );
    }

    /**
     * Stripe's own receipt page for a paid payment (`charge.receipt_url`),
     * null when Stripe has none yet.
     */
    public function receiptUrl(Payment $payment): ?string
    {
        if (blank($payment->provider_reference)) {
            return null;
        }

        $intent = $this->client()->paymentIntents->retrieve((string) $payment->provider_reference, ['expand' => ['latest_charge']]);
        $charge = $intent->latest_charge;

        return $charge instanceof Charge && is_string($charge->receipt_url) ? $charge->receipt_url : null;
    }

    /**
     * Maps a PaymentIntent's live status (not a webhook event type) —
     * `processing` stays Pending with `provider_status` recorded so the app
     * can say "tu pago se está procesando" instead of "pendiente".
     */
    public function outcomeFromIntent(PaymentIntent $intent, string $eventId): PaymentWebhookOutcome
    {
        $status = match ($intent->status) {
            'succeeded' => PaymentStatus::Paid,
            'canceled' => PaymentStatus::Cancelled,
            default => PaymentStatus::Pending,
        };

        return new PaymentWebhookOutcome(
            provider: 'stripe',
            eventId: $eventId,
            providerReference: $intent->id,
            status: $status,
            amountMinor: $status === PaymentStatus::Paid ? $intent->amount_received : $intent->amount,
            currency: strtoupper($intent->currency),
            rawPayload: ['provider_status' => $intent->status],
            providerStatus: $intent->status,
            orderUuid: $this->orderUuidFrom($intent),
        );
    }

    /**
     * Web Payment Element needs the publishable key and a secret key. The
     * webhook secret is strongly recommended (dashboard refunds, late 3DS
     * results) but no longer blocks checkout: the confirmation page re-reads
     * the PaymentIntent server to server (SyncOnlinePayment).
     */
    public function isReadyForCheckout(): bool
    {
        return filled(config('finisher.payments.stripe.key')) && filled(config('finisher.payments.stripe.secret'));
    }

    /**
     * Protected so a test double can override it without real keys or
     * network access; public callers (invoices) use stripe().
     */
    public function stripe(): StripeClient
    {
        return $this->client();
    }

    private function intentPayload(PaymentIntent $intent): OnlinePaymentIntent
    {
        return new OnlinePaymentIntent(
            providerReference: $intent->id,
            clientPayload: [
                'provider' => 'stripe',
                'client_secret' => $intent->client_secret,
                'publishable_key' => config('finisher.payments.stripe.key'),
                'merchant_display_name' => config('finisher.payments.merchant_display_name', 'Finisher Legacy'),
            ],
        );
    }

    /**
     * The events this app subscribes to (spec §25 / Stripe's Payment
     * Element guide): succeeded, processing, payment_failed, canceled and
     * charge.refunded. Anything else is acknowledged and ignored.
     */
    private function mapEvent(Event $event): PaymentWebhookOutcome
    {
        if ($event->type === 'charge.refunded') {
            return $this->mapRefund($event);
        }

        $status = match ($event->type) {
            'payment_intent.succeeded' => PaymentStatus::Paid,
            'payment_intent.payment_failed' => PaymentStatus::Failed,
            'payment_intent.canceled' => PaymentStatus::Cancelled,
            'payment_intent.processing' => PaymentStatus::Pending,
            default => null,
        };

        $intent = $event->data->object;

        if ($status === null || ! $intent instanceof PaymentIntent) {
            throw new UnhandledPaymentWebhookEventException("Evento de Stripe ignorado: {$event->type}");
        }

        // amount_received reflects what Stripe actually captured; for a
        // failed/pending event that's 0, so fall back to `amount` (what
        // was requested) so ProcessPaymentWebhook's amount check still has
        // something meaningful to compare against the expected Payment.
        $amountMinor = $status === PaymentStatus::Paid ? $intent->amount_received : $intent->amount;

        return new PaymentWebhookOutcome(
            provider: 'stripe',
            eventId: $event->id,
            providerReference: $intent->id,
            status: $status,
            amountMinor: (int) $amountMinor,
            currency: strtoupper($intent->currency),
            rawPayload: $event->toArray(),
            providerStatus: $event->type === 'payment_intent.processing' ? 'processing' : $intent->status,
            orderUuid: $this->orderUuidFrom($intent),
        );
    }

    /**
     * `charge.refunded` carries a Charge: compared against the Payment by
     * the charge's original `amount`; full vs partial by `refunded`.
     */
    private function mapRefund(Event $event): PaymentWebhookOutcome
    {
        $charge = $event->data->object;

        $intentRef = $charge instanceof Charge ? ($charge->toArray()['payment_intent'] ?? null) : null;
        $intentId = is_array($intentRef) ? ($intentRef['id'] ?? null) : $intentRef;

        if (! $charge instanceof Charge || ! is_string($intentId) || $intentId === '') {
            throw new UnhandledPaymentWebhookEventException('Reembolso de Stripe sin PaymentIntent.');
        }

        return new PaymentWebhookOutcome(
            provider: 'stripe',
            eventId: $event->id,
            providerReference: $intentId,
            status: $charge->refunded ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
            amountMinor: (int) $charge->amount,
            currency: strtoupper($charge->currency),
            rawPayload: $event->toArray(),
            providerStatus: $charge->refunded ? 'refunded' : 'partially_refunded',
            orderUuid: $this->orderUuidFrom($charge),
            refundedMinor: (int) $charge->amount_refunded,
        );
    }

    /**
     * Read through toArray(): a missing key on a StripeObject would
     * otherwise emit an "undefined property" notice.
     */
    private function orderUuidFrom(StripeObject $object): ?string
    {
        $metadata = $object->toArray()['metadata'] ?? null;
        $uuid = is_array($metadata) ? ($metadata['order_uuid'] ?? null) : null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /**
     * Protected so a test double can override it without real keys or
     * network access.
     */
    protected function client(): StripeClient
    {
        $secret = config('finisher.payments.stripe.secret');

        if (blank($secret)) {
            throw new PaymentGatewayNotConfiguredException('stripe');
        }

        return new StripeClient($secret);
    }

    private function webhookSecret(): string
    {
        $secret = config('finisher.payments.stripe.webhook_secret');

        if (blank($secret)) {
            throw new PaymentGatewayNotConfiguredException('stripe');
        }

        return $secret;
    }
}
