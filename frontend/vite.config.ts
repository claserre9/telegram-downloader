import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// The PHP server (composer serve) answers the API, thumbnails and downloads.
const backend = process.env.BACKEND_URL ?? 'http://localhost:8888';

export default defineConfig({
  plugins: [react()],
  // Built into public/build and served by public/index.php under /build/.
  base: '/build/',
  build: {
    outDir: '../public/build',
    emptyOutDir: true,
  },
  server: {
    proxy: {
      '/api': backend,
      '/thumbnail': backend,
      '/download': backend,
    },
  },
});
