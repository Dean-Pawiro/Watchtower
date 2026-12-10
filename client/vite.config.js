import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { readFileSync } from 'node:fs';

// The app's version (shown in the footer) comes from the root package.json
const { version } = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'));

// The client only ever talks to our own PHP server via /api.
export default defineConfig({
  plugins: [react(), tailwindcss()],
  define: { __APP_VERSION__: JSON.stringify(version) },
  build: {
    rollupOptions: {
      output: {
        // The entry (login screen only) stays public in assets/. Every other JS chunk
        // (the signed-in app and the player sources) goes to api/app/: uploaded inside
        // the api/ folder, it is only reachable through PHP, which hands it out to
        // signed-in users only (server/routes/app.php).
        chunkFileNames: 'api/app/[name]-[hash].js',
      },
    },
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      '/api': 'http://127.0.0.1:4000',
    },
  },
});
