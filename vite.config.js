import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/command-editor.js', 'resources/js/env-var-editor.js', 'resources/js/worker-form.js', 'resources/js/billing-deal-form.js', 'resources/js/two-factor-code-input.js'],
            refresh: true,
        }),
    ],
});
