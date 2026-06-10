import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// During dev, requests to /api are proxied to the Express server on :3001,
// so the frontend can use relative URLs and there are no CORS issues.
export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/api': 'http://localhost:3001',
    },
  },
});
