<div align="center">

<img src="public/assets/img/favicon.svg" width="76" height="76" alt="Inferno Forum logo">

# Inferno Forum

**Modern community forum software for PHP 8.6**

Fast, secure and accessible discussions on SQLite, MariaDB, MySQL or PostgreSQL,
from an ordinary hosting package to several servers, with no dependencies beyond PHP itself.

[![PHP 8.6](https://img.shields.io/badge/PHP-8.6-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Status: Pre-release](https://img.shields.io/badge/Status-Pre--release-orange)](docs/ROADMAP.md)
[![License: MPL 2.0](https://img.shields.io/badge/License-MPL--2.0-1f883d)](LICENSE)
[![Databases](https://img.shields.io/badge/Databases-SQLite%20%C2%B7%20MariaDB%20%C2%B7%20MySQL%20%C2%B7%20PostgreSQL-0b7285)](#requirements)
[![PHPStan level 10](https://img.shields.io/badge/PHPStan-Level%2010-2a5ea7)](phpstan.neon.dist)
[![Runtime dependencies: none](https://img.shields.io/badge/Runtime%20dependencies-None-BBB)](composer.json)
[![CI](https://github.com/rWin-exe/inferno-forum/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/rWin-exe/inferno-forum/actions/workflows/ci.yml)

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

**Why Inferno Forum:**

- **Nothing beyond PHP.** No framework, no Composer packages and no build step for the
  PHP or the browser scripts; it runs on an ordinary hosting package without a command
  line and scales to several servers.
- **Fast at scale.** Hot paths stay index-bound as data grows, on any of the supported
  databases; see [performance](docs/PERFORMANCE.md) for benchmarks and tuning.
- **Accessible and secure by default.** Keyboard-operable components and WCAG 2.1 AA
  colour contrast in both themes; nonce-based Content Security Policy with Trusted Types,
  Argon2id, passkeys, two-step verification and a permission system designed against
  privilege escalation.
- **Multilingual.** English and German ship; forums, groups and whatever else
  administrators name can have a name in every language, forums in one language form a
  section of their own, and pages and e-mails follow each reader's language and time zone.
- **Extensible.** Extensions add events, template hooks, pages, tables, phrases and files.
  One that fails is left out and shown in the Admin control panel instead of taking the
  board down.

> **Project status:** in development. The version is 0.1.0 and has not been released yet.
> The features listed in [docs/FEATURES.md](docs/FEATURES.md) are complete and covered by
> the automated test suites described under [Quality](#quality), but the software has not
> yet run in a production deployment.
> **Nothing is kept compatible until the first release:** a board installed from an earlier
> state of the code may have to be installed anew.
> [Known limitations](#known-limitations) are listed below.

## Features

The short tour below gives an overview; [docs/FEATURES.md](docs/FEATURES.md) lists every
capability with the details.

- **Discussions:** categories, forums, sub-forums and link nodes; prefixes, tags, polls,
  question threads with solutions, suggestion voting, article forums and thread fields;
  unread tracking, watched content, similar threads and live new-reply updates.
- **Writing:** Markdown with forum blocks, syntax highlighting for 26 languages and task
  lists; mentions, quoting, emoji, attachments with thumbnails; media loaded only after
  consent; link cards; preview, drafts and edit history.
- **Community:** reactions, trophies, bookmarks, follows, profile posts, custom profile
  fields, groups, birthdays, alerts, e-mail digests, Web Push and private conversations.
- **Search:** full-text search on every supported database, with forum, author, type and
  sort filters, title-only search and search within one thread.
- **Discovery:** featured threads, a selectable start page, Atom feeds, XML sitemap,
  robots.txt, IndexNow, structured data, Open Graph previews and comments for other
  websites.
- **Accounts:** e-mail verification and password reset; registration for everyone, by
  invitation or closed; passkeys, GitHub/Discord/OpenID Connect sign-in, TOTP, session and
  API-key management, and security checks before sensitive changes.
- **Privacy:** personal data export, account deletion, configurable IP retention, an image
  proxy that keeps readers' browsers from contacting other sites, and versioned terms and
  privacy policy.
- **Moderation:** approval and report queues, batch changes, macros, saved replies, spam
  cleaner, warnings with consequences, bans, member case files and a moderator log.
- **Administration:** browser installer and updates, backups and restore, imports from
  other forum software, appearance editor, notices, pages, permissions, REST API,
  webhooks, system status and a setup checklist.
- **Extensions:** events, template hooks, pages, migrations, phrases, stylesheets and
  scripts, cron tasks and commands, with dependency checks, safe mode and an example
  extension.
- **Interface:** light, dark and automatic themes, responsive layouts, installable as an
  app with an offline page, native popovers and dialogs, print styles, no build step.
- **Languages:** English and German, translatable names and descriptions, per-language
  sections, right-to-left scripts, per-reader language and time zone, ICU plurals and
  translation checks.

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

On Windows, call the command-line tool through PHP: `php bin/inferno install ...` (and the
same for every `bin/inferno` command below).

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
| `bin/inferno import <platform>` | Import another forum's content into a freshly installed board (supported platforms in [Importing another forum](docs/IMPORT.md)) |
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
| Automated tests | 2,952 tests pass on SQLite, PostgreSQL 16 and MariaDB 10.11: 1,292 integration tests run against each database, checking every page for broken ids, references and unnamed controls, every REST API answer against its OpenAPI description, and every counter against a recount. Integration tests also pass on MySQL 8.0 and on a board in a directory of a website; the Redis tests run against Redis 7.0 and the S3 client against a stand-in for S3 and against Garage 2.1 |
| Static analysis | PHPStan level 10, the strictest, reports no errors, without a baseline or ignored errors. TypeScript 7.1 in strict mode reports none in the browser scripts either; it reads their JSDoc comments and compiles nothing |
| Continuous integration | GitHub Actions runs PHPStan and the test suites on PHP 8.6 against SQLite, PostgreSQL 16, MariaDB 10.11 and MySQL 8.0, with Redis 7, and the browser suite on every push; a second workflow builds and tries the container image when its files change |
| Browser tests | A Playwright suite (`tests/Browser`, also a CI job) opens 169 pages as a guest, a member and an administrator at desktop width and 320 px, in light and dark themes and in English and German, checks that pages have room for longer words and run from right to left, and walks the main flows: posting, replying, editing, reacting, searching, conversations, moderation, registration and invitations, suggestions, articles, thread fields, uploads and drafts, link cards, custom emoji, embedded comments, batch changes, language sections and settings, also without JavaScript. Every run must show no console errors, exceptions, CSP or Trusted Types violations, and no page may stick out sideways on a phone |
| Accessibility | In the same suite, axe-core 4.10 reports no WCAG 2.2 A/AA violations on any of those pages in any of the four views. Automated checks only; there has been no manual screen-reader audit yet |
| Security review | Two independent code reviews, one of authentication and access control and one of content handling and injection, both performed with automated tooling rather than as a third-party audit. Every finding is fixed and covered by a regression test ([details](docs/SECURITY.md#review)) |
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
| [Features](docs/FEATURES.md) | The complete list of what the board can do, area by area |
| [Architecture](docs/ARCHITECTURE.md) | Request lifecycle, kernel, routing, templates, database layer, permissions, content pipeline |
| [Hosting packages](docs/WEBHOSTING.md) | Installing and running a board on web space, without a command line |
| [Deployment](docs/DEPLOYMENT.md) | Installation on a server, configuration, upgrades and backups |
| [Container](docs/CONTAINER.md) | The container image: compose, settings, reverse proxy, updates, backups, hardening |
| [Importing](docs/IMPORT.md) | Moving another forum over: supported platforms, what is carried over, passwords, permissions, old addresses |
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
docs/                 Features, architecture, deployment, security and performance documentation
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
