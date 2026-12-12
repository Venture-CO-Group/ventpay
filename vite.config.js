import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
    plugins: [
        laravel({
            // Two entry points, deliberately. The marketing page and the admin
            // interface share nothing: loading Vue, Inertia and the whole
            // component library to render a static page would be paid for by
            // every visitor who never signs in.
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/admin/main.ts',
                // The guest's payment-link page (/m/pay): styles only, no
                // script — its CSP allows none.
                'resources/css/pay.css',
                // The hosted onboarding page (/m/onboarding, Connect V5a):
                // Vue + the component library, and the provider's glue.
                'resources/js/onboarding/main.ts',
            ],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    // Inertia's <Link> is not an <a>, so Vite must not try to
                    // rewrite its href as an asset path.
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
