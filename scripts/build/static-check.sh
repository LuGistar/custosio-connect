#!/usr/bin/env bash
# Static check of a committed tree for operative upstream targets.
# Usage: static-check.sh [--commit=<commit>] [--self-test]
set -euo pipefail
PROG=static-check
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

COMMIT=HEAD; SELF_TEST=0
for arg in "$@"; do
	case "$arg" in
		--commit=*)  COMMIT="${arg#*=}" ;;
		--self-test) SELF_TEST=1 ;;
		*) die "Unknown argument: $arg" ;;
	esac
done
SHA="$(git -C "$REPO_ROOT" rev-parse --verify --end-of-options "${COMMIT}^{commit}")"

if [[ "$SELF_TEST" == 1 ]]; then
	run_in_export "$SHA" -- 'php /tmp/src/scripts/build/static-check.php --self-test'
else
	run_in_export "$SHA" -- 'php /tmp/src/scripts/build/static-check.php --tree=/tmp/src --allow=/tmp/src/scripts/build/static-allow.txt'
fi
