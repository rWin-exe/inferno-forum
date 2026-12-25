// Browser suite for Inferno Forum: walkthroughs and an axe audit against a
// throwaway board that board.sh installs afresh for each run.
// Run: cd tests/Browser && npm ci --ignore-scripts && npx playwright test --trace off
const { defineConfig, devices } = require('@playwright/test');

const port = Number(process.env.BOARD_PORT || 8098);

// Tests of the layout alone give the same result in light and dark.
const dark = { colorScheme: 'dark' };
const grepInvert = /@layout/;

module.exports = defineConfig({
  testDir: './specs',
  // One board, one SQLite file: tests run one after another.
  workers: 1,
  fullyParallel: false,
  forbidOnly: Boolean(process.env.CI),
  retries: 0,
  timeout: 60_000,
  reporter: process.env.CI ? [['list'], ['github']] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    trace: 'off',
    reducedMotion: 'reduce',
    serviceWorkers: 'block',
  },
  webServer: {
    command: 'bash board.sh',
    url: `http://127.0.0.1:${port}/`,
    env: { BOARD_PORT: String(port) },
    reuseExistingServer: false,
    timeout: 120_000,
    stdout: 'ignore',
    // The PHP server logs every request to stderr.
    stderr: 'ignore',
  },
  projects: [
    { name: 'desktop-light', use: { viewport: { width: 1280, height: 900 }, colorScheme: 'light' } },
    { name: 'desktop-dark', grepInvert, use: { viewport: { width: 1280, height: 900 }, ...dark } },
    // The narrowest width WCAG reflow asks for (1.4.10), in both schemes.
    { name: 'phone-light', use: { ...devices['Pixel 7'], viewport: { width: 320, height: 720 }, colorScheme: 'light' } },
    { name: 'phone-dark', grepInvert, use: { ...devices['Pixel 7'], viewport: { width: 320, height: 720 }, ...dark } },
  ],
});
