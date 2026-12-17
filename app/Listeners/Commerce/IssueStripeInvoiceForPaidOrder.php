<?php

namespace App\Listeners\Commerce;

use App\Actions\Commerce\IssueStripeInvoice;
use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Events\Commerce\OrderPaid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * OrderPaid (Stripe) → comprobante de Stripe + receipt_url on the Order,
 * queued so a slow Stripe call never delays the webhook. Retries with
 * backoff; the action itself is idempotent.
 */
class IssueStripeInvoiceForPaidOrder implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(private readonly IssueStripeInvoice $issue) {}

    public function shouldQueue(OrderPaid $event): bool
    {
        return filled(config('finisher.payments.stripe.secret')) && $event->order->payments()
            ->where('provider', PaymentProvider::Stripe)
            ->where('status', PaymentStatus::Paid)
            ->exists();
    }

    public function handle(OrderPaid $event): void
    {
        try {
            $this->issue->handle($event->order);
        } catch (Throwable $e) {
            // Never let a receipt problem surface into the payment flow
            // (sync queues run inside the webhook request): report, retry.
            report($e);

            if ($this->job !== null && $this->attempts() < $this->tries) {
                $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);
            }
        }
    }
}
