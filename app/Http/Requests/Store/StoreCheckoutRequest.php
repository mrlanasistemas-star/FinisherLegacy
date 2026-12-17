<?php

namespace App\Http\Requests\Store;

use App\Support\Commerce\CfdiCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Web checkout "datos básicos + entrega" (spec §28). Amounts are never
 * accepted here — CheckoutCart recomputes everything server-side.
 */
class StoreCheckoutRequest extends FormRequest
{
    private const PHONE_PATTERN = '/^[0-9 +()\-]+$/';

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Contact fields default to the account's own data, so a one-click
     * "pickup" checkout (and older clients) keep working.
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        $this->merge([
            'name' => $this->filled('name') ? $this->input('name') : $user?->name,
            'email' => $this->filled('email') ? $this->input('email') : $user?->email,
            // Only reuse the profile phone when it is already valid here: an
            // old free-form profile number must never block checkout with an
            // error on a field the buyer did not type.
            'phone' => $this->filled('phone') ? $this->input('phone') : $this->usableProfilePhone($user?->phone),
            'delivery_method' => $this->input('delivery_method', 'pickup'),
            // "Necesito factura" only counts when invoicing requests are on.
            'invoice_requested' => (bool) config('finisher.payments.invoices.requests_enabled', true) && $this->boolean('invoice_requested'),
            'billing_rfc' => CfdiCatalog::normalizeRfc($this->input('billing_rfc')),
            'billing_name' => is_string($this->input('billing_name')) ? mb_strtoupper(trim($this->input('billing_name'))) : null,
        ]);
    }

    private function usableProfilePhone(?string $phone): ?string
    {
        $phone = $phone !== null ? trim($phone) : null;

        return $phone !== null && mb_strlen($phone) >= 8 && mb_strlen($phone) <= 30 && preg_match(self::PHONE_PATTERN, $phone) === 1
            ? $phone
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $shipping = $this->input('delivery_method') === 'shipping';

        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:180'],
            'phone' => [Rule::requiredIf($shipping), 'nullable', 'string', 'min:8', 'max:30', 'regex:'.self::PHONE_PATTERN],
            'delivery_method' => ['required', Rule::in(['pickup', 'shipping'])],
            'address_line' => [Rule::requiredIf($shipping), 'nullable', 'string', 'max:200'],
            'address_neighborhood' => ['nullable', 'string', 'max:120'],
            'address_city' => [Rule::requiredIf($shipping), 'nullable', 'string', 'max:120'],
            'address_state' => [Rule::requiredIf($shipping), 'nullable', 'string', 'max:120'],
            'address_postal_code' => [Rule::requiredIf($shipping), 'nullable', 'string', 'regex:/^[0-9]{5}$/'],
            'notes' => ['nullable', 'string', 'max:300'],
            // CFDI 4.0 data ("Necesito factura"), all required together.
            'invoice_requested' => ['boolean'],
            'billing_rfc' => ['exclude_unless:invoice_requested,true', 'required', 'string', 'regex:'.CfdiCatalog::RFC_PATTERN],
            'billing_name' => ['exclude_unless:invoice_requested,true', 'required', 'string', 'max:254'],
            'billing_regime' => ['exclude_unless:invoice_requested,true', 'required', Rule::in(array_keys(CfdiCatalog::regimes()))],
            'billing_use' => ['exclude_unless:invoice_requested,true', 'required', Rule::in(array_keys(CfdiCatalog::uses()))],
            'billing_postal_code' => ['exclude_unless:invoice_requested,true', 'required', 'string', 'regex:/^[0-9]{5}$/'],
            'billing_email' => ['exclude_unless:invoice_requested,true', 'nullable', 'email', 'max:180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'billing_rfc.regex' => __('Revisa el RFC: 12 caracteres (empresa) o 13 (persona física), con homoclave.'),
            'billing_postal_code.regex' => __('El código postal fiscal son 5 dígitos.'),
        ];
    }

    /**
     * CFDI data frozen on the Order (null = no invoice requested).
     *
     * @return array{rfc: string, name: string, regime: string, use: string, postal_code: string, email: string|null}|null
     */
    public function billingDetails(): ?array
    {
        $data = $this->validated();

        if (! ($data['invoice_requested'] ?? false)) {
            return null;
        }

        return [
            'rfc' => $data['billing_rfc'],
            'name' => $data['billing_name'],
            'regime' => $data['billing_regime'],
            'use' => $data['billing_use'],
            'postal_code' => $data['billing_postal_code'],
            'email' => $data['billing_email'] ?? null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('nombre'),
            'email' => __('correo'),
            'phone' => __('teléfono'),
            'delivery_method' => __('método de entrega'),
            'address_line' => __('calle y número'),
            'address_city' => __('ciudad'),
            'address_state' => __('estado||entidad federativa'),
            'address_postal_code' => __('código postal'),
            'billing_rfc' => __('RFC'),
            'billing_name' => __('razón social'),
            'billing_regime' => __('régimen fiscal'),
            'billing_use' => __('uso del CFDI'),
            'billing_postal_code' => __('código postal fiscal'),
            'billing_email' => __('correo para la factura'),
        ];
    }

    /**
     * Frozen on the Order (`customer_snapshot`) — the order keeps what the
     * customer typed even if their profile changes later.
     *
     * @return array<string, mixed>
     */
    public function customerSnapshot(): array
    {
        $data = $this->validated();

        return [
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'delivery' => [
                'method' => $data['delivery_method'],
                'address' => $data['delivery_method'] === 'shipping' ? [
                    'line' => $data['address_line'] ?? null,
                    'neighborhood' => $data['address_neighborhood'] ?? null,
                    'city' => $data['address_city'] ?? null,
                    'state' => $data['address_state'] ?? null,
                    'postal_code' => $data['address_postal_code'] ?? null,
                ] : null,
            ],
            'notes' => $data['notes'] ?? null,
        ];
    }
}
