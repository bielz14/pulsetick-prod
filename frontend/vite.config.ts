import react from '@vitejs/plugin-react';
import { defineConfig, loadEnv } from 'vite';

export default defineConfig(({ mode }) => {
  // NGINX_PORT lives in the repo-root .env that docker compose reads too. loadEnv merges
  // that file with real environment variables (which win); only these two names are used.
  const env = loadEnv(mode, '..', '');
  // In dev, mimic docker/nginx/default.conf: everything goes through the nginx gateway.
  const gateway = env.PULSETICK_GATEWAY || `http://localhost:${env.NGINX_PORT || 80}`;

  return {
    plugins: [react()],
    server: {
      port: 5173,
      proxy: {
        '/api': { target: gateway, changeOrigin: true },
        '/ws': { target: gateway, changeOrigin: true, ws: true },
      },
    },
    build: {
      target: 'es2022',
      sourcemap: true,
    },
  };
});
