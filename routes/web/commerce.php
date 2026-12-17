<?php

use App\Http\Controllers\Admin\CommerceController as AdminCommerceController;
use App\Http\Controllers\Admin\InventoryController as AdminInventoryController;
use App\Http\Controllers\Admin\PaymentSettingsController as AdminPaymentSettingsController;
use App\Http\Controllers\Admin\ProductMediaController as AdminProductMediaController;
use App\Http\Controllers\Admin\Store\OrderController as AdminStoreOrderController;
use App\Http\Controllers\Admin\Store\OrderInvoiceController as AdminOrderInvoiceController;
use App\Http\Controllers\Admin\Store\OrderPortraitController;
use App\Http\Controllers\Admin\Store\PaymentController as AdminStorePaymentController;
use App\Http\Controllers\Store\AppCheckoutController;
use App\Http\Controllers\Store\CheckoutController as StoreCheckoutController;
use App\Http\Controllers\Store\OrderInvoiceDownloadController;
use App\Http\Middleware\AuthorizeAppCheckout;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Commerce (agent A2): checkout payment step + admin COMERCIO workspace
|--------------------------------------------------------------------------
| The original cart/checkout/admin product/order/coupon routes stay in
| routes/web.php with their URLs and names; this file only adds.
*/

/*
| Mobile app → OpenPay web checkout in an in-app browser (no web login):
| a one-time token from POST /api/v1/orders/{uuid}/checkout-session opens
| a session scoped to that one Order (AuthorizeAppCheckout). See
| AppCheckoutController and docs/renovacion/pagos.md.
*/
Route::get('pago/app/{token}', [AppCheckoutController::class, 'start'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:20,1')
    ->name('store.app-checkout.start');

Route::middleware(AuthorizeAppCheckout::class)->prefix('pago/app/pedido/{order:uuid}')->name('store.app-checkout.')->group(function () {
    Route::get('/', [AppCheckoutController::class, 'payInApp'])->name('pay');
    Route::post('cargo', [AppCheckoutController::class, 'chargeInApp'])->middleware('throttle:20,1')->name('charge');
    Route::get('confirmacion', [AppCheckoutController::class, 'confirmationInApp'])->name('confirmation');
    Route::get('estado', [AppCheckoutController::class, 'status'])->middleware('throttle:60,1')->name('status');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::prefix('checkout/{order:uuid}')->name('store.checkout.')->group(function () {
        Route::get('/', [StoreCheckoutController::class, 'pay'])->name('pay');
        Route::get('confirmacion', [StoreCheckoutController::class, 'confirmation'])->name('confirmation');
        Route::get('estado', [StoreCheckoutController::class, 'status'])->middleware('throttle:60,1')->name('status');
    });

    // The buyer's CFDI (PDF/XML) attached by staff — private files.
    Route::get('mis-pedidos/{order:uuid}/factura/{type}', OrderInvoiceDownloadController::class)
        ->whereIn('type', ['pdf', 'xml'])
        ->middleware('throttle:30,1')
        ->name('store.orders.cfdi');

    Route::middleware('can:dashboard.admin.view')->prefix('admin')->name('admin.')->group(function () {
        // Resumen — visible to anyone with any commerce permission
        // (checked in the controller).
        Route::get('comercio', [AdminCommerceController::class, 'index'])->name('commerce.index');

        Route::middleware('can:orders.view')->get('comercio/ventas', [AdminCommerceController::class, 'sales'])->name('commerce.sales');

        Route::middleware('can:inventory.manage')->prefix('comercio/inventario')->name('commerce.inventory.')->group(function () {
            Route::get('/', [AdminInventoryController::class, 'index'])->name('index');
            Route::post('ajustar', [AdminInventoryController::class, 'adjust'])->name('adjust');
            Route::get('variantes/{variant}/movimientos', [AdminInventoryController::class, 'movements'])->name('movements');
            Route::patch('variantes/{variant}/minimo', [AdminInventoryController::class, 'updateMinimum'])->name('minimum');
        });

        Route::middleware('can:orders.manage')->post('orders/items/{item}/return', [AdminStoreOrderController::class, 'returnItem'])->name('orders.items.return');
        // Production file of an ordered Portarretrato (from the OrderItem snapshot).
        Route::middleware(['can:orders.view', 'throttle:20,1'])->get('orders/items/{item}/portarretrato', OrderPortraitController::class)->name('orders.items.portrait');

        // Full OpenPay refund — only applied once OpenPay confirms it.
        Route::middleware(['can:payments.refund', 'throttle:10,1'])
            ->post('orders/{order:uuid}/payments/{payment}/refund', [AdminStorePaymentController::class, 'refund'])
            ->name('orders.payments.refund');

        // Comprobante de Stripe + factura (CFDI) of an order.
        Route::prefix('orders/{order:uuid}/factura')->name('orders.invoice.')->group(function () {
            Route::middleware('can:orders.manage')->post('/', [AdminOrderInvoiceController::class, 'update'])->name('update');
            Route::middleware(['can:orders.manage', 'throttle:10,1'])->post('timbrar', [AdminOrderInvoiceController::class, 'issueWithPac'])->name('pac');
            Route::middleware(['can:orders.manage', 'throttle:10,1'])->post('comprobante-stripe', [AdminOrderInvoiceController::class, 'stripeInvoice'])->name('stripe');
            Route::middleware('can:orders.view')->get('{type}', [AdminOrderInvoiceController::class, 'download'])->whereIn('type', ['pdf', 'xml'])->name('download');
        });

        Route::middleware('can:products.manage')->post('products/media/{media}/poster', [AdminProductMediaController::class, 'poster'])->name('products.media.poster');

        // Pagos: active gateway + OpenPay keys (private key encrypted, write-only).
        Route::middleware('can:payments.configure')->prefix('configuracion/pagos')->name('settings.payments')->group(function () {
            Route::get('/', [AdminPaymentSettingsController::class, 'index']);
            Route::put('/', [AdminPaymentSettingsController::class, 'update'])->name('.update');
            Route::post('probar', [AdminPaymentSettingsController::class, 'test'])->middleware('throttle:10,1')->name('.test');
        });
    });
});
