#!/bin/sh
# Container side: builds the package from the exported commit in /tmp/src into /tmp/out.
# Usage: inner-build.sh <version> <source-date-epoch> [<feed base> <release|test>]
set -eu
cd /tmp/src
mkdir /tmp/out
# Composer does not accept every suffix, so it gets the numeric part for its own metadata.
COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer COMPOSER_DISABLE_NETWORK=1 COMPOSER_ROOT_VERSION="${1%%-*}" \
	composer install --no-dev --no-scripts --no-plugins --no-interaction --no-progress --quiet
php scripts/build/package-zip.php /tmp/src /tmp/out "$1" "$2" "${3:-}" "${4:-release}"
