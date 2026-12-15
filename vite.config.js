import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/storefront.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
    server: {
        // Bind the dev server to an address a Content-Security-Policy can
        // actually name. Left to itself, Node resolves localhost to the IPv6
        // loopback and the hot file reads http://[::1]:5173 -- and CSP's
        // host-source grammar has no way to express a bracketed IPv6 literal,
        // so the browser discards the source as invalid and then blocks every
        // asset the dev server is serving. 127.0.0.1 is the same loopback,
        // written in a form the policy can admit.
        host: '127.0.0.1',
    },
});
