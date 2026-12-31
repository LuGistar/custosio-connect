#!/usr/bin/env bash
# Usage: compare-upstream.sh <fork package.zip> <official pkg_panopticon-1.2.2.zip>
set -euo pipefail
PROG=compare-upstream
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

[[ $# == 2 && -f "$1" && -f "$2" ]] || die "usage: compare-upstream.sh <fork.zip> <upstream.zip>"
abs() { host_path "$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"; }
docker run --rm --pull never --network none -v "$(abs "$1"):/in/fork.zip:ro" -v "$(abs "$2"):/in/upstream.zip:ro" \
	-v "$SCRIPT_DIR/compare-upstream.php:/compare.php:ro" "$IMAGE" php /compare.php /in/fork.zip /in/upstream.zip
