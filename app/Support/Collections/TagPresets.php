<?php

namespace App\Support\Collections;

/**
 * The approved Finisher Legacy Tag designs (docs/cambios/image*.png,
 * 2026-12). Mirrors resources/js/components/tag/tagPresets.ts — the web
 * and the 3D model draw each preset; this list validates the admin input,
 * seeds the Signature collection and points at the static 3D renders
 * (tools/renders/tags3d → public/images/collections/tag-art-v2/{es|en}).
 *
 * A tag is printed in ONE language: the default phrase, the no-phrase
 * line and the back line follow the visitor's locale (Spanish is the
 * source/default). A phrase typed by the admin is shown as typed.
 */
final class TagPresets
{
    public const string RENDER_DIR = '/images/collections/tag-art-v2';

    /** Languages the tag and its renders exist in (first = default). */
    public const array LOCALES = ['es', 'en'];

    /**
     * `phrase` is the Spanish default (source language); `phrases` has it
     * per language.
     *
     * @var array<string, array{name: string, phrase: string, phrases: array{es: string, en: string}, metal: string}>
     */
    public const array PRESETS = [
        'carmesi' => ['name' => 'Carmesí', 'phrase' => 'RECUERDA POR QUÉ EMPEZASTE.', 'phrases' => ['es' => 'RECUERDA POR QUÉ EMPEZASTE.', 'en' => 'REMEMBER WHY YOU STARTED.'], 'metal' => 'oro rosa'],
        'rose' => ['name' => 'Rosé', 'phrase' => 'LO QUE HACEMOS EN VIDA RESUENA EN LA ETERNIDAD.', 'phrases' => ['es' => 'LO QUE HACEMOS EN VIDA RESUENA EN LA ETERNIDAD.', 'en' => 'WHAT WE DO IN LIFE ECHOES IN ETERNITY.'], 'metal' => 'oro rosa'],
        'grafito-oro' => ['name' => 'Grafito Oro', 'phrase' => 'TERMINA LO QUE EMPEZASTE.', 'phrases' => ['es' => 'TERMINA LO QUE EMPEZASTE.', 'en' => 'FINISH WHAT YOU STARTED.'], 'metal' => 'oro champaña'],
        'carbono-forjado' => ['name' => 'Carbono Forjado', 'phrase' => 'CADA KILÓMETRO TIENE UNA HISTORIA.', 'phrases' => ['es' => 'CADA KILÓMETRO TIENE UNA HISTORIA.', 'en' => 'EVERY MILE HAS A STORY.'], 'metal' => 'plata'],
    ];

    /** Static renders of every preset, per view (store gallery order). */
    public const array VIEWS = ['hero', 'front', 'back', 'detail'];

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::PRESETS);
    }

    public static function exists(?string $slug): bool
    {
        return $slug !== null && isset(self::PRESETS[$slug]);
    }

    public static function name(string $slug): string
    {
        return self::PRESETS[$slug]['name'] ?? $slug;
    }

    /** Any locale ("en", "en_US", null…) → the tag's language (es | en). */
    public static function locale(?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return str_starts_with(strtolower($locale), 'en') ? 'en' : 'es';
    }

    /** Default phrase of a preset in a language (request locale by default). */
    public static function phrase(string $slug, ?string $locale = null): ?string
    {
        return self::PRESETS[$slug]['phrases'][self::locale($locale)] ?? null;
    }

    /**
     * A stored phrase in the visitor's language: a DEFAULT phrase (any
     * preset's, Spanish or English) becomes that preset's phrase in
     * `$locale`; a custom phrase typed by the admin is returned as typed.
     */
    public static function localizePhrase(?string $phrase, ?string $locale = null): ?string
    {
        if ($phrase === null || trim($phrase) === '') {
            return $phrase;
        }

        $wanted = mb_strtoupper(trim($phrase), 'UTF-8');

        foreach (self::PRESETS as $preset) {
            if (in_array($wanted, $preset['phrases'], true)) {
                return $preset['phrases'][self::locale($locale)];
            }
        }

        return $phrase;
    }

    /**
     * Root-relative path of a static render (hero | front | back | detail)
     * in a language (request locale by default).
     */
    public static function render(string $slug, string $view = 'hero', int $width = 1200, ?string $locale = null): string
    {
        return self::RENDER_DIR.'/'.self::locale($locale)."/{$slug}-{$view}-{$width}.webp";
    }

    /**
     * The render a store image created by `catalog:publish-tag-collections`
     * stands for (products/tags/tag-{collection}-{preset}-{view}.webp), in
     * the visitor's language. Null for anything else (admin photos).
     */
    public static function renderForProductImage(string $path, ?string $locale = null): ?string
    {
        $views = implode('|', self::VIEWS);
        $presets = implode('|', array_map(fn (string $slug) => preg_quote($slug, '#'), self::slugs()));

        if (preg_match("#^products/tags/tag-[a-z0-9-]*?-?({$presets})-({$views})\.webp$#", $path, $m) !== 1) {
            return null;
        }

        $render = self::render($m[1], $m[2], 1200, $locale);

        return is_file(public_path(ltrim($render, '/'))) ? $render : null;
    }

    /** @return list<array{value: string, label: string, phrase: string}> */
    public static function options(): array
    {
        return array_map(
            fn (string $slug) => ['value' => $slug, 'label' => self::PRESETS[$slug]['name'], 'phrase' => self::PRESETS[$slug]['phrase']],
            self::slugs(),
        );
    }
}
