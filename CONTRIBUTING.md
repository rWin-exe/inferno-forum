# Contributing to Inferno Forum

Thank you for your interest in improving Inferno Forum. This guide explains how to set up
a development environment, which conventions the code follows, and what a pull request
needs before it can be merged.

## Ways to contribute

- **Report bugs** through the issue tracker, using the bug report form. Include the
  version or commit, your PHP version and database, and the steps to reproduce.
- **Propose features** with the feature request form. Describe the problem you want
  solved before the solution you have in mind.
- **Submit pull requests** for bug fixes, documentation or features. For larger changes,
  open an issue first so that the approach can be agreed before you invest the time.

Security vulnerabilities must **not** be reported in public issues. Follow the
[security policy](SECURITY.md) instead.

## Development setup

Requirements: PHP 8.6 with the extensions listed in the [README](README.md#requirements),
and optionally PostgreSQL and MariaDB to run the integration tests against those engines.

```sh
git clone https://github.com/rWin-exe/inferno-forum.git && cd inferno-forum
tools/install.sh                     # downloads and GPG-verifies PHPUnit and PHPStan
bin/inferno install --env=development --db=sqlite --url=http://127.0.0.1:8080
bin/inferno demo:seed
bin/inferno serve
```

In the development environment templates, routes and phrases are recompiled whenever
their source changes, and errors are shown with full details.

## Checks every pull request must pass

```sh
php tools/phpunit.phar                                              # unit + integration, SQLite
INFERNO_TEST_DB=pgsql php tools/phpunit.phar --testsuite Integration
INFERNO_TEST_DB=mysql php tools/phpunit.phar --testsuite Integration
php -d memory_limit=1G tools/phpstan.phar analyse                  # level 10, no errors
```

Changes to pages, styles or scripts also need the browser suite (Node.js 22):

```sh
cd tests/Browser
npm ci --ignore-scripts                 # Playwright, axe-core and TypeScript, at the pinned versions
npx playwright install chromium         # once, if no Chromium for this Playwright is installed
node check-scripts.mjs                  # the scripts parse and their types hold
npx playwright test --trace off         # all four views; --project phone-dark for one of them
```

It installs a throwaway board of its own in `tests/Browser/.board` (your `config/local.php`,
database and caches stay untouched) and walks it at desktop width and at 320 px, in the
light and dark schemes, in English and German, with and without JavaScript. A test fails
on any console error, exception, Content Security Policy or Trusted Types violation, on a
WCAG 2.2 A or AA rule of axe-core, or when a page sticks out sideways on a phone. New pages
belong in `tests/Browser/specs/pages.spec.js`.

The PostgreSQL and MariaDB runs need a database `inferno_test` that the user `inferno` can
access, or the `INFERNO_TEST_DB_HOST`, `INFERNO_TEST_DB_PORT`, `INFERNO_TEST_DB_NAME`,
`INFERNO_TEST_DB_USER` and `INFERNO_TEST_DB_PASSWORD` variables. Addresses are easy to get
wrong for a board in a directory of a website: `INFERNO_TEST_DIRECTORY=/board-4711` runs the
integration tests on one. If you cannot run one of the engines locally,
say so in the pull request.

## Coding standards

### PHP

- Every file starts with `declare(strict_types=1);`. Code targets PHP 8.6; use modern
  language features where they make the code clearer.
- Classes are `final` and, where possible, `readonly`. Properties, parameters and return
  types are always declared; collections are documented with PHPStan generics.
- PHPStan runs at level 10 with no baseline. Fix what it reports instead of ignoring it.
  Values whose type PHP cannot know are checked where they enter, not cast where they are
  used: forms with `Controller::validate()`, configuration with `Config`'s typed getters,
  anything else (JSON, the session, cache entries) with `Inferno\Support\Value`.
- Dependencies are injected through the constructor and resolved by the container. Avoid
  global and static state outside of request-local caches.
- Database access goes through `Inferno\Database\Connection` with bound parameters. Sort
  columns and other identifiers come from enums or allowlists, never from input.
- Every table is made in `database/migrations`, in one file per area, and must work on
  SQLite, MariaDB and PostgreSQL. **Until the first release**, change a table right where it
  is made and install your development board anew: there are no boards to carry along, so
  neither migrations nor code look after earlier states. **From the first release on**, a
  change is a new migration, and existing ones are never edited.
- A new table, or a new column of the most important ones, also needs a decision about
  moving in: either every importer fills it, or `tests/Support/ImportCoverage.php` says why
  one cannot. The tests fail until it is made.
- Authorization decisions belong in policies and services such as `Forum\ForumPolicy`,
  `Permission\PermissionSet` and `Admin\PrivilegeGuard`, not in templates.

### Templates and front end

- `{{ }}` escapes output. Raw output (`{!! !!}`) is reserved for HTML that the application
  generated and sanitized itself, and needs a justification in review.
- Core actions (reading, posting, replying, reacting, moderating, administration) must
  remain usable with plain links and forms. JavaScript is progressive enhancement,
  written as native ES modules without a build step.
- TypeScript checks the scripts in strict mode (`jsconfig.json`) but compiles nothing: the
  types are JSDoc comments, and most editors show the findings while you type. A selector
  tells the type by its last tag, so write `input[data-x]` where the script needs an
  input. Use `need()` for what the template always has, and say with `@type` what you
  expect of a `request()`. There are no exceptions and no `@ts-ignore`.
- HTML inserted from scripts goes through the Trusted Types policy in
  `public/assets/js/modules/dom.js`. No inline scripts or styles: the Content Security
  Policy forbids them.
- Use the design tokens in `public/assets/css/app.css`. New colour combinations must meet
  WCAG 2.1 AA contrast in both the light and dark themes.

### Translations

- Every user-facing string is a phrase in `resources/lang/<locale>/<group>.php`, written
  in ICU MessageFormat (`{count, plural, one {# reply} other {# replies}}`). Templates use
  `@t('group.key')`, PHP code `$this->t()` or `Runtime::translator()`.
- When you add or change a phrase in `resources/lang/en`, update every other locale as
  well. `tests/Unit/I18n/CatalogueTest.php` fails if a translation misses a key, uses
  different arguments or is not valid MessageFormat.
- Look phrases up by their full name in quotes, not by a name built at run time, so
  `tests/Unit/I18n/PhraseUsageTest.php` can check that each one exists. Scripts get only
  the phrases listed in `ShareViewData::CLIENT_PHRASES`, and those may use `{name}` and
  `{count, plural, …}` but nothing else; the same test keeps the list and the scripts in
  step.
- To add a language, copy `resources/lang/en` to a directory named after its code
  (`fr`, `pt_BR`), translate it and run the test suite. It then appears in the language
  menus automatically. A phrase that is meant to read exactly like the English one must
  be listed in `CatalogueTest::SAME_AS_ENGLISH`, so forgotten phrases stand out.
- [docs/TRANSLATING.md](docs/TRANSLATING.md) explains all of this in detail, with the
  rules for plurals, HTML in phrases and the German style.

### Tests

- Bug fixes include a test that fails without the fix.
- Features include integration tests that go through the HTTP stack with
  `Tests\Support\TestClient`, plus unit tests for non-trivial logic.
- Tests must be deterministic: use the frozen clock and avoid sleeping or relying on
  wall-clock timing.

### Documentation

Update the README or the documents in `docs/` when behaviour, configuration or
requirements change, and add an entry to the topmost, unreleased version in the
[changelog](CHANGELOG.md).

## Commits and pull requests

- Keep each pull request focused on one change. Separate refactoring from behaviour
  changes.
- Write commit messages with a short imperative summary line (at most 72 characters),
  followed by a body that explains what changed and why.
- Fill in the pull request template, including how you tested the change.
- Never commit secrets: `config/local.php` holds the application key and is git-ignored
  for that reason.

## License

By contributing, you agree that your contributions are licensed under the
[Mozilla Public License 2.0](LICENSE), the license of the project.
