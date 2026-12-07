/**
 * schema.org builders for SeoHead's `jsonLd` (docs/SEO_GOOGLE_SEARCH.md).
 * Only real catalog values go in: no invented ratings, reviews or stock
 * numbers. Relative URLs are made absolute against the page's server
 * canonical (works during SSR, where there is no `window`).
 */

export type Crumb = { name: string; url: string };

export function absoluteUrl(url: string, base: string | undefined): string {
    try {
        return new URL(url, base).toString();
    } catch {
        return url;
    }
}

export function breadcrumbList(crumbs: Crumb[], base?: string) {
    return {
        '@type': 'BreadcrumbList',
        itemListElement: crumbs.map((crumb, index) => ({
            '@type': 'ListItem',
            position: index + 1,
            name: crumb.name,
            item: absoluteUrl(crumb.url, base),
        })),
    };
}

type OfferVariant = {
    sku: string;
    base_price_minor: number;
    sale_price_minor?: number | null;
    currency: string;
    in_stock: boolean;
};

export function productSchema(options: {
    name: string;
    description: string | null;
    url: string;
    images: string[];
    brand: string | null;
    category: string | null;
    purchasable: boolean;
    variants: OfferVariant[];
}) {
    const priced = options.variants.filter((v) => v.base_price_minor > 0);
    const prices = priced.map(
        (v) => (v.sale_price_minor ?? v.base_price_minor) / 100,
    );
    const anyInStock = priced.some((v) => v.in_stock);
    const availability =
        options.purchasable && anyInStock
            ? 'https://schema.org/InStock'
            : 'https://schema.org/OutOfStock';

    const product: Record<string, unknown> = {
        '@type': 'Product',
        name: options.name,
        url: options.url,
        brand: {
            '@type': 'Brand',
            name: options.brand || 'Finisher Legacy',
        },
    };

    if (options.description) {
        product.description = options.description.slice(0, 5000);
    }

    if (options.images.length) {
        product.image = options.images.map((image) =>
            absoluteUrl(image, options.url),
        );
    }

    if (options.category) {
        product.category = options.category;
    }

    if (priced.length === 1) {
        product.sku = priced[0].sku;
        product.offers = {
            '@type': 'Offer',
            url: options.url,
            price: prices[0].toFixed(2),
            priceCurrency: priced[0].currency || 'MXN',
            availability,
            itemCondition: 'https://schema.org/NewCondition',
        };
    } else if (priced.length > 1) {
        product.offers = {
            '@type': 'AggregateOffer',
            url: options.url,
            lowPrice: Math.min(...prices).toFixed(2),
            highPrice: Math.max(...prices).toFixed(2),
            offerCount: priced.length,
            priceCurrency: priced[0].currency || 'MXN',
            availability,
        };
    }

    return product;
}

/** One `<script type="application/ld+json">` holding several nodes. */
export function graph(...nodes: Record<string, unknown>[]) {
    return { '@context': 'https://schema.org', '@graph': nodes };
}
