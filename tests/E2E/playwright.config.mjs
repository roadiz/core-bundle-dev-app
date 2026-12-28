import { defineConfig } from '@playwright/test'

// BASE_URL: application already served (local Docker stack). Otherwise (CI), serve.sh is started here.
const baseURL = process.env.BASE_URL ?? 'http://127.0.0.1:8090'

export default defineConfig({
    // One database and one PHP server: scenarios run one after the other.
    workers: 1,
    forbidOnly: !!process.env.CI,
    timeout: 60_000,
    expect: { timeout: 10_000 },
    reporter: 'list',
    use: {
        baseURL,
        // The CI job installs Chromium, a workstation uses its own Chrome.
        channel: process.env.CI ? undefined : 'chrome',
        locale: 'en-US',
        viewport: { width: 1400, height: 1000 },
        actionTimeout: 15_000,
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
        launchOptions: {
            // No request leaves the tested site (map tiles, avatars…).
            args: [`--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE ${new URL(baseURL).hostname}`],
        },
    },
    webServer: process.env.BASE_URL
        ? undefined
        : { command: './serve.sh', url: `${baseURL}/rz-admin/login`, timeout: 300_000, stdout: 'pipe' },
})
