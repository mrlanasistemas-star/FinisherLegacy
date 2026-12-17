<?php

namespace App\Http\Requests\Admin;

use App\Services\Commerce\Payments\PaymentSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * /admin/configuracion/pagos. Secret keys (OpenPay private key, Stripe
 * secret key and webhook signing secret) are optional on purpose: a blank
 * field keeps the one already saved (the browser never receives it back,
 * so it can't resend it).
 */
class UpdatePaymentSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('payments.configure') === true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'openpay_merchant_id' => is_string($this->input('openpay_merchant_id')) ? trim($this->input('openpay_merchant_id')) : null,
            'openpay_public_key' => is_string($this->input('openpay_public_key')) ? trim($this->input('openpay_public_key')) : null,
            'openpay_private_key' => is_string($this->input('openpay_private_key')) ? trim($this->input('openpay_private_key')) : null,
            'openpay_production_mode' => $this->boolean('openpay_production_mode'),
            'openpay_use_3d_secure' => $this->boolean('openpay_use_3d_secure'),
            'openpay_webhook_user' => is_string($this->input('openpay_webhook_user')) ? trim($this->input('openpay_webhook_user')) : null,
            'openpay_webhook_password' => is_string($this->input('openpay_webhook_password')) ? trim($this->input('openpay_webhook_password')) : null,
            'openpay_webhook_clear' => $this->boolean('openpay_webhook_clear'),
            'stripe_publishable_key' => is_string($this->input('stripe_publishable_key')) ? trim($this->input('stripe_publishable_key')) : null,
            'stripe_secret_key' => is_string($this->input('stripe_secret_key')) ? trim($this->input('stripe_secret_key')) : null,
            'stripe_webhook_secret' => is_string($this->input('stripe_webhook_secret')) ? trim($this->input('stripe_webhook_secret')) : null,
            'stripe_clear_secrets' => $this->boolean('stripe_clear_secrets'),
            'stripe_invoices_enabled' => $this->boolean('stripe_invoices_enabled', true),
            'invoice_requests_enabled' => $this->boolean('invoice_requests_enabled', true),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'default_gateway' => ['required', 'string', Rule::in(PaymentSettings::GATEWAYS)],
            'openpay_merchant_id' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9]+$/i'],
            'openpay_public_key' => ['nullable', 'string', 'max:191', 'starts_with:pk_'],
            'openpay_private_key' => ['nullable', 'string', 'max:191', 'starts_with:sk_'],
            'openpay_country' => ['required', 'string', Rule::in(PaymentSettings::OPENPAY_COUNTRIES)],
            'openpay_production_mode' => ['boolean'],
            'openpay_use_3d_secure' => ['boolean'],
            // HTTP Basic: no ":" in the user (RFC 7617).
            'openpay_webhook_user' => ['nullable', 'string', 'max:100', 'not_regex:/:/'],
            'openpay_webhook_password' => ['nullable', 'string', 'min:12', 'max:191'],
            'openpay_webhook_clear' => ['boolean'],
            'stripe_publishable_key' => ['nullable', 'string', 'max:255', 'regex:/^pk_(test|live)_[A-Za-z0-9]+$/'],
            // Secret (sk_) or restricted (rk_) key.
            'stripe_secret_key' => ['nullable', 'string', 'max:255', 'regex:/^(sk|rk)_(test|live)_[A-Za-z0-9]+$/'],
            'stripe_webhook_secret' => ['nullable', 'string', 'max:255', 'starts_with:whsec_'],
            'stripe_clear_secrets' => ['boolean'],
            'stripe_invoices_enabled' => ['boolean'],
            'invoice_requests_enabled' => ['boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'openpay_merchant_id.regex' => 'El Merchant ID solo lleva letras y números (cópialo tal cual del panel de OpenPay).',
            'openpay_public_key.starts_with' => 'La llave pública de OpenPay empieza con "pk_".',
            'openpay_private_key.starts_with' => 'La llave privada de OpenPay empieza con "sk_".',
            'openpay_webhook_user.not_regex' => 'El usuario del webhook no puede llevar ":".',
            'openpay_webhook_password.min' => 'Usa una contraseña de al menos 12 caracteres para el webhook.',
            'stripe_publishable_key.regex' => 'La llave publicable de Stripe empieza con "pk_test_" o "pk_live_".',
            'stripe_secret_key.regex' => 'La llave secreta de Stripe empieza con "sk_test_", "sk_live_" (o "rk_" si es restringida).',
            'stripe_webhook_secret.starts_with' => 'El secreto de firma del webhook de Stripe empieza con "whsec_".',
        ];
    }

    /**
     * Choosing OpenPay as the active gateway needs a complete set of keys
     * (from this form, a key already saved, or .env).
     *
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // Webhook Basic auth goes as a pair (a password already
                // saved counts — it is never sent back to the page).
                if ($this->boolean('openpay_webhook_clear')) {
                    return;
                }

                $user = filled($this->input('openpay_webhook_user')) || filled(config('finisher.payments.openpay.webhook_user'));
                $password = filled($this->input('openpay_webhook_password')) || filled(config('finisher.payments.openpay.webhook_password'));

                if (filled($this->input('openpay_webhook_user')) && ! $password) {
                    $validator->errors()->add('openpay_webhook_password', 'Captura también la contraseña del webhook.');
                }

                if (filled($this->input('openpay_webhook_password')) && ! $user) {
                    $validator->errors()->add('openpay_webhook_user', 'Captura también el usuario del webhook.');
                }
            },
            function (Validator $validator): void {
                // Test and live keys can never be mixed.
                $publishable = $this->input('stripe_publishable_key') ?: config('finisher.payments.stripe.key');
                $secret = $this->boolean('stripe_clear_secrets') ? $this->input('stripe_secret_key') : ($this->input('stripe_secret_key') ?: config('finisher.payments.stripe.secret'));
                $publishableMode = PaymentSettings::stripeMode(is_string($publishable) ? $publishable : null);
                $secretMode = PaymentSettings::stripeMode(is_string($secret) ? $secret : null);

                if ($publishableMode !== null && $secretMode !== null && $publishableMode !== $secretMode) {
                    $validator->errors()->add('stripe_secret_key', 'La llave publicable y la secreta deben ser del mismo modo (las dos de prueba o las dos de producción).');
                }

                if ($this->input('default_gateway') !== 'stripe') {
                    return;
                }

                if (blank($publishable)) {
                    $validator->errors()->add('stripe_publishable_key', 'Para activar Stripe captura la llave publicable.');
                }

                if (blank($secret)) {
                    $validator->errors()->add('stripe_secret_key', 'Para activar Stripe captura la llave secreta.');
                }
            },
            function (Validator $validator): void {
                if ($this->input('default_gateway') !== 'openpay') {
                    return;
                }

                $hasPrivate = filled($this->input('openpay_private_key'))
                    || filled(config('finisher.payments.openpay.private_key'));

                if (blank($this->input('openpay_merchant_id')) && blank(config('finisher.payments.openpay.merchant_id'))) {
                    $validator->errors()->add('openpay_merchant_id', 'Para activar OpenPay captura el Merchant ID.');
                }

                if (blank($this->input('openpay_public_key')) && blank(config('finisher.payments.openpay.public_key'))) {
                    $validator->errors()->add('openpay_public_key', 'Para activar OpenPay captura la llave pública.');
                }

                if (! $hasPrivate) {
                    $validator->errors()->add('openpay_private_key', 'Para activar OpenPay captura la llave privada.');
                }
            },
        ];
    }
}
