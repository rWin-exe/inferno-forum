// The everyday walkthroughs, with JavaScript and without it: every action also
// works as a plain form, so a board stays usable when scripts fail to load.
const { test, expect, ADMIN, MEMBER, MEMBER_TWO, signIn, useLanguage, audit, expectNoOverflow } = require('../support');

const unique = (testInfo, label) => `${label} ${testInfo.project.name} ${Date.now().toString(36)}`;

async function startThread(page, title, message, forum = 5) {
  await page.goto(`/forums/${forum}/post-thread`);
  await page.fill('#title', title);
  await page.fill('textarea[name="message"]', message);
  await Promise.all([page.waitForURL(/\/threads\/\d+/), page.click('[data-publish-button]')]);
  await expect(page.locator('h1')).toContainText(title);
}

test.describe('with JavaScript', () => {
  test('an administrator arranges the main menu and the blocks', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const phone = testInfo.project.name.startsWith('phone');
    const links = async () => {
      await page.goto('/');
      return (await page.locator(`${phone ? '.drawer__nav' : '.primary-nav'} a`).allTextContents()).map((text) => text.trim());
    };
    const before = await links();
    const title = unique(testInfo, 'Shop');
    await page.goto('/admin/menus/create/main');
    await page.fill('#url', 'https://shop.example.org/');
    await page.fill('#title', title);
    await Promise.all([page.waitForURL(/\/admin\/menus$/), page.click('main form.card button[type=submit]')]);
    await page.getByRole('button', { name: `Move ${title} up` }).click();
    await page.waitForURL(/#menu-main$/);
    expect(await links()).toEqual([...before.slice(0, -1), title, before.at(-1)]);

    await page.goto('/admin/blocks/create/text');
    await page.selectOption('#place', 'index_top');
    await page.fill('textarea[name="message"]', 'Opening hours: **always**.');
    await Promise.all([page.waitForURL(/\/admin\/blocks$/), page.click('main form.card > .form-actions button[type=submit]')]);
    await page.goto('/');
    await expect(page.locator('.widget strong', { hasText: 'always' })).toBeVisible();
    await audit(page);
    await expectNoOverflow(page);

    // As it was, for the other walkthroughs.
    page.on('dialog', (dialog) => dialog.accept());
    await page.goto('/admin/blocks');
    await page.getByRole('button', { name: 'Remove Own text' }).click();
    await expect(page.getByRole('button', { name: 'Remove Own text' })).toHaveCount(0);
    await page.goto('/admin/menus');
    await page.getByRole('button', { name: `Remove ${title}` }).click();
    await expect(page.getByRole('button', { name: `Remove ${title}` })).toHaveCount(0);
    expect(await links()).toEqual(before);
  });

  test('a chart says what its columns stand for', async ({ page }) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    await page.goto('/admin/statistics');
    const column = page.locator('[data-chart]').nth(2).locator('[data-chart-name]').last();
    const { chartName, chartValue } = await column.evaluate((element) => ({ ...element.dataset }));
    await column.scrollIntoViewIfNeeded();
    await column.hover();
    const tip = page.locator('.chart-tip');
    await expect(tip).toBeVisible();
    await expect(tip).toHaveText(`${chartValue}${chartName}`);
    await expectNoOverflow(page);
    await page.locator('h1').hover();
    await expect(tip).toBeHidden();
    // The same numbers as a table.
    await page.locator('.chart-table summary').click();
    await expect(page.locator('.chart-table tbody tr').first()).toContainText(chartName);
    await expect(page.locator('.chart-table tbody tr').first()).toContainText(chartValue);
  });

  test('a member starts a thread, replies, edits, reacts and finds it', async ({ page }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Seed library');
    await startThread(page, title, 'Who would like to swap tomato seeds?');

    // Quick reply: appears without leaving the page, and focus moves to it.
    await page.fill('[data-quick-reply] textarea', 'I have three kinds of basil as well.');
    await page.click('[data-quick-reply] [type=submit]');
    const reply = page.locator('[data-post-list] > article.post').last();
    await expect(reply).toContainText('three kinds of basil');
    await expect(reply).toBeFocused();

    // Inline edit, saved in place.
    await reply.locator('[data-inline-edit]').click();
    await reply.locator('[data-edit-form] textarea').fill('I have four kinds of basil as well.');
    await reply.locator('[data-edit-form] [type=submit]').click();
    const edited = page.locator('[data-post-list] > article.post').last();
    await expect(edited).toContainText('four kinds of basil');
    await expect(edited.locator('[data-inline-edit]')).toBeFocused();

    // Watching toggles in place.
    const watch = page.locator('[data-watch-form] button');
    const before = await watch.getAttribute('aria-pressed');
    await watch.click();
    await expect(watch).toHaveAttribute('aria-pressed', before === 'true' ? 'false' : 'true');
    await audit(page);

    // Another member reacts to the opening post.
    const other = await page.context().browser().newContext({ viewport: page.viewportSize(), colorScheme: testInfo.project.use.colorScheme });
    const second = await other.newPage();
    await signIn(second, MEMBER_TWO);
    await useLanguage(second, 'en');
    await second.goto(page.url().replace(/#.*$/, ''));
    const opening = second.locator('[data-post-list] > article.post').first();
    await opening.locator('[data-react-trigger]').click();
    await opening.locator('.reaction-picker button[aria-pressed="false"]').first().click();
    await expect(opening.locator('[data-react-trigger]')).toHaveClass(/is-active/);
    // The line below the post names who reacted, to each reader in their own way.
    await expect(opening.locator('.reaction-summary__names')).toHaveText('Reactions: You');
    await other.close();
    await page.reload();
    await expect(page.locator('[data-post-list] > article.post').first().locator('.reaction-summary__names')).toHaveText(`Reactions: ${MEMBER_TWO.login}`);

    // Search finds the thread.
    await page.goto(`/search?q=${encodeURIComponent('tomato seeds')}`);
    await expect(page.locator('.result__title').filter({ hasText: title })).toHaveCount(1);
  });

  test('a member starts a conversation', async ({ page }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Plans');
    await page.goto('/conversations/add');
    await page.fill('#recipients', MEMBER_TWO.login);
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', 'Shall we meet at the garden on Saturday?');
    await Promise.all([page.waitForURL(/\/conversations\/\d+/), page.click('form [type=submit].btn--primary')]);
    await expect(page.locator('h1')).toContainText(title);
    await audit(page);
  });

  test('a member sorts conversations into folders', async ({ page }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'For a folder');
    const folder = unique(testInfo, 'Trips').slice(0, 50);
    await page.goto('/conversations/add');
    await page.fill('#recipients', MEMBER_TWO.login);
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', 'Sorted away soon.');
    await Promise.all([page.waitForURL(/\/conversations\/\d+/), page.click('form [type=submit].btn--primary')]);
    // Into a new folder from the conversation itself.
    await page.getByRole('button', { name: 'Conversation actions' }).click();
    await page.getByRole('button', { name: 'Move to a folder' }).click();
    await page.locator('#folder-dialog').getByLabel('New folder', { exact: true }).check();
    // Without a name it is refused, and the dialog says why.
    await page.locator('#folder-dialog').getByRole('button', { name: 'Move' }).click();
    await expect(page.locator('#folder-dialog .field__error')).toHaveText('This field is required.');
    await expect(page.locator('#folder-title')).toBeFocused();
    await page.fill('#folder-title', folder);
    await audit(page);
    await page.locator('#folder-dialog').getByRole('button', { name: 'Move' }).click();
    await expect(page.locator('.breadcrumbs')).toContainText(folder);
    await page.goto('/conversations');
    await expect(page.locator('.thread-row', { hasText: title })).toHaveCount(0);

    // Back into the inbox from the list.
    await page.getByRole('link', { name: folder }).click();
    await page.getByLabel(`Select “${title}”`).check();
    await expect(page.locator('#bulk-conversations')).toBeVisible();
    await expectNoOverflow(page);
    await audit(page);
    await page.selectOption('#bulk-folder', '0');
    await page.locator('#bulk-conversations').getByRole('button', { name: 'Move' }).click();
    await expect(page.locator('.empty')).toContainText('Nothing here');
    page.on('dialog', (dialog) => dialog.accept());
    await page.goto('/conversations/folders');
    await page.getByRole('button', { name: `Delete the folder ${folder}` }).click();
    await expect(page.getByRole('button', { name: `Delete the folder ${folder}` })).toHaveCount(0);
    await page.goto('/conversations');
    await expect(page.locator('.thread-row', { hasText: title })).toHaveCount(1);
  });

  test('messages with their files appear in a conversation that is open', async ({ page, browser }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Beds');
    const messages = '[data-post-list] > article.post';
    const picture = await page.screenshot({ clip: { x: 0, y: 0, width: 320, height: 180 } });
    await page.goto('/conversations/add');
    await page.fill('#recipients', MEMBER_TWO.login);
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', Array.from({ length: 30 }, (_, i) => `Bed ${i + 1}: peas and beans`).join('\n\n') + '\n\n');
    await page.setInputFiles('[data-upload]', { name: 'beds.png', mimeType: 'image/png', buffer: picture });
    await expect(page.locator('[data-attachments] [data-file]')).toHaveCount(1);
    await Promise.all([page.waitForURL(/\/conversations\/\d+/), page.click('form [type=submit].btn--primary')]);

    // The other member reads it, picture included.
    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const other = await context.newPage();
    await signIn(other, MEMBER_TWO);
    await useLanguage(other, 'en');
    await other.goto(page.url());
    await expect(other.locator(messages)).toHaveCount(1);
    await expect(other.locator(`${messages} .message-body img`)).toHaveJSProperty('complete', true);
    await audit(other);
    await expectNoOverflow(other);

    // While they write, what arrives moves up and the reply box stays where it is.
    const box = other.locator('[data-quick-reply]');
    await other.locator('[data-quick-reply] textarea').focus();
    const before = (await box.boundingBox()).y;
    const write = async (text) => {
      await page.locator('[data-quick-reply] textarea').fill(text);
      await page.click('[data-quick-reply] [type=submit]');
      await expect(page.locator(messages).last()).toContainText(text);
    };
    await write('I bring the seeds.');
    await expect(other.locator(messages)).toHaveCount(2, { timeout: 25_000 });
    await expect(other.locator(messages).last()).toContainText('I bring the seeds.');
    await expect(other.locator('[data-live-status]')).toHaveText('1 new message.');
    await expect(other.locator('[data-live-bar]')).toBeHidden();
    expect(Math.abs((await box.boundingBox()).y - before)).toBeLessThan(3);

    // Further up, a button offers it instead.
    await other.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
    await write('And the cake.');
    const show = other.getByRole('button', { name: 'Show 1 new message' });
    await expect(show).toBeVisible({ timeout: 25_000 });
    await expect(other.locator(messages)).toHaveCount(2);
    await audit(other);
    await show.click();
    await expect(other.locator(messages)).toHaveCount(3);
    await expect(other.locator(messages).last()).toBeInViewport();
    await expect(show).toBeHidden();
    await context.close();

    // Whoever sent the picture finds it among their files.
    await page.goto('/account/attachments');
    await expect(page.locator('.file-list__where', { hasText: title })).toContainText('In the conversation');
    await expectNoOverflow(page);
  });

  test('a moderator announces a thread in every forum and ends it', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Board news');
    await startThread(page, title, 'The board moves to a new server on Sunday.');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    await page.goto(`/threads/${thread}/announce`);
    await audit(page);
    await expectNoOverflow(page);
    if (testInfo.project.name === 'phone-dark') await page.screenshot({ path: testInfo.outputPath('announce.png'), fullPage: true });
    await page.check('input[name="scope"][value="all"]');
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click('form [type=submit].btn--primary')]);
    // Listed above the pinned threads of another forum, with a link to its own.
    await page.goto('/forums/6');
    const row = page.locator('.thread-row', { hasText: title });
    await expect(row.locator('.pill--sticky')).toContainText('Announcement');
    await expect(row.locator('.thread-row__forum')).toContainText('General Discussion');
    await audit(page);
    await expectNoOverflow(page);
    if (testInfo.project.name === 'phone-dark') await row.screenshot({ path: testInfo.outputPath('row.png') });
    await page.goto(`/threads/${thread}/announce`);
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click(`form[action="/threads/${thread}/announce/end"] button`)]);
    await page.goto('/forums/6');
    await expect(page.locator('.thread-row', { hasText: title })).toHaveCount(0);
  });

  test('a moderator features a thread and it shows above the forums', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Garden diary');
    await startThread(page, title, 'Tulips, roses and a small apple tree: our garden this spring.');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    await page.goto(`/threads/${thread}/feature`);
    await audit(page);
    await expectNoOverflow(page);
    await page.fill('#excerpt', 'A year in a small garden, told in photos.');
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click('form [type=submit].btn--primary')]);
    await expect(page.locator('h1 .pill--accent')).toContainText('Featured');
    await page.goto('/');
    const card = page.locator('.featured-card', { hasText: title });
    await expect(card).toContainText('A year in a small garden');
    await audit(page);
    await expectNoOverflow(page);
    if (testInfo.project.name === 'phone-dark') await page.locator('.featured-block').screenshot({ path: testInfo.outputPath('featured-block.png') });
    await page.goto('/featured');
    await expect(page.locator('.featured-card', { hasText: title })).toHaveCount(1);
    await audit(page);
    await expectNoOverflow(page);
    await page.goto(`/threads/${thread}/feature`);
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click(`form[action="/threads/${thread}/feature/remove"] button`)]);
    await page.goto('/featured');
    await expect(page.locator('.featured-card', { hasText: title })).toHaveCount(0);
  });

  test('a moderator sinks a thread and a reply does not bring it back up', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const first = unique(testInfo, 'Sinking');
    await startThread(page, first, 'This one has run its course.');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    const second = unique(testInfo, 'Rising');
    await startThread(page, second, 'This one is news.');

    await page.goto(`/threads/${thread}`);
    await page.locator('[popovertarget="thread-tools"]').click();
    await page.locator('#thread-tools button', { hasText: 'Sink thread' }).click();
    await expect(page.locator('h1 .pill', { hasText: 'Sunk' })).toBeVisible();
    await expect(page.locator('.quick-reply__note')).toContainText('no longer bring it back to the top');
    await audit(page);
    await expectNoOverflow(page);

    await page.fill('#reply-editor', 'One more word on this.');
    await page.locator('[data-quick-reply] [type=submit]').click();
    await expect(page.locator('.post__body', { hasText: 'One more word on this.' })).toBeVisible();
    // The newer thread stays above it, although nobody replied there.
    await page.goto('/forums/5/general-discussion');
    const titles = await page.locator('.thread-row__title').allInnerTexts();
    const place = (title) => titles.findIndex((text) => text.includes(title));
    expect(place(second)).toBeGreaterThanOrEqual(0);
    expect(place(first)).toBeGreaterThan(place(second));
    await audit(page);
    await expectNoOverflow(page);
  });

  test('a moderator inserts a saved reply and runs a macro', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const tag = unique(testInfo, 'Flow');
    // A saved reply of their own, and a macro that pins and locks.
    await page.goto('/mod/saved-replies');
    await page.fill('#title', `${tag} reply`);
    await page.fill('#message', 'Hello {member}, thanks for “{thread}”.');
    await Promise.all([page.waitForURL(/\/mod\/saved-replies$/), page.click('#saved-reply-form [type=submit]')]);
    await audit(page);
    await page.goto('/admin/macros/create');
    await page.fill('#title', `${tag} macro`);
    await page.selectOption('#sticky', '1');
    await page.selectOption('#locked', '1');
    await Promise.all([page.waitForURL(/\/admin\/macros$/), page.click('form [type=submit].btn--primary')]);

    const title = `${tag} thread`;
    await startThread(page, title, 'Something to moderate.');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    // The saved reply goes in where the cursor is, with the thread's details filled in.
    await page.locator('[data-saved-replies] > summary').click();
    await page.locator('[data-saved-reply]', { hasText: `${tag} reply` }).click();
    await expect(page.locator('#reply-editor')).toHaveValue(`Hello Admin, thanks for “${title}”.`);
    await audit(page);
    await page.locator('#reply-editor').fill('');
    await page.goto(`/threads/${thread}/macros`);
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([
      page.waitForURL(new RegExp(`/threads/${thread}/`)),
      page.locator('.macro-card', { hasText: `${tag} macro` }).locator('button').click(),
    ]);
    await expect(page.locator('h1')).toContainText(title);
    await expect(page.locator('h1 .pill--sticky')).toBeVisible();
    await expect(page.locator('h1 .pill--locked')).toBeVisible();
  });

  test('a reply waits for approval, and a moderator approves one and rejects another', async ({ page, browser }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    await page.goto('/admin/settings?group=posting');
    await page.fill('#setting-filtered_words', 'marmalade');
    await page.fill('#setting-flood_seconds', '0');
    await Promise.all([page.waitForURL(/\/admin\/settings/), page.click('form [type=submit].btn--primary')]);
    const title = unique(testInfo, 'Breakfast');
    await startThread(page, title, 'What goes on your bread?');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];

    // The member sees that it waits, at once and when coming back.
    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const member = await context.newPage();
    await signIn(member, MEMBER_TWO);
    await useLanguage(member, 'en');
    const good = unique(testInfo, 'Home-made marmalade');
    const bad = unique(testInfo, 'Cheap marmalade');
    await member.goto(`/threads/${thread}`);
    for (const text of [good, bad]) {
      await member.fill('#reply-editor', text);
      await member.locator('[data-quick-reply] [type=submit]').click();
      await expect(member.locator('.post.is-moderated', { hasText: text })).toContainText('awaiting moderator approval');
    }
    await member.goto(`/threads/${thread}`);
    await expect(member.locator('.post.is-moderated')).toHaveCount(2);
    await audit(member);

    // The queue says why it waits; rejecting asks for a reason and can tell the author.
    await page.goto('/mod/approvals?filter=replies');
    const entry = page.locator('[data-approval]', { hasText: bad });
    await expect(entry.locator('[data-hold-reason]')).toContainText('Contains the filtered word “marmalade”.');
    await entry.locator('.decision__reject > summary').click();
    await audit(page);
    await expectNoOverflow(page);
    await entry.locator('input[name="reason"]').fill('No advertising, please.');
    await Promise.all([page.waitForNavigation(), entry.locator('.decision__reject button').click()]);
    await expect(page).toHaveURL(/\/mod\/approvals\?filter=replies$/);
    await expect(page.locator('[data-approval]', { hasText: bad })).toHaveCount(0);
    // Several at once: the bar rejects after one more question, and approves at once.
    await page.locator('[data-approval]', { hasText: good }).locator('.post__select').check();
    await page.selectOption('.bulk-bar select[name="action"]', 'reject');
    await Promise.all([page.waitForURL(/\/mod\/approvals\/reject/), page.click('.bulk-bar [type=submit]')]);
    await expect(page.locator('h1')).toHaveText('Reject 1 entry');
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(/\/mod\/approvals\?filter=replies$/), page.click('.form-actions a')]);
    await Promise.all([page.waitForNavigation(), page.locator('[data-approval]', { hasText: good }).locator('.decision .btn--primary').click()]);
    await expect(page.locator('[data-approval]', { hasText: good })).toHaveCount(0);

    await member.goto('/alerts');
    await expect(member.locator('main')).toContainText('was not approved. Reason: No advertising, please.');
    await member.goto(`/threads/${thread}`);
    await expect(member.locator('.post', { hasText: good })).toHaveCount(1);
    await expect(member.locator('.post.is-moderated')).toHaveCount(0);
    await context.close();
  });

  test('a member asks to join a group, its leader lets them in, and an invitation is accepted', async ({ page, browser }, testInfo) => {
    // An administrator makes the group and names its leader.
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Bakers');
    await page.goto('/admin/groups/create');
    await page.fill('#title', title);
    await page.check('input[name="access"][value="request"]');
    await page.fill('#description', 'For everyone who bakes **bread**.');
    await Promise.all([page.waitForURL(/\/admin\/groups\/\d+\/permissions/), page.click('form [type=submit].btn--primary')]);
    const group = page.url().match(/\/groups\/(\d+)/)[1];
    await page.goto(`/admin/groups/${group}/edit`);
    await page.fill('#leader', MEMBER.login);
    await Promise.all([page.waitForNavigation(), page.locator('#leaders form', { has: page.locator('#leader') }).locator('[type=submit]').click()]);
    await expect(page.locator('#leaders [data-leader]')).toContainText(MEMBER.login);

    // A member asks, with a note.
    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const member = await context.newPage();
    await signIn(member, MEMBER_TWO);
    await useLanguage(member, 'en');
    await member.goto('/groups');
    const card = member.locator('.group-card', { hasText: title });
    await expect(card).toContainText('For everyone who bakes bread.');
    await Promise.all([member.waitForURL(new RegExp(`/groups/${group}/`)), card.locator('.group-card__actions a').click()]);
    await member.fill('#request-note', 'My sourdough is five years old.');
    await Promise.all([member.waitForNavigation(), member.locator('#joining [type=submit]').click()]);
    await expect(member.locator('#joining')).toContainText('You have asked to join.');
    await audit(member);

    // The leader learns of it, lets the member in, and the member learns of that.
    const leaderContext = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const leader = await leaderContext.newPage();
    await signIn(leader, MEMBER);
    await useLanguage(leader, 'en');
    await leader.goto('/alerts');
    await Promise.all([leader.waitForURL(new RegExp(`/groups/${group}/`)), leader.locator('main a', { hasText: title }).first().click()]);
    const request = leader.locator('#requests [data-request]', { hasText: MEMBER_TWO.login });
    await expect(request).toContainText('My sourdough is five years old.');
    await request.locator('.decision__reject > summary').click();
    await audit(leader);
    await expectNoOverflow(leader);
    if (testInfo.project.name === 'phone-dark') await leader.screenshot({ path: testInfo.outputPath('group-request.png'), fullPage: true });
    await Promise.all([leader.waitForNavigation(), request.locator('form[action$="/accept"] button').click()]);
    await expect(leader.locator('[data-group-members]')).toContainText(MEMBER_TWO.login);
    await expect(leader.locator('#requests [data-request]')).toHaveCount(0);
    await member.goto('/alerts');
    await Promise.all([member.waitForURL(new RegExp(`/groups/${group}/`)), member.locator('main a', { hasText: title }).first().click()]);

    // The member leaves, and comes back on an invitation.
    member.on('dialog', (dialog) => dialog.accept());
    await member.locator('form[action$="/leave"] button').click();
    await expect(member.locator('#request-note')).toBeVisible();
    await leader.goto(`/groups/${group}`);
    await leader.fill('#username', MEMBER_TWO.login);
    await leader.fill('#invite-note', 'Come back, we miss your bread.');
    await Promise.all([leader.waitForNavigation(), leader.locator('#invite [type=submit]').first().click()]);
    await expect(leader.locator('#invite [data-invitation]')).toContainText(MEMBER_TWO.login);
    await member.goto(`/groups/${group}`);
    await expect(member.locator('#joining')).toContainText('Come back, we miss your bread.');
    await audit(member);
    await Promise.all([member.waitForNavigation(), member.locator('#joining form[action$="/join"] button').click()]);
    await expect(member.locator('[data-group-members]')).toContainText(MEMBER_TWO.login);
    await audit(member);
    await expectNoOverflow(member);
    await context.close();
    await leaderContext.close();
  });

  test('someone registers through a link of the board, which an administrator then withdraws', async ({ page, browser }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Open evening');
    await page.goto('/admin/invitations');
    await page.fill('#title', title);
    await page.fill('#note', 'It was good to meet you.');
    await page.selectOption('#group_id', { label: 'Photographers' });
    await Promise.all([page.waitForNavigation(), page.locator('form[aria-labelledby="new-link-title"] [type=submit]').click()]);
    const entry = page.locator('.invitation-list__item', { hasText: title });
    await expect(entry).toContainText('not used yet');
    const link = await entry.locator('code').textContent();
    await audit(page);

    // The link as a code, to print.
    await Promise.all([page.waitForURL(/\/qr$/), entry.getByRole('link', { name: 'QR code' }).click()]);
    await expect(page.locator('.qr-panel svg')).toBeVisible();
    await audit(page);
    await expectNoOverflow(page);

    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const guest = await context.newPage();
    await guest.goto('/');
    await useLanguage(guest, 'en');
    await guest.goto(link);
    await expect(guest).toHaveURL(/\/register$/);
    await expect(guest.locator('[data-invitation]')).toContainText('It was good to meet you.');
    await expect(guest.locator('[data-invitation]')).toContainText('You will be in the group Photographers.');
    await audit(guest);
    await expectNoOverflow(guest);
    const name = `Guest${Date.now().toString(36)}`;
    await guest.fill('#username', name);
    await guest.fill('#email', `${name.toLowerCase()}@example.org`);
    await guest.fill('#password', 'Invited-to-the-board-1');
    await guest.fill('#password_confirmation', 'Invited-to-the-board-1');
    // A form that comes back within three seconds counts as filled in by a program.
    await guest.waitForTimeout(3500);
    await Promise.all([guest.waitForURL((url) => url.pathname === '/'), guest.click('form[action="/register"] [type=submit]')]);
    await guest.goto('/groups/5/photographers');
    await expect(guest.locator('[data-group-members]')).toContainText(name);

    page.on('dialog', (dialog) => dialog.accept());
    await page.goto('/admin/invitations');
    await expect(entry).toContainText('used once');
    await expect(entry.locator('[data-joined]')).toContainText(name);
    await entry.locator('form[action$="/revoke"] button').click();
    await expect(entry).toHaveAttribute('data-invitation-state', 'revoked');

    const late = await (await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL })).newPage();
    await late.goto(link);
    await expect(late.locator('[data-invitation-lapsed]')).toBeVisible();
    await audit(late);
    await late.context().close();
    await context.close();
  });

  test('a guest writes first: posted after signing up, or returned with the reason', async ({ page, browser }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Write first');
    await startThread(page, title, 'What do you think?');
    const thread = new URL(page.url()).pathname;

    const visitor = async () => {
      const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
      const guest = await context.newPage();
      guest.on('console', (message) => { if (message.type() === 'error') throw new Error(`console error on ${guest.url()}: ${message.text()}`); });
      await guest.goto('/');
      await useLanguage(guest, 'en');
      await guest.goto(thread);
      return guest;
    };

    // Written, looked at and sent off with the keyboard: signing up comes next, and the text is still there.
    const newcomer = await visitor();
    const box = newcomer.locator('[data-early-reply]');
    await box.locator('textarea[name="message"]').fill('I think it is a **good** idea.');
    await box.locator('[data-tab="preview"]').click();
    await expect(box.locator('.editor__preview strong')).toHaveText('good');
    await box.locator('[data-tab="write"]').click();
    await audit(newcomer);
    await expectNoOverflow(newcomer);
    await box.locator('textarea[name="message"]').focus();
    await Promise.all([newcomer.waitForURL(/\/register$/), newcomer.keyboard.press('Control+Enter')]);
    await expect(newcomer.locator('[data-early-kept]')).toContainText('I think it is a good idea.');
    await audit(newcomer);
    await expectNoOverflow(newcomer);

    // Elsewhere on the board a line reminds them of it.
    await newcomer.goto('/members');
    await expect(newcomer.locator('[data-early-waiting]')).toContainText('has not been posted yet');
    await audit(newcomer);
    await Promise.all([newcomer.waitForURL(/\/register/), newcomer.locator('[data-early-waiting] a[href^="/register"]').click()]);
    const name = `Early${Date.now().toString(36)}`;
    await newcomer.fill('#username', name);
    await newcomer.fill('#email', `${name.toLowerCase()}@example.org`);
    await newcomer.fill('#password', 'Wrote-before-joining-1');
    await newcomer.fill('#password_confirmation', 'Wrote-before-joining-1');
    // A form that comes back within three seconds counts as filled in by a program.
    await newcomer.waitForTimeout(3500);
    await Promise.all([newcomer.waitForURL((url) => url.pathname.startsWith(thread)), newcomer.click('form[action="/register"] [type=submit]')]);
    const posted = newcomer.locator('article.post').last();
    await expect(posted).toContainText('I think it is a good idea.');
    await expect(posted).toContainText(name);
    await newcomer.context().close();

    // Someone with an account is too late: the thread was locked meanwhile.
    const late = await visitor();
    await late.locator('[data-early-reply] textarea[name="message"]').fill('My answer, a little late.');
    await Promise.all([late.waitForURL(/\/login$/), late.locator('[data-early-reply] button[value="login"]').click()]);
    await page.goto(thread);
    await page.locator('button[popovertarget="thread-tools"]').click();
    await Promise.all([page.waitForNavigation(), page.locator('#thread-tools form:has(input[value="lock"]) button').click()]);
    await late.fill('#login', MEMBER_TWO.login);
    await late.fill('#password', MEMBER_TWO.password);
    await Promise.all([late.waitForURL(/\/early-posts$/), late.click('form[action="/login"] button[type=submit].btn--primary')]);
    const returned = late.locator('[data-early-post]', { hasText: title });
    await expect(returned.locator('[data-early-failed]')).toBeVisible();
    await expect(returned).toContainText('My answer, a little late.');
    await expect(returned.locator('[data-copy]')).toBeVisible();
    await audit(late);
    await expectNoOverflow(late);
    late.on('dialog', (dialog) => dialog.accept());
    await Promise.all([late.waitForNavigation(), returned.locator('form[action$="/delete"] button').click()]);
    await expect(late.locator('[data-early-post]', { hasText: title })).toHaveCount(0);
    await late.context().close();
  });

  test('members vote for a suggestion and hear what becomes of it', async ({ page, browser }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'A map of all gardens');
    await startThread(page, title, 'So that neighbours find each other.', 10);
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    // Nobody votes for their own.
    await expect(page.locator('.suggestion-box')).toContainText('Open');
    await expect(page.locator('.suggestion-box [data-vote-form]')).toHaveCount(0);

    // A vote in the list stays there, and can be taken back.
    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL });
    const member = await context.newPage();
    await signIn(member, MEMBER_TWO);
    await useLanguage(member, 'en');
    await member.goto('/forums/10/feedback-ideas');
    const row = member.locator('.thread-row', { hasText: title });
    const vote = row.locator('[data-vote-form] button');
    await expect(vote).toHaveAttribute('aria-pressed', 'false');
    await vote.click();
    await expect(vote).toHaveAttribute('aria-pressed', 'true');
    await expect(row.locator('[data-vote-count]')).toHaveText('1');
    await vote.click();
    await expect(vote).toHaveAttribute('aria-pressed', 'false');
    await expect(row.locator('[data-vote-count]')).toHaveText('0');

    // The same button in the thread; the vote is still there after coming back.
    await member.goto(`/threads/${thread}`);
    const box = member.locator('.suggestion-box [data-vote-form] button');
    await box.click();
    await expect(box).toHaveAttribute('aria-pressed', 'true');
    await member.goto('/forums/10/feedback-ideas?status=mine');
    await expect(member.locator('.thread-row', { hasText: title }).locator('[data-vote-form] button')).toHaveAttribute('aria-pressed', 'true');

    // The team answers, and whoever voted hears about it.
    await page.goto(`/threads/${thread}/suggestion`);
    await page.check('input[name="status"][value="planned"]');
    await page.fill('#note', 'We start in **spring**.');
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click('form [type=submit].btn--primary')]);
    await expect(page.locator('.suggestion-box')).toContainText('Planned');
    await expect(page.locator('.suggestion-box strong', { hasText: 'spring' })).toBeVisible();
    await expect(async () => {
      await member.goto('/alerts');
      await expect(member.locator('main')).toContainText(`The suggestion “${title}” is planned.`, { timeout: 1_000 });
    }).toPass({ timeout: 15_000 });

    // Done: it leaves the list of what is open to votes, and the vote stays counted.
    await page.goto(`/threads/${thread}/suggestion`);
    await page.check('input[name="status"][value="done"]');
    await page.fill('#note', '');
    await Promise.all([page.waitForURL(new RegExp(`/threads/${thread}/`)), page.click('form [type=submit].btn--primary')]);
    await member.goto('/forums/10/feedback-ideas');
    await expect(member.locator('.thread-row', { hasText: title })).toHaveCount(0);
    await member.goto('/forums/10/feedback-ideas?status=done');
    const done = member.locator('.thread-row', { hasText: title });
    await expect(done.locator('.vote__count')).toHaveText('1');
    await expect(done.locator('[data-vote-form]')).toHaveCount(0);
    await audit(member);
    await expectNoOverflow(member);
    await context.close();
  });

  test('files wait with the draft, a message waits for them, and editing takes them out', async ({ page }, testInfo) => {
    await signIn(page, MEMBER_TWO);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Garden');
    const chips = page.locator('[data-attachments] [data-file]');
    await page.goto('/forums/5/post-thread');
    await page.fill('#title', title);
    const picture = await page.screenshot({ clip: { x: 0, y: 0, width: 320, height: 180 } });
    const saved = page.waitForResponse((response) => response.url().endsWith('/api/drafts') && (response.request().postData() ?? '').includes('[attach='));
    await page.setInputFiles('[data-upload]', { name: 'beds.png', mimeType: 'image/png', buffer: picture });
    await expect(chips).toHaveCount(1);
    await saved;

    // The draft comes back with its file, which can go again.
    await page.reload();
    await expect(page.locator('#title')).toHaveValue(title);
    await expect(chips).toHaveText(/beds\.png/);
    await audit(page);
    await expectNoOverflow(page);
    await page.setInputFiles('[data-upload]', { name: 'mistake.txt', mimeType: 'text/plain', buffer: Buffer.from('Not this one') });
    await expect(chips).toHaveCount(2);
    await page.getByRole('button', { name: 'Remove mistake.txt' }).click();
    await expect(chips).toHaveCount(1);

    // Sent while a file is still on its way, the thread waits for it.
    await page.route('**/attachments/upload', async (route) => {
      await new Promise((resolve) => { setTimeout(resolve, 1200); });
      await route.continue();
    });
    await page.setInputFiles('[data-upload]', { name: 'seeds.txt', mimeType: 'text/plain', buffer: Buffer.from('Peas and beans') });
    await page.click('[data-publish-button]');
    await expect(page.locator('[data-editor-status]')).toHaveText('This is sent as soon as the upload is done …');
    await page.waitForURL(/\/threads\/\d+/);
    const post = page.locator('[data-post-list] > article.post').first();
    await expect(post.locator('.message-body img')).toHaveCount(1);
    await expect(post).toContainText('seeds.txt');

    // While editing, a ticked file goes with the change, also from the text and the preview shows the others.
    await post.locator('[data-inline-edit]').click();
    await expect(post.locator('[data-file]')).toHaveCount(2);
    await post.getByRole('tab', { name: 'Preview' }).click();
    await expect(post.locator('[data-preview] img')).toHaveCount(1);
    await post.getByRole('tab', { name: 'Write' }).click();
    await post.getByRole('checkbox', { name: /beds\.png/ }).check();
    await audit(page);
    await expectNoOverflow(page);
    await post.locator('[data-edit-form] textarea').fill('Only the list is left.');
    await post.locator('[data-edit-form] [type=submit]').click();
    await expect(post).toContainText('Only the list is left.');
    await expect(post).toContainText('seeds.txt');
    await expect(post.locator('img[alt="beds.png"]')).toHaveCount(0);
    await expect(post).not.toContainText('beds.png');
  });

  test('what the editor inserts can be undone, and it says when a message gets too long', async ({ page }) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'de');
    await page.goto('/forums/5/post-thread');
    const field = page.locator('textarea[name="message"]');

    // The toolbar writes in the reader's language and marks what to replace.
    await field.click();
    await page.keyboard.type('Heute: ');
    await page.click('[data-md="bold"]');
    await expect(field).toHaveValue('Heute: **fetter Text**');
    await page.keyboard.type('Suppe');
    await expect(field).toHaveValue('Heute: **Suppe**');
    await field.press('Control+z');
    await field.press('Control+z');
    await expect(field).toHaveValue('Heute: ');
    // A suggested emoji, too.
    await page.keyboard.type(':smil');
    await page.locator('.mention-suggest [role=option]').first().click();
    await expect(field).not.toHaveValue('Heute: :smil');
    await field.press('Control+z');
    await expect(field).toHaveValue('Heute: :smil');

    // How much still fits shows only near the end; an emoji counts as one character.
    const count = page.locator('[data-editor-count]');
    await expect(count).toBeHidden();
    await field.fill('👨‍👩‍👧‍👦'.repeat(3) + 'a'.repeat(49_990));
    await expect(count).toHaveText('Noch 7 Zeichen');
    await field.press('End');
    await page.keyboard.type('zu lang jetzt');
    await expect(count).toHaveText('6 Zeichen zu viel');
    await expect(count).toHaveClass(/is-over/);
    await audit(page);
    await expectNoOverflow(page);
    await field.fill('Kurz.');
    await expect(count).toBeHidden();

    // A picture that arrives while the title is written does not take the cursor away.
    await page.setInputFiles('[data-upload]', '../../public/assets/img/app-icon-192.png');
    await page.locator('#title').focus();
    await expect(field).toHaveValue(/\[attach=\d+\]/);
    await expect(page.locator('#title')).toBeFocused();
    await page.locator('[data-attachments] [data-file] [data-file-delete]').click();
    await expect(page.locator('[data-attachments] [data-file]')).toHaveCount(0);

    // A quote added to a reply can be taken back as well.
    await page.goto('/threads/11');
    const reply = page.locator('[data-quick-reply] textarea');
    await reply.fill('Dazu:');
    await page.locator('[data-post-list] > article.post').first().locator('[data-quote]').first().click();
    await expect(reply).toHaveValue(/^Dazu:\n\n\[quote=/);
    await reply.press('Control+z');
    await expect(reply).toHaveValue('Dazu:');
    await reply.fill('');
  });

  test('a large photo is scaled down before it is uploaded', async ({ page }) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    await page.goto('/forums/5/post-thread');
    // Grain in every pixel, as in a photo taken at night: more than the board takes.
    const photo = Buffer.from(await page.evaluate(async () => {
      const canvas = document.createElement('canvas');
      [canvas.width, canvas.height] = [3000, 4000];
      const context = canvas.getContext('2d');
      const grain = context.createImageData(3000, 4000);
      const pixels = new Uint32Array(grain.data.buffer);
      for (let i = 0, seed = 1; i < pixels.length; i += 1) {
        seed = (seed * 48271) % 2147483647;
        pixels[i] = 0xff000000 | seed;
      }
      context.putImageData(grain, 0, 0);
      const blob = await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', 0.95); });
      const reader = new FileReader();
      await new Promise((resolve) => { reader.addEventListener('load', resolve); reader.readAsDataURL(blob); });
      return reader.result.split(',')[1];
    }), 'base64');
    expect(photo.length).toBeGreaterThan(8 * 1024 * 1024);
    await page.setInputFiles('[data-upload]', { name: 'night.jpg', mimeType: 'image/jpeg', buffer: photo });
    const chip = page.locator('[data-attachments] [data-file]');
    await expect(chip).toHaveText(/night\.jpg/, { timeout: 20_000 });
    const [, id] = (await chip.getAttribute('data-file')).match(/(\d+)/);
    expect(await page.evaluate(async (address) => {
      const image = new Image();
      image.src = address;
      await image.decode();
      return [image.naturalWidth, image.naturalHeight];
    }, `/attachments/${id}`)).toEqual([1920, 2560]);
    await chip.locator('[data-file-delete]').click();
    await expect(chip).toHaveCount(0);

    // As an avatar, too, it would be too large as it is.
    await page.goto('/account');
    await page.setInputFiles('input[name=avatar]', { name: 'night.jpg', mimeType: 'image/jpeg', buffer: photo });
    await expect(page.locator('.toast')).toContainText('Your avatar has been updated.');
  });

  test('a thread says what its forum asks, and the list is filtered by it', async ({ page }, testInfo) => {
    await signIn(page, MEMBER_TWO);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Lamp');
    await page.goto('/forums/12/post-thread');
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', 'It lights up.');
    await page.getByLabel('Price (€)').fill('31.5');
    await page.getByLabel('By post').check();
    // The forum wants to know the condition, too. The rest is still there.
    await page.click('[data-publish-button]');
    await expect(page.locator('.field__error')).toHaveText('This field is required.');
    await expect(page.getByLabel('Condition')).toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByLabel('Price (€)')).toHaveValue('31.50');
    await expect(page.getByLabel('By post')).toBeChecked();
    await expect(page.locator('textarea[name="message"]')).toHaveValue('It lights up.');
    await page.getByLabel('Condition').selectOption({ label: 'Used' });
    await Promise.all([page.waitForURL(/\/threads\/\d+/), page.click('[data-publish-button]')]);
    const facts = page.locator('[data-thread-facts]');
    await expect(facts.locator('dt')).toHaveText(['Price', 'Condition', 'Delivery']);
    await expect(facts.locator('dd').first()).toHaveText('31.50\u00a0€');
    await expect(facts.locator('dd').last()).toHaveText('By post');

    // The author changes them on a page of its own.
    await Promise.all([page.waitForURL(/\/fields$/), facts.locator('a', { hasText: 'Edit details' }).click()]);
    await expect(page.getByLabel('Price (€)')).toHaveValue('31.50');
    await page.getByLabel('Price (€)').fill('28');
    await page.getByLabel('Pick-up').check();
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(/\/threads\/\d+\/lamp/), page.click('main form [type=submit].btn--primary')]);
    await expect(facts.locator('dd').first()).toHaveText('28\u00a0€');

    // An option leads to the forum's threads with it, and the filter narrows them down.
    await Promise.all([page.waitForURL(/\/forums\/12\/marketplace\?f2=\d+$/), facts.locator('a', { hasText: 'Used' }).click()]);
    const rows = page.locator('.thread-row');
    await expect(rows.filter({ hasText: 'Oak shelf' })).toHaveCount(1);
    await expect(rows.filter({ hasText: 'Film camera' })).toHaveCount(0);
    const filter = page.locator('[data-field-filter]');
    await filter.locator('summary').click();
    await filter.getByLabel('Price (€), from').fill('20');
    await filter.getByLabel('Price (€), up to').fill('30');
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(/\?f1_from=20&f1_to=30&f2=\d+$/), filter.locator('button[type="submit"]').click()]);
    await expect(rows.filter({ hasText: title })).toHaveCount(1);
    await expect(rows.filter({ hasText: title }).locator('[data-facts]')).toContainText('28\u00a0€');
    await expect(rows.filter({ hasText: 'Oak shelf' })).toHaveCount(0);
    await Promise.all([page.waitForURL(/marketplace\?f2=\d+$/), filter.locator('a', { hasText: 'Price: 20' }).click()]);
    await expect(rows.filter({ hasText: 'Oak shelf' })).toHaveCount(1);
  });

  test('the form for a thread field shows what its type needs', async ({ page }) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    await page.goto('/admin/thread-fields/create');
    const parts = { options: page.locator('#new_options'), unit: page.locator('#unit'), length: page.locator('#max_length'), filter: page.locator('[name="is_filterable"]') };
    const shown = { text: ['length'], number: ['unit', 'filter'], choice: ['options', 'filter'], choices: ['options', 'filter'], date: ['filter'], url: [] };
    for (const [type, wanted] of Object.entries(shown)) {
      await page.selectOption('#field_type', type);
      for (const [name, part] of Object.entries(parts)) {
        await (wanted.includes(name) ? expect(part, `${name} of ${type}`).toBeVisible() : expect(part, `${name} of ${type}`).toBeHidden());
      }
    }
  });

  test('a member writes an article with a cover, and others comment on it', async ({ page, browser }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Bread');
    await page.goto('/forums/11/community-magazine');
    await Promise.all([page.waitForURL(/\/post-thread$/), page.locator('.page-header a', { hasText: 'Write an article' }).click()]);
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', 'Flour, water, salt and time.\n\n## The dough\n\nMix it in the evening.\n\n### Resting\n\nOvernight.\n\n## The oven\n\nAs hot as it gets.');
    // Any picture will do as a cover: here, one of this page.
    const picture = await page.screenshot({ clip: { x: 0, y: 0, width: 320, height: 180 } });
    await page.setInputFiles('[data-upload]', { name: 'bread.png', mimeType: 'image/png', buffer: picture });
    await expect(page.locator('.attachment-chip:not(.is-uploading)')).toHaveCount(1);
    await Promise.all([page.waitForURL(/\/threads\/\d+/), page.click('[data-publish-button]')]);
    // The upload put the picture into the text, so it does not stand above it a second time.
    const article = page.locator('.post--article');
    await expect(article.locator('.message-body img')).toHaveCount(1);
    await expect(article.locator('img.article__cover')).toHaveCount(0);
    await expect(article.locator('.article__contents a')).toHaveText(['The dough', 'Resting', 'The oven']);
    await audit(page);
    await expectNoOverflow(page);

    // The contents lead to the headings, below the fixed header.
    await article.locator('.article__contents a', { hasText: 'The oven' }).click();
    await expect(page).toHaveURL(/#section-the-oven$/);
    await expect(article.locator('#section-the-oven')).toBeInViewport();

    // Cover and teaser, from the thread's menu.
    await page.locator('button[popovertarget="thread-tools"]').click();
    await Promise.all([page.waitForURL(/\/article$/), page.locator('#thread-tools a', { hasText: 'Cover and teaser' }).click()]);
    await page.fill('#cover_alt', 'A loaf of bread on a table');
    await page.fill('#teaser', 'All it takes is **time**.');
    await audit(page);
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(/\/threads\/\d+\/bread/), page.click('main form [type=submit].btn--primary')]);
    await expect(article.locator('.article__teaser')).toHaveText('All it takes is **time**.');

    // Editing in place keeps it an article; out of the text, the picture stands above it.
    await article.locator('[data-inline-edit]').click();
    await article.locator('[data-edit-form] textarea').fill('Flour, water, salt and a night.\n\n## The dough\n\n## The oven\n\n## The crumb');
    await article.locator('[data-edit-form] [type=submit]').click();
    await expect(article.locator('.article__contents a')).toHaveText(['The dough', 'The oven', 'The crumb']);
    const cover = article.locator('img.article__cover');
    await expect(cover).toHaveAttribute('alt', 'A loaf of bread on a table');
    await expect.poll(() => cover.evaluate((image) => image.naturalWidth)).toBeGreaterThanOrEqual(320);
    const address = page.url();

    // Another member finds it among the cards and comments.
    const context = await browser.newContext({ viewport: page.viewportSize(), colorScheme: testInfo.project.use.colorScheme });
    const reader = await context.newPage();
    await signIn(reader, MEMBER_TWO);
    await useLanguage(reader, 'en');
    await reader.goto('/forums/11/community-magazine');
    const card = reader.locator('.article-card', { hasText: title });
    await expect(card).toHaveClass(/is-unread/);
    await expect(card.locator('.article-card__teaser')).toHaveText('All it takes is **time**.');
    await expect(card).toContainText('No comments yet');
    await Promise.all([reader.waitForURL(/\/threads\/\d+\/bread/), card.locator('.article-card__title a').click()]);
    await reader.fill('[data-quick-reply] textarea', 'And a pinch of patience.');
    await reader.click('[data-quick-reply] [type=submit]');
    await expect(reader.locator('[data-post-list] > article.post').last()).toContainText('pinch of patience');
    // Quoting a part keeps the heading's level, though the article shows it larger.
    await reader.goto(address);
    await reader.locator('#section-the-oven').evaluate((heading) => {
      const range = document.createRange();
      range.selectNode(heading);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      document.dispatchEvent(new Event('selectionchange'));
    });
    await reader.locator('.quote-selection button').first().click();
    await expect(reader.locator('[data-quick-reply] textarea')).toHaveValue(/## The oven/);
    await context.close();
  });

  test('members write with the board\'s own emoji, which an administrator adds, changes and removes', async ({ page, browser }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const code = `ember_${testInfo.project.name.replace(/\W+/g, '_')}_${Date.now().toString(36)}`.toLowerCase().slice(0, 30);
    const picture = Buffer.from(await page.evaluate(() => {
      const canvas = Object.assign(document.createElement('canvas'), { width: 48, height: 48 });
      const paint = canvas.getContext('2d');
      paint.fillStyle = '#d33a00';
      paint.arc(24, 24, 20, 0, 7);
      paint.fill();
      return canvas.toDataURL('image/png').split(',')[1];
    }), 'base64');

    // Added by the name of its file.
    await page.goto('/admin/emoji');
    await page.setInputFiles('input[name="pictures[]"]', { name: `${code}.png`, mimeType: 'image/png', buffer: picture });
    await page.fill('input[name="category"]', 'Browser suite');
    await page.locator('input[name="category"]').press('Enter');
    await expect(page.locator('.emoji-tile').filter({ hasText: `:${code}:` })).toHaveCount(1);

    // Chosen by its name, by a word for what it shows, or by typing its first letters.
    await page.goto('/forums/5/post-thread');
    const box = page.locator('textarea[name="message"]');
    await page.click('[data-emoji-button]');
    const picker = page.locator('.emoji-picker');
    await expect(picker.locator('[role=option]').first()).toBeVisible();
    await audit(page);
    await expectNoOverflow(page);
    await picker.locator('input').fill('heart');
    await expect(picker.locator('[role=option]').first()).toHaveText('❤️');
    await picker.locator('input').press('Enter');
    await expect(box).toBeFocused();
    await expect(box).toHaveValue('❤️');
    await box.press('End');
    await box.pressSequentially(`Warm :${code.slice(0, 12)}`);
    const suggestion = page.locator('.mention-suggest [role=option]').filter({ hasText: code });
    await expect(suggestion).toBeVisible();
    await suggestion.click();
    await expect(box).toHaveValue(`❤️Warm :${code}: `);
    await page.fill('#title', unique(testInfo, 'Emoji'));
    await Promise.all([page.waitForURL(/\/threads\/\d+/), page.click('[data-publish-button]')]);
    const emoji = page.locator('.message-body img.emoji').first();
    await expect(emoji).toHaveAttribute('title', `:${code}:`);
    await expect.poll(() => emoji.evaluate((image) => image.complete && image.naturalWidth)).toBe(48);
    const thread = page.url();
    // Without JavaScript it is there all the same.
    const plain = await browser.newContext({ javaScriptEnabled: false });
    const reader = await plain.newPage();
    await reader.goto(thread);
    await expect(reader.locator('.message-body img.emoji').first()).toHaveAttribute('title', `:${code}:`);
    await plain.close();

    // A description changes every message at once; without the emoji its name is left.
    await page.goto('/admin/emoji');
    await page.locator('.emoji-tile').filter({ hasText: `:${code}:` }).click();
    await page.fill('input[name="name"]', 'A warm ember');
    await Promise.all([page.waitForURL(/\/admin\/emoji$/), page.locator('.form-actions [type=submit]').click()]);
    await page.goto(thread);
    await expect(page.locator('.message-body img.emoji').first()).toHaveAttribute('alt', 'A warm ember');
    await page.goto('/admin/emoji');
    await page.locator('.emoji-tile').filter({ hasText: `:${code}:` }).click();
    page.once('dialog', (dialog) => dialog.accept());
    await Promise.all([page.waitForURL(/\/admin\/emoji$/), page.locator('form[action$="/delete"] [type=submit]').click()]);
    await page.goto(thread);
    await expect(page.locator('.message-body').first()).toContainText(`:${code}:`);
  });

  test('a link on a line of its own becomes a card, at once or a little later', async ({ page }, testInfo) => {
    // A moderator does not wait between two messages.
    await signIn(page, MEMBER);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Bicycle bell');
    await startThread(page, title, 'It goes **ding** and people smile.');
    const address = page.url().replace(/[?#].*$/, '');
    await page.fill('[data-quick-reply] textarea', `${address}\n\nAnd without a card: <${address}>`);
    await page.click('[data-quick-reply] [type=submit]');
    const reply = page.locator('[data-post-list] > article.post').last();
    const card = reply.locator('.link-card');
    await expect(card).toHaveCount(1);
    await expect(card.locator('.link-card__title')).toHaveText(title);
    await expect(card.locator('.link-card__text')).toHaveText('It goes ding and people smile.');
    await expect(card.locator('.link-card__place')).toHaveText('Thread in General Discussion');

    // The board reads pages elsewhere in the background; the page asks for their cards.
    const asked = [];
    await page.route('**/link-cards?*', async (route) => {
      asked.push(new URL(route.request().url()).searchParams.get('keys'));
      const markup = '<div class="link-card link-card--picture"><img class="link-card__picture" src="data:image/png;base64,AAAA" alt="" width="120" height="120">'
        + '<div class="link-card__body"><span class="link-card__place">example.com</span><a class="link-card__title" href="https://example.com/bells">All about bells</a></div></div>';
      await route.fulfill({ json: { cards: asked.length > 1 ? { '7.key': markup } : {} } });
    });
    await reply.locator('.message-body').evaluate((body) => {
      const line = document.createElement('p');
      const link = document.createElement('a');
      line.dataset.linkCard = '7.key';
      link.href = 'https://example.com/bells#brass';
      link.textContent = link.href;
      line.append(link);
      body.append(line);
    });
    const later = reply.locator('.link-card', { hasText: 'All about bells' });
    await expect(later).toBeVisible({ timeout: 15_000 });
    expect(asked).toEqual(['7.key', '7.key']);
    // It leads where the link did, and a picture that does not load is gone.
    await expect(later.locator('.link-card__title')).toHaveAttribute('href', 'https://example.com/bells#brass');
    await expect(later.locator('img')).toHaveCount(0);
    await expect(later).not.toHaveClass(/link-card--picture/);
    await audit(page);
    await expectNoOverflow(page);

    // Quoted, a card is its address again.
    await reply.locator('.message-body').evaluate((body) => {
      const range = document.createRange();
      range.selectNodeContents(body);
      const selection = window.getSelection();
      selection.removeAllRanges();
      selection.addRange(range);
      document.dispatchEvent(new Event('selectionchange'));
    });
    await page.locator('.quote-selection button').first().click();
    const box = page.locator('[data-quick-reply] textarea');
    await expect(box).not.toHaveValue('');
    const quoted = await box.inputValue();
    expect(quoted).toContain(`\n<${address}>\n`);
    expect(quoted).toContain('\n<https://example.com/bells#brass>\n');
    expect(quoted).not.toContain('ding');

    // All of the card is the link.
    await Promise.all([page.waitForURL((url) => url.href.replace(/[?#].*$/, '') === address), card.first().click()]);
    await expect(page.locator('h1')).toContainText(title);
  });

  test('an administrator tags threads in a batch and watches it finish', async ({ page }, testInfo) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    const title = unique(testInfo, 'Batch');
    await startThread(page, title, 'To be tagged in a batch.');
    const thread = page.url().match(/\/threads\/(\d+)/)[1];
    const tag = `batch${Date.now().toString(36)}`;
    // Threads Admin started in this forum since yesterday: a handful, whatever ran before.
    const since = new Date(Date.now() - 86_400_000).toISOString().slice(0, 10);
    await page.goto('/admin/batch/threads');
    await page.check('#batch-find input[name="node_ids[]"][value="5"]');
    await page.fill('#created_from', since);
    await page.fill('#author', 'Admin');
    await Promise.all([page.waitForURL(/preview=1/), page.click('#batch-find [type=submit]')]);
    await expect(page.locator('#batch-found')).toContainText(/match/);
    await audit(page);
    await expectNoOverflow(page);
    await page.selectOption('#action', 'tag');
    await page.fill('#tag', tag);
    await Promise.all([page.waitForURL(/\/admin\/batch\/\d+$/), page.click('#batch-start [type=submit]')]);
    // Done right after the response, or once the page has looked again.
    await expect(page.locator('[data-batch-state]')).toHaveText('Done', { timeout: 15_000 });
    await expect(page.locator('[data-batch-counts]')).toContainText('changed');
    await audit(page);
    await page.goto(`/threads/${thread}`);
    await expect(page.locator('.tag', { hasText: tag })).toBeVisible();
  });

  test('times follow the browser until a member chooses a time zone', async ({ browser }, testInfo) => {
    // Fourteen hours ahead of UTC: in most of a day, a different date there.
    const context = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL, timezoneId: 'Pacific/Kiritimati' });
    const page = await context.newPage();
    const config = () => page.evaluate(() => JSON.parse(document.getElementById('inferno-config').textContent));
    const full = (iso, timeZone) => new Intl.DateTimeFormat('en', { dateStyle: 'long', timeStyle: 'short', timeZone }).format(new Date(iso)).replaceAll('\u202f', ' ');
    const title = async (time) => (await time.getAttribute('title')).replaceAll('\u202f', ' ');
    const opened = page.locator('article.post time[data-ts]').first();

    await page.goto('/threads/19');
    await useLanguage(page, 'en');
    expect((await config()).timezone).toBe('UTC');
    const moment = await opened.getAttribute('datetime');
    await expect.poll(() => title(opened)).toBe(full(moment, 'Pacific/Kiritimati'));
    expect((await context.cookies()).map(({ name }) => name).filter((name) => /zone/i.test(name))).toEqual([]);

    // The account starts in the browser's zone, so the server writes it itself.
    await page.goto('/register');
    const name = `Tide${Date.now().toString(36)}`;
    await page.fill('#username', name);
    await page.fill('#email', `${name.toLowerCase()}@example.org`);
    await page.fill('#password', 'High-water-at-noon-1');
    await page.fill('#password_confirmation', 'High-water-at-noon-1');
    // A form that comes back within three seconds counts as filled in by a program.
    await page.waitForTimeout(3500);
    await Promise.all([page.waitForURL((url) => url.pathname === '/'), page.click('form[action="/register"] [type=submit]')]);
    expect(await config()).toMatchObject({ timezone: 'Pacific/Kiritimati', followsBrowser: true });

    // Further west, the board hears of it while the first page is read.
    const travelling = await browser.newContext({ ...testInfo.project.use, baseURL: testInfo.project.use.baseURL, timezoneId: 'America/New_York', storageState: await context.storageState() });
    const abroad = await travelling.newPage();
    await Promise.all([abroad.waitForResponse((response) => response.url().endsWith('/account/timezone') && response.ok()), abroad.goto('/threads/19')]);
    await expect.poll(() => title(abroad.locator('article.post time[data-ts]').first())).toBe(full(moment, 'America/New_York'));
    await abroad.goto('/account/preferences');
    await expect(abroad.locator('#timezone')).toHaveValue('auto');
    await expect(abroad.locator('#timezone-hint')).toContainText('America/New York');
    await expect(abroad.locator('#locale')).toHaveValue('auto');
    await audit(abroad);
    await expectNoOverflow(abroad);

    // A zone someone chose counts everywhere.
    await abroad.selectOption('#timezone', 'Asia/Tokyo');
    await Promise.all([abroad.waitForNavigation(), abroad.locator('form[action="/account/preferences"] [type=submit]').click()]);
    await abroad.goto('/threads/19');
    expect(await title(abroad.locator('article.post time[data-ts]').first())).toBe(full(moment, 'Asia/Tokyo'));
    await travelling.close();
    await context.close();
  });

  test('an administrator changes a setting', async ({ page }) => {
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    await page.goto('/admin/settings');
    const description = `A board for browser tests (${Date.now().toString(36)})`;
    await page.fill('#setting-board_description', description);
    await Promise.all([page.waitForURL(/\/admin\/settings/), page.click('form [type=submit].btn--primary')]);
    await page.goto('/');
    await expect(page.locator('meta[name="description"]')).toHaveAttribute('content', description);
  });

  test('a forum has a name in each language', async ({ page, browser, baseURL }, testInfo) => {
    const german = unique(testInfo, 'Vorstellungsrunde');
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    await page.goto('/admin/nodes/3/edit');
    const original = await page.inputValue('#title');
    await Promise.all([page.waitForURL(/\/admin\/translations/), page.click('a:has-text("Translate")')]);
    await page.fill('#forum-3-title', german);
    await Promise.all([page.waitForNavigation(), page.click('form.form [type=submit].btn--primary')]);
    await expect(page.locator('#forum-3-title')).toHaveValue(german);
    await audit(page);
    await expectNoOverflow(page);

    const context = await browser.newContext({ baseURL, locale: 'de-DE' });
    const reader = await context.newPage();
    await reader.goto('/');
    await expect(reader.locator('main').getByText(german)).toBeVisible();
    await context.close();
    await page.goto('/');
    await expect(page.locator('main').getByText(original).first()).toBeVisible();
    await expect(page.locator('main').getByText(german)).toHaveCount(0);
  });

  test('forums in one language have a list of their own', async ({ page, browser, baseURL }, testInfo) => {
    const title = unique(testInfo, 'Werkstatt');
    await signIn(page, ADMIN);
    await useLanguage(page, 'en');
    for (const [name, language] of [[title, 'de'], [unique(testInfo, 'Workshop'), 'en']]) {
      await page.goto('/admin/nodes/create');
      await page.fill('#title', name);
      await page.selectOption('#language', language);
      await Promise.all([page.waitForURL(/\/admin\/nodes$/), page.click('form.form [type=submit].btn--primary')]);
    }
    await expect(page.locator('tr', { hasText: title }).locator('.pill[lang=de]')).toHaveText('Deutsch');

    // Whoever reads English sees it only in its own list, or after choosing the language.
    await page.goto('/');
    await expect(page.locator('main').getByText(title)).toHaveCount(0);
    await Promise.all([page.waitForURL('**/de'), page.click('.language-nav a[hreflang=de]')]);
    await expect(page.locator('main').getByText(title).first()).toBeVisible();
    await expect(page.locator('.language-nav [aria-current=page]')).toHaveText('Deutsch');
    await audit(page);
    await expectNoOverflow(page);
    await page.goto('/whats-new');
    await expect(page.locator('.list-intro a[hreflang=de]')).toBeVisible();
    await Promise.all([page.waitForURL(/preferences#forum-languages$/), page.click('.list-intro a[href$="#forum-languages"]')]);
    await expect(page.locator('#forum-languages input[value=de]')).not.toBeChecked();
    await audit(page);
    await expectNoOverflow(page);

    // A guest reads the German list in German, whatever the browser asks for.
    const context = await browser.newContext({ baseURL, locale: 'en-GB' });
    const reader = await context.newPage();
    await reader.goto('/de');
    await expect(reader.locator('html')).toHaveAttribute('lang', 'de');
    await reader.locator('main').getByText(title).first().click();
    await expect(reader.locator('html')).toHaveAttribute('lang', 'de');
    await context.close();
  });
});

test.describe('on another website', () => {
  // A blog that is not there: the browser gets its pages from here. Chromium asks
  // before a website may reach this machine, where the board of the suite runs.
  const blog = (board, attributes = '', styles = '') => `<!doctype html><html lang="en"><head><title>A desk organiser made of walnut</title>
    <meta name="viewport" content="width=device-width, initial-scale=1"><style>body { font-family: serif; ${styles} }</style></head>
    <body><h1>A desk organiser made of walnut</h1><p>Three weekends and a lot of dust.</p>
    <script src="${board}/embed/comments.js" async ${attributes}></script><footer>The workshop blog</footer></body></html>`;

  async function openBlog(page, path, body) {
    await page.context().grantPermissions(['local-network-access'], { origin: 'https://blog.example' });
    await page.route('https://blog.example/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body }));
    await page.goto(`https://blog.example/${path}`);
  }

  test.use({ timezoneId: 'Asia/Tokyo' });

  test('readers see the comments below a page and write theirs on the board', async ({ page, baseURL }) => {
    await openBlog(page, 'walnut-desk-organiser?utm_source=newsletter', blog(baseURL, 'data-language="en"', 'background: #15161a; color: #eee'));
    const frame = page.frameLocator('iframe');
    await expect(frame.locator('h1')).toHaveText(/^\d+ comments$/);
    await expect(frame.locator('html')).toHaveAttribute('data-theme', 'dark');
    // As tall as the comments are, so that only the page scrolls, and never wider than it.
    // Rounded up, as the frame is: scrollHeight rounds 1897.47 down until the frame has its height.
    const tall = () => frame.locator('html').evaluate((html) => Math.ceil(html.getBoundingClientRect().height));
    await expect.poll(async () => Math.round((await page.locator('iframe').boundingBox()).height) - await tall()).toBe(0);
    await expect.poll(() => frame.locator('html').evaluate((html) => html.scrollHeight - html.clientHeight), 'the frame does not scroll').toBe(0);
    await expectNoOverflow(page);
    expect(await page.context().cookies()).toEqual([]);
    const written = frame.locator('time[data-ts]').first();
    const inTokyo = new Intl.DateTimeFormat('en', { dateStyle: 'long', timeStyle: 'short', timeZone: 'Asia/Tokyo' }).format(new Date(await written.getAttribute('datetime')));
    await expect(written).toHaveAttribute('title', inTokyo);

    await frame.getByRole('link', { name: 'Write a comment' }).click();
    await expect(page).toHaveURL(/\/threads\/11\/i-built-a-walnut-desk-organiser#reply$/);
    await expect(page.getByRole('link', { name: /page of blog\.example/ })).toHaveAttribute('href', 'https://blog.example/walnut-desk-organiser');
  });

  test('comments can wait for a button, and a page the board cannot open gets none', async ({ page, baseURL }) => {
    await openBlog(page, 'not-reachable', blog(baseURL, 'data-language="en" data-button="Show comments"'));
    await expect(page.locator('footer')).toBeVisible();
    await expect(page.locator('iframe')).toHaveCount(0);
    await page.getByRole('button', { name: 'Show comments' }).click();
    const frame = page.frameLocator('iframe');
    await expect(frame.locator('html')).toHaveAttribute('data-theme', 'light');
    await frame.getByRole('button', { name: 'Write the first comment' }).click();
    await expect(page).toHaveURL(new RegExp(`^${baseURL}/`));
    await expect(page.locator('main')).toContainText('https://blog.example/not-reachable');
    await audit(page);
    await expectNoOverflow(page);
  });
});

test.describe('without JavaScript', () => {
  test.use({ javaScriptEnabled: false });

  test('a member signs in, posts, replies, edits, reacts, searches and signs out', async ({ page }, testInfo) => {
    await signIn(page, MEMBER);
    await useLanguage(page, 'en').catch(async () => {
      // The language menu sends itself with a script; without one it has a button.
      await page.selectOption('#footer-language', 'en');
      await Promise.all([page.waitForLoadState(), page.click('.language-switch button[type=submit]')]);
    });
    const title = unique(testInfo, 'Compost heaps');
    await startThread(page, title, 'How warm does yours get in winter?');
    const threadUrl = page.url();

    // The reply form posts normally and leads to the new reply.
    await page.fill('[data-quick-reply] textarea', 'Mine stays at about forty degrees.');
    await Promise.all([page.waitForURL(/\/(threads|posts)\//), page.click('[data-quick-reply] [type=submit]')]);
    await expect(page.locator('article.post').last()).toContainText('forty degrees');

    // "Edit" opens the edit page.
    await Promise.all([page.waitForURL(/\/posts\/\d+\/edit/), page.locator('article.post').last().locator('[data-inline-edit]').click()]);
    await page.fill('textarea[name="message"]', 'Mine stays at about fifty degrees.');
    await Promise.all([page.waitForURL(/\/(threads|posts)\//), page.click('form [type=submit].btn--primary')]);
    await expect(page.locator('article.post').last()).toContainText('fifty degrees');

    // Reacting (to someone else's post): the picker is a native popover, its buttons are forms.
    await page.goto('/threads/1');
    const opening = page.locator('article.post').first();
    await opening.locator('[data-react-trigger]').click();
    await Promise.all([page.waitForLoadState(), opening.locator('.reaction-picker button[aria-pressed="false"]').first().click()]);
    await expect(page.locator('article.post').first().locator('[data-react-trigger]')).toHaveClass(/is-active/);

    // Watching, through the form.
    await page.goto(threadUrl);
    const pressed = await page.locator('[data-watch-form] button').getAttribute('aria-pressed');
    await Promise.all([page.waitForLoadState(), page.click('[data-watch-form] button')]);
    await expect(page.locator('[data-watch-form] button')).toHaveAttribute('aria-pressed', pressed === 'true' ? 'false' : 'true');

    // Voting for a suggestion in the list, which opens again as it was.
    await page.goto('/forums/10/feedback-ideas?sort=created');
    const vote = page.locator('.thread-row', { hasText: 'A meet-up once a year' }).locator('[data-vote-form] button');
    const voted = await vote.getAttribute('aria-pressed');
    await Promise.all([page.waitForLoadState(), vote.click()]);
    await expect(vote).toHaveAttribute('aria-pressed', voted === 'true' ? 'false' : 'true');
    await expect(page).toHaveURL(/\/forums\/10\/feedback-ideas\?sort=created$/);

    await page.goto(`/search?q=${encodeURIComponent('compost')}`);
    await expect(page.locator('.result__title').filter({ hasText: title })).toHaveCount(1);

    // Signing out is a form in the account menu (a native popover).
    await page.locator('button[popovertarget="user-menu"]').click();
    await Promise.all([page.waitForLoadState(), page.locator('#user-menu form[action="/logout"] button').click()]);
    await expect(page.locator('header a[href^="/login"]').first()).toBeVisible();
  });

  test('a guest starts a thread first and then logs in', async ({ page }, testInfo) => {
    const title = unique(testInfo, 'Bread ovens');
    await page.goto('/forums/5/post-thread');
    await page.fill('#title', title);
    await page.fill('textarea[name="message"]', 'Clay or brick?');
    await expectNoOverflow(page);
    await Promise.all([page.waitForURL(/\/login$/), page.click('[data-early-thread] button[value="login"]')]);
    await expect(page.locator('[data-early-kept]')).toContainText('Clay or brick?');

    // Second thoughts: back to the form, which still has it.
    await Promise.all([page.waitForURL(/\/forums\/5\/post-thread$/), page.locator('[data-early-kept] a.btn').click()]);
    await expect(page.locator('#title')).toHaveValue(title);
    await page.fill('textarea[name="message"]', 'Clay or brick, and why?');
    await Promise.all([page.waitForURL(/\/login$/), page.click('[data-early-thread] button[value="login"]')]);

    await page.fill('#login', MEMBER.login);
    await page.fill('#password', MEMBER.password);
    await Promise.all([page.waitForURL(/\/threads\/\d+/), page.click('form[action="/login"] button[type=submit].btn--primary')]);
    await expect(page.locator('h1')).toContainText(title);
    await expect(page.locator('article.post').first()).toContainText('Clay or brick, and why?');
  });
});
