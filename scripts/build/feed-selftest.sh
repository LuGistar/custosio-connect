#!/usr/bin/env bash
# Positive and negative tests of the feed generator and the feed check, with synthetic packages.
# Usage: feed-selftest.sh --commit=<commit>
set -euo pipefail
PROG=feed-selftest
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

COMMIT=""
for arg in "$@"; do
	case "$arg" in
		--commit=*) COMMIT="${arg#*=}" ;;
		*) die "Unknown argument: $arg" ;;
	esac
done
resolve_tools common.sh feed-selftest.sh

run_in_export "$SHA" -- 'php /tmp/src/scripts/build/feed-selftest.php /tmp/src/build/templates/update.xml'
