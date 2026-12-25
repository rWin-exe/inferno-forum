<div align="center">

<img src="public/assets/img/favicon.svg" width="76" height="76" alt="Inferno Forum logo">

# Inferno Forum

**Modern community forum software for PHP 8.6**

Fast, secure and accessible discussions on SQLite, MariaDB, MySQL or PostgreSQL,
from an ordinary hosting package to several servers, with no dependencies beyond PHP itself.

[![PHP 8.6](https://img.shields.io/badge/PHP-8.6-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License: MPL 2.0](https://img.shields.io/badge/license-MPL--2.0-1f883d)](LICENSE)
[![Databases](https://img.shields.io/badge/databases-SQLite%20%C2%B7%20MariaDB%20%C2%B7%20MySQL%20%C2%B7%20PostgreSQL-0b7285)](#requirements)
[![PHPStan level 10](https://img.shields.io/badge/PHPStan-level%2010-2a5ea7)](phpstan.neon.dist)
[![Runtime dependencies: none](https://img.shields.io/badge/runtime%20dependencies-none-555555)](composer.json)

[Features](#features) ·
[Quick start](#quick-start) ·
[Web hosting](docs/WEBHOSTING.md) ·
[Deployment](docs/DEPLOYMENT.md) ·
[Architecture](docs/ARCHITECTURE.md) ·
[Security](docs/SECURITY.md) ·
[Performance](docs/PERFORMANCE.md) ·
[API](docs/API.md)

<img src="docs/images/forum-index.png" alt="The list of forums in the light theme" width="900">

</div>

## Overview

Inferno Forum is a complete forum platform: discussions, private conversations,
moderation and administration. It is built from the ground up for PHP 8.6. Pages are
rendered on the server and enhanced progressively in the browser: reading, posting,
replying, reacting and moderating all work with plain links and forms, and scripts add
conveniences such as live updates, previews and autocomplete. The footprint stays small:
no framework, no packages, and no build step for the PHP or the scripts.

- **Secure by default.** Nonce-based Content Security Policy with Trusted Types,
  Argon2id, two-step verification, signed CSRF tokens, strict upload processing and a
  permission system designed against privilege escalation.
- **Fast at scale.** With 646,000 posts, pages take 7 to 18 ms for members and about
  1.5 ms for guests, on any of the databases, and the hot paths stay index-bound as data
  grows.
- **Accessible.** Keyboard-operable components, WCAG 2.1 AA colour contrast in the light
  and dark themes, and layouts that work down to phone width.
- **Portable.** One codebase for SQLite, MariaDB, MySQL and PostgreSQL, from a hosting
  package without a command line to several servers.
- **Multilingual.** English and German are included. Pages follow the language and the time
  zone of each reader's browser; guests can switch the language in the footer, members can
  choose both, and e-mails are written in each recipient's language. Forums, groups and
  whatever else administrators name can have a name in every language, and forums in one
  language a section of their own.
- **Extensible.** Extensions hear the board's events, fill its template hooks and bring
  pages, tables, phrases and files of their own. One that fails is left out and shown in
  the Admin control panel instead of taking the board down.

> **Project status:** in development. The version is 0.1.0 and has not been released yet.
> The features below are complete and covered by the automated test suites described under
> [Quality](#quality), but the software has not yet run in a production deployment.
> **Nothing is kept compatible until the first release:** a board installed from an earlier
> state of the code may have to be installed anew.
> [Known limitations](#known-limitations) are listed below.

## Features

| Area | Capabilities |
| --- | --- |
| **Discussions** | Categories, forums, sub-forums and link nodes · forums where members see only their own threads, for applications or support · forum rules members accept before their first message, and templates for new threads · sticky, locked and sunk threads (new replies no longer bring those back to the top), and announcements in other forums or all of them until an end · thread prefixes with filters · tags with pages across forums that members can follow · question threads with solutions, helpful votes on answers and a most-helpful-first order · community experts per forum, earned from accepted and helpful answers · suggestion forums, where members vote for what they want and the team answers with a status everyone who voted hears about · article forums, listed as cards with cover, teaser and reading time, where any thread can become an article · thread fields a forum asks for, such as a price, a condition or a version, shown above the first post and to filter lists by · highlights of long threads below the opening post · polls · sorting and pagination · per-thread and per-forum unread tracking with "jump to first unread", a list of unread threads and the posts that are new since the last visit marked in the thread · watched threads, forums, forums with their subforums and whole categories, with alerts and optional e-mail that pauses until the member has been back · a catch-up page with the unread replies of watched threads · similar threads while writing a title and below each thread · "Who posted?" for each thread, and the members reading a thread or forum right now · live new-reply updates · answering a post in a new thread, linked both ways · threads written now that appear at a set time · "What's new" feed with unanswered and popular threads, and the best posts of a time or of one of the board's years |
| **Writing** | Markdown with forum blocks (quotes, spoilers, code with syntax highlighting for 26 languages, tables, task lists) · @mentions of members, and of groups that allow it · quoting whole posts or a selection, collected across pages · emoji by name, with a picker, a search in the reader's language and pictures of the board's own · image and file attachments with thumbnails, in posts and private messages, large photos scaled down in the browser before they are uploaded, and a page of one's own files with the upload space each group allows · animated GIFs with a play and pause button · players from YouTube, Vimeo, Twitch, PeerTube, Spotify and SoundCloud that load only after consent, videos with their preview frame served by the board · cards for links on a line of their own: to the board's threads, posts, forums and members with what each reader may see, and optionally to pages elsewhere, read by the board so that readers' browsers contact nobody · server-side preview · a formatting help page with examples the board renders itself · drafts saved while typing, with their files · quick reply and inline editing · edit history with restore |
| **Community** | Reactions that administrators add, weigh and retire, with the names of who gave them below each post, and reaction scores · trophies with points, earned automatically for messages, reactions, mentions and more · bookmarks with notes · ignoring members and forums · following members, with a tab of what they write · profile posts, with the member choosing who may write · member list with search by name, and profiles · custom profile fields with their own audience, optionally beside posts · avatars, signatures that readers can hide, custom titles and titles by message count · birthdays for members who share them · groups that members join at once, on request or by invitation, run by the members who lead them · a team page · who's online, with the record of most visitors at once · alerts for mentions, quotes, replies, reactions, followers, new threads of followed members and moderation, each of which members can turn off, with the replies in a thread and the reactions to a post summed up in one alert until it is read · e-mail right away or as daily or weekly summaries, with one-click unsubscribe · push notifications in the browser, encrypted end to end (Web Push with VAPID) · multi-participant private conversations where new messages appear by themselves, that members can star and sort into folders and their starter can close |
| **Search** | Full-text search on every supported database (SQLite FTS5, PostgreSQL `tsvector`, InnoDB `FULLTEXT`) with forum, author, type and sort filters, in titles only, or within one thread; quoted posts are not indexed a second time, and snippets never show what a spoiler hides |
| **Discovery** | Threads the team features, above the forum list and on a page of their own · a start page of the forum list, the latest threads or the featured ones · Atom feeds for the board, each forum, each tag and the featured threads · XML sitemap · robots.txt · optional IndexNow for search engines that take part · schema.org `DiscussionForumPosting` and breadcrumbs · Open Graph link previews, all limited to what guests may see · comments for other websites: a thread's replies below the pages of a blog or manual, with one line of code and without cookies |
| **Accounts** | E-mail verification · password reset · registration check without third parties (proof of work in the browser, or a question without JavaScript) · registration for everyone, by invitation only, or closed · invitation links from members and from the board, with an end, a number of places and a group, also as a QR code to print · guests write first and sign up afterwards, and the text is posted under their new name · passkeys (WebAuthn) for passwordless log-in · sign-in with GitHub, Discord and OpenID Connect providers (Google, Microsoft Entra ID, GitLab, Keycloak, …), optionally also to create an account · TOTP two-step verification with recovery codes, required for staff if the board wants · e-mail alerts for sign-ins from new browsers · confirmed e-mail changes · username changes with the old name reserved · "stay signed in" with token-theft detection · active session management · confirming again (password, authenticator code, passkey or an e-mailed link) before the Admin control panel and changes to how an account is reached · API keys members make for their own account, where their group may |
| **Privacy** | Download of one's personal data as a ZIP of JSON files, also for members who may no longer view the board · account deletion by the member after a grace period, or at once by an administrator, with content kept under "Deleted member" or removed · IP addresses removed after a configurable period · images from other sites served by the board, so that readers' browsers never contact those sites (or loaded only on request) · versioned terms and privacy policy that members accept at registration and again after changes of substance, with a note on what changed, every earlier version readable and the number of members who accepted each |
| **Moderation** | Batch changes to threads or members found by criteria, previewed and then run in the background with a progress page · macros that do several steps at once (move, prefix, tags, pin, sink, a reply from a template, lock), on one thread or on many · saved replies, a moderator's own or shared with the team, with the thread's details filled in · an approval queue for posts that says why each one waits, with a reason to the author when one is rejected · a queue for registrations, with the applicant's note · posts held for approval once enough established members reported them · an inbox for the contact form, where the team replies by e-mail from the board's address, adds notes and hands messages on · inline moderation of many threads or posts · merging threads, moving and splitting posts · spam cleaner that also removes unanswered private conversations and blocks the account's addresses from registering for a while, unless established members use them too · word filter and blocked e-mail domains · soft and hard deletion with restore · move, rename, lock and stick, now or at a planned time · reply bans for one member in one thread · thread history between the posts · reports about posts, messages and members, with discussion threads, assigned to one moderator · removing what does not belong in a member's profile · member case files with staff notes, bans, warnings, reports and account changes on one timeline · shared IP addresses across accounts · staff e-mails about new work, summarised when busy · warnings from prepared reasons, with points, expiry, notes for the member, the team and under the post, steps that hold posts or ban, and withdrawal · moderator log · IP visibility by permission · temporary and permanent bans |
| **Administration** | Runs on an ordinary hosting package, at the top of a website or in a directory of one · installer and updates in the browser or on the command line · background tasks from cron, an address or visits · backups of the database and files into one ZIP, optionally encrypted, that restores into any of the three databases, also to move a board between them · import from phpBB 3.0–3.3, MyBB 1.8, SMF 2.0–2.1, NodeBB 3–4 (MongoDB, Redis or PostgreSQL), Flarum 1–2, Discourse 2.8 and later, Vanilla 2 and later, XenForo 1.2–2.3, IP.Board 3 and Invision Community 4–5, vBulletin 3.6–5, Burning Board 2–4 and WoltLab Suite Forum 5–6, FluxBB 1.4–1.5, PunBB 1.3–1.4, bbPress 2.2 and later, and wpForo 1.5–3.2 (both with BuddyPress) with passwords, connected accounts, permissions and redirects of old addresses · a checklist for setting up a new board, whose steps tick themselves · system status with checks and recent errors · board settings · appearance editor (any accent colour or a ready-made one, background tone and corners with automatic contrast checks that change a colour only where text would become hard to read, logos for light and dark, site icon, colour scheme for visitors, custom CSS) · notices for everyone, guests, chosen groups, the team or newcomers, with start and end times · pages of the board's own (legal notice, rules, FAQ) in Markdown, per language, for everyone, members or the team, in the footer or the menu, with every version kept · any text of the interface and the e-mails changed per language, with placeholders checked and changed originals flagged after updates · a contact form for everyone or members only, protected like registration · forum and tag management · groups with Allow / Revoke / Never permissions that inherit through the forum tree, an explanation of why a member, group or guest may or may not do something, level by level, and a read-only look at the board as a group or guests see it, and name colours that stay readable in both themes · delegated admin rights · a search over the Admin control panel's pages, settings and records · automatic promotions into groups · REST API for reading, search, posting, reactions, alerts, moderation and administration, with scoped keys and an OpenAPI description · signed webhooks · member management · rebuild tools · maintenance mode with a message and an expected end · admin log with the values before and after each change · background tasks and a test e-mail on the system page · dashboard |
| **Extensions** | Installed, updated, turned off and uninstalled in the Admin control panel or on the command line · events, including refusing or holding back posts before they are saved · template hooks · pages, database migrations, phrases, stylesheets and scripts, cron tasks and commands · requirements on the board, PHP and other extensions checked before every step · clashing pages refused · a failing extension left out and reported · safe mode · an example extension to start from |
| **Interface** | Light, dark and automatic themes · responsive layouts · installable as an app, with an offline page · native popovers and dialogs · cross-document view transitions · print styles · native ES modules and modern CSS, no build step |
| **Languages** | English and German · names and descriptions of forums, groups, prefixes, fields, trophies, notices and more in every language, with those not translated yet and those whose original changed listed · sections per language (`/de`, `/en`) for boards with several language communities, left out of the lists of members who do not read them · pages mirrored for languages that run from right to left, and every message in the direction of its own script · language per member, per guest visit or from the browser's `Accept-Language` · times in the time zone of each reader's browser or account · board default language and time zone · e-mails in the recipient's language · ICU plurals, dates and numbers · tests that keep every translation complete and every phrase the code uses defined |

## Screenshots

<table>
  <tr>
    <td valign="top" width="62%">
      <img src="docs/images/thread-dark.png" alt="Thread view in the dark theme"><br>
      <sub>Thread view, dark theme</sub>
    </td>
    <td valign="top" width="38%" rowspan="2">
      <img src="docs/images/mobile.png" alt="Forum view on a phone"><br>
      <sub>Phone layout</sub>
    </td>
  </tr>
  <tr>
    <td valign="top">
      <img src="docs/images/admin-permissions.png" alt="Group permissions in the Admin control panel"><br>
      <sub>Group permissions in the Admin control panel</sub>
    </td>
  </tr>
</table>

## Requirements

| Component | Requirement |
| --- | --- |
| PHP | **8.6.x** with `ctype`, `dom`, `fileinfo`, `gd` (JPEG and WebP), `intl`, `mbstring`, `openssl`, `pdo`, `sodium`, `uri` and `zip`; OPcache in production |
| Database | SQLite 3.35+ with FTS5, MariaDB 10.11, MySQL 8.0 or PostgreSQL 16 (the tested versions) |
| Web server | An ordinary [hosting package](docs/WEBHOSTING.md) with Apache or LiteSpeed, nginx with PHP-FPM ([configurations included](deploy/)), the [container image](docs/CONTAINER.md), or any server that routes requests to `public/index.php` |

PHP 8.6 is a hard requirement: the code uses language features introduced in 8.6.

## Quick start

**On a hosting package:** download the code as a ZIP file, upload it, point your domain at
the directory `public/`, and open its address: the installer does the rest. There is nothing
to build, and no command line is needed. [The guide](docs/WEBHOSTING.md) has the details.

**On your own computer:**

```sh
git clone https://github.com/rWin-exe/inferno-forum.git && cd inferno-forum
bin/inferno install --env=development --db=sqlite --url=http://127.0.0.1:8080
bin/inferno demo:seed      # optional sample content
bin/inferno serve          # http://127.0.0.1:8080
```

The installer asks for anything not passed as an option (board title, administrator
account, database credentials) and writes `config/local.php`. That file contains the
application key and must never be committed.

You can also install in the browser: run `bin/inferno serve` without installing and open
the address. Until `config/local.php` exists, every page shows the installer. It asks
for a token from `storage/install-token.txt` (`bin/inferno setup:token` prints it), so
only someone with access to the server's files can install. It sets the board up for
production; for development, set `'env' => 'development'` in `config/local.php` afterwards.

The optional demo content creates members `demo1@example.com` to `demo11@example.com`.
Each one signs in with the password `demo-password-N!`, where N is the number in the
address.

**Or run it in a container.** [`compose.yaml`](compose.yaml) starts the board with
PostgreSQL:

```sh
echo "INFERNO_DB_PASSWORD=$(openssl rand -hex 24)" > .env
docker compose up -d --build
docker compose logs web        # shows the install token
```

Then open <http://localhost:8080> and follow the installer; the database comes from
`compose.yaml`. Settings such as e-mail, Redis or a bucket can be given the same way, as
`INFERNO_*` variables or secret files. See [CONTAINER.md](docs/CONTAINER.md).

## Deployment

[On a hosting package](docs/WEBHOSTING.md) is the guide for web space without a server of your
own. The [deployment guide](docs/DEPLOYMENT.md) covers a server step by step:
PHP-FPM and nginx with the configurations in [`deploy/`](deploy/), TLS and reverse proxies,
SMTP, cron, upgrades, backups and multi-server setups. The tuning recommendations are
backed by benchmark measurements; see [performance](docs/PERFORMANCE.md). The
[container guide](docs/CONTAINER.md) covers the image: settings, a reverse proxy, updates
and backups.

## Command-line reference

| Command | Purpose |
| --- | --- |
| `bin/inferno install` | Create the configuration, database schema and first administrator |
| `bin/inferno upgrade` | After deploying new files: apply database migrations and renew compiled caches |
| `bin/inferno migrate [--status]` | Apply (or list) pending database migrations |
| `bin/inferno setup:token` | Show the token that the installer or the update page in the browser asks for |
| `bin/inferno extension [install\|update\|enable\|disable\|uninstall <vendor/name>]` | List extensions, or change one (see [Extensions](docs/EXTENSIONS.md)) |
| `bin/inferno import phpbb\|mybb\|smf\|nodebb\|flarum\|discourse\|vanilla\|xenforo\|invision\|vbulletin\|woltlab\|fluxbb\|punbb\|bbpress\|wpforo` | Import a phpBB, MyBB, SMF, NodeBB, Flarum, Discourse, Vanilla, XenForo, Invision Community, vBulletin, WoltLab, FluxBB, PunBB, bbPress or wpForo forum into a freshly installed board (see [Importing another forum](docs/IMPORT.md)) |
| `bin/inferno cron` | Periodic maintenance; schedule every 5–15 minutes (without a command line, [an address or visits](docs/WEBHOSTING.md#4-have-the-background-tasks-run) do it) |
| `bin/inferno storage:check` | Write, read and remove a test file where the board keeps files (disk or bucket) |
| `bin/inferno storage:copy [--to-local] [--dry-run]` | Copy attachments, avatars and the board's look into the S3 bucket, or back (see [Files in a bucket](docs/DEPLOYMENT.md#files-in-a-bucket)) |
| `bin/inferno queue:work` | Optional worker that sends queued e-mails as they arrive (`--once` stops when the queue is empty) |
| `bin/inferno cache:clear` | Delete compiled templates, routes, phrases and cached data |
| `bin/inferno views:warm` | Precompile all templates during deployment |
| `bin/inferno routes` | List all HTTP routes |
| `bin/inferno key:generate` | Print a new application key |
| `bin/inferno serve` | Run the PHP development server |
| `bin/inferno demo:seed` | Create demo content (refused in production unless `--force` is given) |
| `bin/inferno bench:seed [--members=1000] [--threads=5000] [--replies=10]` | Fill a test board with many members, threads and posts for load tests (always refused in production) |
| `bin/inferno user:reset-two-step <username>` | Turn off two-step verification for a member who lost their authenticator and recovery codes (see [Account recovery](docs/DEPLOYMENT.md#12-account-recovery)) |
| `bin/inferno admin:grant <username>` | Make a member a full administrator, for a board whose administrators locked themselves out |

## Quality

| Area | Result |
| --- | --- |
| Automated tests | 2,952 tests pass on SQLite, PostgreSQL 16 and MariaDB 10.11 (the 1,292 integration tests run against each database, each checking every page it receives for broken ids, references and unnamed controls and every answer of the REST API against its OpenAPI description, and the forum tests checking afterwards that every counter equals a recount). The integration tests also pass on MySQL 8.0, and on a board in a directory of a website; the Redis tests run against Redis 7.0, and the S3 client against a stand-in for S3 and against Garage 2.1 |
| Static analysis | PHPStan level 10, the strictest, reports no errors, without a baseline or ignored errors. TypeScript 7.1 in strict mode reports none in the browser scripts either; it reads their JSDoc comments and compiles nothing |
| Continuous integration | GitHub Actions is set up to run PHPStan and the test suites on PHP 8.6 against SQLite, PostgreSQL 16, MariaDB 10.11 and MySQL 8.0, with Redis 7, on every push; a second workflow builds the container image and tries it when its files change |
| Browser tests | A Playwright suite in the repository (`tests/Browser`, also a CI job) opens 169 pages as a guest, a member and an administrator, at desktop width and at 320 px, in the light and dark schemes and in English and German, checks at both widths that they have room for longer words and run from right to left, and walks posting, replying, editing, reacting, searching, starting a conversation, messages and files arriving in an open one, announcing a thread in every forum, featuring a thread, sinking one, saved replies and macros, approving and rejecting posts, joining a group, registering through an invitation, writing before registering, voting for a suggestion and answering it, writing an article with a cover, saying what a forum's thread fields ask for and filtering by it, keeping uploaded files with a draft and taking them out of a post, posting a link that becomes a card, writing with emoji an administrator adds, showing the comments of a thread on another website, a batch change, naming a forum in another language, a section in one language, and settings, also without JavaScript. Every run must show no console errors, exceptions, CSP or Trusted Types violations, and no page may stick out sideways on a phone |
| Accessibility | In the same suite, axe-core 4.10 reports no WCAG 2.2 A/AA violations on any of those pages in any of the four views. Automated checks only; there has been no manual screen-reader audit yet |
| Security review | Two independent code reviews, one of authentication and access control and one of content handling and injection, both performed with automated tooling rather than as a third-party audit. Every finding is fixed and covered by a regression test ([details](docs/SECURITY.md#review)). |
| Performance | With 645,765 posts on 4 vCPUs, members' pages take 7 to 18 ms and a server sends 250 to 500 of them per second; guests get kept pages in 1.1 to 1.6 ms, 900 to 2,800 per second ([details](docs/PERFORMANCE.md)) |

These results were last verified on PHP 8.6.0. Integration tests exercise the complete
HTTP stack (routing, middleware, sessions, CSRF protection, templates) against a real
database. To run the checks locally:

```sh
tools/install.sh                                  # downloads and GPG-verifies PHPUnit and PHPStan
php tools/phpunit.phar                            # unit and integration tests (SQLite)
INFERNO_TEST_DB=pgsql php tools/phpunit.phar --testsuite Integration
INFERNO_TEST_DB=mysql php tools/phpunit.phar --testsuite Integration
php -d memory_limit=1G tools/phpstan.phar analyse
cd tests/Browser && npm ci --ignore-scripts && npx playwright test --trace off   # browser suite
```

The PostgreSQL and MariaDB runs expect a database named `inferno_test` that the user
`inferno` can access. Override the connection with the `INFERNO_TEST_DB_HOST`,
`INFERNO_TEST_DB_PORT`, `INFERNO_TEST_DB_NAME`, `INFERNO_TEST_DB_USER` and
`INFERNO_TEST_DB_PASSWORD` variables. With `INFERNO_TEST_DIRECTORY=/board-4711`, the
integration tests run on a board in a directory of a website.
The Redis tests run when `INFERNO_TEST_REDIS` names a Redis (`127.0.0.1:6379`), with
`INFERNO_TEST_REDIS_PASSWORD` if it needs one; otherwise they are skipped. The tests
against a real S3-compatible service run when `INFERNO_TEST_S3_ENDPOINT`,
`INFERNO_TEST_S3_REGION`, `INFERNO_TEST_S3_BUCKET`, `INFERNO_TEST_S3_KEY` and
`INFERNO_TEST_S3_SECRET` name one (`INFERNO_TEST_S3_PATH_STYLE=0` for addresses with the
bucket in the host name); they write only under a prefix of their own and remove what
they wrote.

## Documentation

| Document | Contents |
| --- | --- |
| [Architecture](docs/ARCHITECTURE.md) | Request lifecycle, kernel, routing, templates, database layer, permissions, content pipeline |
| [Hosting packages](docs/WEBHOSTING.md) | Installing and running a board on web space, without a command line |
| [Deployment](docs/DEPLOYMENT.md) | Installation on a server, configuration, upgrades and backups |
| [Container](docs/CONTAINER.md) | The container image: compose, settings, reverse proxy, updates, backups, hardening |
| [Importing](docs/IMPORT.md) | Moving a phpBB, MyBB, SMF, NodeBB, Flarum, Discourse, Vanilla, XenForo, Invision Community, vBulletin, WoltLab, FluxBB, PunBB, bbPress or wpForo forum over: what is carried over, passwords, permissions, old addresses |
| [Comments for other websites](docs/EMBEDDING.md) | Showing a thread's replies below the pages of a blog or manual: setup, options, privacy, security |
| [Permissions](docs/PERMISSIONS.md) | Groups, Allow, Revoke and Never, how the board decides, every permission with its defaults, recipes for common setups |
| [Translating](docs/TRANSLATING.md) | Phrase files, writing translatable code, the checks, adding a language, German style |
| [Security](docs/SECURITY.md) | Security controls, review results and accepted risks |
| [Performance](docs/PERFORMANCE.md) | Benchmark methodology and results, tuning guidance |
| [API](docs/API.md) | The REST API (keys, scopes, endpoints, errors, limits) and webhooks (events, signatures, delivery) |
| [Extensions](docs/EXTENSIONS.md) | Writing and managing extensions: security model, layout, updates, events, template hooks, pages, migrations, files |
| [Roadmap](docs/ROADMAP.md) | What comes next, and why |
| [Contributing](CONTRIBUTING.md) | Development setup, coding standards and pull requests |
| [Changelog](CHANGELOG.md) | Release history |

## Project layout

```text
bin/inferno           Command-line entry point
config/               Installation configuration (local.php is generated and git-ignored)
database/migrations/  Schema migrations, written against a dialect-neutral schema builder
deploy/               nginx, PHP-FPM and php.ini configurations, and those of the container image
docs/                 Architecture, deployment, security and performance documentation
examples/extensions/  An example extension to start from
extensions/           Installed extensions, one directory each (not tracked, except its README)
public/               Web root: front controller and static assets
resources/            Templates (resources/views) and translations (resources/lang)
src/                  Application source (namespace Inferno\)
storage/              SQLite database, caches, logs and uploads (must be writable)
tests/                PHPUnit unit and integration tests
tools/                Build helpers and verified tool archives
Dockerfile            The container image (docs/CONTAINER.md)
compose.yaml          The image with PostgreSQL
```

## Known limitations

The [roadmap](docs/ROADMAP.md) says what comes next.

- English and German ship. Pages are mirrored for scripts that run from right to left, but
  nobody who reads one every day has reviewed them yet.
- There is no rich-text (WYSIWYG) editor. The REST API leaves
  permissions, settings and the team's own accounts to the Admin control panel on purpose.
- Of other forum software, phpBB, MyBB, SMF, NodeBB, Flarum, Discourse, Vanilla,
  XenForo, Invision Community, vBulletin, WoltLab, FluxBB, PunBB, bbPress and wpForo can be
  imported. The importers are tested with forums rebuilt after each software's tables.
  Those for Vanilla, XenForo, Invision, vBulletin and WoltLab rest on what import tools say
  about these tables, since their source is not (or no longer) public
  ([Vanilla](docs/IMPORT.md#what-is-carried-over-from-vanilla),
  [XenForo](docs/IMPORT.md#what-is-carried-over-from-xenforo),
  [Invision](docs/IMPORT.md#what-is-carried-over-from-invision-community),
  [vBulletin](docs/IMPORT.md#what-is-carried-over-from-vbulletin),
  [WoltLab](docs/IMPORT.md#what-is-carried-over-from-woltlab)), and those for
  [bbPress](docs/IMPORT.md#what-is-carried-over-from-bbpress) and
  [wpForo](docs/IMPORT.md#what-is-carried-over-from-wpforo) have not met a real website
  yet.
- Extensions are trusted PHP code without a sandbox, installed from files on the server;
  there is no directory of extensions to browse or upload from. They fill the template
  hooks and hear the events the board offers so far ([details](docs/EXTENSIONS.md#limitations)).
- With several web servers, files go to an S3-compatible bucket (or shared storage) and
  the data cache to Redis; memcached is not supported. The board sends files from a
  bucket itself, so downloads pass through the web servers (a CDN in front helps), and
  running several servers has not been benchmarked.
- Forums sorted by replies, views or title sort all of their threads for every page, which
  takes up to half a second at 300,000 threads. The usual order by the last post does not.
- AVIF uploads are accepted only where PHP's GD extension can re-encode them.
- Searching one thread for a word that occurs in a large share of all posts is fast on
  PostgreSQL, but on SQLite and MariaDB it takes about as long as searching the whole
  board for that word, or longer: about a second on MariaDB with 300,000 search entries
  and the word in a third of them. Rarer words take milliseconds everywhere.
- Similar threads are found by their titles alone; common words are left out for English
  and German only.
- IndexNow announces threads that leave public view only when a moderator deletes or
  moves them; threads removed with a deleted account, merged into another or hidden by a
  change of forum permissions are noticed by search engines on their next visit.
- Hosting packages were imitated with Apache and PHP's three ways to run under it; the board
  has not run at a real provider or on LiteSpeed yet. Importing another forum, and backups
  made by the board itself, need a command line.
- The container image is not published to a registry yet: build it from the repository.
  It has been tried on x86-64 only, and not with several containers serving one board.
- Push notifications are tested against the worked example of RFC 8291 and a simulated
  push service, not yet against the live push services of Chrome, Firefox, Safari and
  Edge (the development environment's browser has no push service).
- Signing in with GitHub and Discord is tested against simulated services that answer as
  their documentation describes, not yet with a client registered there.

## Contributing

Contributions are welcome. Please read the [contributing guide](CONTRIBUTING.md) for the
development setup, coding standards and the checks a pull request must pass.

## Security

Please report vulnerabilities privately, as described in the
[security policy](SECURITY.md). Do not open public issues for them.

## License

Inferno Forum is released under the [Mozilla Public License 2.0](LICENSE). It includes
icons from [Lucide](https://lucide.dev), licensed under ISC
(see [`public/assets/img/LICENSE-lucide.txt`](public/assets/img/LICENSE-lucide.txt)).
