# Architecture

Inferno Forum is one PHP application with no runtime package dependencies. `src/autoload.php`
finds its classes by their names (`Inferno\Forum\Thread` is in `src/Forum/Thread.php`), so
the files run as they are, without an installation step. Each part
(container, router, templates, database layer, formatter) is small and written for this
product, not adapted from a general-purpose framework. This document follows a request
through the system and then describes each subsystem.

## Request lifecycle

```
public/index.php
  └─ Kernel\Application        composition root: config, container, service wiring
       └─ Http\HttpKernel      runs the global middleware pipeline
            ├─ ExceptionBoundary   last-resort error page / log
            ├─ TrustedProxies      client IP and scheme (only from configured proxies)
            ├─ SecurityHeaders     CSP nonce, Trusted Types, frame/referrer/COOP headers
            ├─ CacheGuestPages     answers guests from the page cache, with this request's nonce
            ├─ BootExtensions      starts the extensions that are turned on (see Extensions)
            ├─ StartSession        DB session (lazy for guests) and CSRF secret
            ├─ Authenticate        member + compiled permissions, or guest; remember-me; language
            ├─ ShareViewData       board settings, visitor, theme for templates
            ├─ RenderErrors        validation → redirect back; HTTP errors → themed page
            ├─ MatchRoute          compiled router (single regex per method)
            ├─ VerifyCsrfToken     signed double-submit token + Fetch Metadata check
            ├─ BoardAccess         closed board; "view board" permission (e.g. members-only)
            ├─ LegalAcceptance     members accept a new version of the terms or privacy policy
            ├─ TrackActivity       who's-online, one write per 30 s (members: at once on a new thread or forum)
            └─ RouteDispatcher     route middleware → controller method → Response
  └─ Application::terminate()  after fastcgi_finish_request(): deferred work
                               (alert and e-mail fan-out, thread view counters)
```

Request-scoped services (`Request`, `Session`, `Visitor`) are bound by their middleware.
Resolving one before that throws, so code cannot silently get an empty object.

`public/index.php` first loads `src/needs.php`, which even an old PHP understands and which
says what is missing (PHP 8.6, `intl`, `mbstring`) before anything else can fail.

## Kernel

- **Container** (`Kernel\Container`): autowiring through constructor reflection, with
  singleton and factory bindings, interface bindings and `#[FromConfig('key')]` for scalar
  configuration. What a service asks for is a lazy ghost at first (PHP 8.4): the object is
  there, but it is built, with whatever it asks for itself, when it is first used. A
  controller can so ask for everything its pages need, and each page builds its part of it.
  Two services may need each other, as long as neither uses the other in its constructor.
- **Config** merges `config/*.php` with the generated `config/local.php` (or the file
  `INFERNO_LOCAL_CONFIG` names), then the few settings the environment gives a container
  (`INFERNO_TRUSTED_PROXIES`, `INFERNO_CRON`).
- **BoardAddress** knows where the board is, also in a directory of a website
  (`https://example.com/forum`). Inside the board, paths are the routes' (`Request::path()`,
  `LocalUrl`); addresses that leave it, in pages, redirects, e-mails and cookies, get the
  directory in front (`Router`, `Assets`, `Runtime::address()`).
- **Clock** is injected everywhere instead of calling `time()`. Tests freeze it with
  `FrozenClock`, and `demo:seed` uses it to create realistic timelines.

## Routing

Controllers declare routes with attributes (`#[Get('/threads/{id:int}[/{slug:slug}]',
name: 'thread')]`, `#[RouteGroup]`). `RouteCache` discovers controllers once and writes a
PHP array that OPcache keeps in shared memory. `RouteCompiler` merges each method's
dynamic routes into one regular expression using `(*MARK)` labels, so matching costs
one `preg_match` whatever the number of routes. Named routes generate URLs: `route()`
in templates, `url()` / `redirectTo()` in controllers.

## Templates

`resources/views/**/*.html` use a small Blade-like syntax. `View\TemplateCompiler`
compiles each template to a PHP closure, cached and optionally precompiled with
`views:warm`. `{{ }}` always escapes, `{!! !!}` is raw output and appears in six
audited places. Directives cover control flow, layouts and sections, stacks, includes,
translation (`@t`), permission checks (`@can`), CSRF fields and CSP nonces. Helpers
(`View\helpers.php`) return `SafeHtml` for markup they build themselves, such as avatars,
user links, relative times and icons.

Front end: no build step. `public/assets/js/app.js` loads native ES modules. An import
map fingerprints every module, so `/assets` can be cached immutably. All DOM HTML
insertion goes through one Trusted Types policy (`modules/dom.js`). Every enhancement
(quick reply, inline edit, previews, popovers, autocomplete, live updates) degrades to
links and plain form posts.

## Languages

Phrases live in `resources/lang/<locale>/*.php` and are formatted with ICU
MessageFormat by `I18n\Translator`, which caches each locale's flattened catalogue as a
PHP file (the fallback language underneath, so a missing phrase shows in English rather
than as a key). `I18n\LocaleNegotiator` picks the language for each request in the
`Authenticate` middleware: the member's preference, then a guest's choice from the
footer switch (kept in the session), then the browser's `Accept-Language` header if the
board allows it, and finally the board's default language. Responses therefore vary by
`Cookie` and `Accept-Language`. Dates and numbers use ICU formats for the same locale,
and the client-side code receives the few phrases it needs with the page. Deferred
e-mails switch the translator to each recipient's language while they are rendered.

Names administrators give (forums, groups, notices …) are translated in
`content_translations`. `I18n\ContentTranslations` loads the texts of one locale at a time,
cached, and lays them over the rows repositories read; without a translation the original
stands. The Admin control panel, data exports and webhooks run in `originals()`, which
leaves the translations out. Addresses are built from the original names, so they do not
depend on the reader.

Forums can be in one language (`nodes.language`, inherited from the category above).
`Forum\LanguageSections` takes note in `Authenticate` of who asks for which page; for a
guest who picked no language, the section's language replaces the browser's. Lists of what
is new pass their forums through `listed()`, which leaves out languages the visitor does
not read. This is never a permission: whatever decides about access must not use it.

## Database layer

`Database\Connection` wraps PDO, using the PHP 8.4+ `PDO::connect()` driver subclasses.
It provides typed helpers (`select`, `first`, `scalar`, `insert`, `upsert`,
`insertIgnore`, …), nested transactions through savepoints, expansion of `IN (?)` lists,
a query log, and optional persistent connections. Values always travel apart from the SQL.
PostgreSQL gets what is asked for the first time in a request in one message with its
values; only what is asked again is prepared. `Dialect\{Sqlite,Mysql,Pgsql}Dialect`
encapsulate engine differences: DDL, upsert syntax, identity reset, case-insensitive
matching and planner statistics. `Schema\Blueprint` defines tables in a dialect-neutral
way, and `database/migrations` runs in order through `Migrator`: one file per area makes
all tables, and changes after the first release will be migrations of their own. What a new
board starts with (groups, permissions, forums, reactions, menus, blocks) is in
`Install\DefaultData`.

Conventions:

- Timestamps are integer Unix seconds (`BIGINT`).
- There are no database foreign keys. Integrity is enforced by the services, inside
  transactions.
- Hot aggregates are stored on their rows: reply, post and thread counters, last-post
  data, and message counts. They are updated in the same transaction as the change, and
  `Admin\Maintenance` can rebuild them.
- Unread private conversations are counted from indexed per-participant flags instead of
  a stored counter, so concurrent replies and reads cannot make the badge drift.

## Permissions

`Permission\Permission` is an enum of every permission. Each one has a scope (global or
per-forum) and a bit in a mask. Groups set each permission to *Allow*, *Revoke* or
*Never*, globally and per forum. Forum values inherit through the node tree. *Never*
overrides any Allow from another group.

`PermissionCompiler` resolves each distinct combination of groups into one global mask
plus a mask per forum (`PermissionSet`). Results are stored in `permission_combinations`
and loaded together with the member row in a single join. A permission check is a bitwise
AND. Combinations are versioned by a hash of the enum's definition, so adding a
permission triggers a rebuild.

Delegated administration is checked by `Admin\PrivilegeGuard`. Holding one Admin CP right
(for example "manage members") never allows reaching the others. For administrators,
[PERMISSIONS.md](PERMISSIONS.md) describes every permission and how to combine them.

## Content pipeline

`Formatter\Formatter` turns member text into HTML in four steps:

1. `Sanitizer` normalizes line endings, strips control characters and enforces a size cap.
2. `BlockParser` handles CommonMark-style blocks, GFM tables and forum blocks (`[quote]`,
   `[spoiler]`), with limits on nesting and table cells.
3. `InlineParser` handles emphasis, links, autolinks, mentions, emoji and attachments,
   using linear-time scanners.
4. `HtmlRenderer` emits a fixed tag set. Every text node is escaped, and every URL passes
   through `UrlPolicy`, which uses WHATWG parsing, an allowlist of schemes and rejects
   off-site relative links.

Fenced code with a language goes through `Internal\SyntaxHighlighter`: one combined
regular expression per language (26 of them, with their usual aliases) splits the code
into tokens, and words are told apart by keyword lists and by what follows them (a call,
a type, a constant). The output is the escaped code with `<span class="tok-…">`
around tokens, so readers without CSS still see plain code. Per block and per message a
size budget applies; beyond it the code stays plain.

A link to supported media (YouTube, Vimeo, Twitch, Spotify, SoundCloud, PeerTube) on a
line of its own is stored as that link, marked with the provider and the media id. When a
message is shown, `Forum\MessageHtml` turns the marks of the sites the board offers
(`Media\EmbedSites`, from the settings) into a `figure`, so switching a site on or off
applies to old messages at once. The browser builds the player from the figure after the
visitor agrees (`modules/embeds.js`), and the content security policy allows frames from
those sites' hosts only.

**Emoji.** The built-in names (`Formatter\Internal\Emoji`) become characters. Any other
`:name:` is stored as text with a mark, and `Forum\MessageHtml` puts the picture of the
board's own emoji there (`Emoji\EmojiRepository`), so a new, changed or deleted emoji
shows in every message at once and nothing is formatted again. Their files live with the
logo and other files of the board's look (`Appearance\LookFiles`), named after their
content. The editor asks for all of them once, when somebody opens the picker or types
`:` and two letters (`GET /emoji`, kept by the browser as long as its ETag matches).

Rendered HTML is stored with the post together with `Formatter::VERSION`. When the
formatter changes, posts are re-rendered the next time they are displayed, and signatures
are re-rendered by cron. `Forum\MessageRenderer` supplies board-specific context: member
URLs, attachments and the site host. Animated GIFs are uploaded with a still of their
first frame as the thumbnail; the post shows the still and links to the animation, and
`modules/gifs.js` turns that into a play and pause button (playing at once unless the
reader prefers reduced motion or saves data).

## Forum domain

- `Forum\PostingService`: creating threads and replies. Post positions are assigned
  without races because the counter is incremented atomically before being read back.
  It also handles moderation queueing (new-member, per-forum and link-spam rules), flood
  control and notification hand-off.
- `Forum\ForumPolicy`: every "can this visitor see or do X" rule, shared by controllers
  and templates.
- `Forum\Notifier`: alerts and e-mails for quotes, mentions and watched-thread replies.
  It runs after the response, and checks each recipient's permission to view the post.
- `Forum\ReadTracker`: read markers per thread and per forum, plus a board-wide
  "mark all read" cutoff.
- `Forum\ForumIgnores`: forums a member ignores, including their sub-forums. What's
  new, the unread markers on the forum list and the new-thread alerts through followed
  members and tags leave them out; ignoring stops watching the forum and its sub-forums.
- `Forum\PopularThreads`: the board-wide ranking of threads by replies and reactions in
  the last day, week or month, kept in the cache for 15 minutes. What's new filters it
  for each visitor: forums they may read and do not ignore, visible threads only.
- `Conversation\ConversationService`: private conversations, which only active
  participants can read. `Conversation\ConversationFolders` keeps each participant's own
  folders; a conversation stands in one of them or in the inbox.
- `Notification\MissedMail`: one e-mail to members who asked for it once they have been
  away for a while, picked from the ranking of popular threads by what each may read.
- `Moderation\ContentMover`: merging threads and moving posts between threads. Posts
  keep their visibility, and positions, counters, member statistics, solutions and
  search entries are recomputed in the same transaction (member statistics as the
  difference before and after, so every change is counted once). A thread left without
  posts is removed and its address redirects.
- `Forum\PublicContent`: the forums guests may read. Feeds, the sitemap and robots.txt
  are built from it alone, so they are the same for every visitor and cannot reveal
  anything reserved for members.
- `Privacy\AccountEraser`, `Privacy\DataExporter`, `Privacy\IpRetention`: account
  deletion (personal records removed, content kept under "Deleted member" or removed),
  the personal data archive, and the removal of old IP addresses.
- `Moderation\ModerationService`, `Moderation\BulkModeration`, `Report\ReportService`,
  `Alert\AlertService`, `Search\SearchService` / `SearchIndexer`: as their names say.
- `Profile\FollowService`, `Profile\FollowingFeed`: following members and the
  "Following" tab of What's new. The tab merges two keyset-paged sources (posts and
  profile posts of the last 30 days, each read through a `(user_id, created_at)` index)
  into one order by time, kind and id, so a page boundary never skips or repeats an item.
- `Profile\ProfilePostService`, `Profile\ProfileFieldService`: profile posts with the
  owner's choice of who may write, and administrator-defined profile fields with their
  audiences; field definitions are cached, values are checked again when shown.
- `Reaction\ReactionCatalogue`: the reactions administrators manage. A changed weight
  queues a job that recomputes the reaction scores of the posts and members concerned in
  batches, from the reactions themselves rather than by adding differences.
- `Forum\HelpfulVoteService`, `Forum\ExpertService`: helpful votes keep a count on the
  post (`posts.vote_count`). Experts are stored per forum and member (`node_experts`),
  recomputed for one member right after a solution or vote changes and for everyone by
  the hourly background task, or at once after the rules change. Lapsed experts are kept
  for 90 days so that coming back is not announced again. The set of forums that have
  experts is cached, so thread pages in other forums do not ask.
- `Forum\ThreadHighlights`: the most valued replies of long threads. Finding them reads
  all of a thread's replies (about 30 ms for 100,000 replies on SQLite), so the candidate
  ids are cached for 10 minutes and dropped whenever a reaction or helpful vote in the
  thread changes; each reply is checked again when shown.
- `Search\SimilarThreads`: threads whose titles share words with a given title, from the
  title column of the search index (FTS5 column filter on SQLite, a `FULLTEXT` index on
  the title alone on MariaDB and MySQL, a partial GIN index over `to_tsvector('simple',
  title)` on PostgreSQL). The engine returns up to 100 candidates; the board keeps those
  that share at least half of the title's words, with common English and German words
  left out, and orders them by shared words, forum, replies and activity. The list below
  a thread is cached for 10 minutes per set of readable forums.
- `Forum\CatchUp`: the catch-up page. One query finds watched threads with replies by
  others after the member's read time (thread, forum and board-wide marks are compared
  one by one), probing each candidate thread through the `(thread_id, created_at)` index
  of posts; per thread it then loads at most 10 replies and a count capped at 1,000. A thread's mark is set to the time of the last
  reply shown, one second earlier when the next unread reply shares that second, so
  marking never covers a reply that was not shown.

- `Member\ActivityRecorder`, `Member\OnlineService`, `Member\OnlineRecord`: "who's
  online" keeps one row per member and per guest browser (`visitor_activity`), with the
  thread and forum the page belongs to. Guests are keyed by a daily-changing keyed hash
  of address and browser, without the address. "Who is reading" is one query through the
  `(thread_id, last_activity_at)` or `(node_id, last_activity_at)` index that fetches at
  most 101 rows; only when more are reading does it count members and guests separately.
  The record of most visitors at once is raised whenever the online count is taken.
- `Forum\ThreadPosters`: "Who posted?", one grouped query over the thread's visible
  posts, at most 200 names.
- `Member\Birthdays`: the day's birthdays through an index on `(birth_month, birth_day)`,
  cached for 10 minutes per date and dropped when a member changes theirs. February 29
  counts as February 28 in other years.
- `User\TitleLadder`: titles by message count, applied in SQL where members are loaded
  (one indexed lookup per member row), so lists and posts need no extra query.
- `Member\StaffDirectory`: the team page, staff groups by rank with each member once,
  under the highest staff group among their primary and secondary groups.

## Caching

- **OPcache**: compiled templates, routes, phrases and the asset manifest are all PHP
  files.
- **`Cache\FileCache`**: settings, board statistics, the node tree and the guest
  permission set. Entries are invalidated explicitly on change and also expire.
  `RedisCache` replaces it where several servers share the data; `ArrayCache` is used in
  tests.
- **Pages for guests** (`Cache\GuestPageCache`): whole pages of routes marked
  `#[CacheForGuests]`, for visitors without a session, kept for a short time. Changes to
  settings and by administrators and moderators make them all stale at once; new posts
  reach guests within that time.
- **HTTP**: pages are `Cache-Control: private, no-cache` because they contain per-visitor
  data. Fingerprinted assets are immutable.

## File storage

Attachments, avatars and the files of the board's look go through `Storage\FileStore`:
put, get, open a range, download, exists and delete, by relative key. `LocalStore` keeps
them in a directory (written to a temporary file and renamed, so a reader never sees half
a file); `S3Store` keeps them in a bucket through `S3\S3Client`, which signs requests with
AWS Signature Version 4 (`S3\Signature`, checked against the examples AWS publishes) and
retries what is worth retrying. `Stores` holds the three stores that `config/storage.php`
asks for; settings that are wrong give `UnavailableStore`s, which fail every operation
with the reason, so pages keep working.

- **Sending**: `AttachmentController` streams files (`Http\StreamResponse`) and answers
  single ranges (`Http\ByteRange`). With files on disk, nginx can send them instead
  (X-Accel-Redirect) and sends avatars and the board's look itself. With a bucket,
  `StoredFileController` sends avatars from it, and copies the files of the board's look
  into `public/data/appearance` the first time they are asked for.
- **Removing**: `Storage\FileRemover` removes files and, when the store cannot be
  reached, notes them in `file_deletions` for cron to remove later.
- **Failing**: a `StorageException` that no one catches becomes a 503 page asking to try
  again, with the cause in the log.
- **Moving**: `Storage\StorageCopier` (`bin/inferno storage:copy`) copies what the other
  side lacks, between the disk and the bucket, from the database's list of files.

## Background work

Work that does not belong in the response (alert fan-out, thread view counters) is
deferred with `Application::defer()` and runs after `fastcgi_finish_request()`. Work that
can fail or must be retried goes to the job queue (`Queue\JobQueue`, the `jobs` table):
e-mails, and web push notifications (one job per browser, so a slow push service only
delays its own deliveries). Jobs carry scalar payloads only. Any number of workers can
claim jobs, since an update that only one of them can win decides who runs a job; a job
whose worker died is free again after ten minutes, and failures are retried after 1, 2,
4 and 8 minutes before the job is kept as failed. Jobs queued by a request run right
after its response; `bin/inferno cron` and the optional `bin/inferno queue:work` handle
the rest. There is no separate queue daemon to install. The search index is updated
synchronously, in the same transaction as the post, so it never disagrees with the content.

Periodic maintenance is a list of tasks (`System\BackgroundTasks`) that `bin/inferno cron`
runs. Where a hosting package has no command line, its scheduler opens the address
`/cron/{key}` instead (`System\CronAddress`; the key is derived from `app.key`), and where
nothing has run for 20 minutes, a visit does it (`System\TasksByVisits`): after its page was
sent, or, where PHP cannot end a response early, in a request that the page's script sends
off. A lease in the database keeps two runs apart. The tasks are expiry
and garbage collection, bans and warnings, account deletions whose grace period has
passed, removal of IP addresses past the retention period, daily statistics, the query
planner's view of the tables' sizes where the database does not keep it itself, signature re-rendering, and trophies and promotions. Every trophy and
promotion criterion is a column of the member's row or counted over an index, so each is
checked for the whole board with one query rather than member by member.

IndexNow (`Discovery\IndexNow`, when an administrator switches it on) runs with the
same tasks. It does not keep a queue of its own: each run looks at what changed since
the last one through indexed timestamps (`threads.last_post_at`, `posts.last_edit_at`,
`moderation_log.created_at`), keeps the threads guests can read and sends their
addresses in one request. Moves and deletions note in the moderation log whether guests
could read the thread until then, so that a thread that left public view can be
announced without ever naming one that was not public. A run stops short of the
present by 30 seconds, or by the lifetime of guest pages if that is longer (a minute by
default): search engines visit as guests and would otherwise find the old page in the
cache. A failed request is repeated
with the next run; after a pause of more than a day only the last day is caught up on
(the sitemap covers the rest).

## Extensions

Extensions live in `extensions/<vendor>/<name>/` and are described by an
`extension.json` (`Extension\Manifest`). Which ones are installed, in which version and
whether they are on is stored in the `extensions` table (`Extension\ExtensionStore`,
cached). [EXTENSIONS.md](EXTENSIONS.md) describes them for their authors; this is how
the board runs them.

- **Loading** (`Extension\ExtensionRegistry::loaded()`) reads the manifests of the
  extensions that are on and makes their classes loadable (PSR-4, one autoloader for the
  process). An extension whose files are of another version than the installed one, or
  that needs another version of the board, PHP or an extension that is not running,
  is left out. No extension code runs at this step. Templates (`vendor/name::view`),
  phrases (`vendor/name::file.key`) and controllers are found from the loaded set.
- **Booting** (`BootExtensions`, and `bin/inferno` before any command) builds each
  extension's class and calls its `boot()`. What it registers through
  `Extension\ExtensionContext` (event listeners, template hooks, commands) is applied
  only once `boot()` has returned, so an extension that throws leaves nothing half
  registered; it is logged and reported in the Admin control panel.
- **Events** (`Event\EventDispatcher`) call listeners by priority. Listener classes are
  built by the container only when their event happens. Events about what already
  happened (a thread started, a member joined) are dispatched with `Application::defer()`
  after the response; `PostSubmitting` is dispatched before a post is saved, so
  listeners can refuse it or hold it for approval.
- **Template hooks** (`@hook('post.author', [...])`, `View\Hooks`) render the views or
  closures extensions registered, with data providers that run only when the hook does.
  In production a failing listener or hook is logged and skipped; elsewhere it is
  thrown.
- **Routes** of extensions are compiled after the board's into the same table. An
  extension whose routes clash with the board's or an earlier extension's is left out
  of the table (`RouteCache`), and the reason is kept for the Admin control panel.
- **Caches** of routes and phrases are named for the set of running extensions and their
  versions (`ExtensionRegistry::cacheKey()`), and compiled extension views carry their
  extension's version. A new extension version is picked up on every server without
  clearing anything.
- **Lifecycle** (`Extension\ExtensionManager`): installing, updating, turning on and off
  and uninstalling check requirements, dependents and route clashes before they change
  anything. Extension migrations (`Extension\ExtensionMigrator`) are recorded in the
  board's `migrations` table as `vendor/name:file` and undone by `down()` on
  uninstalling. Every change drops the cached set of extensions and the pages cached for
  guests.
- **Files** in an extension's `public/` are served by `ExtensionAssetController` with a
  fingerprint, only for running extensions, only of known types, and never outside
  `public/`.

## Testing strategy

- **Unit** (`tests/Unit`): router compilation, template compiler, the formatter
  (including XSS vectors, fuzz-derived cases and performance bounds), the QR encoder,
  the GIF sanitizer and relative time formatting.
- **Integration** (`tests/Integration`): every request goes through the real
  `Application` and middleware stack via `Tests\Support\TestClient`, which keeps a cookie
  jar and handles CSRF. Each test runs in a transaction on SQLite, PostgreSQL or MariaDB,
  chosen with `INFERNO_TEST_DB`. A frozen clock makes flood control and expiry
  deterministic.
