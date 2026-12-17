<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\MobileApp\AppStoreLinks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only system configuration overview (brief §5/§45) — surfaces
 * config/finisher.php values that operators actually need to see day to
 * day; changing them still happens via .env/config, never a settings
 * table (brief §143 explicitly avoids scattered constants, not a new
 * database-backed settings system). The one exception is the mobile app
 * store links (updateAppLinks), which the owner fills in the day the apps
 * are published.
 */
class SettingsController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('admin/settings/Index', [
            'commerce' => [
                'default_currency' => config('finisher.commerce.default_currency'),
                'default_inventory_location_slug' => config('finisher.commerce.default_inventory_location_slug'),
                'order_payment_expiry_minutes' => config('finisher.commerce.order_payment_expiry_minutes'),
                'coupon_reservation_minutes' => config('finisher.commerce.coupon_reservation_minutes'),
            ],
            'media' => [
                'free_images_per_participation' => config('finisher.event_media.free_images_per_participation'),
                'free_videos_per_participation' => config('finisher.event_media.free_videos_per_participation'),
                'max_image_bytes' => config('finisher.event_media.max_image_bytes'),
                'max_video_bytes' => config('finisher.event_media.max_video_bytes'),
            ],
            'payments' => [
                'stripe_configured' => filled(config('finisher.payments.stripe.secret')) && filled(config('finisher.payments.stripe.webhook_secret')),
            ],
            'apiVersion' => config('finisher.api_version'),
            'appLinks' => [
                'stored' => AppStoreLinks::stored(),
                'effective' => AppStoreLinks::resolve(),
                'env' => [
                    'play_store_url' => config('legacy_tags.app.android_url') ?: null,
                    'app_store_url' => config('legacy_tags.app.ios_url') ?: null,
                    'android_package' => config('nfc.app.android_package') ?: null,
                ],
                'can_edit' => $request->user()?->can('content.manage') === true,
            ],
        ]);
    }

    /**
     * Store links shown to someone who taps a Tag without the app (and
     * returned by GET /api/v1/app/links). Empty = use .env, then /app.
     */
    public function updateAppLinks(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'play_store_url' => ['nullable', 'url:https', 'max:255'],
            'app_store_url' => ['nullable', 'url:https', 'max:255'],
            'android_package' => ['nullable', 'string', 'max:150', 'regex:/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/'],
        ], [
            'android_package.regex' => 'Usa el formato de paquete de Android, por ejemplo com.finisherlegacy.app.',
        ]);

        AppStoreLinks::store($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Enlaces de la app actualizados.']);

        return back();
    }
}
