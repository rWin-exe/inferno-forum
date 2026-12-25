# Deployment

This guide installs Inferno Forum on a Linux server with nginx and PHP-FPM. For a hosting
package without a server of its own, see [On a hosting package](WEBHOSTING.md). The
configuration files referenced here are in `deploy/`. They are the files used for the
measurements in [PERFORMANCE.md](PERFORMANCE.md), adapted only for paths. To run the
board in a container instead, see [CONTAINER.md](CONTAINER.md).

## 1. PHP 8.6

Inferno Forum needs **PHP 8.6.x** (stable). Install it from your distribution or a
trusted package repository if one provides 8.6. Otherwise build it from the official
source tarball and verify the checksum published on php.net. The development
environment for this project had only PHP 8.3, so 8.6.0 was built from source with:

```sh
./configure --prefix=/opt/php-8.6 \
  --with-config-file-path=/opt/php-8.6/etc --with-config-file-scan-dir=/opt/php-8.6/etc/conf.d \
  --enable-fpm --enable-mbstring --enable-intl --enable-exif --enable-gd --with-jpeg --with-webp \
  --with-freetype --with-openssl --with-zlib --with-sodium --with-password-argon2 \
  --with-pdo-mysql=mysqlnd --with-pdo-pgsql --with-pdo-sqlite --with-zip
make -j"$(nproc)" && make install
```

Check that the required extensions are present: `php -m` must list ctype, dom, fileinfo,
gd, intl, json, mbstring, openssl, PDO (and the driver for your database), sodium, uri,
zip (for members' data downloads) and Zend OPcache. `php -r 'print_r(gd_info());'` should
report JPEG and WebP support.

## 2. Code and permissions

```sh
sudo git clone https://github.com/rWin-exe/inferno-forum.git /srv/inferno
cd /srv/inferno
sudo chown -R root:root /srv/inferno
sudo chown -R www-data:www-data storage public/data
```

Only `storage/` and `public/data/` need to be writable by the PHP user, and `config/`
while the board is being installed (step 4).

## 3. Database

- **PostgreSQL** (recommended for larger boards): create a role and a database owned by
  it, with UTF-8 encoding.
- **MariaDB / MySQL**: `CREATE DATABASE inferno CHARACTER SET utf8mb4 COLLATE
  utf8mb4_unicode_ci;` and a user with full rights on it. Tested with MariaDB 10.11 and
  MySQL 8.0. On a large board, raise `innodb_buffer_pool_size` above the size of the table
  `search_index` ([why](PERFORMANCE.md#searching-a-large-board-and-mariadbs-memory)).
- **SQLite**: nothing to create. The file lives in `storage/` and uses WAL mode.
  This suits small to medium communities on a single server.

## 4. Install

The installer creates the database tables and the first administrator account, and
writes `config/local.php`: application key, URL, environment and database settings. For
PostgreSQL it enables persistent connections (see
[PERFORMANCE.md](PERFORMANCE.md#postgresql-use-persistent-connections)). Let the PHP user
write to `config/` for the installation:

```sh
sudo chown www-data config
```

Then install on the command line:

```sh
sudo -u www-data bin/inferno install \
  --env=production --url=https://forum.example.com \
  --db=pgsql --db-host=127.0.0.1 --db-name=inferno --db-user=inferno \
  --title="Example Community" --language=en --timezone=Europe/London \
  --admin=Admin --email=admin@example.com
```

Options you leave out, such as the database and administrator passwords, are asked for
interactively. Language and time zone are the board's own: visitors whose browser asks for
another installed language, or whose clock is in another zone, get theirs.

**Or install in the browser.** Set up PHP-FPM and nginx first (steps 5 and 6), then open
the board's address. As long as `config/local.php` does not exist, every address shows
the installer. It checks PHP, its extensions, the writable directories and whether private files can be
fetched from the web, then asks for the database, the board's name, address and time zone,
how to send e-mails, and the administrator account. The language it is shown in becomes the
board's. So that nobody else can install the board before you do, it also asks for a token
that it writes to the server:

```sh
sudo -u www-data bin/inferno setup:token
```

The token is deleted once the board is installed. Neither installer touches a database
that already contains a board, and both check the administrator's details before they
create any tables.

To keep the settings somewhere else than `config/local.php`, set `INFERNO_LOCAL_CONFIG`
to the file's path in the environment of PHP-FPM and of the command line. The container
image does this to keep them with the board's data.

Afterwards, give `config/` back to root and make `config/local.php` readable only by
root and the PHP user:

```sh
sudo chown root:root config
sudo chown root:www-data config/local.php && sudo chmod 640 config/local.php
sudo -u www-data bin/inferno views:warm
```

After signing in, the dashboard of the Admin control panel lists what a new board still
needs, from its forums to cron and a first backup. The steps tick themselves once they are
done.

## 5. PHP-FPM and php.ini

- Copy `deploy/php.ini` to PHP's `conf.d` directory, for example
  `/opt/php-8.6/etc/conf.d/90-inferno.ini` or `/etc/php/8.6/fpm/conf.d/90-inferno.ini`.
  It enables OPcache with `validate_timestamps=0`, so **reload PHP-FPM after every
  deploy**.
- Copy `deploy/php-fpm.conf` as a pool, for example `/etc/php/8.6/fpm/pool.d/inferno.conf`.
  Adjust `pm.max_children` to your CPU and memory: a request peaks at about 5 MB, and a
  member's page takes 6 to 10 ms of processor time. If you use PostgreSQL persistent
  connections, keep `max_connections` above the total number of FPM workers.

## 6. nginx

Copy `deploy/nginx.conf` to `/etc/nginx/sites-available/inferno`, set `server_name`, then
enable it. Only `public/` is the web root, only `index.php` is executable, dotfiles are
denied, and fingerprinted `/assets` are cached immutably. Other addresses ending in
`.php` go to the front controller as well, which redirects those of an imported forum
(see [Importing another forum](IMPORT.md)) and answers the rest with "not found".

### In a directory of a website

The board can also be a part of a website that has other content, as in
`https://example.com/forum`. Install it with that address, put a symbolic link to `public/`
into the website, and give nginx this for the website's `server`:

```sh
sudo ln -s /srv/inferno/public /srv/website/forum
```

```nginx
location /forum {
    root /srv/website;
    location ~ ^/forum/(?:assets|data)/ { try_files $uri /forum/index.php$is_args$args; }
    location ~ /\. { deny all; }
    location = /forum/index.php {
        fastcgi_pass unix:/run/php/inferno.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root/forum/index.php;
        fastcgi_param HTTP_PROXY "";
    }
    location ~ \.php$ { rewrite ^ /forum/index.php last; }
    try_files $uri /forum/index.php$is_args$args;
}
```

Search engines read `robots.txt` only at the top of a website: name the board's sitemap in
the one there (`Sitemap: https://example.com/forum/sitemap.xml`). To move a board to
another address, change `app.url` and run `bin/inferno cache:clear`.

### TLS and reverse proxies

Serve the board over HTTPS only (certbot, or TLS at a load balancer). Set `app.url` to the
`https://` address. HSTS and the `__Host-` session cookie are then used automatically.
If TLS ends at a proxy in front of nginx, list that proxy's addresses in
`config/local.php`:

```php
'app' => ['trusted_proxies' => ['10.0.0.0/8']],
```

Only then are `X-Forwarded-For` and `X-Forwarded-Proto` honoured.

## 7. Mail and push notifications

The installer in the browser sets this up if you like. Otherwise messages are written to
`storage/mail/`, which is meant for development; for production, add SMTP settings to
`config/local.php`:

```php
'mail' => [
    'transport' => 'smtp',
    'from_address' => 'no-reply@example.com',
    'from_name' => 'Example Community',
    'smtp' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls',
               'username' => '…', 'password' => '…'],
],
```

`'transport' => 'php'` hands e-mails to PHP's `mail()` instead, and with that to the
server's own mail program (`sendmail_path`); it needs no more than a `from_address`.

`encryption` is `tls` (STARTTLS, required before any credentials are sent), `ssl`
(implicit TLS) or `none`. Configure SPF and DKIM for the sending domain. The SMTP client
is tested against a scripted SMTP server: authentication, envelope, MIME framing,
dot-stuffing, and refusal to authenticate without STARTTLS. Then try it with your own
provider: **System status** in the Admin control panel sends a test e-mail to your own
address straight away (not through the queue) and shows the mail server's error if it
fails.

**E-mail log** in the Admin control panel lists what was sent to whom and what became of
it: the recipient, the kind of e-mail and the mail server's answer, never the subject or
the text. Entries are kept for 30 days (Settings → Privacy). "Sent" means that your mail
server took the e-mail; whether it arrived shows only if it comes back.

### E-mails that come back

A board that keeps writing to addresses that do not work is soon taken for a spammer, and
its e-mails to everybody else suffer. Give returned e-mails an address and a mailbox of
their own, and the board learns from them:

```php
'mail' => [
    // …
    'returned' => [
        'address' => 'returned@example.com',
        'pop3' => ['host' => 'pop.example.com', 'port' => 995, 'encryption' => 'ssl',
                   'username' => '…', 'password' => '…'],
    ],
],
```

- The address becomes the sender on the envelope (Return-Path), so its domain needs an
  SPF record that allows your mail server. Readers still see `from_address`.
- Cron looks into the mailbox every ten minutes. It deletes the returned e-mails it
  recognises and leaves everything else alone; still, use a mailbox for nothing else.
  `encryption` is `ssl` (implicit TLS), `tls` (STLS, required before the password is
  sent) or `none`. IMAP and sign-in with OAuth are not supported.
- If your mail server delivers `returned+anything@example.com` to the same mailbox, set
  `'plus_tags' => true`. The board then recognises e-mails even from the few mail servers
  that do not say which one they return.
- With a mail server of your own, the board needs no mailbox: let the address hand each
  e-mail to `bin/inferno mail:bounce`, run as the board's system user. In Postfix that is
  a line `returned: "|/usr/bin/php /srv/inferno/bin/inferno mail:bounce"` in an alias file
  that belongs to this user. `bin/inferno mail:bounce --file=mail.eml` tries it with one
  e-mail.
- Services that deliver e-mail for you may keep returned e-mails to themselves and show
  them in their own interface; the board has no connection to those.

What happens then:

- When a mailbox does not exist, the member gets no more notifications by e-mail at once.
  When it is full, or its server refuses the board's e-mails, that happens after returned
  e-mails on three different days within 30 days.
- Password resets, confirmation links and messages about the account's security are still
  sent.
- The member sees a notice on every page, and can enter another address or have a link
  sent to this one. Opening it, or an administrator's word on the member's page, brings
  the notifications back.
- Only an e-mail that carries the random mark of one the board sent counts, so nobody can
  switch off somebody else's e-mails with a made-up one.

The parts are tested with reports as mail servers write them and against a scripted POP3
server, not yet with a real provider's mailbox.

### Push notifications

Push notifications need the board on HTTPS (browsers only allow service workers and
push there, and on `localhost`) and outbound HTTPS from the server to the push services
browsers use. By default these are `fcm.googleapis.com` (Chrome, Edge on Android, Opera,
Samsung Internet), `updates.push.services.mozilla.com` (Firefox), `web.push.apple.com`
(Safari) and `*.notify.windows.com` (Edge on Windows). The board sends to no other host;
change the list in `config/local.php` if you need to:

```php
'push' => ['hosts' => ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', '*.push.apple.com', '*.notify.windows.com']],
```

If outbound traffic must go through a proxy, set `https_proxy` for PHP-FPM (in the
pool: `env[https_proxy] = http://proxy:3128`) and for cron; cURL uses it. The board
creates its push key (VAPID) on first use and stores it encrypted with `app.key`.
Replacing `app.key` therefore also replaces the push key, and members turn push
notifications on again. The contact e-mail address from the board settings is sent to
push services as the contact for the board. Administrators can turn push notifications
off in the board settings.

### Cards for links to other sites

Off by default. With *Settings → Posting & spam → Cards for links* set to all links, the
board reads the pages members link to, to show their title, description and, if wanted,
their preview picture. Like the image proxy, this needs PHP's curl extension and outbound
HTTP and HTTPS to the public internet, and does not use `https_proxy`. Pages are read by
the job queue, right after a request or by cron. The sites see the server's address and
the client name `InfernoForum-LinkPreview`, not who reads or wrote the post. Titles,
descriptions and pictures are the work of others: check whether showing them is allowed
where you are, and leave out sites that object under *Sites without cards*.

### Images from other sites

Images that posts embed from other sites are fetched by the board and served from its
own address, so that readers' browsers never contact those sites (**Settings → Posting &
spam → Images from other sites**). This needs PHP's curl extension and outbound HTTP and
HTTPS from the server to the public internet. The image proxy does not use `https_proxy`
or other proxy settings: it connects only to the address it has checked, so that no
proxy can carry it into the internal network. If the server cannot reach the internet
directly, choose "Load from their site after consent" or "Show as links" instead.

Copies are kept in `storage/image-proxy/`, at most 1 GB by default (the images fetched
longest ago go first). `config/images.php` changes the place and the limit, and lets
boards on an intranet embed images from private networks (loopback and link-local
addresses stay refused). Each copy is fetched again
after a week and removed 30 days after its last fetch; cron prunes the directory, which
needs no backup. **System status** shows how many copies the board keeps.

With the proxy, the board stores and serves copies of images that others published.
When a post is changed or deleted to remove an image, readers no longer ask for it, and
its copy is removed within 30 days. To remove every copy at once, empty
`storage/image-proxy/`.

In this mode, YouTube and Vimeo videos in posts also show their preview frame, which the
board fetches the same way: from `i.ytimg.com` for YouTube, and for Vimeo after asking
`vimeo.com` once per video which image on `i.vimeocdn.com` is the frame, and for videos
on the PeerTube servers you name, after asking that server the same. Readers' browsers
contact the video site only when they agree to load the player.

### Players for videos and audio

**Admin control panel → Settings → Posting** lists the sites whose players a message may
offer: YouTube, Vimeo, Twitch, Spotify and SoundCloud, each with a switch, and PeerTube
servers by their host name (`framatube.org`), as anybody can run one. A link on a line of
its own then shows a button that loads the player once the reader agrees; for sites that
are switched off it stays a link. Twitch plays only on boards served over `https://`.

### Sign-in providers

**Admin control panel → Sign-in providers** adds services members can sign in with:
GitHub, Discord, and every service that supports OpenID Connect, such as Google,
Microsoft Entra ID, GitLab, Keycloak or Authentik. Register the board at the service
first, as a web application with a client secret, and enter the redirect address shown on
that page: `https://<your board>/auth/oidc/callback`, built from `app.url`, which must
therefore be the board's public `https://` address. It is the same address for every
service.

**GitHub and Discord.** The page lists the steps on their site. The board asks the service
whether it accepts the client ID and the secret before it saves them, and says so when the
redirect address is missing there. It reads who signed in from their API (`github.com`,
`api.github.com`, `discord.com`): the number of the account, its names and its e-mail
address, nothing else, and keeps no access to the account. Each can be added once. A
GitHub Enterprise server of your own is not supported.

**OpenID Connect.** Add the provider with its issuer address, client ID and secret; the
board fetches `<issuer>/.well-known/openid-configuration` when it is saved. Issuer
addresses of common providers:

| Provider | Issuer |
| --- | --- |
| Google | `https://accounts.google.com` |
| Microsoft Entra ID | `https://login.microsoftonline.com/<tenant ID>/v2.0` (one tenant; the `common` address cannot be used, its issuer is a template) |
| GitLab | `https://gitlab.com`, or your own GitLab's address |
| Keycloak | `https://<host>/realms/<realm>` |
| Authentik | `https://<host>/application/o/<application slug>/` |

The scopes `openid email profile` suit most providers. For a provider inside your own
network (a Keycloak on the intranet, say), set `allow_private_addresses` in
`config/oidc.php`; loopback and link-local addresses stay refused.

All of them need PHP's curl extension and outbound HTTPS from the server to the service;
like the image proxy, these requests use no proxy settings and reach only public
addresses.

**After an import** from Discourse, Flarum, NodeBB, phpBB, XenForo, Invision or WoltLab,
the services members signed in with are listed already, as "Not set up yet". Enter a client
of the board's own for each, and those members sign in as before; see
[Importing](IMPORT.md#signing-in-with-other-services).

Client secrets are encrypted with a key derived from `app.key`. If `app.key` is
replaced, the secrets can no longer be read: the provider's page says so, and nobody
can sign in with that provider until the secret is entered again.

### Search engines (IndexNow)

**Settings → Search engines** can tell search engines that take part in
[IndexNow](https://www.indexnow.org) (Bing, Yandex and others) about new and changed
public threads, so that they visit them soon. It is off by default. When it is on,
cron sends the addresses with each run to `https://api.indexnow.org/indexnow` (outbound
HTTPS; `https_proxy` is used if set), together with the board's key, which the board
serves at `/<key>.txt` while IndexNow is on. That file must be reachable at the board's
address from `app.url`; `deploy/nginx.conf` passes it to PHP like every other address
that is not a file.
Only what changes after the setting is switched on is sent. **System status** shows
when addresses were last sent and why the service refused them, if it did.

## 8. Cron

```cron
*/5 * * * * www-data /usr/local/bin/php /srv/inferno/bin/inferno cron > /dev/null
```

Errors go to the error output, so this line keeps quiet while all is well, and cron mails
you what went wrong (to `MAILTO`, if the server can send mail).

**Without a command line**, as on many hosting packages, there are two more ways:

- **An address.** The system page of the Admin control panel shows one, under "Background
  tasks", that runs them when it is opened. Have your provider's scheduler open it every 5
  to 15 minutes. It ends in a key derived from `app.key`, and answers in one line how the
  run went.
- **Visits.** When nothing has run the tasks for 20 minutes, the next visit does, after its
  page was sent, for about ten seconds at most; the visit after that goes on with what was
  left. This needs nothing set up, but on a quiet board summaries and scheduled threads
  come late. `'app' => ['tasks_by_visits' => false]` in `config/local.php` turns it off.

Cron runs queued jobs that are still waiting, carries out scheduled thread changes,
sends the summaries of staff e-mails that waited out their quarter hour, writes to members
who asked to hear what they missed while they were away, expires sessions, tokens, bans,
reply bans and rate limits, prunes old alerts, read markers, uploads and login records,
deletes accounts whose grace period has passed, removes IP addresses past the retention
period, updates daily statistics, has SQLite and PostgreSQL look at the sizes of tables they pass
over by themselves, re-renders outdated signatures, awards trophies, applies automatic promotions and removes old copies of images
from other sites.

Scheduled thread changes run on the first cron run after their time, so with the
schedule above up to five minutes late. A thread whose change has come due is brought
up to date as soon as someone opens it, so readers never see it in the old state.
Scheduled threads work the same way: cron publishes them, and a forum publishes those
that are due as soon as someone opens it.

**System status** in the Admin control panel lists these tasks with when each last ran,
how many items it handled and how long it took, and can run one or all of them at once,
for example promotions right after changing them, or everything while cron is not set up
yet. Runs started there, and those by visits, are marked and do not count as cron having
run. One run at a time,
also across servers that share the database: a run holds `storage/cron.lock` and a lease
in the database, and a cron run that finds another one busy does nothing and exits
normally. A task that fails is logged; the others still run, and
`bin/inferno cron` exits with an error at the end. Its error is shown next to the task,
and until it runs without one the task counts as a warning in the status, which the
dashboard sums up.

The page also shows when cron last ran and warns when it has not run for an hour, unless
visits do its work. It also checks the job queue, e-mail delivery, PHP's
upload limits against the board's, OPcache, disk space, writable directories and the
protection of `config/local.php`, and lists the newest warnings and errors from
`storage/logs`. Only full administrators can open it.

### Optional: a queue worker

E-mails are queued. They are sent right after the request that caused them, and cron
sends anything left over and retries failures. On busy boards, a worker sends them
continuously instead, for example with systemd:

```ini
# /etc/systemd/system/inferno-queue.service
[Unit]
Description=Inferno Forum queue worker
After=network.target

[Service]
User=www-data
ExecStart=/usr/local/bin/php /srv/inferno/bin/inferno queue:work --max-seconds=3600
Restart=always

[Install]
WantedBy=multi-user.target
```

The worker exits after an hour (so updated code is picked up when systemd restarts it)
and finishes the current job before stopping on SIGTERM. The Admin control panel shows
how many jobs are waiting or have failed, and can retry failed jobs.

## 9. Upgrades

To close the board while you work on it, for example during a move or a long backup,
use **Maintenance** in the Admin control panel: a message and an expected end, which
visitors see and search engines get as `Retry-After`. Administrators and groups allowed
to use a closed board (moderators by default) keep working. The board does not reopen by
itself. An update without a command line (below) closes the board on its own.

Back up the database first (step 10). Then fetch the new files and update:

```sh
cd /srv/inferno
sudo git pull
sudo -u www-data bin/inferno upgrade
sudo systemctl reload php8.6-fpm      # or your FPM service name
```

`bin/inferno upgrade` applies the new database migrations, renews the compiled
templates, routes and phrases, and compiles the templates again. Migrations are
append-only. On SQLite and PostgreSQL each one runs in a transaction; on MySQL/MariaDB
DDL commits implicitly, which is one more reason for the backup.

**Without a command line**, upload the new files instead. Until the database has caught
up, the board answers every request with a page saying that it is being updated (HTTP
503 with `Retry-After`, so search engines come back later; the API answers in JSON).
That page also has the button to run the update. It asks for a token it writes to
`storage/upgrade-token.txt` (`bin/inferno setup:token` shows it), so only someone with
access to the server's files can press it. While an update is pending, `bin/inferno cron` and `queue:work` stop with an
error instead of running.

Compiled templates, routes and phrases are not checked against their sources in
production. They are renewed automatically whenever the board's version changes, by
either way of updating. If you change files between releases, renew them yourself with
`bin/inferno cache:clear`, or with **Tools → Caches** in the Admin control panel.

### Extensions

Extensions ([EXTENSIONS.md](EXTENSIONS.md)) are code like the board's: keep
`extensions/` owned by root and readable by the PHP user. The board never writes there.
To add one, copy its directory to `extensions/<vendor>/<name>/` and install it in the
Admin control panel (**Extensions**) or on the command line:

```sh
sudo -u www-data bin/inferno extension install acme/hello
```

To update one, replace its files and run its update there, or with
`bin/inferno extension update acme/hello`. `bin/inferno upgrade` also runs every
extension update that is waiting, after the board's own. Until its update has run, the
extension is left out; the rest of the board keeps working. With several web servers,
deploy the same extension files to each: a server whose files are of another version
than the installed one leaves the extension out.

If an extension keeps the board from working, set
`'extensions' => ['safe_mode' => true]` in `config/local.php`. No extension runs then,
and the broken one can still be turned off or uninstalled. Remove the setting afterwards.

## 10. Backups

`bin/inferno backup` writes the database and the files (attachments, avatars, the files of
the board's look, also from a bucket) into one ZIP that restores into **any** of the three
databases:

```sh
# Daily from cron: a dated file in the directory, the newest 14 kept, encrypted.
INFERNO_BACKUP_PASSPHRASE='…' bin/inferno backup --dir=/var/backups/inferno --keep=14 --encrypt
# One file of your choosing, without the files (the database only).
bin/inferno backup --output=/tmp/board.zip --without-files
```

- **What is in it:** every table as lines of JSON (`tables/<name>.jsonl`), the files
  (`files/<store>/<key>`), and a `manifest.json` with the version, the migrations, and each
  table's row count and SHA-256. It is read in one consistent snapshot (PostgreSQL
  `REPEATABLE READ`, MariaDB's transaction snapshot, an SQLite read transaction), a block
  of rows at a time, while the board keeps running.
- **What is not:** `config/local.php` with its passwords and `app.key` (back it up on its
  own, somewhere safe), sessions (a stolen backup signs nobody in), the search index (rebuilt
  on restore), rate limits and who is online.
- **Encryption** (`--encrypt`, needs PHP's sodium extension): Argon2id turns the passphrase
  (at least 12 characters, from `INFERNO_BACKUP_PASSPHRASE` or typed in) into a key, and
  XChaCha20-Poly1305 encrypts the file in authenticated chunks. Without the passphrase the
  backup cannot be read, so keep it apart from the backups. Unencrypted backups hold
  personal data in the clear: the files are created readable by their owner only.
- **Room:** the tables are first written to PHP's temporary directory (`sys_temp_dir` in
  `php.ini`, else `TMPDIR` or `/tmp`), then packed next to the backup's final place. Files
  on the server's own disk take no room besides that: until they are packed, they have a
  second name (a hard link) in `storage/backup-links/`, so that the backup has them even if
  the board deletes them meanwhile. Files from a bucket, or on a drive that knows no hard
  links, are copied to the temporary directory first. All of it is removed when the backup
  is done or fails.
- The system page shows when the last backup was made, and warns after a week.
- Keep copies on another host. With files in a bucket ([section 11](#files-in-a-bucket)),
  the provider's versioning or replication is a good second line.

### Restoring, and moving to another database

`bin/inferno restore <file>` restores into the database in the configuration, which must be
empty; `--force` replaces whatever is in it (asked once more when run by hand). It makes the
tables with the migrations the backup was made with, loads the rows and checks their count
and checksum, runs the migrations the backup did not have yet (so an older backup restores
into a newer version, not the other way round), lets every table's counter continue after
its rows, puts the files back, rebuilds the permissions and the search index, and clears the
caches. Extensions' tables are restored when the extension is in `extensions/`.

Because the database may be of another kind than the backup's, this is also how a board
moves, for example from SQLite to PostgreSQL:

1. Close the board (Admin control panel → Maintenance), then
   `bin/inferno backup --output=board.zip`.
2. Create an empty PostgreSQL or MariaDB database, and point the `database` settings in
   `config/local.php` at it.
3. `bin/inferno restore board.zip`, check the board, and open it again (the restored
   setting keeps it closed until then).

Restore with the same `app.key`: two-step verification secrets and sign-in providers'
secrets are encrypted with it, and the restore warns when the key differs. Try a restore on
a separate host now and then.

## 11. Several web servers

Sessions, rate limits and all board data live in the database. Uploads, compiled
templates and the pages kept for guests are on local disk, and by default so is the data
cache. To run several web servers:

- keep attachments, avatars and the files of the board's look in a bucket that every
  server uses ([below](#files-in-a-bucket)), or share `storage/attachments`,
  `public/data/avatars` and `public/data/appearance` over a shared file system such as
  NFS;
- put the data cache in Redis, so that a change made through one server (settings, the
  version of the pages kept for guests) reaches the others at once. In
  `config/local.php`:

  ```php
  'cache' => [
      'driver' => 'redis',
      'redis' => ['host' => '10.0.0.5', 'password' => 'a long random password'],
  ],
  ```

  `config/cache.php` lists the other options: port, database number, an ACL user name,
  a key prefix for several boards sharing one Redis, a timeout and TLS. Entries are
  signed with a key derived from `app.key`, so a value written to Redis by anyone else is
  ignored. If Redis cannot be reached, the board keeps running without a cache and logs a
  warning; **System status** in the Admin control panel shows whether it answers.
  Without Redis, each server caches for itself: cached settings and reactions expire after
  60 seconds and board statistics after 5 minutes, so a change made through one server
  reaches the others within a minute;
- keep `storage/image-proxy` local to each server, or share it to fetch each image from
  other sites only once (`'images' => ['proxy_path' => '/shared/image-proxy']`);
- keep `storage/cache` local to each server. Each server also keeps its own pages for
  guests; with Redis, changes that empty that cache at once reach every server, otherwise
  the others follow within the cache's lifetime; and
- run cron on every server or on one, as is easier: a run holds a lease in the database,
  so a run on another server meanwhile does nothing and says so, and a server that dies
  in a run frees it after half an hour;
- deploy the same code to every server, then run `bin/inferno upgrade` on one and
  `cache:clear` and `views:warm` on the others. Updates hold a lease too: servers that
  run `upgrade` at once (as the container image does at every start) update one after
  the other, and the later ones find nothing left to do.

On a single server, Redis is slower than the file cache (see
[PERFORMANCE.md](PERFORMANCE.md#redis)). This configuration has not been benchmarked
with several servers.

### Files in a bucket

Attachments, avatars and the files of the board's look (logos, the site icon and the
board's stylesheets) can be kept in a bucket of an S3-compatible service: Amazon S3,
Cloudflare R2, Backblaze B2, Wasabi, MinIO, Garage, Ceph and others that accept requests
signed with AWS Signature Version 4. In `config/local.php`:

```php
'storage' => [
    'driver' => 's3',
    's3' => [
        'endpoint' => 'https://s3.eu-central-1.amazonaws.com',
        'region' => 'eu-central-1',
        'bucket' => 'forum-files',
        'key' => 'AKIA…',
        'secret' => '…',
    ],
],
```

`config/storage.php` lists the other options: a prefix (for several boards in one
bucket), a session token for temporary credentials, addresses with the bucket in the
host name (`'path_style' => false`), a timeout and a CA file for a service with a
certificate of its own. Cloudflare R2 expects the region `auto`.

- **Keep the bucket private.** The board signs every request and sends the files
  itself, after the same permission checks as for files on its own disk: an attachment
  in a forum guests cannot read stays hidden from them. The key needs to read, write and
  delete objects and nothing else; on Amazon S3 that is `s3:GetObject`, `s3:PutObject`
  and `s3:DeleteObject`, plus `s3:ListBucket`, without which S3 answers a missing file
  with "access denied" instead of "not found".
- **Avatars** come from the bucket through the board, with headers that let browsers
  keep each version for a year; a CDN or caching proxy in front of the board takes that
  load off the servers. Members' avatars are not copied to the servers, so one that is
  removed is gone everywhere at once.
- **The files of the board's look** are copied to each server's
  `public/data/appearance/` the first time they are asked for; from then on the web
  server sends them itself. The copies can be deleted at any time. `deploy/nginx.conf`
  passes requests for files that are not on disk under `/data/avatars/` and
  `/data/appearance/` to the board; keep that in a configuration of your own.
- **Attachments** are streamed from the bucket for every download, in pieces when a
  player or a download manager asks for ranges, and never kept on the server. Put the
  bucket close to the servers. `app.accel_redirect_prefix` only applies to files on the
  server's own disk.
- **Moving to the bucket**: copy the files that are already on disk first,

  ```sh
  sudo -u www-data bin/inferno storage:copy
  ```

  then set the driver to `s3` on every server and run the command once more for what was
  uploaded in between. It copies only what the bucket lacks and removes nothing on either
  side; `--dry-run` shows what it would copy. `storage:copy --to-local` copies everything
  back to the server's disk, for leaving the bucket.
- **Checking**: `bin/inferno storage:check` writes, reads and removes a test file in each
  store and names what fails. **System status** does the same with the attachments store
  at most every ten minutes, and shows where files are kept and any removals still
  waiting. The dashboard shows the last result without testing anew, so that a bucket
  that does not answer cannot hold it up.
- **When the bucket cannot be reached**, pages keep working. Uploads and changes to
  avatars and the board's look fail with a message, attachments answer 503 with
  `Retry-After`, and a data export is refused rather than made without the files. A file
  that cannot be removed (a deleted attachment, a replaced logo, an erased account's
  avatar) is noted, and cron removes it once the bucket answers again. Wrong settings
  are reported the same way, on **System status** and by `storage:check`, instead of
  stopping the board.

## 12. Account recovery

A member who lost both their authenticator and their recovery codes cannot sign in.
An administrator can turn two-step verification off for them in the Admin control
panel (**Members**). Where nobody can, for example because the only administrator is
the one locked out, or because the board requires two-step verification for staff and
no other administrator has it, turn it off on the server:

```sh
sudo -u www-data bin/inferno user:reset-two-step <username>
```

The command asks for confirmation (`--yes` skips it) and notes the reset in the board's
log in `storage/logs/`. Afterwards the member signs in with their password; if the board
requires two-step verification for staff, their staff rights wait until they set it up
again.

Members who signed in only with a provider that was removed or switched off, or who lost
their account at the provider, set a password with **Forgot password**: the link goes to
the address on their account.

A board whose administrators all lost their rights (the Admin control panel refuses
changes that would lock oneself out, but a board can be changed in the database, or an
administrator account lost) gets one back on the server:

```sh
sudo -u www-data bin/inferno admin:grant <username>
```

It adds the member to the Administrators group and gives that group back the rights to
open the Admin control panel and manage groups if they were taken away. What can still
stand in the way is reported rather than changed: *Never* for *Access the Admin control
panel* on another of the member's groups, or two-step verification the board requires of
staff.
