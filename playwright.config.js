import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser',
    workers: 1,
    use: {
        browserName: 'chromium',
        screenshot: 'only-on-failure',
    },
});
