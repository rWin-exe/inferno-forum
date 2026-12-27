// Shared helpers for the browser suite. Every page a test opens is watched:
// a console error, an uncaught exception, a Content Security Policy or Trusted
// Types violation, or a failed request for the board's own files fails the test.
const fs = require('fs');
const base = require('@playwright/test');

const axeSource = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');

const ADMIN = { login: 'Admin', password: 'Browser-suite-pass-42' };
// Demo members from `bin/inferno demo:seed`.
const MEMBER = { login: 'Ember', password: 'demo-password-1!' };
const MEMBER_TWO = { login: 'Jonas', password: 'demo-password-3!' };

const test = base.test.extend({
  problems: [async ({}, use) => { await use([]); }, { scope: 'test' }],
  page: async ({ page, problems }, use) => {
    watch(page, problems);
    await use(page);
  },
  // Fails the test once it is over if anything went wrong in a watched page.
  guard: [async ({ problems }, use) => {
    await use();
    base.expect(problems, 'console errors, exceptions or policy violations').toEqual([]);
  }, { auto: true }],
});

function watch(page, problems) {
  page.on('pageerror', (error) => problems.push(`exception on ${page.url()}: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') problems.push(`console error on ${page.url()}: ${message.text()}`);
  });
  page.on('response', (response) => {
    const url = new URL(response.url());
    if (url.origin === new URL(page.url() || response.url()).origin && url.pathname.startsWith('/assets/') && response.status() >= 400) {
      problems.push(`${response.status()} for ${url.pathname}`);
    }
  });
  // CSP and Trusted Types violations also reach the console, but not always as errors.
  page.addInitScript(() => {
    document.addEventListener('securitypolicyviolation', (event) => {
      console.error(`policy violation: ${event.violatedDirective} (${event.blockedURI || 'inline'})`);
    });
  });
}

/** Signs in through the form and waits for the page it leads to. */
async function signIn(page, who = ADMIN) {
  await page.goto('/login');
  await page.fill('#login', who.login);
  await page.fill('#password', who.password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.startsWith('/login')),
    page.click('form[action="/login"] button[type=submit].btn--primary'),
  ]);
}

/** Switches the board's language with the footer menu (works for guests and members). */
async function useLanguage(page, code) {
  if ((await page.locator('html').getAttribute('lang')) === code) return;
  await Promise.all([page.waitForURL(() => true, { waitUntil: 'load' }), page.selectOption('#footer-language', code.replace('-', '_'))]);
  await base.expect(page.locator('html')).toHaveAttribute('lang', code);
}

/**
 * WCAG 2.2 A and AA rules of axe-core. Evaluated through the debugging protocol,
 * which neither the CSP nor Trusted Types govern, so the page stays as served.
 * Checked from the top: in a page scrolled down, whatever the fixed header happens
 * to cover halfway would count as too small to tap. And only once the page has been
 * drawn: that is when it learns which tables scroll, and a load event can come first.
 */
async function audit(page, { soft = false } = {}) {
  await page.evaluate(axeSource);
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  await page.evaluate(() => new Promise((drawn) => requestAnimationFrame(() => requestAnimationFrame(drawn))));
  const violations = await page.evaluate(async () => {
    const result = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] } });
    return result.violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(' | ')}${v.nodes.length > 3 ? ` and ${v.nodes.length - 3} more` : ''}`);
  });
  (soft ? base.expect.soft : base.expect)(violations, `axe on ${page.url()}`).toEqual([]);
}

/** Nothing sticks out sideways (WCAG 1.4.10 at 320 px). */
async function expectNoOverflow(page, { soft = false } = {}) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  (soft ? base.expect.soft : base.expect)(overflow, `horizontal overflow on ${page.url()}`).toBeLessThanOrEqual(0);
}

module.exports = { test, expect: base.expect, ADMIN, MEMBER, MEMBER_TWO, signIn, useLanguage, audit, expectNoOverflow };
