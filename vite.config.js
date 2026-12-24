import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                // Listed so the manifest names it and the page head can preload it
                // (partials/fonts.blade.php); app.css references the same file.
                'node_modules/@fontsource-variable/inter/files/inter-latin-wght-normal.woff2',
            ],
            refresh: true,
        }),
    ],
});
