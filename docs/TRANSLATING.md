# Translating

Inferno Forum's interface is written in English and translated into German. Every
language is a directory of phrase files; adding one needs no code. This guide is for
translators and for developers who write text that people read.

## How it works

- **Phrases** live in `resources/lang/<language>/<group>.php`. Each file returns an array
  of names and [ICU MessageFormat](https://unicode-org.github.io/icu/userguide/format_parse/messages/)
  patterns; nested arrays add levels. The phrase `'new_thread'` in `forum.php` is called
  `forum.new_thread`.
- **English is the reference.** A phrase missing from a translation is shown in English;
  a name that exists nowhere is shown as the name itself, which the tests catch (see
  [Checks](#checks)).
- **The language of a page** is the member's choice under **Account → Preferences**;
  for guests, the language they picked in the page footer; otherwise, if **Settings →
  Detect guests’ language from their browser** is on, the best match for the browser's
  languages (`de-CH` finds `de`); otherwise **Settings → Default language**.
- **E-mails and push messages** are written in the recipient's language, whoever caused
  them. Messages of the REST API are in the language of the key's owner.
- **Dates, times, numbers and plurals** follow the language through ICU (PHP's `intl`
  extension, and `Intl` in the browser).
- **The language menu** names each installed language in its own words through ICU
  (`Deutsch`, `English`), so a new directory appears there by itself.
- **Compiled catalogues** are cached in `storage/cache`. In development they are rebuilt
  when a phrase file changes. In production, run `bin/inferno cache:clear` (or **Tools &
  logs → Caches**) after changing phrase files; updating the board does it by itself.
- **Extensions** bring their phrases in `lang/<language>/<group>.php` inside the
  extension, addressed as `vendor/name::group.key`, so they never replace the board's
  (see [Extensions](EXTENSIONS.md)).
- **A board's own wording** does not need these files: under **Admin control panel →
  Texts**, administrators with *Change board settings* change any phrase, the board's and
  extensions', per language. The changed texts are kept in the database (`phrase_overrides`),
  survive updates and are laid over the files when a catalogue is built, so they cost a
  page nothing. A text may use only the placeholders of the original, and must stay a valid
  message; after an update, texts whose original changed are listed so that someone can check
  them. Translations that should reach every board still belong in the files.

## Writing translatable code

In templates, `@t()` prints a phrase escaped; `t()` returns it for use in an expression.
In PHP, controllers call `$this->t()`, other code the `t()` helper. Scripts call
`phrase()` from `modules/dom.js`.

```html
<h1>@t('privacy.title')</h1>
<input placeholder="@t('search.this_thread_placeholder')" aria-label="@t('common.search')">
<p>@t('forum.started_by', ['name' => $thread->username])</p>
<span>@t('forum.replies_count', ['count' => $thread->replyCount])</span>
<p>{{ t_html('forum.ignoring_with', ['forum' => new SafeHtml($link)]) }}</p>
```

- **Every text people read** goes through a phrase: text, `aria-label`, `title`,
  `placeholder`, `alt`, e-mail subjects and messages of exceptions that reach the page.
  Not translated: what members write and usernames. Names administrators give are
  translated on the board itself (see
  [Names administrators give](#names-administrators-give)).
- **Whole sentences with placeholders.** Never glue phrases together
  (`t('common.by') . ' ' . $name`): word order differs between languages. Write one
  phrase with a placeholder instead, such as `forum.started_by` ("Started by {name}").
- **Counts** use ICU plurals, `{count, plural, one {# reply} other {# replies}}`, with
  `#` for the formatted number. German has two forms like English; other languages have
  up to six, which a translation adds as needed (`few`, `many`, …).
- **Variants** use `select`: `{state, select, open {Open} closed {Closed} other {Unknown}}`.
- **Markup in a sentence:** `t_html()` escapes the phrase and every plain argument, and
  puts arguments that are HTML (`SafeHtml`) where their placeholder stands. The phrase
  itself stays plain text, so translators never write HTML.
- **Names put together at run time** (`'admin.perm_' . $permission`) are fine for closed
  sets such as enums. Keep the prefix and the cases in one place: the tests cannot see
  these names, so a missing one only shows on the page.
- **Phrases for scripts** are listed in `ShareViewData::CLIENT_PHRASES` and sent with
  every page. `phrase()` in the browser understands `{name}` and plain plurals (no
  `select`, nothing nested in a plural branch); the tests check both the list and the
  forms in every language.
- **Same English, different meaning:** give each meaning its own phrase, named for its
  place (`moderation.lock` for the action, `forum.locked` for the state), so that a
  translation can differ.

## Both directions of writing

Arabic, Hebrew, Persian and other scripts run from right to left. A page in such a
language is mirrored: `dir="rtl"` stands on `<html>`, as ICU knows it for the language, and
everything else follows from these rules.

- **Styles name sides "start" and "end"**: `margin-inline-start`, `inset-inline-end`,
  `border-start-start-radius`, `text-align: start`. `StylesheetTest` refuses "left" and
  "right" except where they are meant. For what has no such name (`translate`, `rotate`,
  shadows), multiply by `var(--flow)`: 1 from left to right, -1 from right to left.
- **Icons that point along the text** (arrows, chevrons, reply, send) are mirrored by the
  stylesheet; add a new one to the list below `.icon`. Clocks, check marks and play signs
  look the same everywhere.
- **What members write has a direction of its own**, whatever the language of the page. Put
  `dir="auto"` on the element that holds a message, excerpt, description or title; links,
  headings, usernames, text fields and the paragraphs of a message do it by themselves. Code
  and addresses always run from left to right.
- **Names within a sentence** need nothing: `t()`, `listed()` and `phrase()` mark an
  argument as a unit of its own when it runs against the sentence, so that the punctuation
  around it stays in place.
- **Scripts that place something** next to a button ask for `getComputedStyle(…).direction`
  before they choose a side (see `popovers.js`).

### Two made-up languages

Set `'app' => ['pseudo_locales' => true]` in `config/local.php` of a development board, and
the language menu offers two more, made from the English phrases as they are read:

- **English (Pseudo-Accents)**, `en_XA`: "[Ñéŵ ţĥŕéåð one]". Text without accents is not a
  phrase yet, a missing bracket was cut off, and a layout that has room for it has room for
  German or Finnish.
- **Arabic (Pseudo-Bidi)**, `ar_XB`: from right to left, with every word turned around.
  Whatever still stands on the left was forgotten.

The browser suite opens every page in both, at 320 and 1280 pixels.

## Checks

```bash
php tools/phpunit.phar --filter 'CatalogueTest|PhraseUsageTest'
```

They run with the rest of the tests and check that:

- every translation has exactly the names of the English catalogue, no more, no fewer;
- each translated phrase uses the same placeholders as the English one and is valid
  ICU MessageFormat in its own language;
- phrases spelled the same as in English are listed in `CatalogueTest::SAME_AS_ENGLISH`
  (words such as "Tags" or "Version"); anything else identical to English is taken for
  a phrase nobody translated;
- every phrase the code looks up by its full name exists;
- scripts receive exactly the phrases they use, in a form `phrase()` can format;
- every English phrase is used somewhere (`UnusedPhrasesTest`): by its full name, or
  through a name put together at run time from a quoted start (`'admin.perm_' . $name`,
  `"logs.{$action}"`), which covers every phrase beginning that way. When you remove the
  last use of a phrase, remove it from every language.

## Adding a language

1. Copy `resources/lang/en` to `resources/lang/<code>`, with an ICU locale code such as
   `fr`, `pt_BR` or `zh_Hant`.
2. Translate every file. Keep the names and the placeholders (`{name}`, `{count}`); you
   may move placeholders within a sentence and add plural forms your language needs.
3. Run the checks above. List the phrases that are meant to stay identical to English
   under your code in `CatalogueTest::SAME_AS_ENGLISH`.
4. On a running board, run `bin/inferno cache:clear`. The language then appears in the
   language menu and the preferences, and can become the default.

The file `defaults.php` holds the names and descriptions of the forums and groups a new
board starts with. The installer writes them into the database, in the board's language as
originals and in every other one as translations, so they are plain text: no placeholders
and no straight apostrophes. On a board that exists already, **Translations** in the Admin
control panel offers to add those of a new language. The reactions a board starts with are
ordinary phrases until an administrator renames them.

A language that runs from right to left needs nothing more: pages in it are mirrored (see
[Both directions of writing](#both-directions-of-writing)). None ships yet, so the layout has
only been checked with the made-up language `ar_XB`, not by people who read such a script
every day; reports are welcome.

## Names administrators give

What administrators name and write themselves is no phrase. They translate it under
**Admin control panel → Translations**, or with the *Translate* button where they edit it:

| Kind | Texts | Who may translate |
| --- | --- | --- |
| Forums and categories | title, description, rules, template for new threads | *Manage forums* |
| Prefixes | title | *Manage forums* |
| Thread fields | title, description, unit, and the title of every option | *Manage forums* |
| Groups | title, description, the title members get, and the title ladder | *Manage groups and permissions* |
| Trophies | title, description | *Manage members* |
| Profile fields | title, description, options (one line for each) | *Manage members* |
| Reactions | name, once an administrator renamed the reaction | *Change board settings* |
| Notices | title, message | *Change board settings* |
| Settings | the board's description, the message while it is closed, the question at registration and its answers | *Change board settings* |

- **A text without a translation shows its original**, so the originals should be in the
  board's default language, which most readers understand. The original is always the one
  in the edit form; a translation into its own language is not needed.
- **Names from the installer** come with their translations. When the board learns another
  language later, the page offers to add them for whatever nobody renamed.
- **When an original changes**, its translations stay but are listed under *Original
  changed since*, until someone changes the translation or says that it still fits.
- **The original remains in** the addresses of pages (they are the same in every
  language), the logs, the Admin control panel, data exports and webhooks. The REST API
  answers in the language of the member the key acts as.
- **Registration answers:** a newcomer may answer the question in any language it is
  asked in; the original answers always count.
- **Pages** (*Pages* in the Admin control panel) and the legal documents have their
  languages in their own editors.
- **Not translatable:** the board's title, tags, the names of custom emoji, and what only
  the team reads (warning presets, macros, saved replies).

For developers: `I18n\Translatable` lists the kinds with their texts, and
`I18n\ContentTranslations` lays translations over the rows a repository loads (`row()`),
so what is built from them is in the reader's language. What is stored for others, such as
alerts and log entries, keeps the original (`stored()`) next to the id and is translated
when it is read. Something cached for all readers holds the plain rows, never the
translated ones.

## Forums in one language

A board can serve several language communities. In the form of a category or forum
(**Admin control panel → Forums**), *Language* says what its members write in; a category
decides for everything below it. Forums without a language are for everyone.

- **Each language has a list of its own** at its code, such as `/de` or `/pt-BR`: the
  forums in it, and those for everyone.
- **The forum list, What's new and featured threads** show a reader the forums in the
  language they read the board in, or in those a member ticked under *Preferences →
  Languages of forums*. Where the board has no forum in a reader's language, they see all.
  The pages of What's new say which languages they leave out.
- **It is an order, not a lock.** Links, search, tags, followed members, digests and alerts
  lead into every forum a visitor may see. To keep people out, use permissions.
- **Guests who picked no language** read the list, forums and threads of a section in its
  language, whatever their browser asks for. Everyone else keeps their own.
- **What members write** gets a `lang` attribute where its language is not that of the
  page, so that screen readers, hyphenation and spell checking know it.

A forum in German needs no German name; *Translations* lists it for the other languages
only. For developers: `Forum\LanguageSections` answers which language a forum is in and
which forums the visitor's lists show.

## German style

- Informal **du**, written in lower case (`dein Profil`), as German-speaking
  communities usually do. "Du" is capitalised only at the start of a sentence.
- Short and natural rather than literal. Buttons are verbs or nouns, as in common
  German software ("Speichern", "Abbrechen", "Antworten").
- Typography: „deutsche Anführungszeichen“, a dash with spaces („ – “), and the
  ellipsis character („…“).
- Keep placeholders exactly as they are.

### Glossary

| English | German |
| --- | --- |
| thread, new thread | Thema, Thema erstellen |
| post, reply | Beitrag, Antwort / antworten |
| forum, category, sub-forum | Forum (Foren), Kategorie, Unterforum |
| member, guest, staff | Mitglied, Gast, Team |
| conversation | Unterhaltung |
| alert, notification | Benachrichtigung |
| watch | beobachten |
| bookmark | Lesezeichen |
| reaction | Reaktion |
| thread prefix, tag | Themen-Präfix, Tag |
| poll | Umfrage |
| solution | Lösung |
| warning | Verwarnung |
| ban, reply ban | Sperre / sperren, Antwortsperre |
| report | Meldung / melden |
| approval queue | Freischaltungen |
| profile post | Profilnachricht |
| signature | Signatur |
| trophy, promotion | Trophäe, Beförderung |
| notice | Hinweis |
| draft | Entwurf |
| attachment | Anhang |
| log in, log out, register | anmelden, abmelden, registrieren |
| two-step verification, passkey | Zwei-Schritt-Verifizierung, Passkey |
| preferences | Einstellungen |
| ignore, follow | ignorieren, folgen |
| unread, mark read | ungelesen, als gelesen markieren |
| what's new | Neuigkeiten |
| summary (digest) | Zusammenfassung |
| API key | API-Schlüssel |
| spam cleaner | Spam-Bereiniger |
| lock, stick, move, merge | schließen, anpinnen, verschieben, zusammenführen |
| quote, mention | zitieren, Erwähnung |
| moderator log | Moderationsprotokoll |
| case file | Akte |
| edit history | Bearbeitungsverlauf |
| scheduled threads | geplante Themen |
| experts | Profis |
