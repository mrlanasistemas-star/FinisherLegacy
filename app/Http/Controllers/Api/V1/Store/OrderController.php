<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Actions\Commerce\CancelOrder;
use App\Actions\Commerce\SyncOnlinePayment;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\OrderNotCancellableException;
use App\Http\Controllers\Api\V1\Concerns\ApiResponses;
use App\Http\Controllers\Api\V1\Concerns\ResolvesAuthenticatedUser;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\OrderResource;
use App\Models\Order;
use App\Services\Commerce\InventoryService;
use App\Support\Commerce\CustomerOrderCancellation;
use App\Support\Commerce\LineName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class OrderController extends Controller
{
    use ApiResponses;
    use ResolvesAuthenticatedUser;

    /**
     * Standard Laravel resource pagination — `{data, links, meta}` — like
     * every other paginated list in /api/v1 (medals, events). It used to go
     * through respond(), which silently dropped links/meta.
     */
    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()
            ->where('user_id', $this->sanctumUser($request)->id)
            ->with(['items.productVariant', 'items.product.media', 'latestPayment'])
            ->orderByDesc('created_at')
            ->paginate(20);

        LineName::preload($orders->getCollection()->flatMap->items->pluck('product'));

        return OrderResource::collection($orders)->response();
    }

    /**
     * What the app polls after the in-app web checkout closes. While the
     * latest Stripe/OpenPay attempt is still pending, it is re-read from the
     * provider (server to server, at most every few seconds per Order) and
     * applied through the webhook path — so the answer never depends on the
     * browser redirect, nor on the webhook being configured yet.
     */
    public function show(Request $request, Order $order, SyncOnlinePayment $sync): JsonResponse
    {
        abort_unless($order->user_id === $this->sanctumUser($request)->id, 403);

        $latest = $order->latestPayment()->first();

        if ($latest !== null
            && in_array($latest->provider->value, ['openpay', 'stripe'], true)
            && filled($latest->provider_reference)
            && in_array($latest->status, [PaymentStatus::Pending, PaymentStatus::Authorized], true)
            && Cache::add("api.orders.openpay-sync.{$order->id}", true, now()->addSeconds(4))) {
            try {
                $order = $sync->handle($order);
            } catch (Throwable $e) {
                // The webhook (or the next poll) settles it.
                report($e);
            }
        }

        return $this->respond(new OrderResource($order->loadMissing(['items.productVariant', 'items.product.media', 'latestPayment'])));
    }

    /**
     * The buyer cancels their own unpaid order (app "Cancelar pedido"):
     * reserved stock and a reserved coupon are released through CancelOrder,
     * the same path as automatic expiry. Under a row lock, and re-checked
     * there, so a concurrent payment or expiry can never interleave. A paid
     * order, or one with a card attempt that may still complete (3-D
     * Secure), answers 409 ORDER_NOT_CANCELLABLE.
     */
    public function cancel(Request $request, Order $order, CancelOrder $cancelOrder, InventoryService $inventory): JsonResponse
    {
        abort_unless($order->user_id === $this->sanctumUser($request)->id, 403);

        $cancelled = DB::transaction(function () use ($order, $cancelOrder, $inventory) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === OrderStatus::Cancelled) {
                return $locked; // Idempotent: a second tap is not an error.
            }

            if (! CustomerOrderCancellation::allowed($locked, $locked->latestPayment()->first())) {
                return null;
            }

            $cancelled = $cancelOrder->handle($locked, $inventory->defaultLocation());

            activity('commerce')->performedOn($cancelled)->causedBy(request()->user())
                ->event('order.cancelled_by_customer')
                ->log(__('El cliente canceló su pedido sin pagar.'));

            return $cancelled;
        });

        if ($cancelled === null) {
            throw new OrderNotCancellableException;
        }

        return $this->respond(new OrderResource($cancelled->load(['items.productVariant', 'items.product.media', 'latestPayment'])), __('Pedido cancelado.'));
    }
}
