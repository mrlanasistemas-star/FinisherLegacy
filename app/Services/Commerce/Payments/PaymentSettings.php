<?php

namespace App\Services\Commerce\Payments;

use App\Models\PaymentSetting;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Openpay\Data\OpenpayApiError;
use Stripe\Exception\AuthenticationException as StripeAuthenticationException;
use Stripe\Exception\PermissionException as StripePermissionException;
use Stripe\StripeClient;
use Throwable;

/**
 * Admin-editable payment configuration (/admin/configuracion/pagos).
 *
 * Values saved in `payment_settings` override config/finisher.php (.env)
 * key by key; anything left empty keeps the .env value. The merge is
 * applied to the runtime config once per request (see
 * App\Providers\PaymentSettingsServiceProvider) so every existing reader
 * of `config('finisher.payments.*')` — gateways, checkout, photo fees —
 * sees the same values without knowing this class exists.
 *
 * The cache holds the row's RAW attributes, i.e. the private key still
 * encrypted — a decrypted secret never lands in the cache store.
 */
class PaymentSettings
{
    private const string CACHE_KEY = 'payment_settings.row.v1';

    /** Last OpenPay webhook verification code (one hour, admin-only). */
    public const string VERIFICATION_CACHE_KEY = 'payment_settings.openpay_webhook_verification';

    /** When the last authenticated OpenPay webhook arrived (status only, no payload). */
    public const string LAST_WEBHOOK_CACHE_KEY = 'payment_settings.openpay_webhook_last';

    /** Last authenticated Stripe webhook (status only, no payload). */
    public const string STRIPE_LAST_WEBHOOK_CACHE_KEY = 'payment_settings.stripe_webhook_last';

    /** @var list<string> Stripe first: it is the primary gateway. */
    public const array GATEWAYS = ['stripe', 'openpay'];

    /**
     * Events to subscribe in Stripe → Developers → Webhooks (anything else
     * is acknowledged and ignored by StripeWebhookController).
     *
     * @var list<string>
     */
    public const array STRIPE_WEBHOOK_EVENTS = [
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.processing',
        'payment_intent.canceled',
        'charge.refunded',
    ];

    /** @var list<string> */
    public const array OPENPAY_COUNTRIES = ['MX'];

    public function __construct(private readonly OpenPayClientFactory $openpay) {}

    public function row(): ?PaymentSetting
    {
        try {
            /** @var array<string, mixed> $attributes */
            $attributes = Cache::rememberForever(
                self::CACHE_KEY,
                fn () => PaymentSetting::query()->first()?->getAttributes() ?? [],
            );
        } catch (Throwable) {
            // Table not migrated yet (fresh install, early boot) — .env only.
            return null;
        }

        if ($attributes === []) {
            return null;
        }

        $row = (new PaymentSetting)->setRawAttributes($attributes, true);
        $row->exists = true;

        return $row;
    }

    /**
     * Overrides `finisher.payments.*` with whatever an admin saved.
     */
    public function applyToConfig(): void
    {
        $row = $this->row();

        if ($row === null) {
            return;
        }

        $overrides = array_filter([
            'finisher.payments.default_gateway' => in_array($row->default_gateway, self::GATEWAYS, true) ? $row->default_gateway : null,
            'finisher.payments.openpay.merchant_id' => $row->openpay_merchant_id,
            'finisher.payments.openpay.public_key' => $row->openpay_public_key,
            'finisher.payments.openpay.private_key' => $this->privateKey($row),
            'finisher.payments.openpay.country' => $row->openpay_country,
            'finisher.payments.openpay.production_mode' => $row->openpay_production_mode,
        ], fn ($value) => $value !== null && $value !== '');

        // Webhook Basic auth: user and password always travel together, so
        // a half-configured pair can never lock OpenPay out.
        $webhookPassword = $this->decrypted($row, 'openpay_webhook_password');

        if (filled($row->openpay_webhook_user) && filled($webhookPassword)) {
            $overrides['finisher.payments.openpay.webhook_user'] = $row->openpay_webhook_user;
            $overrides['finisher.payments.openpay.webhook_password'] = $webhookPassword;
        }

        if ($row->openpay_use_3d_secure) {
            $overrides['finisher.payments.openpay.use_3d_secure'] = true;
        }

        // Stripe: each key independently overrides its .env counterpart.
        $stripe = array_filter([
            'finisher.payments.stripe.key' => $row->stripe_publishable_key,
            'finisher.payments.stripe.secret' => $this->decrypted($row, 'stripe_secret_key'),
            'finisher.payments.stripe.webhook_secret' => $this->decrypted($row, 'stripe_webhook_secret'),
        ], fn ($value) => is_string($value) && $value !== '');

        // Invoicing switches (the row always holds a value for both).
        $attributes = $row->getAttributes();

        if (array_key_exists('stripe_invoices_enabled', $attributes) && $attributes['stripe_invoices_enabled'] !== null) {
            $overrides['finisher.payments.invoices.stripe_enabled'] = (bool) $row->stripe_invoices_enabled;
        }

        if (array_key_exists('invoice_requests_enabled', $attributes) && $attributes['invoice_requests_enabled'] !== null) {
            $overrides['finisher.payments.invoices.requests_enabled'] = (bool) $row->invoice_requests_enabled;
        }

        config([...$overrides, ...$stripe]);
    }

    /**
     * @param  array<string, mixed>  $data  Validated by UpdatePaymentSettingsRequest.
     */
    public function save(array $data, User $by): PaymentSetting
    {
        $row = PaymentSetting::query()->first() ?? new PaymentSetting;
        $before = $row->exists ? $this->auditSnapshot($row) : [];

        $row->fill([
            'default_gateway' => $data['default_gateway'],
            'openpay_merchant_id' => $this->clean($data['openpay_merchant_id'] ?? null),
            'openpay_public_key' => $this->clean($data['openpay_public_key'] ?? null),
            'openpay_country' => $data['openpay_country'] ?? 'MX',
            'openpay_production_mode' => (bool) ($data['openpay_production_mode'] ?? false),
            'openpay_use_3d_secure' => (bool) ($data['openpay_use_3d_secure'] ?? false),
            'updated_by' => $by->id,
        ]);

        // A blank private key means "keep the one already saved".
        $privateKey = $this->clean($data['openpay_private_key'] ?? null);

        if ($privateKey !== null) {
            $row->openpay_private_key = $privateKey;
            $row->openpay_private_key_last4 = substr($privateKey, -4);
        }

        // Webhook Basic auth: "clear" removes both; otherwise a blank
        // password keeps the saved one (it is never sent back to the page).
        if ((bool) ($data['openpay_webhook_clear'] ?? false)) {
            $row->openpay_webhook_user = null;
            $row->openpay_webhook_password = null;
        } else {
            $webhookUser = $this->clean($data['openpay_webhook_user'] ?? null);
            $webhookPassword = $this->clean($data['openpay_webhook_password'] ?? null);

            if ($webhookUser !== null) {
                $row->openpay_webhook_user = $webhookUser;
            }

            if ($webhookPassword !== null) {
                $row->openpay_webhook_password = $webhookPassword;
            }
        }

        if ($row->isDirty(['openpay_merchant_id', 'openpay_private_key', 'openpay_production_mode', 'openpay_country'])) {
            $row->openpay_verified_at = null;
        }

        // Stripe: publishable key in clear (it is public); the secret key
        // and the webhook signing secret are write-only — blank keeps the
        // saved one, "clear" removes it (back to .env).
        if (array_key_exists('stripe_publishable_key', $data)) {
            $row->stripe_publishable_key = $this->clean($data['stripe_publishable_key']);
        }

        if ((bool) ($data['stripe_clear_secrets'] ?? false)) {
            $row->stripe_secret_key = null;
            $row->stripe_secret_key_last4 = null;
            $row->stripe_webhook_secret = null;
        } else {
            $stripeSecret = $this->clean($data['stripe_secret_key'] ?? null);

            if ($stripeSecret !== null) {
                $row->stripe_secret_key = $stripeSecret;
                $row->stripe_secret_key_last4 = substr($stripeSecret, -4);
            }

            $stripeWebhook = $this->clean($data['stripe_webhook_secret'] ?? null);

            if ($stripeWebhook !== null) {
                $row->stripe_webhook_secret = $stripeWebhook;
            }
        }

        if (array_key_exists('stripe_invoices_enabled', $data)) {
            $row->stripe_invoices_enabled = (bool) $data['stripe_invoices_enabled'];
        }

        if (array_key_exists('invoice_requests_enabled', $data)) {
            $row->invoice_requests_enabled = (bool) $data['invoice_requests_enabled'];
        }

        if ($row->isDirty(['stripe_publishable_key', 'stripe_secret_key'])) {
            $row->stripe_verified_at = null;
        }

        $row->save();

        $this->forget();
        $this->applyToConfig();

        activity('payments')
            ->causedBy($by)
            ->performedOn($row)
            ->event('updated')
            ->withProperties(['old' => $before, 'attributes' => $this->auditSnapshot($row)])
            ->log('Actualizó la configuración de pagos');

        return $row;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Status for the admin page — only public / non-secret values ever.
     *
     * @return array<string, mixed>
     */
    public function adminSummary(): array
    {
        $row = $this->row();
        $config = (array) config('finisher.payments');
        $openpay = (array) ($config['openpay'] ?? []);
        $stripe = (array) ($config['stripe'] ?? []);

        $privateFromPanel = $row !== null
            && filled($row->openpay_private_key_last4)
            && filled($row->getRawOriginal('openpay_private_key'));
        $privateKey = (string) ($openpay['private_key'] ?? '');
        $privateLast4 = $privateFromPanel
            ? $row->openpay_private_key_last4
            : ($privateKey !== '' ? substr($privateKey, -4) : null);

        $missing = [];

        if (blank($openpay['merchant_id'] ?? null)) {
            $missing[] = 'Merchant ID';
        }

        if (blank($openpay['public_key'] ?? null)) {
            $missing[] = 'Llave pública';
        }

        if ($privateKey === '') {
            $missing[] = 'Llave privada';
        }

        $production = (bool) ($openpay['production_mode'] ?? false);
        $webhookAuth = filled($openpay['webhook_user'] ?? null) && filled($openpay['webhook_password'] ?? null);
        $webhookFromPanel = $row !== null && filled($row->openpay_webhook_user) && filled($row->getRawOriginal('openpay_webhook_password'));
        $lastWebhook = Cache::get(self::LAST_WEBHOOK_CACHE_KEY);
        $verifiedAt = $row?->openpay_verified_at?->toIso8601String();

        // The "Para habilitar OpenPay" checklist (docs/renovacion/pagos.md),
        // in order. Booleans only — never a secret.
        $checklist = [
            ['key' => 'merchant_id', 'label' => 'Merchant ID', 'done' => filled($openpay['merchant_id'] ?? null)],
            ['key' => 'public_key', 'label' => 'Llave pública (pk_…)', 'done' => filled($openpay['public_key'] ?? null)],
            ['key' => 'private_key', 'label' => 'Llave privada (sk_…), cifrada', 'done' => $privateKey !== ''],
            ['key' => 'connection', 'label' => 'Probar conexión con OpenPay', 'done' => $verifiedAt !== null],
            ['key' => 'webhook_auth', 'label' => 'Usuario y contraseña del webhook (recomendado)', 'done' => $webhookAuth],
            ['key' => 'webhook', 'label' => 'Webhook creado y verificado en el panel de OpenPay', 'done' => is_array($lastWebhook)],
            ['key' => 'gateway', 'label' => 'OpenPay como pasarela activa', 'done' => ($config['default_gateway'] ?? 'openpay') === 'openpay'],
        ];

        return [
            'default_gateway' => (string) ($config['default_gateway'] ?? 'stripe'),
            'api_gateway' => (string) ($config['api_gateway'] ?? 'openpay'),
            'openpay' => [
                'merchant_id' => $openpay['merchant_id'] ?? null,
                'public_key' => $openpay['public_key'] ?? null,
                'private_key_hint' => $privateLast4 !== null ? '••••'.$privateLast4 : null,
                'private_key_source' => $privateLast4 === null ? null : ($privateFromPanel ? 'panel' : 'env'),
                'country' => (string) ($openpay['country'] ?? 'MX'),
                'production_mode' => $production,
                'use_3d_secure' => (bool) ($openpay['use_3d_secure'] ?? false),
                'configured' => $missing === [],
                'missing' => $missing,
                'verified_at' => $verifiedAt,
                'webhook_url' => route('api.webhooks.openpay'),
                'webhook_verification' => Cache::get(self::VERIFICATION_CACHE_KEY),
                'webhook_auth' => [
                    'configured' => $webhookAuth,
                    'user' => $webhookAuth ? (string) $openpay['webhook_user'] : null,
                    'source' => $webhookAuth ? ($webhookFromPanel ? 'panel' : 'env') : null,
                ],
                'webhook_last_received_at' => is_array($lastWebhook) ? ($lastWebhook['at'] ?? null) : null,
                'checklist' => $checklist,
                'dashboard_url' => $production ? 'https://dashboard.openpay.mx' : 'https://sandbox-dashboard.openpay.mx',
            ],
            'stripe' => $this->stripeSummary($row, $stripe, (string) ($config['default_gateway'] ?? 'stripe')),
            'invoices' => [
                'stripe_enabled' => (bool) data_get($config, 'invoices.stripe_enabled', true),
                'requests_enabled' => (bool) data_get($config, 'invoices.requests_enabled', true),
            ],
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Calls OpenPay's read-only "merchant info" endpoint with the current
     * (merged) credentials. Never creates a charge.
     *
     * @return array{ok: bool, message: string}
     */
    public function testOpenPayConnection(): array
    {
        $openpay = (array) config('finisher.payments.openpay');

        if (blank($openpay['merchant_id'] ?? null) || blank($openpay['private_key'] ?? null)) {
            return ['ok' => false, 'message' => 'Faltan el Merchant ID o la llave privada.'];
        }

        try {
            $client = $this->openpay->make(
                (string) $openpay['merchant_id'],
                (string) $openpay['private_key'],
                (string) ($openpay['country'] ?? 'MX'),
                (bool) ($openpay['production_mode'] ?? false),
            );
            $merchant = $client->getMerchantInfo();
        } catch (OpenpayApiError $e) {
            $unauthorized = (int) $e->getHttpCode() === 401 || (int) $e->getErrorCode() === 1002;

            return ['ok' => false, 'message' => $unauthorized
                ? 'OpenPay rechazó las credenciales. Revisa el Merchant ID, la llave privada y el modo (sandbox o producción).'
                : 'OpenPay respondió con un error: '.($e->getDescription() ?: $e->getMessage())];
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => 'No pudimos conectar con OpenPay. Intenta de nuevo en unos minutos.'];
        }

        $row = PaymentSetting::query()->first();

        if ($row !== null) {
            $row->forceFill(['openpay_verified_at' => now()])->save();
            $this->forget();
        }

        $name = is_object($merchant) && isset($merchant->name) ? trim((string) $merchant->name) : '';

        return [
            'ok' => true,
            'message' => $name !== '' ? "Conexión correcta con OpenPay ({$name})." : 'Conexión correcta con OpenPay.',
        ];
    }

    /**
     * Stripe block of the admin page — public values and masked hints only.
     *
     * @param  array<string, mixed>  $stripe  Merged `finisher.payments.stripe`.
     * @return array<string, mixed>
     */
    private function stripeSummary(?PaymentSetting $row, array $stripe, string $defaultGateway): array
    {
        $publishable = (string) ($stripe['key'] ?? '');
        $secret = (string) ($stripe['secret'] ?? '');
        $webhookSecret = (string) ($stripe['webhook_secret'] ?? '');

        $secretFromPanel = $row !== null && filled($row->stripe_secret_key_last4) && filled($row->getRawOriginal('stripe_secret_key'));
        $webhookFromPanel = $row !== null && filled($row->getRawOriginal('stripe_webhook_secret'));
        $publishableFromPanel = $row !== null && filled($row->stripe_publishable_key);

        $publishableMode = self::stripeMode($publishable);
        $secretMode = self::stripeMode($secret);
        $lastWebhook = Cache::get(self::STRIPE_LAST_WEBHOOK_CACHE_KEY);
        $verifiedAt = $row?->stripe_verified_at?->toIso8601String();

        $missing = array_values(array_filter([
            $publishable === '' ? 'Llave publicable (pk_…)' : null,
            $secret === '' ? 'Llave secreta (sk_…)' : null,
            $webhookSecret === '' ? 'Secreto de firma del webhook (whsec_…)' : null,
        ]));

        return [
            'publishable_key' => $publishable !== '' ? $publishable : null,
            'publishable_key_source' => $publishable === '' ? null : ($publishableFromPanel ? 'panel' : 'env'),
            'secret_key_hint' => $secret !== '' ? '••••'.substr($secret, -4) : null,
            'secret_key_source' => $secret === '' ? null : ($secretFromPanel ? 'panel' : 'env'),
            'webhook_secret_configured' => $webhookSecret !== '',
            'webhook_secret_source' => $webhookSecret === '' ? null : ($webhookFromPanel ? 'panel' : 'env'),
            // Derived from the key prefix (pk_test_ / pk_live_): never a guess.
            'mode' => $publishableMode ?? $secretMode,
            'mode_mismatch' => $publishableMode !== null && $secretMode !== null && $publishableMode !== $secretMode,
            'configured' => $missing === [],
            // Kept for older UI code: keys present (webhook aside).
            'webhook_configured' => $webhookSecret !== '',
            'missing' => $missing,
            'verified_at' => $verifiedAt,
            'webhook_url' => route('api.webhooks.stripe'),
            'webhook_events' => self::STRIPE_WEBHOOK_EVENTS,
            'webhook_last_received_at' => is_array($lastWebhook) ? ($lastWebhook['at'] ?? null) : null,
            'dashboard_url' => $publishableMode === 'live' ? 'https://dashboard.stripe.com' : 'https://dashboard.stripe.com/test',
            'checklist' => [
                ['key' => 'publishable_key', 'label' => 'Llave publicable (pk_…)', 'done' => $publishable !== ''],
                ['key' => 'secret_key', 'label' => 'Llave secreta (sk_…), cifrada', 'done' => $secret !== ''],
                ['key' => 'connection', 'label' => 'Probar conexión con Stripe', 'done' => $verifiedAt !== null],
                ['key' => 'webhook_secret', 'label' => 'Webhook creado en Stripe y su secreto de firma (whsec_…)', 'done' => $webhookSecret !== ''],
                ['key' => 'webhook', 'label' => 'Stripe ya envió un webhook firmado', 'done' => is_array($lastWebhook)],
                ['key' => 'gateway', 'label' => 'Stripe como pasarela activa', 'done' => $defaultGateway === 'stripe'],
            ],
        ];
    }

    /**
     * 'test' | 'live' from a Stripe key prefix (pk_/sk_/rk_), null if unknown.
     */
    public static function stripeMode(?string $key): ?string
    {
        $key = (string) $key;

        return match (true) {
            (bool) preg_match('/^(pk|sk|rk)_live_/', $key) => 'live',
            (bool) preg_match('/^(pk|sk|rk)_test_/', $key) => 'test',
            default => null,
        };
    }

    /**
     * Read-only call (account retrieve) with the merged Stripe secret key.
     * Never creates anything.
     *
     * @return array{ok: bool, message: string}
     */
    public function testStripeConnection(): array
    {
        $secret = (string) config('finisher.payments.stripe.secret');

        if ($secret === '') {
            return ['ok' => false, 'message' => 'Falta la llave secreta de Stripe (sk_…).'];
        }

        try {
            $account = (new StripeClient($secret))->accounts->retrieve();
        } catch (StripeAuthenticationException|StripePermissionException) {
            return ['ok' => false, 'message' => 'Stripe rechazó la llave secreta. Cópiala de nuevo desde Developers → API keys (modo prueba o producción, según corresponda).'];
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => 'No pudimos conectar con Stripe. Intenta de nuevo en unos minutos.'];
        }

        $row = PaymentSetting::query()->first();

        if ($row !== null) {
            $row->forceFill(['stripe_verified_at' => now()])->save();
            $this->forget();
        }

        $data = $account->toArray();
        $name = trim((string) (data_get($data, 'settings.dashboard.display_name') ?: data_get($data, 'business_profile.name') ?: ''));
        $mode = self::stripeMode($secret) === 'live' ? 'producción' : 'prueba';
        $charges = (bool) ($data['charges_enabled'] ?? true);

        $message = $name !== ''
            ? "Conexión correcta con Stripe ({$name}, modo {$mode})."
            : "Conexión correcta con Stripe (modo {$mode}).";

        if (! $charges && $mode === 'producción') {
            $message .= ' Ojo: la cuenta aún no tiene cobros habilitados; termina la activación en Stripe.';
        }

        return ['ok' => true, 'message' => $message];
    }

    /** For the admin checklist: "Stripe already reached us". No payload kept. */
    public function recordStripeWebhookReceived(string $type): void
    {
        Cache::forever(self::STRIPE_LAST_WEBHOOK_CACHE_KEY, [
            'at' => now()->toIso8601String(),
            'type' => mb_substr($type, 0, 60),
        ]);
    }

    /**
     * Webhook HTTP Basic check (OpenPay's only webhook authentication).
     * Not configured → true (trust still comes from re-reading the charge).
     */
    public function webhookCredentialsMatch(?string $user, ?string $password): bool
    {
        $expectedUser = (string) config('finisher.payments.openpay.webhook_user');
        $expectedPassword = (string) config('finisher.payments.openpay.webhook_password');

        if ($expectedUser === '' || $expectedPassword === '') {
            return true;
        }

        return hash_equals($expectedUser, (string) $user) && hash_equals($expectedPassword, (string) $password);
    }

    /** For the admin checklist: "OpenPay already reached us". No payload kept. */
    public function recordWebhookReceived(string $type): void
    {
        Cache::forever(self::LAST_WEBHOOK_CACHE_KEY, [
            'at' => now()->toIso8601String(),
            'type' => mb_substr($type, 0, 60),
        ]);
    }

    private function privateKey(PaymentSetting $row): ?string
    {
        return $this->decrypted($row, 'openpay_private_key');
    }

    private function decrypted(PaymentSetting $row, string $attribute): ?string
    {
        try {
            $value = $row->getAttribute($attribute);

            return is_string($value) ? $value : null;
        } catch (DecryptException) {
            // APP_KEY rotated — the saved secret can no longer be decrypted.
            return null;
        }
    }

    private function clean(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value === '' ? null : $value;
    }

    /**
     * Never the secret itself — only its masked hint.
     *
     * @return array<string, mixed>
     */
    private function auditSnapshot(PaymentSetting $row): array
    {
        return [
            'default_gateway' => $row->default_gateway,
            'openpay_merchant_id' => $row->openpay_merchant_id,
            'openpay_public_key' => $row->openpay_public_key,
            'openpay_private_key' => filled($row->openpay_private_key_last4) ? '••••'.$row->openpay_private_key_last4 : null,
            'openpay_country' => $row->openpay_country,
            'openpay_production_mode' => $row->openpay_production_mode,
            'openpay_use_3d_secure' => $row->openpay_use_3d_secure,
            'openpay_webhook_user' => $row->openpay_webhook_user,
            'openpay_webhook_password' => filled($row->getAttributes()['openpay_webhook_password'] ?? null) ? '••••' : null,
            'stripe_publishable_key' => $row->stripe_publishable_key,
            'stripe_secret_key' => filled($row->stripe_secret_key_last4) ? '••••'.$row->stripe_secret_key_last4 : null,
            'stripe_webhook_secret' => filled($row->getAttributes()['stripe_webhook_secret'] ?? null) ? '••••' : null,
            'stripe_invoices_enabled' => $row->stripe_invoices_enabled,
            'invoice_requests_enabled' => $row->invoice_requests_enabled,
        ];
    }
}
