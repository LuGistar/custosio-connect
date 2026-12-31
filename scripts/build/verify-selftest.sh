#!/usr/bin/env bash
# Negative tests of the verification, run on a package built from the given commit.
# Usage: verify-selftest.sh --commit=<commit> --version=<version> [--feed-base=<https URL> [--test-build]]
set -euo pipefail
PROG=verify-selftest
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

COMMIT=""; VERSION=""
for arg in "$@"; do
	case "$arg" in
		--commit=*)  COMMIT="${arg#*=}" ;;
		--version=*) VERSION="${arg#*=}" ;;
		*) feed_argument "$arg" || die "Unknown argument: $arg" ;;
	esac
done
resolve_commit common.sh verify-selftest.sh

run_in_export "$SHA" -- 'sh /tmp/src/scripts/build/inner-build.sh "$1" "$2" "$3" "$4"
php /tmp/src/scripts/build/verify-selftest.php "/tmp/out/pkg_panopticon-$1.zip" "$1" /tmp/src "$2" "$3" "$4"' \
	"$VERSION" "$EPOCH" "$FEED_BASE" "$BUILD_MODE"
