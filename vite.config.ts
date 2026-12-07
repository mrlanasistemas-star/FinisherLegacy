import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
            fonts: [
                // Manual de identidad: Manrope (UI/texto), Montserrat
                // (encabezados), Syncopate Bold (momentos de marca).
                // Only the faces the first paint needs are preloaded (body
                // text 400/600 + 600 headings); the rest load on demand with
                // font-display: swap. 300 was dropped: nothing renders
                // Manrope light.
                bunny('Manrope', {
                    weights: [400, 500, 600, 700],
                    preload: [{ weight: 400 }, { weight: 600 }],
                }),
                bunny('Montserrat', {
                    weights: [400, 500, 600, 700],
                    preload: [{ weight: 600 }],
                }),
                bunny('Syncopate', {
                    weights: [700],
                    preload: false,
                }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
    ],
});
