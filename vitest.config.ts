import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Unit tests run by `make test` with Vitest (DECISIONS.md §15). Kept apart from vite.config.ts so the Laravel plugin is not loaded.
export default defineConfig({
    resolve: {
        alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) },
    },
    test: {
        // Frontend logic, and the mock provider service (docker/mock-provider, DECISIONS.md §17).
        include: ['resources/js/**/*.test.ts', 'docker/mock-provider/**/*.test.mjs'],
        environment: 'node',
    },
});
