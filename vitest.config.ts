import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Unit tests run by `make test` with Vitest (DECISIONS.md §15). Kept apart from vite.config.ts so the Laravel plugin is not loaded.
export default defineConfig({
    resolve: {
        alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) },
    },
    test: {
        // Frontend logic and both local HTTP mocks. No API key or internet is needed.
        include: [
            'resources/js/**/*.test.ts',
            'docker/mock-provider/**/*.test.mjs',
            'docker/fake-anthropic/**/*.test.mjs',
            '.claude/hooks/**/*.test.mjs',
        ],
        environment: 'node',
    },
});
