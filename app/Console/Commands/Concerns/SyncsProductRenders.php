<?php

namespace App\Console\Commands\Concerns;

use App\Enums\ProductMediaType;
use App\Models\Product;
use App\Models\ProductMedia;
use Illuminate\Support\Facades\Storage;

/**
 * Keeps a catalog product's studio renders (tools/renders/hardgoods3d) in
 * its gallery without ever touching photos uploaded in the admin:
 *
 *  - a product without media gets every render, the first one primary;
 *  - rows that still point to an older concept file (`$legacy`, path on the
 *    public disk => key of the render that replaces it) are repointed in
 *    place, keeping their order and primary flag;
 *  - only when the gallery holds nothing but our own concept files, the
 *    renders it is missing are appended.
 *
 * Files are copied from public/ to the public disk (again when a render
 * was regenerated); nothing is ever deleted.
 */
trait SyncsProductRenders
{
    /**
     * @param  array<string, array{0: string, 1: string}>  $renders  key => [path relative to public/, alt text]
     * @param  array<string, string>  $legacy  old public-disk path => render key that replaces it
     * @return int rows created or repointed
     */
    protected function syncRenders(Product $product, string $diskDir, array $renders, array $legacy = []): int
    {
        $changed = 0;
        $diskPath = fn (string $key): string => $diskDir.'/'.basename($renders[$key][0]);
        $media = ProductMedia::query()->where('product_id', $product->id)->orderBy('sort_order')->get();

        foreach ($media as $row) {
            $key = $legacy[$row->path] ?? null;

            if ($key === null || ! $this->copyRender($renders[$key][0], $diskPath($key))) {
                continue;
            }

            $row->forceFill([
                'path' => $diskPath($key),
                'disk' => 'public',
                'mime' => 'image/webp',
                'size' => filesize(public_path($renders[$key][0])) ?: null,
                'alt_text' => $renders[$key][1],
            ])->save();
            $changed++;
        }

        $ours = array_merge(array_keys($legacy), array_map($diskPath, array_keys($renders)));
        $onlyOurs = $media->every(fn (ProductMedia $row): bool => $row->disk === 'public' && in_array($row->path, $ours, true));

        if (! $onlyOurs) {
            return $changed;
        }

        $present = ProductMedia::query()->where('product_id', $product->id)->pluck('path')->all();
        $order = (int) ProductMedia::query()->where('product_id', $product->id)->max('sort_order') + ($present === [] ? 0 : 1);
        $hasPrimary = ProductMedia::query()->where('product_id', $product->id)->where('is_primary', true)->exists();

        foreach (array_keys($renders) as $key) {
            if (in_array($diskPath($key), $present, true) || ! $this->copyRender($renders[$key][0], $diskPath($key))) {
                continue;
            }

            ProductMedia::query()->create([
                'product_id' => $product->id,
                'type' => ProductMediaType::Image,
                'disk' => 'public',
                'path' => $diskPath($key),
                'mime' => 'image/webp',
                'size' => filesize(public_path($renders[$key][0])) ?: null,
                'sort_order' => $order,
                'is_primary' => ! $hasPrimary,
                'alt_text' => $renders[$key][1],
            ]);
            $hasPrimary = true;
            $order++;
            $changed++;
        }

        return $changed;
    }

    private function copyRender(string $relative, string $diskPath): bool
    {
        $source = public_path($relative);

        if (! is_file($source)) {
            $this->warn("Sin imagen: no se encontró public/{$relative}");

            return false;
        }

        $disk = Storage::disk('public');

        // re-copy when the render was regenerated (size changed)
        if (! $disk->exists($diskPath) || $disk->size($diskPath) !== filesize($source)) {
            $disk->put($diskPath, (string) file_get_contents($source));
        }

        return true;
    }
}
