<?php

namespace App\Console\Commands;

use App\Enums\ProductStatus;
use App\Models\Collection;
use App\Models\CollectionDesign;
use App\Support\Collections\TagPresets;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Seeds the approved Finisher Legacy Tag designs (docs/cambios/image*.png,
 * 2026-12) as the "Signature" collection: its primary design is Carmesí
 * and Rosé, Grafito Oro and Carbono Forjado are collection_designs rows —
 * each one a preset (App\Support\Collections\TagPresets) + its phrase.
 *
 * `--legacy` also (re)seeds the first concept collections (Veracruz,
 * Cozumel, Valle de Bravo) with their destination art from the strategy
 * deck; they are no longer the default and nothing deletes them.
 *
 * Idempotent: matches collections by slug, only fills empty fields unless
 * --force, and creates a missing collection ONLY as a draft — no prices,
 * no products, no stock (catalog:publish-tag-collections does that).
 */
#[Signature('collections:seed-tag-art {--force : Overwrite tag fields an admin already filled} {--legacy : Also seed the old destination collections (Veracruz, Cozumel, Valle de Bravo)}')]
#[Description('Seed the approved tag designs (Signature: Carmesí, Rosé, Grafito Oro, Carbono Forjado) into collections')]
class SeedCollectionTagArt extends Command
{
    private const string LEGACY_ART = '/images/collections/tag-art/';

    /** The Signature collection: primary preset + extra designs. */
    private const array SIGNATURE = [
        'slug' => 'signature',
        'name' => 'Signature',
        'tagline' => 'Cuatro diseños para cada meta que cruzas.',
        'description' => 'Finisher Legacy Tag de PVC rígido con marco metálico, impresión HD resistente al agua y correa de nylon negra. Elige tu diseño y acércale tu celular para revivir tu carrera.',
        'year' => 2026,
        'primary' => 'carmesi',
        'designs' => ['rose', 'grafito-oro', 'carbono-forjado'],
    ];

    /**
     * @var list<array{slug: string, name: string, destination: string, discipline: string, year: int, art: string, accent: string, designs: list<array{slug: string, name: string, art: string, accent: string|null}>}>
     */
    private const array LEGACY = [
        [
            'slug' => 'veracruz', 'name' => 'Veracruz', 'destination' => 'Veracruz', 'discipline' => 'Triatlón', 'year' => 2026,
            'art' => 'veracruz.webp', 'accent' => '#E0B36A', 'designs' => [],
        ],
        [
            'slug' => 'cozumel', 'name' => 'Cozumel', 'destination' => 'Cozumel', 'discipline' => 'Triatlón', 'year' => 2026,
            'art' => 'cozumel-arrecife.webp', 'accent' => '#3FA7A3',
            'designs' => [
                ['slug' => 'mapache', 'name' => 'Cozumel · Mapache', 'art' => 'cozumel-mapache.webp', 'accent' => '#C9AE8B'],
            ],
        ],
        [
            'slug' => 'valle-de-bravo', 'name' => 'Valle de Bravo', 'destination' => 'Valle de Bravo', 'discipline' => 'Triatlón', 'year' => 2026,
            'art' => 'valle-de-bravo.webp', 'accent' => '#C9AE8B', 'designs' => [],
        ],
    ];

    public function handle(): int
    {
        $force = (bool) $this->option('force');

        $this->seedSignature($force);

        if ($this->option('legacy')) {
            $this->seedLegacy($force);
        }

        return self::SUCCESS;
    }

    private function seedSignature(bool $force): void
    {
        $seed = self::SIGNATURE;
        $collection = Collection::query()->where('slug', $seed['slug'])->first();
        $created = false;

        if ($collection === null) {
            $collection = Collection::create([
                'uuid' => (string) Str::uuid(),
                'name' => $seed['name'],
                'slug' => $seed['slug'],
                'tagline' => $seed['tagline'],
                'description' => $seed['description'],
                'year' => $seed['year'],
                // Never published by a seeder: catalog:publish-tag-collections or an admin decides.
                'status' => ProductStatus::Draft,
                // First in every list: the approved designs are the catalog now.
                'sort_order' => 0,
            ]);
            $created = true;
        }

        $primary = $seed['primary'];
        $fill = [
            'tag_preset' => $primary,
            'tag_phrase' => TagPresets::PRESETS[$primary]['phrase'],
            'tag_accent' => '#C9A45C',
            'tag_discipline_line' => 'FINISHER LEGACY',
        ];

        foreach ($fill as $column => $value) {
            if ($force || blank($collection->{$column})) {
                $collection->{$column} = $value;
            }
        }

        $collection->save();

        foreach ($seed['designs'] as $i => $slug) {
            $row = CollectionDesign::query()->firstOrNew(['collection_id' => $collection->id, 'slug' => $slug]);

            if (! $row->exists || $force) {
                $row->fill([
                    'name' => TagPresets::name($slug),
                    'preset' => $slug,
                    'phrase' => TagPresets::PRESETS[$slug]['phrase'],
                    'accent' => '#C9A45C',
                    'sort_order' => $i + 1,
                ])->save();
            }
        }

        $this->line(sprintf(
            '%s %s (%s, %s) · %s + %s',
            $created ? 'Creada (borrador)' : 'Actualizada',
            $collection->name,
            $collection->slug,
            $collection->status->value,
            TagPresets::name($primary),
            implode(', ', array_map(TagPresets::name(...), $seed['designs'])),
        ));
    }

    private function seedLegacy(bool $force): void
    {
        foreach (self::LEGACY as $seed) {
            if (! is_file(public_path(ltrim(self::LEGACY_ART.$seed['art'], '/')))) {
                $this->warn("Falta el arte {$seed['art']}; se omite {$seed['name']}.");

                continue;
            }

            $collection = $this->find($seed);
            $created = false;

            if ($collection === null) {
                $collection = Collection::create([
                    'uuid' => (string) Str::uuid(),
                    'name' => $seed['name'],
                    'slug' => $seed['slug'],
                    'destination' => $seed['destination'],
                    'discipline' => $seed['discipline'],
                    'year' => $seed['year'],
                    'status' => ProductStatus::Draft,
                    'sort_order' => 10,
                ]);
                $created = true;
            }

            $fill = [
                'tag_front_art' => self::LEGACY_ART.$seed['art'],
                'tag_accent' => $seed['accent'],
            ];

            foreach ($fill as $column => $value) {
                if ($force || blank($collection->{$column})) {
                    $collection->{$column} = $value;
                }
            }

            $collection->save();

            foreach ($seed['designs'] as $i => $design) {
                $row = CollectionDesign::query()->firstOrNew(['collection_id' => $collection->id, 'slug' => $design['slug']]);

                if (! $row->exists || $force) {
                    $row->fill([
                        'name' => $design['name'],
                        'front_art_path' => self::LEGACY_ART.$design['art'],
                        'accent' => $design['accent'],
                        'sort_order' => $i + 1,
                    ])->save();
                }
            }

            $this->line(sprintf(
                '%s %s (%s, %s) · arte de destino (legado)',
                $created ? 'Creada (borrador)' : 'Actualizada',
                $collection->name,
                $collection->slug,
                $collection->status->value,
            ));
        }
    }

    /**
     * @param  array{slug: string, destination: string}  $seed
     */
    private function find(array $seed): ?Collection
    {
        return Collection::query()->where('slug', $seed['slug'])->first()
            ?? Collection::query()->where('slug', 'like', $seed['slug'].'-%')->orderBy('id')->first()
            ?? Collection::query()->where('destination', $seed['destination'])->orderBy('id')->first();
    }
}
