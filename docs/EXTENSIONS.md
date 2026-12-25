# Extensions

Extensions add features to Inferno Forum without changing its code. An extension can

- listen to **events**, for example when a member joins or a post is about to be saved,
  and refuse or hold back that post;
- fill **template hooks**, places in the board's pages such as the start page's sidebar
  or a post's author column, with views of its own;
- add **pages**, with controllers like the board's;
- bring its own **database tables** (migrations), **phrases** in any language,
  **stylesheets, scripts and images**, **cron tasks** and **commands**.

[examples/extensions/example/welcome-wall](../examples/extensions/example/welcome-wall)
uses each of these once and is the best place to start.

## Security model

Extensions are PHP code that runs with the same rights as the board. There is no
sandbox, so the rules for them are about who decides what runs:

- **Files come from whoever runs the server.** Extensions are put into the extensions
  directory by hand or by a deployment. Nothing in the board uploads, downloads or
  updates extension code.
- **Only full administrators manage them.** The Extensions page in the Admin control panel
  is open to members of the Administrators group only, like webhooks and API keys.
  Administrators with only some Admin control panel permissions do not see it.
- **Every step is checked first.** Installing, updating and turning an extension on are
  refused with a reason when it needs another version of the board, PHP or another
  extension, or when its pages would take addresses that are already taken. A failed
  installation undoes its database changes.
- **A broken extension cannot take the board down.** An extension that fails while it
  starts is left out of the request and the failure is logged and shown in the Admin
  control panel. In production, failing event listeners and template hooks are logged and
  skipped as well; in development and tests they are thrown, so that their author sees
  them.
- **Safe mode** turns off every extension at once, for when the board does not even
  start: set `'safe_mode' => true` in the `extensions` section of `config/local.php`.
  Extensions can still be turned off and uninstalled in safe mode.

Install only extensions whose authors you trust, as you would for any software on the
server.

## Layout

An extension lives in `extensions/<vendor>/<name>/`. The directory names are its id,
`vendor/name`, in lower-case letters, digits and hyphens (at most 40 characters each).
The extensions directory can be moved with `path` in `config/extensions.php`.

```
extensions/acme/hello/
├── extension.json        required: who it is and what it needs
├── src/                  PHP classes, namespace from extension.json (PSR-4)
│   ├── Hello.php           the extension's class (optional)
│   └── Controller/         controllers with routes (optional)
├── views/                templates: "acme/hello::<view>"
├── lang/en/*.php         phrases: "acme/hello::<file>.<key>", one directory per language
├── migrations/*.php      database changes, applied in file-name order
└── public/               files served at /extensions/acme/hello/<path>
```

Only `extension.json` is required. An extension of only views and phrases needs no PHP
class.

## extension.json

```json
{
    "id": "acme/hello",
    "name": "Hello",
    "description": "Greets everyone on the start page.",
    "version": "1.2.0",
    "author": "Acme",
    "url": "https://acme.example/hello",
    "namespace": "Acme\\Hello\\",
    "class": "Acme\\Hello\\Hello",
    "requires": {
        "inferno": "^0.1",
        "php": ">=8.6",
        "acme/base": "^2.1"
    },
    "hooks": {
        "layout.head": "head"
    }
}
```

| Field | Required | Meaning |
| --- | --- | --- |
| `id` | yes | The same as its directory: `vendor/name`. |
| `name` | yes | Shown in the Admin control panel (at most 80 characters). |
| `version` | yes | `major.minor.patch`, optionally with a pre-release such as `-beta.1`. Every release needs a new version (see [Updates](#updates)). |
| `description`, `author`, `url` | no | Shown in the Admin control panel; `url` must be a web address. |
| `namespace` | with `src/` | The PHP namespace of `src/`, ending in a backslash. It cannot be the board's (`Inferno\`). |
| `class` | no | Its class in that namespace, which extends `Inferno\Extension\Extension`. |
| `requires` | no | Version constraints for `inferno`, `php` and other extensions by id. |
| `hooks` | no | Template hooks it fills with a view from `views/`, without `.html`. |

Constraints are comparisons separated by spaces, all of which must hold (`>=1.0 <2.0`),
`^1.2` for 1.2 or later before 2.0 (before 1.0, `^0.3` means 0.3.x), or an exact
version. A mistake in `extension.json` is shown with the extension in the Admin control
panel, which then cannot be installed.

## Installing and managing

In the Admin control panel, **Extensions** lists every extension in the extensions
directory and every installed one, with its state and, where something is wrong, why.
The same can be done on the command line:

```sh
bin/inferno extension                                  # list them
bin/inferno extension install acme/hello
bin/inferno extension update acme/hello
bin/inferno extension disable acme/hello              # and enable
bin/inferno extension uninstall acme/hello [--yes]
```

- **Install** runs its migrations and its `install()`, records the version and turns it
  on. If anything fails, its migrations are undone.
- **Turn off** stops it from running; its tables and data stay. **Turn on** starts it
  again.
- **Uninstall** runs its `uninstall()` and undoes its migrations, the newest first:
  its tables and everything in them are deleted. On the command line it asks first,
  unless `--yes` is given. When its files are missing or broken, only the board's
  records of it are removed and its tables stay.
- An extension that others need cannot be turned off while they are on, or uninstalled
  while they are installed.

Every change empties the page cache for guests, and changes made in the Admin control
panel are recorded in the administrator log.

### Updates

To update an extension, replace its files with the new version. Until its update has
run, the extension does not run at all, so that new code never meets an old database.
Pages that were cached for guests before the files changed are still served until they
expire; they run none of its code. The update runs

- with **Run update** on the Extensions page, or `bin/inferno extension update <id>`;
- or as part of `bin/inferno upgrade`, which updates every extension that waits for it,
  after the board's own database changes.

An update applies the migrations that have not run yet and calls `update()` with the
version that was installed. If it fails, the migrations that ran stay applied; running
the update again continues with the rest. Files of an older version than the installed
one are refused: put the newer files back.

The cached routes and phrases are named for the extensions that run and their versions,
and compiled views carry their extension's version. A new version is therefore picked up
everywhere without clearing anything. In development the board also notices changed
files of the same version; in production, change the version with every release, or run
`bin/inferno upgrade`, which renews all compiled caches.

## The extension class

```php
namespace Acme\Hello;

use Inferno\Event\MemberJoined;
use Inferno\Extension\Extension;
use Inferno\Extension\ExtensionContext;

final class Hello extends Extension
{
    public function __construct(private readonly Greeter $greeter)
    {
    }

    public function boot(ExtensionContext $context): void
    {
        $context->listen(MemberJoined::class, [Greeter::class, 'welcome']);
        $context->hook('forum.index.sidebar', 'sidebar', [Greeter::class, 'sidebar']);
        $context->cron('Old greetings', [Greeter::class, 'prune']);
        $context->command(GreetCommand::class);
    }
}
```

The board's container builds the class, so its constructor can ask for the board's
services (`Connection`, `Clock`, `UserRepository`, `Translator` and so on) and for the
extension's own classes. `boot()` runs on every request while the extension is on, so it
should only say what the extension does. Its listeners, data providers and tasks are
classes that are built only when they are needed. What `boot()` registers takes effect
only if it finishes; an extension that throws leaves nothing half registered.

| Method | When it runs |
| --- | --- |
| `boot(ExtensionContext $context)` | Every request and command while it is on. |
| `install(ExtensionContext $context)` | Once, after its migrations, when it is installed. |
| `update(ExtensionContext $context, string $from)` | After the migrations of a new version, with the version that was installed. |
| `uninstall(ExtensionContext $context)` | Before its migrations are undone. |

What `ExtensionContext` offers:

| Method | |
| --- | --- |
| `listen(string $event, $listener, int $priority = 0)` | Listens to an event: a closure, `[Class::class, 'method']` or an invokable class. Higher priorities run first. |
| `hook(string $hook, string\|Closure $handler, $data = null)` | Fills a template hook with a view of its own (`'badge'` for `views/badge.html`) or a closure. `$data` provides more variables for the view. |
| `cron(string $label, $task)` | A task for `bin/inferno cron`. It returns how many things it handled. |
| `command(string $class)` | A command with `#[AsCommand]`, run as `bin/inferno <name>`. It cannot take a name the board's commands have. |
| `asset(string $path)` | The URL of a file in `public/`, with its fingerprint. |
| `id()`, `path(string $relative)` | Its id and a path inside its directory. |

## Events

Events are classes in `Inferno\Event`. Listeners get the event object.

| Event | When | Carries |
| --- | --- | --- |
| `PostSubmitting` | Before a new thread, reply or edit is saved, after the board's own checks. | `visitor`, `node`, `thread` (null for a new thread), `post` (for an edit), `title`, `message`, `fields` (texts, numbers, dates and links typed into thread fields, by field id; when only these change, `post` is the opening post). `reject($reason)` refuses it and the member sees the reason; `holdForApproval($reason)` saves a new thread or reply for moderators to approve; the reason, up to 100 characters, is shown to them in the approval queue. |
| `ThreadCreated` | A thread was started. | `thread`, `post`, `author`; `isVisible()` is false while it awaits approval. |
| `PostCreated` | A reply was posted. | `thread`, `post`, `author`, `isVisible()`. |
| `PostEdited` | A post was edited. | `thread`, `post`, `editor`, `previousMessage`. |
| `ContentApproved` | A moderator approved a thread or a reply that waited for approval; everyone who may read the thread sees it now. | `thread`, `post`, `author` (null if the account is gone), `moderator`, `isThread()`. |
| `MemberJoined` | An account became active: right after registration, or once its e-mail address was confirmed or an administrator approved it. | `member`. |
| `CronRunning` | `bin/inferno cron` runs. | Used by `ExtensionContext::cron()`. |

An edit cannot be held back, only refused. Members who may post without approval
(moderators) are never held back either; use `reject()` for what nobody may post.

`ThreadCreated`, `PostCreated`, `PostEdited`, `ContentApproved` and `MemberJoined` are dispatched after the
page has been sent, so a slow listener does not slow down the member who posted. What
they report has already happened and cannot be undone by a listener.

## Template hooks

Hooks are the places in the board's templates that extensions fill. Each one gets the
page's shared data (such as `visitor`) and what is listed here.

| Hook | Where | Data |
| --- | --- | --- |
| `layout.head` | Inside `<head>` of every page | |
| `layout.end` | Before `</body>` | |
| `layout.navigation` | The main navigation; shown twice, in the header and the menu drawer | |
| `layout.footer` | The footer's links | |
| `forum.index.top` | The start page, above the forums | |
| `forum.index.sidebar` | The start page's sidebar, below the board's boxes | |
| `thread.top` | A thread, above its posts | `thread`, `node` |
| `post.author` | A post's author column, below the statistics | `post`, `thread`, `author` |
| `post.after_message` | Below a post's message and attachments | `post`, `thread` |
| `member.profile` | A member's profile, below its header | `member` |
| `account.navigation` | The account settings menu | `section` |
| `admin.navigation` | The Admin control panel's menu | `section` |

A hook is filled by a view of the extension, given the hook's data. A data provider,
`[Class::class, 'method']` or a closure, can add variables; it is called only when the
hook is rendered, so pages that do not show it pay nothing:

```php
$context->hook('post.author', 'badge', fn (array $data): array => ['since' => $this->clock->timestamp() - 86400]);
```

A closure can fill a hook directly. What it returns is escaped, unless it is
`Inferno\View\SafeHtml`.

Views use the board's template syntax (see [ARCHITECTURE.md](ARCHITECTURE.md#templates))
and helpers, and are named `vendor/name::view`. A page of an extension can extend the
board's layout with `@extends('layouts/app')`.

## Phrases

Phrases live in `lang/<locale>/<file>.php`, which return arrays like the board's, and are
used as `vendor/name::file.key`:

```html
<h2>@t('acme/hello::hello.title')</h2>
```

A phrase missing in the member's language is shown in English, so `lang/en/` should be
complete. Phrases use ICU MessageFormat (`{count, plural, one {# member} other {# members}}`).
An extension cannot change the board's phrases.

## Pages

Controllers are classes whose names end in `Controller`, in a `Controller` directory
under `src/`. Their routes are declared with the board's attributes:

```php
namespace Acme\Hello\Controller;

use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Get;

final class HelloController extends Controller
{
    #[Get('/hello', name: 'acme-hello')]
    #[CacheForGuests]
    public function index(): Response
    {
        return $this->render('acme/hello::page', ['greeting' => 'Hello']);
    }
}
```

Forms posted to an extension's routes are protected against cross-site requests like the
board's; templates add the token with `@csrf`. Permissions are checked in the controller
(`$visitor->authorize(...)`) or with the board's middleware, for example
`RequireAdmin`.

Form fields are checked with the board's rules from `Inferno\Validation\Field`:

```php
$input = $this->validate($request, [
    'title' => Field::text()->required()->max(80),
    'count' => Field::int()->min(1)->default(1),
    'public' => Field::bool(),
]);
$title = $input->string('title');
$count = $input->int('count');
```

If a field is not valid, the visitor is sent back to the form with the messages and what
they entered (JSON clients get status 422 with the messages). Otherwise `validate()`
returns each field with its type: `string()`, `int()`, `intOrNull()`, `bool()`, and
`ints()` for `Field::intList()`. Reading a field that was not checked, or with the wrong
getter, is a programming error and throws a `LogicException`.

An extension's pages cannot take an address (method and fixed path) or a route name
that the board or another running extension already has: installing or turning it on is
refused. If two extensions clash anyway, for example after one was turned on in the
database by hand, the first by id keeps its pages and the other's are left out; the
Admin control panel says why. Addresses with parameters are not compared, so give an
extension's pages a prefix of their own, such as `/hello/…`.

## Migrations

A migration returns an object of a class that extends `Inferno\Database\Migration`, with
the board's schema builder:

```php
use Inferno\Database\Migration;
use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('acme_hello_greetings', static function (Blueprint $t): void {
            $t->id();
            $t->integer('user_id');
            $t->timestamp('created_at');
            $t->index('user_id');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('acme_hello_greetings');
    }
};
```

- Name the files so that they sort in the order they apply, such as
  `2026_12_14_000100_create_greetings.php`.
- Name tables after the extension (`acme_hello_…`), so they never meet the board's or
  another extension's.
- `down()` undoes `up()` when the extension is uninstalled. Without it, the tables stay.
- Applied migrations are recorded in the board's `migrations` table as
  `vendor/name:file`.
- On SQLite and PostgreSQL each migration runs in a transaction. MariaDB and MySQL
  commit schema changes on their own, so a migration that fails halfway may leave part
  of its changes behind there.
- Keep to the schema builder and portable SQL: the board runs on SQLite, MariaDB and
  PostgreSQL.

## Files: stylesheets, scripts and images

Files in `public/` are served at `/extensions/<vendor>/<name>/<path>`, only while the
extension runs, and only of these types: CSS, JavaScript (`.js`, `.mjs`), JSON, source
maps, PNG, JPEG, GIF, WebP, AVIF, SVG, ICO, WOFF, WOFF2 and plain text. Names starting
with a dot are not served, and links that lead out of `public/` are not followed. SVG
files are sent with a policy that keeps scripts in them from running.

Link them with `extension_asset()`, which adds a fingerprint of the file. Browsers may
then keep the file for a year, until it changes:

```html
<link rel="stylesheet" href="{{ extension_asset('acme/hello', 'css/hello.css') }}">
<script type="module" src="{{ extension_asset('acme/hello', 'js/hello.js') }}" @nonce></script>
```

The board's Content Security Policy applies to extensions too:

- Scripts need `@nonce` and cannot be inline event handlers (`onclick`). Scripts they
  load are allowed (`strict-dynamic`).
- Trusted Types are enforced: assigning HTML strings to `innerHTML` and similar sinks
  fails. Build elements with `createElement` and `textContent`.
- Styles come from stylesheets; `style` attributes and inline `<style>` are blocked.
- Requests from scripts go to the board's own address only.

An administrator can allow more sources with `security.csp_extra` in
`config/local.php`.

## Cron tasks and commands

```php
$context->cron('Old greetings', [Greeter::class, 'prune']);   // returns how many it handled
$context->command(GreetCommand::class);                       // #[AsCommand(name: 'hello-greet', …)]
```

Cron tasks run after the board's own, each on its own: one that fails is logged and
reported, the others still run, and `bin/inferno cron` then exits with an error.
Commands are classes that extend `Inferno\Console\Command`, as the board's do.

## Limitations

- Extensions are trusted code; there is no sandbox and no permission system between
  them and the board.
- Extensions are installed from files on the server only. There is no directory of
  extensions to browse, and no way to upload one in the browser.
- Requirements on other extensions are checked, not resolved: the extensions an
  extension needs have to be installed first.
- The update in the browser applies the board's database changes only; extension
  updates run on the Extensions page or with `bin/inferno upgrade`.
- Extensions cannot replace the board's templates or phrases, only fill its hooks. The
  set of hooks and events will grow as extensions need them.
