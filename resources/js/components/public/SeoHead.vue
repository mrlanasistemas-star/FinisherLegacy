<script setup lang="ts">
/**
 * Per-page SEO in one place: <title>, meta description, canonical and the
 * OpenGraph/Twitter overrides of the site-wide defaults in app.blade.php
 * (Inertia dedupes by name/property, so these replace — never duplicate —
 * the defaults). Canonical comes from the existing useCanonicalUrl().
 */
import { Head, usePage } from '@inertiajs/vue3';
import { computed, h } from 'vue';
import { useCanonicalUrl } from '@/composables/useCanonicalUrl';
import { absoluteUrl } from '@/lib/seo/structuredData';

const props = withDefaults(
    defineProps<{
        title: string;
        description: string;
        image?: string | null;
        type?: 'website' | 'profile' | 'article' | 'product';
        noindex?: boolean;
        /**
         * Optional schema.org structured data (e.g. a SportsEvent) rendered
         * as a single <script type="application/ld+json"> inside the head.
         * Pass a plain object of already-real values — never fabricate data.
         */
        jsonLd?: Record<string, unknown> | null;
    }>(),
    {
        image: null,
        type: 'website',
        noindex: false,
        jsonLd: null,
    },
);

const canonicalUrl = useCanonicalUrl();

// The server decides too (staging, private paths): either one is enough.
const page = usePage();
// `<` escaped so a value can never close the script element early.
const jsonLdNode = computed(() =>
    props.jsonLd
        ? h(
              'script',
              { type: 'application/ld+json' },
              JSON.stringify(props.jsonLd).replace(/</g, '\\u003c'),
          )
        : null,
);

// Social bots need absolute image URLs ("/images/…" is not enough).
const absoluteImage = computed(() =>
    props.image ? absoluteUrl(props.image, canonicalUrl) : null,
);
const robotsNoindex = computed(
    () => props.noindex || page.props.seo?.indexable === false,
);

// The document title gets " | Finisher Legacy" from app.ts; social cards
// need the full branded string themselves.
const socialTitle = computed(() =>
    props.title.includes('Finisher Legacy')
        ? props.title
        : `${props.title} | Finisher Legacy`,
);
</script>

<template>
    <Head :title="title">
        <meta name="description" :content="description" />
        <meta v-if="robotsNoindex" name="robots" content="noindex, nofollow" />
        <link v-if="canonicalUrl" rel="canonical" :href="canonicalUrl" />
        <meta property="og:type" :content="type" />
        <meta property="og:title" :content="socialTitle" />
        <meta property="og:description" :content="description" />
        <meta v-if="canonicalUrl" property="og:url" :content="canonicalUrl" />
        <meta
            v-if="absoluteImage"
            property="og:image"
            :content="absoluteImage"
        />
        <meta name="twitter:title" :content="socialTitle" />
        <meta name="twitter:description" :content="description" />
        <meta
            v-if="absoluteImage"
            name="twitter:image"
            :content="absoluteImage"
        />
        <!--
            Inertia's <Head> serializes its children to HTML strings itself
            (SSR and browser alike): only a vnode whose children are a plain
            string comes out as script text. `v-text` on <component> became a
            `textContent="…"` attribute and left the script empty, so the
            JSON-LD is passed as a ready-made vnode (see `jsonLdNode`).
        -->
        <component :is="jsonLdNode" v-if="jsonLdNode" />
        <slot />
    </Head>
</template>
