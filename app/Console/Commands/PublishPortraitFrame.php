<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\SyncsProductRenders;
use App\Enums\ProductAvailability;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates the "Portarretrato inteligente" in the catalog
 * (docs/renovacion/portarretrato.md): an acrylic frame whose base carries
 * an NFC chip that opens the digital album. It is serialized exactly like
 * a Finisher Legacy Tag (`tracks_units`): every frame is one LegacyTag row
 * with its `/t/{code}` link and its activation code, received by lot and
 * activated from the app or the web.
 *
 * Idempotent and safe to run on the VPS: an existing product (matched by
 * slug) never gets its price, name, texts or status overwritten — the
 * admin owns those after the first run. Its images only move from the old
 * concept files to the studio renders; admin-uploaded photos are never
 * touched (see SyncsProductRenders). Without `--price` the product is
 * created as a DRAFT so the owner sets the price in Admin > Productos and
 * publishes it; with `--price` it is published right away.
 *
 *   php artisan catalog:publish-portrait-frame            # borrador
 *   php artisan catalog:publish-portrait-frame --price=1290
 */
class PublishPortraitFrame extends Command
{
    use SyncsProductRenders;

    public const string SLUG = 'portarretrato-inteligente';

    public const string SKU = 'PORTARRETRATO-20X25';

    /**
     * Studio renders (tools/renders/hardgoods3d), relative to public/; the
     * first is the primary image.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array RENDERS = [
        'hero' => ['images/products/portarretrato/v2/portarretrato-hero-1200.webp', 'Portarretrato inteligente Finisher Legacy: foto de meta entre dos acrílicos con postes oro rosa sobre una base de carbono'],
        'front' => ['images/products/portarretrato/v2/portarretrato-front-1200.webp', 'Portarretrato inteligente de frente: foto de 20 × 25 cm y base de carbono con la leyenda «Acerca tu celular»'],
        'scene' => ['images/products/portarretrato/v2/portarretrato-scene-1200.webp', 'Portarretrato inteligente en un librero junto a una medalla de finisher'],
        'detail' => ['images/products/portarretrato/v2/portarretrato-detail-1200.webp', 'Detalle de la base: carbono forjado, filo oro rosa, monograma FL y el ícono NFC donde se acerca el celular'],
        'side' => ['images/products/portarretrato/v2/portarretrato-side-1200.webp', 'Perfil del portarretrato: dos hojas de acrílico, postes oro rosa y base de carbono'],
    ];

    /** The first concept images (public disk) and the render that replaces each one. */
    private const array LEGACY_IMAGES = [
        'products/portarretrato/portarretrato-inteligente.webp' => 'hero',
        'products/portarretrato/portarretrato-inteligente-escena.webp' => 'scene',
    ];

    protected $signature = 'catalog:publish-portrait-frame
        {--price= : Precio inicial en MXN. Sin precio el producto queda como borrador (el dueño lo fija y publica en el admin)}
        {--dry-run : Muestra lo que haría sin guardar}';

    protected $description = 'Crea el Portarretrato inteligente (marco con NFC, 20×25 cm) en el catálogo';

    public function handle(): int
    {
        $priceOption = $this->option('price');
        $price = $priceOption !== null && $priceOption !== '' ? (float) $priceOption : null;

        if ($price !== null && $price <= 0) {
            $this->error('El precio debe ser mayor a 0.');

            return self::FAILURE;
        }

        $existing = Product::query()->where('slug', self::SLUG)->first();
        $publish = $price !== null;

        $state = match (true) {
            $existing !== null => 'ya existe (sin cambios de precio, nombre ni estado)',
            $publish => 'nuevo · publicado · $'.number_format((float) $price, 2).' MXN',
            default => 'nuevo · BORRADOR sin precio',
        };

        if ($this->option('dry-run')) {
            $this->table(['Producto', 'Nombre', 'Estado'], [[self::SLUG, 'Portarretrato inteligente', $state]]);
            $this->info('Simulación: no se guardó nada.');

            return self::SUCCESS;
        }

        $product = DB::transaction(function () use ($existing, $publish, $price): Product {
            if ($existing !== null) {
                // Only fill what is still missing; never touch what the admin owns.
                $this->ensureVariant($existing, null);
                $this->attachImages($existing);

                return $existing;
            }

            $product = new Product;
            $product->fill([
                'uuid' => (string) Str::uuid(),
                'slug' => self::SLUG,
                'name' => 'Portarretrato inteligente',
                'tagline' => 'Tu foto de meta en casa. Acerca el celular y se abre el álbum.',
                'description' => implode("\n\n", [
                    'Un marco de acrílico de 20 × 25 cm para tu foto de exhibición. No tiene pantalla, batería ni cables: en la base lleva un chip NFC y basta acercar el celular para abrir tu álbum digital con fotos y mensaje de voz.',
                    'Tú diseñas la foto: eliges la imagen, la plantilla y tus datos de carrera, y descargas el archivo al tamaño exacto del marco, listo para imprimir.',
                    'Se activa una sola vez, desde la app o desde la web, con el código que viene en la caja. Tú decides quién puede ver el álbum.',
                ]),
                'type' => ProductType::Accessory,
                'category_id' => ProductCategory::query()->where('slug', 'accessories')->value('id'),
                'brand' => 'Finisher Legacy',
                'status' => $publish ? ProductStatus::Active : ProductStatus::Draft,
                'availability' => ProductAvailability::Available,
                'taxable' => false,
                'requires_shipping' => true,
                'qr_capable' => false,
                'tracks_inventory' => true,
                // One LegacyTag row per frame: public link + activation code.
                'tracks_units' => true,
                'active' => $publish,
                'material' => 'Acrílico transparente con base negra y chip NFC',
                'dimensions' => 'Foto de 20 × 25 cm',
                'instructions' => 'Activa tu portarretrato desde la app o en la web con el código de la caja. Diseña e imprime tu foto de 20 × 25 cm y colócala en el acrílico. Para abrir el álbum, acerca el celular a la base. Evita apoyarlo sobre superficies metálicas: debilitan la lectura NFC.',
            ]);
            $product->save();

            $this->ensureVariant($product, $price);
            $this->attachImages($product);

            return $product;
        });

        $this->table(['Producto', 'Nombre', 'Estado'], [[$product->slug, $product->name, $state]]);

        if ($existing !== null) {
            $this->info('Sin cambios: el producto ya existía. Edítalo en Admin > Productos.');
        } elseif ($publish) {
            $this->info('Listo: publicado. Cambia el precio en Admin > Productos. Para venderlo, recibe un lote de marcos en Inventario > Lotes.');
        } else {
            $this->info('Listo: quedó como BORRADOR. Fija el precio y publícalo en Admin > Productos; después recibe un lote de marcos en Inventario > Lotes.');
        }

        $this->line('Fotos incluidas del álbum: Admin > Límites y tarifas > regla para este producto (ver docs/renovacion/portarretrato.md).');

        return self::SUCCESS;
    }

    /** The single 20 × 25 cm variant, created once. A null price leaves it at 0 for the admin to set. */
    private function ensureVariant(Product $product, ?float $price): void
    {
        if (ProductVariant::query()->where('product_id', $product->id)->exists()) {
            return;
        }

        ProductVariant::query()->create([
            'uuid' => (string) Str::uuid(),
            'product_id' => $product->id,
            'sku' => self::SKU,
            'name' => '20 × 25 cm',
            'base_price_minor' => (int) round(($price ?? 0) * 100),
            'currency' => 'MXN',
            'active' => true,
        ]);
    }

    /** Studio renders into the gallery; old concept files are repointed, admin photos untouched. */
    private function attachImages(Product $product): void
    {
        $this->syncRenders($product, 'products/portarretrato/v2', self::RENDERS, self::LEGACY_IMAGES);
    }
}
