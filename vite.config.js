import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import path from 'path';
import fs from 'node:fs';

// Serve the Vite dev server over HTTPS on the same domain as the Laragon
// vhost. `.dev` domains are HSTS-preloaded (Chrome forces HTTPS), so a plain
// HTTP dev server gets blocked as mixed content -> blank page. Reusing
// Laragon's trusted cert avoids both mixed-content and cross-origin issues.
const devHost = process.env.VITE_DEV_HOST || 'restaurant-management.dev';
const certFile = process.env.VITE_DEV_CERT || 'C:/laragon/etc/ssl/laragon.crt';
const keyFile = process.env.VITE_DEV_KEY || 'C:/laragon/etc/ssl/laragon.key';

// Only enable HTTPS if the cert exists; otherwise fall back to plain HTTP so
// this config still works on machines without Laragon's certificate.
const https =
    fs.existsSync(certFile) && fs.existsSync(keyFile)
        ? { key: fs.readFileSync(keyFile), cert: fs.readFileSync(certFile) }
        : undefined;

// Laragon's shared `laragon.crt` lists EVERY local site as a SAN, and Vite
// prints one dev-server URL per certificate SAN. That floods the terminal with
// unrelated projects (front.dev, inventory-pos.dev, …). This dev-only plugin
// trims the printed list to just this project's own host(s) + localhost. It is
// cosmetic — it does not touch the cert, the served URLs, or the `hot` file.
const onlyThisProjectUrls = {
    name: 'only-this-project-urls',
    apply: 'serve',
    configureServer(server) {
        const printUrls = server.printUrls.bind(server);
        server.printUrls = () => {
            const keep = (urls) =>
                (urls || []).filter((u) => u.includes(devHost) || u.includes('localhost'));
            if (server.resolvedUrls) {
                server.resolvedUrls.local = keep(server.resolvedUrls.local);
                server.resolvedUrls.network = keep(server.resolvedUrls.network);
            }
            printUrls();
        };
    },
};

export default defineConfig({
    plugins: [
        onlyThisProjectUrls,
        laravel({
            input: ['resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    resolve: {
        alias: {
            '@': path.resolve(__dirname, 'resources/js'),
        },
    },
    build: {
        rollupOptions: {
            output: {
                manualChunks(id) {
                    if (!id.includes('node_modules')) return undefined;
                    if (id.includes('lucide-vue-next')) return 'icons';
                    if (id.includes('chart.js')) return 'charts';
                    if (id.includes('dexie')) return 'offline-db';
                    return 'vendor';
                },
            },
        },
    },
    server: {
        host: devHost,
        port: 5173,
        strictPort: true,
        cors: true,
        ...(https ? { https } : {}),
        hmr: { host: devHost },
    },
});
