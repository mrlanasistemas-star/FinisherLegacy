<?php

namespace App\Http\Controllers;

use App\Support\Seo\Seo;
use Illuminate\Http\Response;

/**
 * GET /robots.txt — built from APP_URL so every environment points at its
 * own sitemap, and anything that isn't production disallows everything
 * (docs/SEO_GOOGLE_SEARCH.md). Private areas are disallowed; pages that
 * stay crawlable but must not be indexed answer `X-Robots-Tag: noindex`.
 */
class RobotsController extends Controller
{
    /** Private / transactional areas crawlers have nothing to do in. */
    public const DISALLOW = [
        '/admin', '/dashboard', '/settings', '/operator', '/production', '/imports',
        '/ally', '/fotografo', '/api/', '/broadcasting/', '/horizon', '/_inertia/',
        '/buscar', '/carrito', '/checkout', '/pago/', '/mis-pedidos', '/notifications',
        '/login', '/register', '/entrar', '/logout', '/forgot-password', '/reset-password',
        '/confirm-password', '/verify-email', '/two-factor-challenge', '/user/', '/email/',
        '/preregistrations/', '/l/*/continue/', '/t/', '/n/', '/activar', '/mi-legacy',
        '/legacy/para/', '/animo/',
    ];

    public function __invoke(): Response
    {
        $lines = ['User-agent: *'];

        if (! Seo::environmentIsIndexable()) {
            $lines[] = 'Disallow: /';
        } else {
            $lines[] = 'Allow: /';

            foreach (self::DISALLOW as $path) {
                $lines[] = 'Disallow: '.$path;
            }
        }

        $lines[] = '';
        $lines[] = 'Sitemap: '.route('sitemap');

        return response(implode("\n", $lines)."\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
