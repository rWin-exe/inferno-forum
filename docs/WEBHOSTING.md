# On a hosting package

This guide puts Inferno Forum on an ordinary hosting package: web space with PHP, where you
upload files and have no server of your own to look after. Nothing has to be built or
installed beforehand. For a server of your own, see [Deployment](DEPLOYMENT.md).

## What the package needs

- **PHP 8.6.** Many packages offer several versions and start with an older one; the choice
  is in the control panel, often per domain or directory. If your provider does not have
  8.6 yet, ask when it will: the board does not run on older versions, and says so instead
  of showing an empty page.
- **The usual PHP extensions.** `intl`, `gd`, `mbstring`, `zip` and `sodium` are the ones
  to look for. The installer checks them all and names what is missing.
- **Apache or LiteSpeed**, which read the `.htaccess` files that come with the board.
- **A database, or none.** MariaDB or MySQL is the usual choice. With SQLite there is
  nothing to create: the database is a file, which suits small and medium boards.

## 1. Upload the files

Download the ZIP file of a [release](https://github.com/rWin-exe/inferno-forum/releases),
or of the code as it is now (**Code → Download ZIP**), and unpack it. Upload everything in
it, best as the ZIP file itself if your provider's file manager can unpack it: there are
about 1,700 files.

**Files whose names begin with a dot belong to it**, such as `.htaccess`. Many FTP programs
hide them; look for a setting like "show hidden files" before you upload.

## 2. Point your domain at `public/`

Only the directory `public/` is meant to be seen from the web. In the control panel, set the
directory of your domain or subdomain to it, for example `/forum/public`. That is the best
way, and all it takes.

Where that cannot be set, the board also works with all of its files in the website:

- in the directory of the domain, for `https://forum.example.com`;
- in a directory of another website, for `https://example.com/forum`. Upload the board into
  a directory `forum` there.

Its `.htaccess` files then answer every address from `public/` and keep settings, database,
logs and uploads out of reach. The installer asks the web server whether that works, and
does not go on if it does not. Later, **System status** in the Admin control panel keeps an
eye on it.

> Often all domains of a package lie side by side in one directory that has an address of
> its own as well. The `.htaccess` file in the board's topmost directory looks after that
> case, too: leave it where it is, even if your domain points at `public/`.

## 3. Install

1. For MariaDB or MySQL, create a database in the control panel and note its name, the
   user, the password and the host.
2. Open your board's address. The installer appears, checks the server and asks for a
   token. You find that in the file `storage/install-token.txt` on your web space, with the
   file manager or your FTP program. So nobody else can install the board before you do.
3. Fill in the rest. The address is found by itself, also in a directory.
4. For e-mails, "PHP sends them" works on most packages without further ado. The sender
   should be an address of your domain that exists. Sending through a mailbox (SMTP) is more
   reliable; the installer signs in there once to see whether the details are right.

The dashboard then leads you through what else a new board needs. A test e-mail is one of
the first things there.

## 4. Have the background tasks run

E-mail summaries, scheduled threads, trophies and cleaning up are done in the background.
**Admin control panel → System status → Background tasks** shows an address for that. If the
package has cron jobs or scheduled tasks, have them open it every 5 to 15 minutes, or as
often as they can. Where a command can be run instead, the page shows that as well.

Without either, visits do it: when nothing has run the tasks for 20 minutes, the next
visitor's page is sent first, and then they run. For a small board that is enough.

## Updating

1. Make a backup (below).
2. Upload the files of the new version over the old ones. Your settings
   (`config/local.php`), `storage/` and `public/data/` are not among them and stay.
3. Open the board. If the database needs changes, a page says so; an administrator starts
   the update there with the token from `storage/upgrade-token.txt`.

## Backups

Most providers make backups of web space and databases; find out how far back they go and
how you get at them. To make your own, save

- the database, exported in the control panel (often with phpMyAdmin). With SQLite it is the
  file `storage/inferno.sqlite`, best copied while the board is closed for maintenance;
- `config/local.php`, which holds the board's key: without it, two-step verification and
  other encrypted data are lost;
- `storage/attachments/` and `public/data/`.

## What needs a command line

Many packages have one (SSH). These commands have no counterpart in the browser yet:

- [importing another forum](IMPORT.md);
- `bin/inferno backup` and `restore`, which also move a board between databases;
- getting back in without e-mail ([account recovery](DEPLOYMENT.md#12-account-recovery)).

Take care that `php` is version 8.6 there, too: `php -v` tells. Providers often have it as
`php8.6` or under a path of its own, as in `php8.6 bin/inferno cron`.

Without a command line, import and move a board on your own computer, then upload it with
its database.

## If something does not work

| What you see | What it is |
| --- | --- |
| "Inferno Forum needs PHP 8.6 or newer" | The domain still uses an older version. Change it in the control panel. |
| Only the first page works, everything else is "not found" | The `.htaccess` files are missing, or the web server does not read them. Upload the hidden files, or ask your provider for `mod_rewrite` and `AllowOverride All`. |
| "Internal Server Error" on every page | The web server does not know something in a `.htaccess` file. The provider's error log names the line. |
| "Anyone can fetch the board's private files" | The website begins in the board's topmost directory, and the `.htaccess` file there is missing. |
| A page without colours and layout | The address in `config/local.php` (`app.url`) is not the one you opened. |
| Files below the board's own limit are "too large" | PHP takes less than the board allows. **System status** shows both; `upload_max_filesize` and `post_max_size` are often in the control panel. |
| No e-mails arrive | **System status** sends a test e-mail and shows the error. Try SMTP instead of PHP's `mail()`. |

The board writes its errors to `storage/logs/`; **System status** shows the newest ones.

## Changing the address

After a move to another domain or directory, change `app.url` in `config/local.php`, without
a slash at its end, and clear the caches (**Tools → Caches**). In a directory of another
website, keep two things in mind:

- Search engines read `robots.txt` only at the top of a website. Put a line for the board
  into the one there: `Sitemap: https://example.com/forum/sitemap.xml`.
- A path in a menu, a link forum or a post, such as `/pages/rules`, means the board. To
  link to another part of the website, write the whole address.

## What has been tried

An imitation of such packages on Apache 2.4: PHP 8.6 through PHP-FPM, as FastCGI and as a
module of Apache; the board at the top of a website, in a directory and behind an alias;
`open_basedir`, 128 MB of memory, and functions such as `exec`, `set_time_limit` and
`disk_free_space` switched off; MariaDB 10.11 and SQLite. Installing, signing in, writing
with a picture, replying, searching, the REST API and the background tasks were walked
through in a browser. It has not been tried at a real provider or on LiteSpeed yet.
