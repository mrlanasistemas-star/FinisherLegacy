<?php

namespace App\Http\Middleware;

use App\Support\Seo\Seo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `X-Robots-Tag: noindex, nofollow` on every web response that must stay
 * out of Google: the whole site outside production, and private/auth/
 * admin/checkout pages everywhere (docs/SEO_GOOGLE_SEARCH.md). The same
 * decision is printed as `<meta name="robots">` by app.blade.php.
 */
class AddRobotsHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->headers->has('X-Robots-Tag')) {
            return $response;
        }

        if (! Seo::environmentIsIndexable()) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            return $response;
        }

        $isPage = str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            || $response->headers->has('X-Inertia');

        if ($isPage && ! app(Seo::class)->indexable()) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
