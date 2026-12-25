# Container image

The repository builds one image that runs the whole board: nginx, PHP-FPM 8.6 and the
background tasks. It is based on the official `php:8.6-fpm-trixie` image (Debian 13) and
adds the PHP extensions the board needs. [`compose.yaml`](../compose.yaml) runs it with
PostgreSQL. The image is not published to a registry yet: build it from the repository.

For a board without containers, see the [deployment guide](DEPLOYMENT.md). Most of it
applies here too (mail, push notifications, sign-in providers, Redis, a bucket); this
guide covers what is different.

## Quick start

```sh
git clone https://github.com/rWin-exe/inferno-forum.git && cd inferno-forum
echo "INFERNO_DB_PASSWORD=$(openssl rand -hex 24)" > .env
docker compose up -d --build
docker compose logs web        # shows the install token
```

Open <http://localhost:8080> and follow the installer: enter the token from the log, and
the board's name and first administrator. The database comes from `compose.yaml`
(`INFERNO_DB_*`, [below](#settings)), so the installer does not ask for it. The port is
reachable from this machine only; for anything else, put a reverse proxy with TLS in
front ([below](#reverse-proxy-and-https)).

The command line installs a board too. It asks for what the options leave out, except for
the database, which it takes from `compose.yaml` as well:

```sh
docker compose exec web inferno install --url=http://localhost:8080
```

## What runs in the container

The image runs as `www-data` (uid 33) under [tini](https://github.com/krallin/tini).
Its command chooses what runs:

| Command | What runs |
| --- | --- |
| `web` (the default) | nginx on port 8080, PHP-FPM, and `bin/inferno cron` every `INFERNO_CRON_INTERVAL` seconds |
| `cron` | only the background tasks, for a container of their own |
| anything else | that program, for example `inferno upgrade` or `sh` |

`inferno` in the container is `bin/inferno`: `docker compose exec web inferno routes`.
The background tasks start about 10 seconds after the installation and then run every
5 minutes; their output appears in the container's log only when something fails. When
`docker stop` (SIGTERM) arrives, requests in progress are finished first.

## Data

| Path | Contents |
| --- | --- |
| `/srv/inferno/storage` | the board's settings (`storage/config/local.php`, with its key), attachments, a SQLite database if you chose one, logs, e-mails written instead of sent, caches and tokens |
| `/srv/inferno/public/data` | avatars and the files of the board's look (logos, site icon, stylesheets) |

Both are volumes. With `compose.yaml`, the database is in the volume `db`. Nothing else
in the container changes, so the root file system can be read-only.

**Backups:** the database and both volumes. With `compose.yaml`:

```sh
docker compose exec -T db pg_dump --username=inferno inferno > inferno.sql
docker run --rm -v inferno_storage:/data:ro -v "$PWD":/backup debian:trixie-slim \
  tar czf /backup/storage.tar.gz -C /data .
docker run --rm -v inferno_public-data:/data:ro -v "$PWD":/backup debian:trixie-slim \
  tar czf /backup/public-data.tar.gz -C /data .
```

`storage.tar.gz` contains the board's key: keep it as safe as the database.

## Settings

The environment sets what depends on where the board runs:

| Variable | Default | Meaning |
| --- | --- | --- |
| `INFERNO_TRUSTED_PROXIES` | (none) | Reverse proxies whose `X-Forwarded-For` and `X-Forwarded-Proto` are believed: addresses or ranges, separated by commas or spaces ([below](#reverse-proxy-and-https)) |
| `INFERNO_PHP_WORKERS` | `8` | PHP-FPM processes, each serving one request at a time |
| `INFERNO_CRON` | `on` | `off` leaves the background tasks to another container |
| `INFERNO_CRON_INTERVAL` | `300` | Seconds between runs of the background tasks, at least 60 |
| `INFERNO_ACCESS_LOG` | `off` | `on` writes nginx's access log to the container's log. It shows the proxy's address, not the visitor's. |
| `INFERNO_LOCAL_CONFIG` | `/srv/inferno/storage/config/local.php` | Where the board's settings are kept |
| `INFERNO_UPGRADE` | `on` | `off` leaves database changes of a newer image to `inferno upgrade` or the browser ([below](#updates)) |

The board's own settings can come from the environment too. They win over
`storage/config/local.php`, and the installer neither asks for them nor writes them
there. Each also works with `_FILE` appended, naming a file that holds the value (a
Docker or Kubernetes secret), which keeps passwords out of `docker inspect`; a line break
at the end of the file is ignored. Setting both is an error, as is a value of the wrong
kind, and the container's log names the variable (never the value).

| Variable | Setting ([deployment guide](DEPLOYMENT.md)) |
| --- | --- |
| `INFERNO_URL` | The board's address, `app.url` |
| `INFERNO_KEY` | The board's key, `app.key` (base64, 32 bytes). Keep it: sessions, two-step secrets and encrypted backups depend on it |
| `INFERNO_DB_DRIVER` | `sqlite`, `mysql` or `pgsql` |
| `INFERNO_DB_HOST`, `INFERNO_DB_PORT` | Database server and port |
| `INFERNO_DB_NAME` | Database name; for SQLite the file, relative to `/srv/inferno` |
| `INFERNO_DB_USER`, `INFERNO_DB_PASSWORD` | Database user and password |
| `INFERNO_DB_PERSISTENT` | `on` keeps connections open between requests (recommended for PostgreSQL) |
| `INFERNO_MAIL_TRANSPORT` | `smtp` to send e-mail, `log` to write it to `storage/mail` (`php` needs a mail program, which the image does not have) |
| `INFERNO_MAIL_FROM`, `INFERNO_MAIL_FROM_NAME` | Sender address and name |
| `INFERNO_SMTP_HOST`, `INFERNO_SMTP_PORT`, `INFERNO_SMTP_ENCRYPTION` | Mail server, port, `tls`, `ssl` or `none` |
| `INFERNO_SMTP_USER`, `INFERNO_SMTP_PASSWORD` | Mail server sign-in |
| `INFERNO_MAIL_RETURN_ADDRESS`, `INFERNO_MAIL_RETURN_PLUS_TAGS` | Where undeliverable e-mails come back to, and `on` if that address takes a mark behind a plus ([details](DEPLOYMENT.md#e-mails-that-come-back)) |
| `INFERNO_POP3_HOST`, `INFERNO_POP3_PORT`, `INFERNO_POP3_ENCRYPTION` | The mailbox for them: server, port, `ssl`, `tls` or `none` |
| `INFERNO_POP3_USER`, `INFERNO_POP3_PASSWORD` | Sign-in to that mailbox |
| `INFERNO_CACHE_DRIVER` | `file` or `redis` |
| `INFERNO_REDIS_HOST`, `INFERNO_REDIS_PORT`, `INFERNO_REDIS_DATABASE` | Redis server, port and database number |
| `INFERNO_REDIS_USER`, `INFERNO_REDIS_PASSWORD`, `INFERNO_REDIS_TLS` | Redis sign-in, and `on` for TLS |
| `INFERNO_STORAGE_DRIVER` | `local` or `s3` |
| `INFERNO_S3_ENDPOINT`, `INFERNO_S3_REGION`, `INFERNO_S3_BUCKET`, `INFERNO_S3_PREFIX` | The bucket |
| `INFERNO_S3_KEY`, `INFERNO_S3_SECRET`, `INFERNO_S3_PATH_STYLE` | Its access key and secret, and `off` for virtual-host-style addresses |

The system status page lists which of these are set (by name only). Everything else, such
as sign-in providers, is in `storage/config/local.php`. The container has no editor, so
copy the file out, change it and copy it back:

```sh
docker compose exec web cat storage/config/local.php > local.php
# edit local.php
docker compose exec -T web sh -c 'cat > storage/config/local.php' < local.php
docker compose restart web
rm local.php                   # it contains the board's key
```

Copying with `cat` keeps the file's owner and permissions (`www-data`, `0640`).
`docker compose cp` would leave it owned by root and readable by everyone. The restart is
needed because OPcache does not check files for changes.

## Reverse proxy and HTTPS

The container speaks plain HTTP on port 8080. Put Caddy, nginx, Traefik or a load
balancer in front for TLS, and:

- set `INFERNO_TRUSTED_PROXIES` to the proxy's address, **before installing** if you can,
  so that the installer suggests the `https://` address, sign-in records show visitors'
  addresses and rate limits apply to each visitor. List only proxies: whoever connects
  from a listed address can claim to be any visitor;
- check that the proxy sends `X-Forwarded-For` and `X-Forwarded-Proto` (Caddy and
  Traefik do by default) and accepts request bodies of at least 12 MB, the largest
  upload the image accepts;
- use the `https://` address as the board's address (`app.url`).

A proxy on the host that connects to `127.0.0.1:8080` reaches the container from the
gateway of the compose network. That is the address to trust:

```sh
docker network inspect inferno_default --format '{{(index .IPAM.Config 0).Gateway}}'
```

nginx on the host, for example:

```nginx
server {
    listen 443 ssl;
    server_name forum.example.com;
    # ssl_certificate and ssl_certificate_key …
    client_max_body_size 12m;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}
```

## Updates

Back up first, then:

```sh
git pull
docker compose up -d --build
docker compose logs web
```

The new container notices that another image used the volume before, and renews the
compiled templates, routes and phrases in `storage/cache`. If the new version also
changes the database, it applies the changes before it serves pages, and the log lists
them. Containers that start at once take turns; the later ones find nothing left to do.
Should the update fail, the board shows "This board is being updated", the log says why,
and the next start tries again.

With `INFERNO_UPGRADE=off` the board waits instead, and the log names an update token. Run
the update then:

```sh
docker compose exec web inferno upgrade
```

or open the board in a browser and enter the token. Until the update has run, the
background tasks wait too, and say so in the log.

## Host directories

Volumes created by Docker belong to the right user by themselves. A host directory
mounted instead (`./storage:/srv/inferno/storage`) must be writable for uid 33:
`sudo chown -R 33:33 ./storage ./public-data`. Alternatively, start the container as
root (`user: root` in `compose.yaml`). It then gives the data directories to `www-data`
and carries on as `www-data` without any capabilities; only tini keeps root. That needs
the capabilities `CHOWN`, `SETUID` and `SETGID`, so with `cap_drop: [ALL]` add them
again with `cap_add`.

## Hardening

`compose.yaml` runs the image with a read-only root file system (only the two volumes
and a `tmpfs` at `/tmp` are writable), without any capabilities, with
`no-new-privileges`, and with the port bound to `127.0.0.1`. PHP-FPM listens on a Unix
socket in `/tmp` that only `www-data` can use; nginx serves `public/` alone and passes
every other request to `public/index.php`. The health check asks PHP-FPM through nginx,
from inside the container. The board's settings are written readable for `www-data`
only.

## Extensions

The image contains none. Either mount a directory read-only:

```yaml
    volumes:
      - ./extensions:/srv/inferno/extensions:ro
```

or build an image of your own with them:

```dockerfile
FROM inferno-forum:local
COPY extensions/acme/hello /srv/inferno/extensions/acme/hello
```

Then install them as usual: `docker compose exec web inferno extension install acme/hello`
(see [Extensions](EXTENSIONS.md)).

## Several containers

Several web containers for one board need what several web servers need
([deployment guide](DEPLOYMENT.md#11-several-web-servers)): a bucket for files, Redis for
the data cache, and the same settings in each, for example through a read-only file at
`INFERNO_LOCAL_CONFIG`. The background tasks may run in every container: a run holds a
lease in the database, so only one works at a time. To keep them off the web containers
anyway, set `INFERNO_CRON=off` there and run one container with the command `cron`.
This has not been tried yet with several containers.

## Building

```sh
docker build -t inferno-forum .
```

The build downloads Debian packages; `--build-arg PHP_VERSION=8.6` is the default. A
package mirror or proxy is passed the usual way, for example
`--build-arg https_proxy=…`.

The image is about 850 MB, of which about 730 MB is the official PHP image (it keeps the
compilers for building extensions). Its PHP is built thread-safe (ZTS). The measurements
in [PERFORMANCE.md](PERFORMANCE.md) were made without a container and with a
non-thread-safe PHP; the image itself has not been benchmarked.

## Tested

With Docker 29 and Compose 5.7 on x86-64 (`amd64`):

- an installation in the browser with PostgreSQL 17 (`compose.yaml`) and SQLite, and
  one with the command line against MariaDB 10.11; then a thread with an attachment, an
  avatar and a data download, without errors in the browser's console;
- background tasks shortly after the installation and then on schedule, also in a
  container of their own;
- restarting and re-creating the container, a newer image with and without database
  changes, and `docker stop`;
- starting as root with host directories that belong to root, with and without the
  capabilities it needs;
- the forwarded address and scheme with and without `INFERNO_TRUSTED_PROXIES`;
- an installation with the database from `compose.yaml`'s `INFERNO_DB_*` variables, in the
  browser and on the command line, an update applied at start, a password from
  `INFERNO_DB_PASSWORD_FILE`, and the message for a wrong variable (December 2026).

ARM (`arm64`) and several containers for one board have not been tested.
