import { defineConfig } from 'vitest/config';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig({
  plugins: [
    laravel({
      input: ['resources/js/app.ts', 'resources/js/share.ts', 'resources/js/auth.ts'],
      refresh: true,
    }),
    vue(),
  ],
  css: {
    preprocessorOptions: {
      scss: {
        // Bootstrap 5 still uses the legacy Sass APIs internally
        silenceDeprecations: ['import', 'global-builtin', 'color-functions', 'if-function'],
        quietDeps: true,
      },
    },
  },
  test: {
    environment: 'jsdom',
    include: ['tests/js/**/*.test.ts'],
  },
});
