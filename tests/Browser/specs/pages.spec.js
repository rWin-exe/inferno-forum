// Every page a visitor, a member or an administrator reaches from the menus,
// in English and German: it loads, passes the WCAG 2.2 AA rules of axe, has
// no horizontal overflow and logs no errors. Each project (desktop and phone,
// light and dark) runs the whole sweep. Two made-up languages (PseudoLocale) check
// the layout once more: with words a third longer, and from right to left.
const { test, expect, ADMIN, MEMBER, signIn, useLanguage, audit, expectNoOverflow } = require('../support');

const GUEST_PAGES = [
  '/', '/forums/5/general-discussion', '/threads/1', '/threads/2', '/whats-new', '/whats-new?tab=posts',
  '/whats-new?tab=unanswered', '/whats-new?tab=popular', '/whats-new/best?period=ever', '/members', '/members?q=em', '/members/2', '/staff',
  '/online', '/tags', '/trophies', '/search?q=community', '/help/formatting', '/help/api', '/pages/about', '/contact',
  '/login', '/register', '/password/forgot', '/groups', '/groups/5/photographers', '/groups/6/beta-testers', '/forums/5/post-thread',
  '/forums/10/feedback-ideas?status=all', '/threads/19', '/forums/11/community-magazine', '/threads/27',
  '/forums/12/marketplace', '/forums/12/marketplace?f1_from=50&f1_to=130', '/threads/32',
  '/embed/comments?url=https://blog.example/walnut-desk-organiser', '/embed/comments?url=https://blog.example/another-page', '/comments?url=https://blog.example/another-page',
];

const MEMBER_PAGES = [
  '/', '/threads/1', '/whats-new?tab=unread', '/whats-new?tab=following', '/whats-new/catch-up', '/whats-new/best',
  '/forums/5/post-thread', '/conversations', '/conversations/add', '/conversations/folders', '/alerts', '/members/2',
  '/account', '/account/preferences', '/account/security', '/account/two-factor',
  '/account/privacy', '/account/bookmarks', '/account/watched', '/account/following',
  '/account/ignored', '/contact', '/account/attachments', '/account/api-keys', '/account/warnings',
  '/groups', '/groups/5/photographers', '/groups/6/beta-testers', '/account/invitations', '/account/invitations/1/qr', '/early-posts',
  '/forums/10/feedback-ideas', '/forums/10/post-thread', '/threads/24', '/forums/11/post-thread', '/threads/26',
  '/forums/12/post-thread', '/forums/12/marketplace?f1_from=5000',
];

const ADMIN_PAGES = [
  '/admin', '/admin/settings', '/admin/maintenance', '/admin/appearance', '/admin/reactions', '/admin/emoji', '/admin/emoji/1/edit', '/admin/warnings',
  '/admin/notices', '/admin/legal', '/admin/search?q=general', '/admin/pages', '/admin/pages/create', '/admin/pages/1/edit', '/admin/pages/1/history?locale=en', '/admin/phrases', '/admin/phrases?q=forum&filter=changed', '/admin/phrases/edit?locale=en&key=common.whats_new', '/admin/translations', '/admin/translations?kind=group&locale=de&filter=missing', '/admin/nodes', '/admin/nodes/create', '/admin/nodes/5/permissions?group=2',
  '/admin/prefixes', '/admin/tags', '/admin/macros', '/admin/macros/create', '/admin/batch/threads', '/admin/batch/threads?preview=1&node_ids%5B%5D=5',
  '/admin/batch/members', '/admin/batch/members?preview=1&max_messages=5', '/admin/batch/members?preview=1&email_domain=not%20a%20domain', '/admin/groups', '/admin/groups/create', '/admin/groups/6/edit', '/admin/groups/2/permissions', '/admin/permissions/explain?who=member&member=Jonas&node=5&permission=forum.post_reply', '/admin/permissions/explain?who=group&group=2&node=5', '/admin/promotions',
  '/admin/members', '/admin/members/2', '/admin/trophies', '/admin/trophies/create', '/admin/profile-fields', '/admin/webhooks',
  '/admin/api-keys', '/admin/sign-in', '/admin/sign-in/new/oidc', '/admin/sign-in/new/github', '/admin/sign-in/new/discord', '/admin/websites', '/admin/websites/new', '/admin/websites/1', '/admin/extensions', '/admin/tools', '/admin/statistics', '/admin/statistics?range=12m', '/admin/menus', '/admin/menus/create/main', '/admin/menus/2/edit', '/admin/blocks', '/admin/blocks/create/text', '/admin/blocks/4/edit', '/admin/log', '/admin/mail', '/admin/system',
  '/mod', '/mod/approvals', '/mod/approvals?filter=reported', '/mod/reports', '/mod/contact', '/mod/contact/1', '/mod/registrations', '/mod/registration-blocks', '/mod/log',
  '/mod/saved-replies', '/featured', '/forums', '/groups', '/groups/6/beta-testers',
  '/admin/invitations', '/admin/invitations?show=members', '/admin/invitations/2/qr',
  '/admin/nodes/10/edit', '/threads/24/suggestion', '/threads/24/type', '/forums/11/community-magazine', '/threads/27/article',
  '/admin/thread-fields', '/admin/thread-fields/create', '/admin/thread-fields/1/edit', '/admin/thread-fields/2/edit', '/threads/32/fields',
];

async function sweep(page, paths, isPhone, { layoutOnly = false } = {}) {
  // A list that grows gets more time, while a single page that hangs still fails on its own.
  test.setTimeout(test.info().timeout + paths.length * 2_000);
  for (const path of paths) {
    await test.step(path, async () => {
      // Soft checks: one run lists every page with a problem, not only the first.
      const response = await page.goto(path, { timeout: 15_000 });
      expect.soft(response?.status(), `status of ${path}`).toBeLessThan(400);
      if (!layoutOnly) await audit(page, { soft: true });
      if (isPhone || layoutOnly) await expectNoOverflow(page, { soft: true });
    });
  }
}

// The confirmation page appears when a session did not start with signing in: here, one
// resumed from the "remember me" cookie alone.
test('confirmation page before account security', async ({ page, context }, testInfo) => {
  await page.goto('/login');
  await page.fill('#login', MEMBER.login);
  await page.fill('#password', MEMBER.password);
  await page.check('input[name="remember"]');
  await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('form[action="/login"] button[type=submit].btn--primary')]);
  const kept = (await context.cookies()).filter((cookie) => cookie.name.includes('remember'));
  expect(kept.length, 'remember-me cookie').toBe(1);
  await context.clearCookies();
  await context.addCookies(kept);

  await page.goto('/account/security');
  await expect(page).toHaveURL(/\/confirm\?return=%2Faccount%2Fsecurity$/);
  await audit(page);
  if (testInfo.project.name.startsWith('phone')) await expectNoOverflow(page);
  await page.fill('#confirm-password', MEMBER.password);
  await Promise.all([page.waitForURL(/\/account\/security$/), page.click('form[action="/confirm"] button[type=submit]')]);
  await expect(page.locator('h1')).toBeVisible();
});

test('a table that becomes too wide later can be scrolled with the keyboard', { tag: '@layout' }, async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await signIn(page, ADMIN);
  await page.goto('/admin/groups');
  const box = page.locator('.table-scroll').first();
  await expect(box.locator('tbody tr').first()).toBeVisible();
  await expect(box).not.toHaveAttribute('tabindex');

  // As when a time in it is written anew, only by more. The box keeps its size.
  await box.locator('table').evaluate((table) => { table.style.minWidth = '2000px'; });
  await expect(box).toHaveAttribute('tabindex', '0');
  await audit(page);

  await box.locator('table').evaluate((table) => { table.style.minWidth = ''; });
  await expect(box).not.toHaveAttribute('tabindex');
});

for (const language of ['en', 'de']) {
  test.describe(`pages in ${language}`, () => {
    test('guest pages', async ({ page }, testInfo) => {
      await page.goto('/');
      await useLanguage(page, language);
      await sweep(page, GUEST_PAGES, testInfo.project.name.startsWith('phone'));
    });

    test('member pages', async ({ page }, testInfo) => {
      await signIn(page, MEMBER);
      await useLanguage(page, language);
      await sweep(page, MEMBER_PAGES, testInfo.project.name.startsWith('phone'));
    });

    test('administrator and moderator pages', async ({ page }, testInfo) => {
      await signIn(page, ADMIN);
      await useLanguage(page, language);
      await sweep(page, ADMIN_PAGES, testInfo.project.name.startsWith('phone'));
    });
  });
}

for (const [language, direction] of [['en-XA', 'ltr'], ['ar-XB', 'rtl']]) {
  test(`every page has room and runs the right way in ${language}`, { tag: '@layout' }, async ({ page }) => {
    await page.goto('/');
    await useLanguage(page, language);
    await expect(page.locator('html')).toHaveAttribute('dir', direction);
    // The menu button stands where lines begin.
    const button = await page.locator('.app-header button').first().boundingBox({ timeout: 5_000 });
    const width = page.viewportSize().width;
    expect(direction === 'rtl' ? button.x > width / 2 : button.x < width / 2, 'the menu button is on the side where lines begin').toBe(true);
    await sweep(page, GUEST_PAGES, false, { layoutOnly: true });
    await signIn(page, ADMIN);
    await useLanguage(page, language);
    // The first invitation is another member's, and so is its page to print.
    await sweep(page, [...MEMBER_PAGES.filter((path) => path !== '/account/invitations/1/qr'), ...ADMIN_PAGES], false, { layoutOnly: true });
    await audit(page);
    await useLanguage(page, 'en');
  });
}
