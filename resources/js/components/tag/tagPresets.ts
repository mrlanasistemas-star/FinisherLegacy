/**
 * The approved Finisher Legacy Tag designs (docs/cambios/image*.png,
 * 2026-12). Every tag is the same object — chamfered PVC card, metal
 * bezel, flat black webbing strap — and a design is a PRESET: palette,
 * carbon pattern, bezel metal and the default phrase.
 *
 * The slugs are stored in `collections.tag_preset` and
 * `collection_designs.preset` (App\Support\Collections\TagPresets mirrors
 * this list for validation and the seeders).
 */
import type { TagArt } from '@/components/three/tagStageContext';

/** Languages a tag is printed in (Spanish is the source/default). */
export type TagLocale = 'es' | 'en';

export type TagMetal = 'rose' | 'champagne' | 'silver';
export type TagPattern = 'twill' | 'forged';
export type TagPresetSlug =
    'carmesi' | 'rose' | 'grafito-oro' | 'carbono-forjado';

export type MetalSpec = {
    /** Polished highlight → body → shadow (2D gradients). */
    light: string;
    mid: string;
    dark: string;
    /** Base color of the PBR metal (MeshPhysicalMaterial.color). */
    pbr: string;
    roughness: number;
};

export const TAG_METALS: Record<TagMetal, MetalSpec> = {
    rose: {
        light: '#fbe3d6',
        mid: '#d9a088',
        dark: '#8d5a47',
        pbr: '#e9b49c',
        roughness: 0.17,
    },
    champagne: {
        light: '#f8ebcf',
        mid: '#d2b07a',
        dark: '#86683d',
        pbr: '#e2c693',
        roughness: 0.18,
    },
    silver: {
        light: '#ffffff',
        mid: '#c3c7cd',
        dark: '#6d7178',
        pbr: '#dfe2e6',
        roughness: 0.14,
    },
};

/** Gold ink of the phrase / brand line / NFC mark. */
export const TAG_INK = {
    light: '#f7dfb4',
    mid: '#e0b77f',
    dark: '#b98652',
} as const;

/** Rose-gold tint of the metallic FL monogram (all designs). */
export const MONOGRAM_TINT = '#f6cdb8';

export type TagPreset = {
    slug: TagPresetSlug;
    /** Spanish display name (product name). */
    name: string;
    metal: TagMetal;
    pattern: TagPattern;
    /** Base gradient (top-left → bottom-right). */
    base: [string, string, string];
    /** Default phrase in Spanish (the source language). */
    phrase: string;
    /** Default phrase per language (never mix languages on a tag). */
    phrases: Record<TagLocale, string>;
    /** Big FL watermark in the middle (Grafito Oro) instead of the small one. */
    bigWatermark?: boolean;
    /**
     * Phrase block (center y + max height, design units) when the default
     * one would touch this design's band — long phrases (Spanish) need it.
     */
    phraseBox?: { y: number; maxH: number };
};

export const TAG_PRESETS: Record<TagPresetSlug, TagPreset> = {
    carmesi: {
        slug: 'carmesi',
        name: 'Carmesí',
        metal: 'rose',
        pattern: 'twill',
        base: ['#9a1530', '#6d0c1f', '#3a0510'],
        // The crimson band rises to y≈212 at the right edge.
        phraseBox: { y: 171, maxH: 66 },
        phrase: 'RECUERDA POR QUÉ EMPEZASTE.',
        phrases: {
            es: 'RECUERDA POR QUÉ EMPEZASTE.',
            en: 'REMEMBER WHY YOU STARTED.',
        },
    },
    rose: {
        slug: 'rose',
        name: 'Rosé',
        metal: 'rose',
        pattern: 'twill',
        base: ['#1d1d20', '#121214', '#08080a'],
        phrase: 'LO QUE HACEMOS EN VIDA RESUENA EN LA ETERNIDAD.',
        phrases: {
            es: 'LO QUE HACEMOS EN VIDA RESUENA EN LA ETERNIDAD.',
            en: 'WHAT WE DO IN LIFE ECHOES IN ETERNITY.',
        },
    },
    'grafito-oro': {
        slug: 'grafito-oro',
        name: 'Grafito Oro',
        metal: 'champagne',
        pattern: 'twill',
        base: ['#2a2a2d', '#18181a', '#0b0b0c'],
        phrase: 'TERMINA LO QUE EMPEZASTE.',
        phrases: {
            es: 'TERMINA LO QUE EMPEZASTE.',
            en: 'FINISH WHAT YOU STARTED.',
        },
        bigWatermark: true,
    },
    'carbono-forjado': {
        slug: 'carbono-forjado',
        name: 'Carbono Forjado',
        metal: 'silver',
        pattern: 'forged',
        base: ['#1c1c1f', '#121214', '#0a0a0b'],
        phrase: 'CADA KILÓMETRO TIENE UNA HISTORIA.',
        phrases: {
            es: 'CADA KILÓMETRO TIENE UNA HISTORIA.',
            en: 'EVERY MILE HAS A STORY.',
        },
    },
};

export const TAG_PRESET_ORDER: TagPresetSlug[] = [
    'carmesi',
    'rose',
    'grafito-oro',
    'carbono-forjado',
];

/** Without a preset (and without legacy art) a tag is drawn as Grafito Oro. */
export const DEFAULT_PRESET: TagPresetSlug = 'grafito-oro';

export function isPresetSlug(value: unknown): value is TagPresetSlug {
    return typeof value === 'string' && value in TAG_PRESETS;
}

export function presetOf(slug: string | null | undefined): TagPreset {
    return TAG_PRESETS[isPresetSlug(slug) ? slug : DEFAULT_PRESET];
}

/** Any app locale ("en", "en-US", "es", null…) → the tag's language. */
export function tagLocale(locale: string | null | undefined): TagLocale {
    return (locale ?? '').toLowerCase().startsWith('en') ? 'en' : 'es';
}

/** Default phrase of a preset in a language. */
export function presetPhrase(
    slug: string | null | undefined,
    locale: string | null | undefined,
): string {
    return presetOf(slug).phrases[tagLocale(locale)];
}

const normalize = (text: string) => text.trim().toLocaleUpperCase('es-MX');

/**
 * A stored phrase in the visitor's language: a DEFAULT phrase (any
 * preset's, in Spanish or English) becomes that preset's phrase in
 * `locale`; a custom phrase typed by the admin is shown as typed.
 */
export function localizePhrase(
    phrase: string | null | undefined,
    locale: string | null | undefined,
): string | null {
    if (!phrase || !phrase.trim()) {
        return phrase ?? null;
    }

    const wanted = normalize(phrase);
    const lang = tagLocale(locale);

    for (const preset of Object.values(TAG_PRESETS)) {
        if (
            normalize(preset.phrases.es) === wanted ||
            normalize(preset.phrases.en) === wanted
        ) {
            return preset.phrases[lang];
        }
    }

    return phrase;
}

/** Fixed lines printed on the tag, per language. */
export const TAG_LINES: Record<TagLocale, { tap: string; back: string }> = {
    es: { tap: 'ACERCA TU CELULAR', back: 'TU HISTORIA SIGUE VIVA' },
    en: { tap: 'TAP NFC', back: 'YOUR STORY LIVES ON' },
};

/**
 * Static 3D renders (tools/renders/tags3d) of a preset, one set per
 * language: /images/collections/tag-art-v2/{es|en}/…
 */
export const TAG_RENDER_DIR = '/images/collections/tag-art-v2';

export function presetRender(
    slug: TagPresetSlug,
    view: 'hero' | 'front' | 'back' | 'detail' = 'hero',
    width: 480 | 800 | 1200 = 800,
    locale: string | null = 'es',
): string {
    return `${TAG_RENDER_DIR}/${tagLocale(locale)}/${slug}-${view}-${width}.webp`;
}

export function groupRender(
    width: 480 | 800 | 1200 = 1200,
    dark = false,
    locale: string | null = 'es',
): string {
    return `${TAG_RENDER_DIR}/${tagLocale(locale)}/coleccion-signature${dark ? '-noche' : ''}-${width}.webp`;
}

/**
 * A preset as tag artwork (static pages: About, Cómo funciona…).
 * `phrase: null` draws the "ACERCA TU CELULAR" / "TAP NFC" variant. The
 * default phrase is translated when drawn (tagFace → localizePhrase).
 */
export function presetArt(
    slug: TagPresetSlug,
    options: { phrase?: string | null; backLine?: string | null } = {},
): TagArt {
    const preset = TAG_PRESETS[slug];

    return {
        name: `Signature ${preset.name}`,
        subtitle: null,
        year: null,
        accent: null,
        preset: slug,
        phrase: options.phrase === undefined ? preset.phrase : options.phrase,
        backLine: options.backLine ?? null,
    };
}
