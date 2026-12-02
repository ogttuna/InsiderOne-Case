import { defineConfig } from '@playwright/test';

// The end-to-end flow (`make e2e`): runs in the `playwright` service of compose.e2e.yaml, against an isolated stack.
export default defineConfig({
    testDir: 'tests/e2e',
    outputDir: 'storage/e2e/results',
    timeout: 120_000,
    workers: 1,
    retries: 0,
    reporter: [['list']],
    use: {
        baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:8000',
        trace: 'retain-on-failure',
    },
});
