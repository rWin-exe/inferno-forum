#!/bin/bash
# Inferno Forum — the container image's entrypoint (see docs/CONTAINER.md).
#
#   web        nginx and PHP-FPM on port 8080, and the background tasks
#              unless INFERNO_CRON=off (the default command)
#   cron       only the background tasks, every INFERNO_CRON_INTERVAL seconds
#   <program>  anything else runs as given, for example "inferno upgrade"
#              (the board's command line) or "sh"
set -euo pipefail

app=/srv/inferno
cd "$app"
: "${INFERNO_LOCAL_CONFIG:=$app/config/local.php}"
export INFERNO_LOCAL_CONFIG

say() { printf 'inferno: %s\n' "$*" >&2; }

# Started as root (to use a host directory that belongs to someone else):
# hand the board's data to www-data, then carry on as www-data. The image
# itself starts as www-data and never gets here.
if [ "$(id -u)" = 0 ]; then
  for dir in storage public/data; do
    mkdir -p "$app/$dir"
    if ! find "$app/$dir" \! -user www-data -exec chown www-data:www-data {} +; then
      say "Could not give $dir to www-data. Starting as root needs the capabilities CHOWN, SETUID and SETGID."
      exit 1
    fi
  done
  # The container's output belongs to root; PHP-FPM and nginx open it again as
  # www-data (/proc/self/fd/2), which the container runtime only allows when it
  # starts the container as that user itself. Only pipes and terminals, never a
  # file or device that the output might point to.
  for fd in 1 2; do
    case "$(readlink "/proc/$$/fd/$fd")" in
      pipe:*|/dev/pts/*) chown www-data:www-data "/proc/$$/fd/$fd" ;;
    esac
  done
  exec setpriv --reuid=www-data --regid=www-data --init-groups --inh-caps=-all --no-new-privs "$0" "$@"
fi

# The background tasks: on or off, and how often. Both are passed on as
# read here, so that PHP-FPM and the board see the same values.
case "${INFERNO_CRON:-on}" in
  off|0|false|no) INFERNO_CRON=off ;;
  *) INFERNO_CRON=on ;;
esac
if ! [[ ${INFERNO_CRON_INTERVAL:-300} =~ ^[0-9]{1,6}$ ]] || [ "${INFERNO_CRON_INTERVAL:-300}" -lt 60 ]; then
  say "INFERNO_CRON_INTERVAL must be a number of seconds, at least 60; using 300."
  INFERNO_CRON_INTERVAL=300
fi
INFERNO_CRON_INTERVAL=$(( 10#${INFERNO_CRON_INTERVAL:-300} ))
export INFERNO_CRON INFERNO_CRON_INTERVAL

mkdir -p /tmp/inferno /tmp/nginx
for dir in storage/attachments storage/cache storage/logs storage/mail public/data/avatars public/data/appearance "$(dirname "$INFERNO_LOCAL_CONFIG")"; do
  if ! mkdir -p "$dir" 2>/dev/null || [ ! -w "$dir" ]; then
    say "$dir is not writable for $(id -un) (uid $(id -u)). Give the volume or host directory to uid 33 (www-data), or start the container once as root."
  fi
done

installed() { [ -f "$INFERNO_LOCAL_CONFIG" ]; }

# Compiled templates, routes and phrases (and guest pages) in storage/cache
# are not checked against their sources. When another image used the volume
# last, they are cleared once, as "inferno upgrade" does after an update;
# database changes still wait for "inferno upgrade".
renew_cache() {
  local build previous stamp=storage/cache/.image-build
  build=$(cat "$app/.image-build")
  previous=$(cat "$stamp" 2>/dev/null || true)
  [ "$previous" = "$build" ] && return 0
  if php bin/inferno cache:clear > /tmp/inferno/cache-clear.log 2>&1 && printf '%s\n' "$build" > "$stamp"; then
    if [ -n "$previous" ]; then
      say "Another image ran here before: compiled templates, routes and phrases were renewed."
    fi
  else
    say "storage/cache could not be cleared for this image:"
    cat /tmp/inferno/cache-clear.log >&2
  fi
}

# Runs bin/inferno cron every INFERNO_CRON_INTERVAL seconds once the board is
# installed; until then it looks every 10 seconds, so that the first run
# follows the installer. Its output is shown only when something went wrong
# (a task failed, or an update waits for "inferno upgrade").
cron_loop() {
  local child=0 pause log=/tmp/inferno/cron.log
  trap 'if [ "$child" -gt 0 ]; then kill -TERM "$child" 2>/dev/null || true; fi; exit 0' TERM INT QUIT
  while :; do
    pause=10
    if installed; then
      php bin/inferno cron > "$log" 2>&1 &
      child=$!
      if ! wait "$child"; then
        cat "$log" >&2
      fi
      pause=$INFERNO_CRON_INTERVAL
    fi
    sleep "$pause" &
    child=$!
    wait "$child" || true
  done
}

web() {
  # The access log is off unless asked for: see nginx.conf.
  case "${INFERNO_ACCESS_LOG:-off}" in
    on|1|true|yes) echo 'access_log /dev/stdout combined;' > /tmp/nginx/access-log.conf ;;
    *) echo 'access_log off;' > /tmp/nginx/access-log.conf ;;
  esac
  echo web > /tmp/inferno/mode

  # The install token, or the update token while the database waits for
  # "inferno upgrade" after a newer image was started.
  if ! installed; then
    say "The board is not installed yet. Open it in a browser and follow the installer."
  fi
  php bin/inferno setup:token 2>&1 | sed 's/^/inferno: /' >&2 || true

  local fpm nginx cron=0 status=0
  php-fpm &
  fpm=$!
  nginx -e stderr -g 'daemon off;' &
  nginx=$!
  if [ "$INFERNO_CRON" = on ]; then
    cron_loop &
    cron=$!
  fi
  say "Inferno Forum is listening on port 8080$([ "$cron" -gt 0 ] && echo ", with the background tasks every $INFERNO_CRON_INTERVAL seconds")."

  # "docker stop" (SIGTERM; SIGQUIT too, which bash would otherwise ignore):
  # requests in progress are finished, then everything ends.
  stop() {
    trap - TERM INT QUIT
    kill -QUIT "$nginx" "$fpm" 2>/dev/null || true
    if [ "$cron" -gt 0 ]; then kill -TERM "$cron" 2>/dev/null || true; fi
    wait || true
  }
  trap 'stop; exit 0' TERM INT QUIT

  # Should nginx, PHP-FPM or the background tasks end on their own, the
  # container ends too, and the orchestrator can start it again.
  if [ "$cron" -gt 0 ]; then wait -n "$fpm" "$nginx" "$cron" || status=$?; else wait -n "$fpm" "$nginx" || status=$?; fi
  say "A process of the container ended unexpectedly (exit status $status); stopping."
  stop
  exit $(( status == 0 ? 1 : status ))
}

# A newer image's database changes are applied at start, unless INFERNO_UPGRADE=off
# leaves them to "inferno upgrade" or the browser. Containers starting at once take
# turns (a lease in the database); the later ones find nothing left to do. Should the
# update fail, the board stays closed and says so, and the log has the reason.
upgrade_on_start() {
  case "${INFERNO_UPGRADE:-on}" in off|0|false|no) return 0 ;; esac
  installed || return 0
  if ! php bin/inferno upgrade --if-needed > /tmp/inferno/upgrade.log 2>&1; then
    say "The update at start failed; the board stays closed until it succeeds:"
    cat /tmp/inferno/upgrade.log >&2
  elif ! grep -q 'is up to date' /tmp/inferno/upgrade.log; then
    sed 's/^/inferno: /' /tmp/inferno/upgrade.log >&2
  fi
}

renew_cache

case "${1:-web}" in
  web) upgrade_on_start; web ;;
  cron)
    upgrade_on_start
    echo cron > /tmp/inferno/mode
    say "Running the background tasks every $INFERNO_CRON_INTERVAL seconds."
    cron_loop
    ;;
  *) exec "$@" ;;
esac
