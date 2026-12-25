# Roadmap

This document describes where Inferno Forum is going and what it stays away from. What it
can do today is in the [README](../README.md#features) and, in detail, in the
[changelog](../CHANGELOG.md).

It started with a comparison with the established commercial forum platforms (XenForo,
Invision Community and WoltLab Suite) and with asking why those products have stayed in
demand for well over a decade. Later the comparison took in NodeBB, Discourse, Flarum,
Vanilla, vBulletin, phpBB, MyBB and SMF. The goal is not to copy them. Every feature is
shaped by the principles below, and some deliberately differ from what the established
products do.

## Principles

A feature ships only if it keeps these intact:

- **Private by default.** No requests to third parties unless an administrator enables
  them and the visitor agrees. Personal data such as IP addresses has a retention period.
- **Secure by default.** New input paths go through the same validation, permission
  checks, CSRF protection and Content Security Policy as everything else.
- **Usable without JavaScript.** Scripts make things faster and nicer; the plain form
  still works.
- **Accessible.** WCAG 2.1 AA in the light and dark themes, including any colours that
  administrators choose.
- **No runtime dependencies.** PHP 8.6 and its bundled extensions only.
- **Portable and tested.** Every feature works on SQLite, MariaDB and PostgreSQL and is
  covered by integration tests on all three.
- **Fast.** Common pages stay index-bound; a feature that costs every visitor time needs
  a very good reason.

## What made the established platforms last

1. **Moderation that scales.** Bulk moderation, warnings with consequences, spam
   cleaners, edit histories and approval queues let a few volunteers look after a large
   community. Communities choose software that makes moderation cheap.
2. **Reasons to come back.** Watched content, alerts, e-mail digests, push notifications,
   reactions and recognition (solutions, trophies) keep members returning.
3. **Structure for content.** Prefixes and tags, question threads with solutions, polls
   and featured content help members organise and find discussions, and help search
   engines index them.
4. **An ecosystem.** Add-ons, styles and APIs let each community adapt the software. The
   marketplaces around these products are a large part of their value.
5. **A way in and a way forward.** Importers from other software, web installers and
   smooth upgrades lower the cost of switching and of staying.
6. **Search visibility.** Clean URLs, sitemaps and structured data make forum content
   findable, which is how most communities grow.
7. **Trust and compliance.** Quick security fixes and, in Europe in particular, data
   protection tools: data export, account deletion and consent for external content.

## What comes next

The first release will be 0.1.0. Until then nothing is kept compatible with earlier states
of the code; from then on, boards are updated from version to version.

These candidates have no order yet:

- **A live service for boards on a server of their own**: one small process keeps a
  connection to each reader open and tells them at once about replies and alerts. Under
  PHP-FPM every open connection would hold a worker, so without the service pages go on
  asking at intervals while they are visible.
- **More languages**, each only once its translation has been reviewed. Open to
  contributions, see [Translating](TRANSLATING.md).
- **Permissions and alerts of an extension's own**, and **uploads in pieces**, for files
  larger than the server takes in one request.
- The board as a sign-in provider for other applications, and confirming a sensitive
  action through the provider one signed in with.
- **Importing and making backups in the browser**, for hosting packages without a command
  line.
- E-mails to groups.
- Saved filters as forums.
- A leaderboard.
- Completing one's profile.
- Posting anonymously in chosen forums.
- A minimum age at registration.
- A check for modified files.
- An external search engine such as OpenSearch.

Outside the development environment:

- The importers with real forums, above all those for Vanilla, XenForo, Invision Community,
  vBulletin and WoltLab, whose source is not public.
- Web push against the live push services of the major browsers.
- A board on the hosting packages of real providers, and on LiteSpeed.
- A benchmark with several web servers sharing one board.
- A published container image for x86-64 and ARM.

## Not planned for the core

- **A WYSIWYG editor.** The Markdown editor with toolbar, preview and drafts stays: posts
  remain portable plain text, and the core stays small.
- **Paid subscriptions, shop, chat, blogs, galleries and calendars.** In the established
  platforms these are products of their own. They belong in extensions.
- **A marketplace or installing extensions from the browser.** Extensions run with the
  board's rights, so they are put on the server by whoever runs it, as files.
- **Thread ratings, down-votes and reputation points.** Reactions with weights and
  helpful votes say more than a star rating, and down-votes tend to punish unpopular
  opinions rather than poor posts.
- **Infinite scrolling.** Page numbers keep addresses stable, let readers find their
  place again and work with assistive technology.
- **Read receipts for private messages.** Whether and when someone read a message is
  theirs to tell.
- **Signing in as another member.** Administrators see the board as a group or as a
  guest, read-only, instead of acting in someone else's name.
- **Discouraging members in secret**, with artificial delays and errors (XenForo's
  "discouragement"): moderation should be visible to the member it concerns.
- **Post icons, forum passwords, "send this thread to a friend", Jabber notifications and
  bumping one's own thread.** Prefixes, permissions, sharing links and push
  notifications do these jobs better, and e-mail to strangers invites abuse.
- **Third-party spam services and advertising scripts.** They would send visitors' data
  elsewhere and break the Content Security Policy.
