<?php

namespace App\Console\Commands;

use App\Enums\ProductAvailability;
use App\Enums\ProductMediaType;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Collection;
use App\Models\CollectionDesign;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductMedia;
use App\Models\ProductVariant;
use App\Support\Collections\TagPresets;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Publishes the tag collections seeded by `collections:seed-tag-art` and
 * creates one Finisher Legacy Tag product per design (main design + every
 * collection_designs row). Preset designs (Signature: Carmesí, Rosé,
 * Grafito Oro, Carbono Forjado) get their static 3D renders as images
 * (hero primary + front, back, detail — public/images/collections/
 * tag-art-v2/es, tools/renders/tags3d); legacy designs their destination
 * art. The store serves those images in the visitor's language
 * (ProductMedia::url → TagPresets::renderForProductImage).
 *
 * `--archive-legacy` sets the old destination collections (Veracruz,
 * Cozumel, Valle de Bravo) and their tag products to draft; nothing is
 * deleted.
 *
 * Idempotent and safe to run on the VPS: existing products are matched by
 * slug and never get their price, name or status overwritten (the admin
 * owns those after the first run). The price is only a starting value —
 * edit it in Admin → Productos.
 *
 *   php artisan collections:seed-tag-art
 *   php artisan catalog:publish-tag-collections --price=400 [--archive-legacy]
 */
class PublishTagCollections extends Command
{
    protected $signature = 'catalog:publish-tag-collections
        {--price=400 : Precio inicial en MXN para productos nuevos (editable en el admin)}
        {--collections=signature : Slugs de colección separados por coma}
        {--archive-legacy : Pasa a borrador los productos de las colecciones de destino anteriores}
        {--dry-run : Muestra lo que haría sin guardar}';

    protected $description = 'Publica las colecciones del Tag y crea un producto por diseño con su imagen';

    /** The first destination collections (concept art from the strategy deck). */
    private const array LEGACY_COLLECTIONS = ['veracruz', 'cozumel', 'valle-de-bravo'];

    public function handle(): int
    {
        $price = (float) $this->option('price');
        if ($price <= 0) {
            $this->error('El precio debe ser mayor a 0.');

            return self::FAILURE;
        }

        $slugs = array_filter(array_map('trim', explode(',', (string) $this->option('collections'))));
        $collections = Collection::query()->whereIn('slug', $slugs)->get();

        if ($collections->isEmpty()) {
            $this->error('No hay colecciones con esos slugs. Corre primero: php artisan collections:seed-tag-art');

            return self::FAILURE;
        }

        $category = ProductCategory::query()->where('slug', 'legacy')->first();
        $dry = (bool) $this->option('dry-run');
        $rows = [];

        foreach ($collections as $collection) {
            $primaryPreset = TagPresets::exists($collection->tag_preset) ? $collection->tag_preset : null;
            $designs = [
                [null, $collection->tag_front_art, $primaryPreset ? $collection->name.' '.TagPresets::name($primaryPreset) : $collection->name, $primaryPreset ? '-'.$primaryPreset : '', $primaryPreset],
                ...CollectionDesign::query()->where('collection_id', $collection->id)->whereNull('archived_at')->orderBy('sort_order')->get()
                    ->map(function (CollectionDesign $d) use ($collection) {
                        $preset = TagPresets::exists($d->preset) ? $d->preset : null;

                        return [$d, $d->front_art_path, $preset ? $collection->name.' '.$d->name : $d->name, '-'.$d->slug, $preset];
                    })->all(),
            ];

            foreach ($designs as [$design, $art, $label, $suffix, $preset]) {
                $slug = 'tag-'.$collection->slug.$suffix;
                $exists = Product::query()->where('slug', $slug)->exists();
                $rows[] = [$slug, 'Finisher Legacy Tag · '.$label, $exists ? 'ya existe (sin cambios de precio)' : 'nuevo · $'.number_format($price, 2).' MXN'];

                if ($dry) {
                    continue;
                }

                DB::transaction(function () use ($collection, $design, $art, $label, $slug, $exists, $price, $category, $preset) {
                    $product = Product::query()->firstOrNew(['slug' => $slug]);

                    if (! $exists) {
                        $product->fill([
                            'uuid' => (string) Str::uuid(),
                            'name' => 'Finisher Legacy Tag · '.$label,
                            'tagline' => 'Acerca tu celular y revive tu carrera.',
                            'description' => $preset
                                ? 'Tag NFC Finisher Legacy, diseño '.TagPresets::name($preset).': tarjeta de PVC rígido de 1.2 mm con marco metálico ('.TagPresets::PRESETS[$preset]['metal'].'), impresión HD resistente al agua y correa de nylon negra. Se activa desde la app o la web y abre tu recuerdo: fotos, historia, resultado y mensaje de voz.'
                                : "Tag NFC de la colección {$collection->name}. Se activa desde la app o la web y abre tu recuerdo: fotos, historia, resultado y mensaje de voz.",
                            'type' => ProductType::LegacyTag,
                            'category_id' => $category?->id,
                            'brand' => 'Finisher Legacy',
                            'status' => ProductStatus::Active,
                            'availability' => ProductAvailability::Available,
                            'taxable' => false,
                            'requires_shipping' => true,
                            'qr_capable' => false,
                            'tracks_inventory' => true,
                            'tracks_units' => true,
                            'active' => true,
                            'strap_type' => $preset ? 'Correa de nylon tejido negra' : 'Loop de silicona negro',
                            'material' => $preset ? 'PVC rígido con marco metálico' : null,
                        ]);
                    }

                    // Keep the design link and collection in sync on every run.
                    $product->fill([
                        'collection_id' => $collection->id,
                        'collection_design_id' => $design?->id,
                    ]);
                    $product->save();

                    if (! $exists) {
                        ProductVariant::query()->create([
                            'uuid' => (string) Str::uuid(),
                            'product_id' => $product->id,
                            'sku' => Str::upper(Str::limit(str_replace('-', '', $slug), 20, '')),
                            'name' => 'Única',
                            'base_price_minor' => (int) round($price * 100),
                            'currency' => 'MXN',
                            'active' => true,
                        ]);
                    }

                    if ($preset) {
                        $this->attachRenders($product, $preset, $label);
                    } else {
                        $this->attachImage($product, $art, $label);
                    }
                });
            }

            if (! $dry && $collection->status !== ProductStatus::Active) {
                $collection->update(['status' => ProductStatus::Active, 'launch_at' => $collection->launch_at ?? now()]);
            }
        }

        if ($this->option('archive-legacy')) {
            $legacy = Product::query()->where('slug', 'like', 'tag-%')
                ->whereHas('collection', fn ($q) => $q->whereIn('slug', self::LEGACY_COLLECTIONS))
                ->where('status', '!=', ProductStatus::Draft->value);
            $count = $legacy->count();

            $oldCollections = Collection::query()->whereIn('slug', self::LEGACY_COLLECTIONS)
                ->where('status', '!=', ProductStatus::Draft->value);
            $collectionsCount = $oldCollections->count();

            if (! $dry) {
                $legacy->get()->each(fn (Product $p) => $p->update(['status' => ProductStatus::Draft]));
                // Hidden (draft), never deleted: an admin can republish them.
                $oldCollections->get()->each(fn (Collection $c) => $c->update(['status' => ProductStatus::Draft]));
            }

            $this->line("Legado a borrador: {$count} producto(s) de tag y {$collectionsCount} colección(es) de destino.");
        }

        $this->table(['Producto', 'Nombre', 'Estado'], $rows);
        $this->info($dry ? 'Simulación: no se guardó nada.' : 'Listo. Cambia precios en Admin → Productos. Para vender, recibe un lote de tags en Inventario.');

        return self::SUCCESS;
    }

    /**
     * The preset's static 3D renders as the product gallery (hero primary),
     * added only when the product has no media yet (admin photos win).
     */
    private function attachRenders(Product $product, string $preset, string $label): void
    {
        if (ProductMedia::query()->where('product_id', $product->id)->exists()) {
            return;
        }

        // Spanish (default) renders; ProductMedia::url() swaps the language.
        foreach (TagPresets::VIEWS as $i => $view) {
            $source = public_path(ltrim(TagPresets::render($preset, $view, 1200, 'es'), '/'));

            if (! is_file($source)) {
                $this->warn("Falta el render {$source}");

                continue;
            }

            $path = 'products/tags/'.$product->slug.'-'.$view.'.webp';
            Storage::disk('public')->put($path, (string) file_get_contents($source));

            ProductMedia::query()->create([
                'product_id' => $product->id,
                'type' => ProductMediaType::Image,
                'disk' => 'public',
                'path' => $path,
                'mime' => 'image/webp',
                'size' => filesize($source) ?: null,
                'sort_order' => $i,
                'is_primary' => $i === 0,
                'alt_text' => 'Finisher Legacy Tag '.$label.match ($view) {
                    'front' => ' · frente',
                    'back' => ' · reverso',
                    'detail' => ' · detalle del marco metálico',
                    default => '',
                },
            ]);
        }
    }

    /** Copies the design art (public/…) to the public disk as the primary image, once. */
    private function attachImage(Product $product, ?string $art, string $label): void
    {
        if (! $art || ProductMedia::query()->where('product_id', $product->id)->exists()) {
            return;
        }

        $source = public_path(ltrim(parse_url($art, PHP_URL_PATH) ?: $art, '/'));
        if (! is_file($source)) {
            $source = Storage::disk('public')->path($art);
        }
        if (! is_file($source)) {
            $this->warn("Sin imagen para {$product->slug}: no se encontró {$art}");

            return;
        }

        $path = 'products/tags/'.$product->slug.'.'.pathinfo($source, PATHINFO_EXTENSION);
        Storage::disk('public')->put($path, (string) file_get_contents($source));

        ProductMedia::query()->create([
            'product_id' => $product->id,
            'type' => ProductMediaType::Image,
            'disk' => 'public',
            'path' => $path,
            'mime' => mime_content_type($source) ?: 'image/webp',
            'size' => filesize($source) ?: null,
            'sort_order' => 0,
            'is_primary' => true,
            'alt_text' => 'Finisher Legacy Tag '.$label,
        ]);
    }
}
