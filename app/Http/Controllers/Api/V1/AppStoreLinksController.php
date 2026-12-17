<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\MobileApp\AppStoreLinks;
use Illuminate\Http\JsonResponse;

/**
 * `GET /api/v1/app/links` — public store links of the mobile app (for
 * "Comparte la app" in the app and any client that needs them). Values
 * come from Admin › Ajustes, then .env; a null store URL means "not
 * published yet" and clients should use `fallback_url` (the /app landing).
 */
class AppStoreLinksController extends Controller
{
    public function show(): JsonResponse
    {
        $links = AppStoreLinks::resolve();

        return response()->json(['data' => [
            'play_store_url' => $links['play_store_url'],
            'app_store_url' => $links['app_store_url'],
            'android_package' => $links['android_package'],
            'fallback_url' => $links['fallback_url'],
            'share_url' => $links['fallback_url'],
        ]]);
    }
}
