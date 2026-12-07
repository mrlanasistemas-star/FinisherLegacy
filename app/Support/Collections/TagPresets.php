<?php

namespace App\Support\Collections;

/**
 * The approved Finisher Legacy Tag designs (docs/cambios/image*.png,
 * 2026-12). Mirrors resources/js/components/tag/tagPresets.ts — the web
 * and the 3D model draw each preset; this list validates the admin input,
 * seeds the Signature collection and points at the static 3D renders
 * (tools/renders/tags3d → public/images/collections/tag-art-v2).
 */
final class TagPresets
{
    public const string RENDER_DIR = '/images/collections/tag-art-v2';

    /**
     * @var array<string, array{name: string, phrase: string, metal: string}>
     */
    public const array PRESETS = [
        'carmesi' => ['name' => 'Carmesí', 'phrase' => 'REMEMBER WHY YOU STARTED.', 'metal' => 'oro rosa'],
        'rose' => ['name' => 'Rosé', 'phrase' => 'WHAT WE DO IN LIFE ECHOES IN ETERNITY.', 'metal' => 'oro rosa'],
        'grafito-oro' => ['name' => 'Grafito Oro', 'phrase' => 'FINISH WHAT YOU STARTED.', 'metal' => 'oro champaña'],
        'carbono-forjado' => ['name' => 'Carbono Forjado', 'phrase' => 'EVERY MILE HAS A STORY.', 'metal' => 'plata'],
    ];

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

    /** Root-relative path of a static render (hero | front | back | detail). */
    public static function render(string $slug, string $view = 'hero', int $width = 1200): string
    {
        return self::RENDER_DIR."/{$slug}-{$view}-{$width}.webp";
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
