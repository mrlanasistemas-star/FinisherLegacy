<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdatePaymentSettingsRequest;
use App\Services\Commerce\Payments\PaymentSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * /admin/configuracion/pagos — active gateway, Stripe and OpenPay
 * credentials, invoicing switches. Secret keys are write-only: stored
 * encrypted, the page only ever receives a masked hint ("••••1234").
 */
class PaymentSettingsController extends Controller
{
    public function index(PaymentSettings $settings): Response
    {
        return Inertia::render('admin/settings/Payments', [
            'settings' => $settings->adminSummary(),
        ]);
    }

    public function update(UpdatePaymentSettingsRequest $request, PaymentSettings $settings): RedirectResponse
    {
        $settings->save($request->validated(), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Configuración de pagos guardada.']);

        return to_route('admin.settings.payments');
    }

    /**
     * "Probar conexión" — read-only call to the chosen provider
     * (`provider=stripe|openpay`, OpenPay when omitted for older clients).
     */
    public function test(Request $request, PaymentSettings $settings): JsonResponse
    {
        return response()->json($request->input('provider') === 'stripe'
            ? $settings->testStripeConnection()
            : $settings->testOpenPayConnection());
    }
}
