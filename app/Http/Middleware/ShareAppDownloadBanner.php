<?php

namespace App\Http\Middleware;

use App\Support\MobileApp\AppStoreLinks;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shares `appBanner` (AppStoreLinks::banner) with the pages an NFC tap can
 * land on without the app installed: /t/{code}, /activar…, /legacy/{story}
 * and the recipient link. The page renders AppDownloadBanner from it.
 */
class ShareAppDownloadBanner
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('appBanner', fn () => AppStoreLinks::banner($request));

        return $next($request);
    }
}
