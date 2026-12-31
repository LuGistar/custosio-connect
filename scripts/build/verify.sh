#!/usr/bin/env bash
# Verifies a package against a commit: rebuilds it, compares contents, versions and bytes, checks the
# build-info and scans the package for upstream targets.
# Usage: verify.sh <package.zip> --commit=<commit> --version=<version> [--feed-base=<https URL> [--test-build]]
# The feed base and the build mode are stated by the caller, not taken from the build-info.
set -euo pipefail
PROG=verify
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

ZIP=""; COMMIT=""; VERSION=""
for arg in "$@"; do
	case "$arg" in
		--commit=*)  COMMIT="${arg#*=}" ;;
		--version=*) VERSION="${arg#*=}" ;;
		--*) feed_argument "$arg" || die "Unknown argument: $arg" ;;
		*) ZIP="$arg" ;;
	esac
done
[[ -f "$ZIP" ]] || die "No such package: $ZIP"
resolve_commit common.sh verify.sh
ZDIR="$(host_path "$(cd "$(dirname "$ZIP")" && pwd)")"
ZNAME="$(basename "$ZIP")"
fail() { echo "FAIL $*"; exit 1; }

[[ "$ZNAME" == "pkg_panopticon-$VERSION.zip" ]] || fail "wrong version: file name $ZNAME, expected $VERSION"
INFO="$ZDIR/${ZNAME%.zip}.build-info.txt"
[[ -f "$INFO" ]] || fail "build-info missing"
for line in "file: $ZNAME" "sha256: $(sha256sum "$ZDIR/$ZNAME" | cut -d' ' -f1)" "commit: $SHA" "version: $VERSION" \
	"source_date_epoch: $EPOCH" "image: $IMAGE"; do
	grep -Fxq -- "$line" "$INFO" || fail "build-info does not say '$line'"
done
FEED_URL=""
if [[ -n "$FEED_BASE" ]]; then
	for line in "feed_base: $FEED_BASE" "build: $BUILD_MODE"; do
		grep -Fxq -- "$line" "$INFO" || fail "build-info does not say '$line'"
	done
	CHANNEL=stable
	[[ "$VERSION" != *-* ]] || CHANNEL=beta
	FEED_URL="$FEED_BASE/$CHANNEL.xml"
fi

run_in_export "$SHA" -v "$ZDIR/$ZNAME:/in/candidate.zip:ro" -- 'sh /tmp/src/scripts/build/inner-build.sh "$1" "$2" "$3" "$4"
status=0
php /tmp/src/scripts/build/verify-zip.php /in/candidate.zip "/tmp/out/pkg_panopticon-$1.zip" "$1" "$3" || status=1
php /tmp/src/scripts/build/static-check.php --package=/in/candidate.zip --allow=/tmp/src/scripts/build/static-allow.txt ${5:+"--feed-url=$5"} || status=1
exit $status' "$VERSION" "$EPOCH" "$FEED_BASE" "$BUILD_MODE" "$FEED_URL"
