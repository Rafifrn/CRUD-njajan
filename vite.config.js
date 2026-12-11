import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/sass/app.scss',
                'resources/js/app.js',
                'resources/js/order-live.js',
                'resources/js/toaster.js',
                'resources/js/sheet.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
