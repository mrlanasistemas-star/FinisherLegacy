<?php

namespace App\Support\Seo;

use App\Support\I18n\LocalizedUrls;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Server-side SEO decisions of the current request (docs/SEO_GOOGLE_SEARCH.md),
 * so crawlers get them in the first byte of HTML — not only after JS:
 *
 *  - indexable(): production + a public GET page that exists in every
 *    language (LocalizedUrls) + not one of config('seo.noindex_paths').
 *  - canonical(): this page's absolute URL in the request's language,
 *    without query string except `?page=N` of paginated listings.
 */
class Seo
{
    public function __construct(
        private readonly Request $request,
        private readonly LocalizedUrls $urls,
    ) {}

    /** The environment may be indexed at all (production unless overridden). */
    public static function environmentIsIndexable(): bool
    {
        $forced = config('seo.indexable');

        if ($forced !== null && $forced !== '') {
            return filter_var($forced, FILTER_VALIDATE_BOOLEAN);
        }

        return app()->isProduction();
    }

    public function indexable(): bool
    {
        if (! self::environmentIsIndexable() || ! $this->urls->isLocalizable()) {
            return false;
        }

        /** @var list<string> $noindex */
        $noindex = config('seo.noindex_paths', []);

        return ! Str::is($noindex, trim($this->request->path(), '/'));
    }

    public function canonical(): string
    {
        $url = $this->urls->to(app()->getLocale(), $this->request->url());
        $page = (int) $this->request->query('page', '1');

        return $page > 1 ? $url.'?page='.$page : $url;
    }

    /**
     * Props shared with every Inertia page (SeoHead reads them).
     *
     * @return array{canonical: string, indexable: bool}
     */
    public function shared(): array
    {
        return [
            'canonical' => $this->canonical(),
            'indexable' => $this->indexable(),
        ];
    }
}
