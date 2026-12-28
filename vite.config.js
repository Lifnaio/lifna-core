import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import lucideSubset from './vite-plugins/lucide-subset.js';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/confirm.js', 'resources/js/notifications.js', 'resources/js/command-editor.js', 'resources/js/env-var-editor.js', 'resources/js/billing-deal-form.js', 'resources/js/card-form.js', 'resources/js/marketing.js', 'resources/js/pricing-calculator.js'],
            refresh: true,
        }),
        // Only the marketing entry imports the subset; the app still loads icons from its layout for now.
        lucideSubset({
            scan: ['resources/views/marketing', 'resources/views/components/marketing', 'resources/views/support/help', 'app/Services/Support', 'node_modules/@lifnaio/ui/resources/views'],
        }),
    ],
});
