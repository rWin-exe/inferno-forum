# Features

Inferno Forum is a complete forum platform: discussions, private conversations,
moderation and administration. The [README](../README.md#features) gives a short tour;
this document lists every capability, area by area.

## Discussions

- Categories, forums, sub-forums and link nodes.
- Forums where members see only their own threads, for applications or support.
- Forum rules members accept before their first message, and templates for new threads.
- Sticky, locked and sunk threads (new replies no longer bring those back to the top), and
  announcements in other forums or all of them until an end.
- Thread prefixes with filters.
- Tags with pages across forums that members can follow.
- Question threads with solutions, helpful votes on answers and a most-helpful-first order.
- Community experts per forum, earned from accepted and helpful answers.
- Suggestion forums, where members vote for what they want and the team answers with a
  status everyone who voted hears about.
- Article forums, listed as cards with cover, teaser and reading time, where any thread can
  become an article.
- Thread fields a forum asks for, such as a price, a condition or a version, shown above
  the first post and to filter lists by.
- Highlights of long threads below the opening post.
- Polls.
- Sorting and pagination.
- Per-thread and per-forum unread tracking with "jump to first unread", a list of unread
  threads and the posts that are new since the last visit marked in the thread.
- Watched threads, forums, forums with their subforums and whole categories, with alerts
  and optional e-mail that pauses until the member has been back.
- A catch-up page with the unread replies of watched threads.
- Similar threads while writing a title and below each thread.
- "Who posted?" for each thread, and the members reading a thread or forum right now.
- Live new-reply updates.
- Answering a post in a new thread, linked both ways.
- Threads written now that appear at a set time.
- "What's new" feed with unanswered and popular threads, and the best posts of a time or
  of one of the board's years.

## Writing

- Markdown with forum blocks (quotes, spoilers, code with syntax highlighting for 26
  languages, tables, task lists).
- @mentions of members, and of groups that allow it.
- Quoting whole posts or a selection, collected across pages.
- Emoji by name, with a picker, a search in the reader's language and pictures of the
  board's own.
- Image and file attachments with thumbnails, in posts and private messages, large photos
  scaled down in the browser before they are uploaded, and a page of one's own files with
  the upload space each group allows.
- Animated GIFs with a play and pause button.
- Players from YouTube, Vimeo, Twitch, PeerTube, Spotify and SoundCloud that load only
  after consent, videos with their preview frame served by the board.
- Cards for links on a line of their own: to the board's threads, posts, forums and
  members with what each reader may see, and optionally to pages elsewhere, read by the
  board so that readers' browsers contact nobody.
- Server-side preview.
- A formatting help page with examples the board renders itself.
- Drafts saved while typing, with their files.
- Quick reply and inline editing.
- Edit history with restore.

## Community

- Reactions that administrators add, weigh and retire, with the names of who gave them
  below each post, and reaction scores.
- Trophies with points, earned automatically for messages, reactions, mentions and more.
- Bookmarks with notes.
- Ignoring members and forums.
- Following members, with a tab of what they write.
- Profile posts, with the member choosing who may write.
- Member list with search by name, and profiles.
- Custom profile fields with their own audience, optionally beside posts.
- Avatars, signatures that readers can hide, custom titles and titles by message count.
- Birthdays for members who share them.
- Groups that members join at once, on request or by invitation, run by the members who
  lead them.
- A team page.
- Who's online, with the record of most visitors at once.
- Alerts for mentions, quotes, replies, reactions, followers, new threads of followed
  members and moderation, each of which members can turn off, with the replies in a
  thread and the reactions to a post summed up in one alert until it is read.
- E-mail right away or as daily or weekly summaries, with one-click unsubscribe.
- Push notifications in the browser, encrypted end to end (Web Push with VAPID).
- Multi-participant private conversations where new messages appear by themselves, that
  members can star and sort into folders and their starter can close.

## Search

- Full-text search on every supported database (SQLite FTS5, PostgreSQL `tsvector`,
  InnoDB `FULLTEXT`).
- Forum, author, type and sort filters; in titles only, or within one thread.
- Quoted posts are not indexed a second time, and snippets never show what a spoiler hides.

## Discovery

- Threads the team features, above the forum list and on a page of their own.
- A start page of the forum list, the latest threads or the featured ones.
- Atom feeds for the board, each forum, each tag and the featured threads.
- XML sitemap.
- robots.txt.
- Optional IndexNow for search engines that take part.
- schema.org `DiscussionForumPosting` and breadcrumbs.
- Open Graph link previews, all limited to what guests may see.
- Comments for other websites: a thread's replies below the pages of a blog or manual,
  with one line of code and without cookies (see [Comments for other websites](EMBEDDING.md)).

## Accounts

- E-mail verification.
- Password reset.
- Registration check without third parties (proof of work in the browser, or a question
  without JavaScript).
- Registration for everyone, by invitation only, or closed.
- Invitation links from members and from the board, with an end, a number of places and a
  group, also as a QR code to print.
- Guests write first and sign up afterwards, and the text is posted under their new name.
- Passkeys (WebAuthn) for passwordless log-in.
- Sign-in with GitHub, Discord and OpenID Connect providers (Google, Microsoft Entra ID,
  GitLab, Keycloak, …), optionally also to create an account.
- TOTP two-step verification with recovery codes, required for staff if the board wants.
- E-mail alerts for sign-ins from new browsers.
- Confirmed e-mail changes.
- Username changes with the old name reserved.
- "Stay signed in" with token-theft detection.
- Active session management.
- Confirming again (password, authenticator code, passkey or an e-mailed link) before the
  Admin control panel and changes to how an account is reached.
- API keys members make for their own account, where their group may.

## Privacy

- Download of one's personal data as a ZIP of JSON files, also for members who may no
  longer view the board.
- Account deletion by the member after a grace period, or at once by an administrator,
  with content kept under "Deleted member" or removed.
- IP addresses removed after a configurable period.
- Images from other sites served by the board, so that readers' browsers never contact
  those sites (or loaded only on request).
- Versioned terms and privacy policy that members accept at registration and again after
  changes of substance, with a note on what changed, every earlier version readable and
  the number of members who accepted each.

## Moderation

- Batch changes to threads or members found by criteria, previewed and then run in the
  background with a progress page.
- Macros that do several steps at once (move, prefix, tags, pin, sink, a reply from a
  template, lock), on one thread or on many.
- Saved replies, a moderator's own or shared with the team, with the thread's details
  filled in.
- An approval queue for posts that says why each one waits, with a reason to the author
  when one is rejected.
- A queue for registrations, with the applicant's note.
- Posts held for approval once enough established members reported them.
- An inbox for the contact form, where the team replies by e-mail from the board's address,
  adds notes and hands messages on.
- Inline moderation of many threads or posts.
- Merging threads, moving and splitting posts.
- Spam cleaner that also removes unanswered private conversations and blocks the account's
  addresses from registering for a while, unless established members use them too.
- Word filter and blocked e-mail domains.
- Soft and hard deletion with restore.
- Move, rename, lock and stick, now or at a planned time.
- Reply bans for one member in one thread.
- Thread history between the posts.
- Reports about posts, messages and members, with discussion threads, assigned to one
  moderator.
- Removing what does not belong in a member's profile.
- Member case files with staff notes, bans, warnings, reports and account changes on one
  timeline.
- Shared IP addresses across accounts.
- Staff e-mails about new work, summarised when busy.
- Warnings from prepared reasons, with points, expiry, notes for the member, the team and
  under the post, steps that hold posts or ban, and withdrawal.
- Moderator log.
- IP visibility by permission.
- Temporary and permanent bans.

## Administration

- Runs on an ordinary hosting package, at the top of a website or in a directory of one.
- Installer and updates in the browser or on the command line.
- Background tasks from cron, an address or visits.
- Backups of the database and files into one ZIP, optionally encrypted, that restores into
  any supported database, also to move a board between them.
- Import from phpBB 3.0–3.3, MyBB 1.8, SMF 2.0–2.1, NodeBB 3–4 (MongoDB, Redis or
  PostgreSQL), Flarum 1–2, Discourse 2.8 and later, Vanilla 2 and later, XenForo 1.2–2.3,
  IP.Board 3 and Invision Community 4–5, vBulletin 3.6–5, Burning Board 2–4 and WoltLab
  Suite Forum 5–6, FluxBB 1.4–1.5, PunBB 1.3–1.4, bbPress 2.2 and later, and wpForo
  1.5–3.2 (both with BuddyPress) with passwords, connected accounts, permissions and
  redirects of old addresses (see [Importing another forum](IMPORT.md)).
- A checklist for setting up a new board, whose steps tick themselves.
- System status with checks and recent errors.
- Board settings.
- Appearance editor (any accent colour or a ready-made one, background tone and corners
  with automatic contrast checks that change a colour only where text would become hard to
  read, logos for light and dark, site icon, colour scheme for visitors, custom CSS).
- Notices for everyone, guests, chosen groups, the team or newcomers, with start and end
  times.
- Pages of the board's own (legal notice, rules, FAQ) in Markdown, per language, for
  everyone, members or the team, in the footer or the menu, with every version kept.
- Any text of the interface and the e-mails changed per language, with placeholders
  checked and changed originals flagged after updates.
- A contact form for everyone or members only, protected like registration.
- Forum and tag management.
- Groups with Allow / Revoke / Never permissions that inherit through the forum tree.
- An explanation of why a member, group or guest may or may not do something, level by
  level.
- A read-only look at the board as a group or guests see it.
- Name colours that stay readable in both themes.
- Delegated admin rights.
- A search over the Admin control panel's pages, settings and records.
- Automatic promotions into groups.
- REST API for reading, search, posting, reactions, alerts, moderation and administration,
  with scoped keys and an OpenAPI description (see [API](API.md)).
- Signed webhooks.
- Member management.
- Rebuild tools.
- Maintenance mode with a message and an expected end.
- Admin log with the values before and after each change.
- Background tasks and a test e-mail on the system page.
- Dashboard.

## Extensions

- Installed, updated, turned off and uninstalled in the Admin control panel or on the
  command line.
- Events, including refusing or holding back posts before they are saved.
- Template hooks.
- Pages, database migrations, phrases, stylesheets and scripts, cron tasks and commands.
- Requirements on the board, PHP and other extensions checked before every step.
- Clashing pages refused.
- A failing extension left out and reported.
- Safe mode.
- An example extension to start from.

See [Extensions](EXTENSIONS.md) for the security model and how to write one.

## Interface

- Light, dark and automatic themes.
- Responsive layouts.
- Installable as an app, with an offline page.
- Native popovers and dialogs.
- Cross-document view transitions.
- Print styles.
- Native ES modules and modern CSS, no build step.

## Languages

- English and German.
- Names and descriptions of forums, groups, prefixes, fields, trophies, notices and more
  in every language, with those not translated yet and those whose original changed listed.
- Sections per language (`/de`, `/en`) for boards with several language communities, left
  out of the lists of members who do not read them.
- Pages mirrored for languages that run from right to left, and every message in the
  direction of its own script.
- Language per member, per guest visit or from the browser's `Accept-Language`.
- Times in the time zone of each reader's browser or account.
- Board default language and time zone.
- E-mails in the recipient's language.
- ICU plurals, dates and numbers.
- Tests that keep every translation complete and every phrase the code uses defined.

See [Translating](TRANSLATING.md) for phrase files and adding a language.
