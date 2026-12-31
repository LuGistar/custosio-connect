#!/usr/bin/env bash
# Builds the update channel of the lab and runs the update checks on both Joomla versions. See README.md.
# usage: channel.sh --commit=<commit> --inputs=<directory> --out=<new directory>
set -euo pipefail

COMMIT= INPUTS= OUT=
for arg in "$@"; do
	case "$arg" in
		--commit=*) COMMIT=${arg#*=} ;;
		--inputs=*) INPUTS=${arg#*=} ;;
		--out=*) OUT=${arg#*=} ;;
		*) echo "Unknown argument: $arg" >&2; exit 2 ;;
	esac
done
[ -n "$COMMIT" ] && [ -d "$INPUTS" ] && [ -n "$OUT" ] || { echo "usage: see README.md" >&2; exit 2; }

REPO=$(cd "$(dirname "$0")/../.." && pwd)
BASE=https://updates.test/connector
# The real address pattern of release assets; github.com resolves to the lab update server.
DOWNLOAD='https://github.com/pnptc-owner/pnptc-repo/releases/download/v{version}/'
mkdir -p "$OUT/pkgs" "$OUT/feeds" "$OUT/neg"
[ -z "$(ls -A "$OUT/pkgs")" ] || { echo "--out has been used before" >&2; exit 2; }

overall=0
# step <name> <expected exit code> <command...>
step() {
	local name=$1 expected=$2 code=0
	shift 2
	"$@" > "$OUT/$name.log" 2>&1 || code=$?
	echo "$name exit=$code expected=$expected" | tee -a "$OUT/summary.log"
	[ "$code" = "$expected" ] || overall=1
}

for version in 1.3.0-beta.1 1.3.0-beta.2 1.3.0 1.3.1-beta.1; do
	step "build-$version" 0 bash "$REPO/scripts/build/package.sh" --commit="$COMMIT" --version="$version" \
		--feed-base="$BASE" --test-build --out="$OUT/pkgs"
	step "verify-$version" 0 bash "$REPO/scripts/build/verify.sh" "$OUT/pkgs/pkg_panopticon-$version.zip" \
		--commit="$COMMIT" --version="$version" --feed-base="$BASE" --test-build
done

# feeds <set> <version>...
feeds() {
	local set=$1 version packages=()
	shift
	for version in "$@"; do packages+=("$OUT/pkgs/pkg_panopticon-$version.zip"); done
	step "feeds-$set" 0 bash "$REPO/scripts/build/feeds.sh" --commit="$COMMIT" --feed-base="$BASE" --test-build \
		--download-base="$DOWNLOAD" --out="$OUT/feeds/$set" "${packages[@]}"
}
feeds beta1 1.3.0-beta.1
feeds beta2 1.3.0-beta.2
feeds stable 1.3.0-beta.2 1.3.0
feeds next 1.3.1-beta.1 1.3.0

# A feed which lacks a checksum does not pass the check of the generator.
for sum in sha256 sha384 sha512; do
	mkdir -p "$OUT/neg/$sum"
	sed "/<$sum>/d" "$OUT/feeds/beta2/beta.xml" > "$OUT/neg/$sum/beta.xml"
	step "no-$sum" 1 bash "$REPO/scripts/build/feeds.sh" --commit="$COMMIT" --feed-base="$BASE" --test-build \
		--download-base="$DOWNLOAD" --check="$OUT/neg/$sum" "$OUT/pkgs/pkg_panopticon-1.3.0-beta.2.zip"
	grep -q "needs exactly one $sum" "$OUT/no-$sum.log" ||
		{ echo "no-$sum: expected message missing" | tee -a "$OUT/summary.log"; overall=1; }
done
step feed-selftest 0 bash "$REPO/scripts/build/feed-selftest.sh" --commit="$COMMIT"
step static-check 0 bash "$REPO/scripts/build/static-check.sh" --commit="$COMMIT"

for target in 5.4.12/8.3 6.2.2/8.4; do
	joomla=${target%/*} php=${target#*/}
	common=(--joomla="$joomla" --php="$php" --db=mariadb:11.4 --zip="$OUT/pkgs/pkg_panopticon-1.3.0-beta.1.zip"
		--upstream="$INPUTS/pkg_panopticon-1.2.2.zip" --version=1.3.0-beta.1 --feed-base="$BASE")
	step "channel-$joomla" 0 bash "$REPO/tests/joomla/run.sh" "${common[@]}" --channel="$OUT" \
		--fork="$INPUTS/pkg_panopticon-1.2.3-fork.6.zip"
	step "connector-$joomla" 0 bash "$REPO/tests/joomla/run.sh" "${common[@]}"
done

echo "overall=$overall" | tee -a "$OUT/summary.log"
exit "$overall"
