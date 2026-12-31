#!/usr/bin/env bash
# Generates beta.xml and stable.xml from built packages and checks them, or only checks existing feeds.
# Usage: feeds.sh --commit=<commit> --feed-base=<https URL> [--test-build] [--php-minimum=x.y.z]
#                 --download-base=https://github.com/<owner>/<repository>/releases/download/<tag>/
#                 (--out=<directory> | --check=<directory>) <package.zip>...
# The tag may contain {version}, which stands for the version of each package.
# The build-info of every package must lie next to it. Nothing is uploaded.
set -euo pipefail
PROG=feeds
# shellcheck source=common.sh
. "$(dirname "${BASH_SOURCE[0]}")/common.sh"

COMMIT=""; OUT=""; CHECK=""; PHPMIN=""; DOWNLOAD=""; PACKAGES=()
for arg in "$@"; do
	case "$arg" in
		--commit=*)      COMMIT="${arg#*=}" ;;
		--out=*)         OUT="${arg#*=}" ;;
		--check=*)       CHECK="${arg#*=}" ;;
		--php-minimum=*) PHPMIN="${arg#*=}" ;;
		--download-base=*) DOWNLOAD="${arg#*=}" ;;
		--*) feed_argument "$arg" || die "Unknown argument: $arg" ;;
		*) PACKAGES+=("$arg") ;;
	esac
done
[[ -n "$FEED_BASE" ]] || die "Specify --feed-base=<https URL of the feed directory>."
[[ -n "$DOWNLOAD" ]] || die "Specify --download-base=https://github.com/<owner>/<repository>/releases/download/<tag>/."
[[ -n "$OUT" && -z "$CHECK" ]] || [[ -z "$OUT" && -n "$CHECK" ]] || die "Specify either --out or --check."
[[ ${#PACKAGES[@]} -gt 0 ]] || die "Name at least one package."
resolve_tools common.sh feeds.sh

mounts=(); inside=()
for package in "${PACKAGES[@]}"; do
	[[ -f "$package" && -f "${package%.zip}.build-info.txt" ]] || die "Package or build-info missing: $package"
	dir="$(host_path "$(cd "$(dirname "$package")" && pwd)")"
	name="$(basename "$package")"
	mounts+=(-v "$dir/$name:/in/$name:ro" -v "$dir/${name%.zip}.build-info.txt:/in/${name%.zip}.build-info.txt:ro")
	inside+=("/in/$name")
done

if [[ -n "$CHECK" ]]; then
	[[ -f "$CHECK/beta.xml" ]] || die "No beta.xml in $CHECK"
	dir="$(host_path "$(cd "$CHECK" && pwd)")"
	mounts+=(-v "$dir:/feeds:ro")
	run_in_export "$SHA" "${mounts[@]}" -- 'base=$1 mode=$2 php=$3 download=$4; shift 4
php /tmp/src/scripts/build/feed-check.php /feeds "$base" "$mode" "$php" "$download" "$@"' \
		"$FEED_BASE" "$BUILD_MODE" "$PHPMIN" "$DOWNLOAD" "${inside[@]}"
	exit
fi

mkdir -p "$OUT"
OUT="$(host_path "$(cd "$OUT" && pwd)")"
for target in "$OUT/beta.xml" "$OUT/stable.xml"; do
	[[ ! -e "$target" && ! -L "$target" ]] || die "Output exists: $target"
done
PARTIAL="$OUT/.feeds.partial.tar"
trap 'rm -f -- "$PARTIAL"' EXIT
# The feeds leave the container only after the check has passed.
run_in_export "$SHA" "${mounts[@]}" -- 'base=$1 mode=$2 php=$3 download=$4; shift 4
mkdir /tmp/feeds
php /tmp/src/scripts/build/feed-generate.php /tmp/feeds /tmp/src/build/templates/update.xml "$base" "$mode" "$php" "$download" "$@"
php /tmp/src/scripts/build/feed-check.php /tmp/feeds "$base" "$mode" "$php" "$download" "$@" 1>&2
tar -C /tmp/feeds -cf - .' "$FEED_BASE" "$BUILD_MODE" "$PHPMIN" "$DOWNLOAD" "${inside[@]}" > "$PARTIAL"
(cd "$OUT" && tar -xf .feeds.partial.tar)
(cd "$OUT" && sha256sum ./*.xml)
