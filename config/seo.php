<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Indexing
    |--------------------------------------------------------------------------
    |
    | Only production is indexable: any other environment (local, staging,
    | a preview VPS) answers every page with `noindex, nofollow` and a
    | robots.txt that disallows everything. SEO_INDEXABLE forces it either
    | way (e.g. `false` while the production domain is still private).
    | docs/SEO_GOOGLE_SEARCH.md
    |
    */

    'indexable' => env('SEO_INDEXABLE'),

    /*
    | Public pages that still should not be indexed (on top of every page
    | behind login and the private paths of config/i18n.php `prefix.except`).
    */

    'noindex_paths' => [
        'buscar', 'buscar/*', 'activar', 'activar/*', 'legacy/para/*',
        'notifications', 'notifications/*', 'mis-pedidos', 'mis-pedidos/*',
        'animo/*', 'pago/*',
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Search Console
    |--------------------------------------------------------------------------
    |
    | The `content` value of the HTML-tag verification method. Empty = the
    | meta tag is not rendered (verify by DNS TXT instead).
    |
    */

    'google_site_verification' => env('GOOGLE_SITE_VERIFICATION'),

];
