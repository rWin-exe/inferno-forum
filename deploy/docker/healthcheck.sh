#!/bin/sh
# Inferno Forum — the container's health check: nginx and PHP-FPM answer.
# It does not ask the database, so that a database outage does not get the
# container restarted (the board shows its own error page meanwhile).
# A container that runs only the background tasks counts as healthy.
if [ "$(cat /tmp/inferno/mode 2>/dev/null)" = web ]; then
  exec curl --fail --silent --show-error --max-time 4 --output /dev/null http://127.0.0.1:8080/fpm-ping
fi
exit 0
