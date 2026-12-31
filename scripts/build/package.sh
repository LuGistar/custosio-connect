#!/usr/bin/env bash
# Builds a test package from a committed tree. No Phing, no Akeeba build files, no network.
# Usage: package.sh --commit=<commit> --version=<version> [--feed-base=<https URL> [--test-build]] [--out=<directory>]
# Versions X.Y.Z, X.Y.Z-beta.N and X.Y.Z-rc.N need --feed-base; 1.2.3-fork.N refuses it.
set -euo pipefail
PROG=package
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

COMMIT=""; VERSION=""; OUT=""
for arg in "$@"; do
	case "$arg" in
		--commit=*)  COMMIT="${arg#*=}" ;;
		--version=*) VERSION="${arg#*=}" ;;
		--out=*)     OUT="${arg#*=}" ;;
		*) feed_argument "$arg" || die "Unknown argument: $arg" ;;
	esac
done
resolve_commit common.sh package.sh

[[ -n "$OUT" ]] || OUT="$REPO_ROOT/release"
mkdir -p "$OUT"
OUT="$(host_path "$(cd "$OUT" && pwd)")"
NAME="pkg_panopticon-$VERSION"
for target in "$OUT/$NAME.zip" "$OUT/$NAME.build-info.txt"; do
	[[ ! -e "$target" && ! -L "$target" ]] || die "Output exists: $target"
done

PARTIAL="$OUT/.$NAME.partial"
trap 'rm -f -- "$PARTIAL"' EXIT
run_in_export "$SHA" -- 'sh /tmp/src/scripts/build/inner-build.sh "$1" "$2" "$3" "$4" 1>&2
cat "/tmp/out/pkg_panopticon-$1.zip"' "$VERSION" "$EPOCH" "$FEED_BASE" "$BUILD_MODE" > "$PARTIAL"
[[ -s "$PARTIAL" ]] || die "Empty package."
HASH="$(sha256sum "$PARTIAL" | cut -d' ' -f1)"
printf 'file: %s.zip\nsha256: %s\ncommit: %s\nversion: %s\nsource_date_epoch: %s\nimage: %s\n' \
	"$NAME" "$HASH" "$SHA" "$VERSION" "$EPOCH" "$IMAGE" > "$OUT/$NAME.build-info.txt"
[[ -z "$FEED_BASE" ]] || printf 'feed_base: %s\nbuild: %s\n' "$FEED_BASE" "$BUILD_MODE" >> "$OUT/$NAME.build-info.txt"
mv -- "$PARTIAL" "$OUT/$NAME.zip"
echo "$OUT/$NAME.zip"
echo "sha256 $HASH"
