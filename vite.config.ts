import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'path';

// The public directory is independent of the provider's account switcher.
const toolbox = process.env.TOOLBOX_URL ? new URL(process.env.TOOLBOX_URL) : null;
if (toolbox && (toolbox.protocol !== 'https:' || toolbox.username || toolbox.password)) {
  throw new Error('TOOLBOX_URL must be a public HTTPS link without credentials.');
}

export default defineConfig({
  define: { __TOOLBOX_URL__: JSON.stringify(toolbox?.href ?? '') },
  plugins: [
    laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.jsx',
                'resources/js/navbar.tsx',
                'resources/js/trips/main.tsx',
            ],
      refresh: true,
    }),
    react(),
    tailwindcss(),
  ],
  resolve: {
    alias: {
      '@': path.resolve(import.meta.dirname, 'resources/js'),
      'react': path.resolve(import.meta.dirname, 'node_modules/react'),
      'react-dom': path.resolve(import.meta.dirname, 'node_modules/react-dom'),
    },
  },
  build: {
    rollupOptions: {
      external: (id) => /\.test\.[tj]sx?$/.test(id) || id.includes('/__tests__/'),
    }
  }
});
