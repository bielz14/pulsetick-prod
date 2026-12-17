#!/bin/sh
# Generates the RS256 key pair for access tokens ONCE, into ./secrets/jwt:
#   secrets/jwt/private.pem          -> core and workers servers only
#   secrets/jwt/public/public.pem    -> booking and realtime servers
# Usage (repository root, core-symfony image present):
#   JWT_PASSPHRASE=<same as in deploy/core/.env> scripts/jwt-keys.sh
# Does nothing if the keys already exist. Generate on ONE machine and copy the
# files: keys generated separately on each server would not match.
set -eu

: "${JWT_PASSPHRASE:?set JWT_PASSPHRASE (the value in deploy/core/.env)}"
image="${IMAGE_PREFIX:-pulsetick-prod}/core-symfony:${IMAGE_TAG:-latest}"
dir="${JWT_OUT_DIR:-$(cd "$(dirname "$0")/.." && pwd)/secrets/jwt}"
mkdir -p "$dir"

docker run --rm --user root \
  -e JWT_PASSPHRASE \
  -e JWT_PRIVATE_KEY_PATH=/run/secrets/jwt/private.pem \
  -e JWT_PUBLIC_KEY_PATH=/run/secrets/jwt/public/public.pem \
  -v "$dir:/run/secrets/jwt" \
  "$image" sh -c '
    php bin/console lexik:jwt:generate-keypair --skip-if-exists \
    && chown -R www-data:www-data /run/secrets/jwt \
    && chmod 600 /run/secrets/jwt/private.pem \
    && chmod 755 /run/secrets/jwt/public \
    && chmod 644 /run/secrets/jwt/public/public.pem'

echo "Keys in $dir: copy the whole directory to core/workers servers, public/ to booking/realtime."
