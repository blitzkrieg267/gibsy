#!/bin/sh
# Install any extra CA certificates mounted at /extra-ca (e.g. the peer's Caddy internal root), then run the real command.
if ls /extra-ca/*.crt >/dev/null 2>&1; then cp /extra-ca/*.crt /usr/local/share/ca-certificates/ && update-ca-certificates >/dev/null 2>&1; fi
exec docker-php-entrypoint "$@"
