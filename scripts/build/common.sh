# shellcheck shell=bash
# Shared host side of the build scripts. The host only runs git and docker; PHP and Composer run in a
# throw-away container without network and without host mounts other than read-only inputs.
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'

die() { echo "$PROG: $*" >&2; exit 2; }
host_path() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

SCRIPT_DIR="$(host_path "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)")"
REPO_ROOT="$(git -C "$SCRIPT_DIR" rev-parse --show-toplevel)"
IMAGE="${PANOPTICON_FORKBUILD_IMAGE:-}"
[[ "$IMAGE" =~ ^sha256:[a-f0-9]{64}$ ]] || die "Set PANOPTICON_FORKBUILD_IMAGE to the reviewed local image ID (sha256:...)."

FEED_BASE=""
BUILD_MODE=release

# Handles the arguments of the update channel. Returns 1 for any other argument.
feed_argument() {
	case "$1" in
		--feed-base=*) FEED_BASE="${1#*=}" ;;
		--test-build)  BUILD_MODE=test ;;
		*) return 1 ;;
	esac
}

# Resolves $COMMIT and $VERSION, and refuses build tools which differ from the ones in that commit.
# The URL itself is validated by scripts/build/feed.php.
resolve_commit() {
	local number='(0|[1-9][0-9]*)'
	if [[ "${VERSION:-}" =~ ^1\.2\.3-fork\.[1-9][0-9]*$ ]]; then
		[[ -z "$FEED_BASE" && "$BUILD_MODE" == release ]] || die "A test version has no update server: omit --feed-base and --test-build."
	elif [[ "${VERSION:-}" =~ ^$number\.$number\.$number(-(beta|rc)\.[1-9][0-9]*)?$ ]]; then
		[[ -n "$FEED_BASE" ]] || die "Specify --feed-base=<https URL of the feed directory>."
	else
		die "Specify --version=1.2.3-fork.N, X.Y.Z-beta.N, X.Y.Z-rc.N or X.Y.Z."
	fi
	resolve_tools "$@"
}

# Resolves $COMMIT and refuses tools which differ from the ones in that commit.
resolve_tools() {
	[[ -n "${COMMIT:-}" ]] || die "Specify --commit=<commit>."
	SHA="$(git -C "$REPO_ROOT" rev-parse --verify --end-of-options "${COMMIT}^{commit}")"
	EPOCH="$(git -C "$REPO_ROOT" show -s --format=%ct "$SHA")"
	local tool
	for tool in "$@"; do
		[[ "$(git -C "$REPO_ROOT" hash-object -- "$SCRIPT_DIR/$tool")" == "$(git -C "$REPO_ROOT" rev-parse --verify --quiet "$SHA:scripts/build/$tool")" ]] ||
			die "scripts/build/$tool differs from the one in commit $SHA."
	done
}

# Byte exact export of a commit as a tar stream.
export_commit() {
	git -C "$REPO_ROOT" -c core.autocrlf=false -c core.eol=lf -c core.attributesFile=/dev/null archive --format=tar "$1"
}

# run_in_export <commit> <docker run options...> -- <shell snippet> [args...]
# The snippet runs with the exported commit in /tmp/src.
run_in_export() {
	local sha="$1" opts=()
	shift
	while [[ "$1" != -- ]]; do opts+=("$1"); shift; done
	shift
	local snippet="$1"
	shift
	export_commit "$sha" | docker run -i --rm --pull never --network none "${opts[@]}" -e TZ=UTC "$IMAGE" \
		sh -ec "mkdir /tmp/src && tar -x -C /tmp/src
$snippet" sh "$@"
}
