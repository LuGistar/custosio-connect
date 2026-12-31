# Building the connector package

Nothing here publishes anything. Packages of the test versions `1.2.3-fork.N` declare no update server; see [Update channel](#update-channel) for releases.

## Requirements

Git, Bash, Docker and a local build image with PHP 8.3 (ext-zip) and Composer 2, for example `panopticon-fork-dev:local` of the central repository. No Phing, no Akeeba build files. All containers run with `--network none`.

```bash
export PANOPTICON_FORKBUILD_IMAGE="$(docker image inspect panopticon-fork-dev:local --format '{{.Id}}')"
bash scripts/build/package.sh --commit=<commit> --version=1.2.3-fork.N --out=<directory>
bash scripts/build/verify.sh <directory>/pkg_panopticon-1.2.3-fork.N.zip --commit=<commit> --version=1.2.3-fork.N
```

## Update channel

The version decides which update server the package declares. The feed base is a build parameter; there is no default. A release build only accepts the value of `APPROVED_FEED_BASE` in `scripts/build/feed.php`, the one place in the repository where it is stated. The address is recorded in installed sites; changing it needs a new release which they still receive from the old address. Release and prerelease versions must be greater than `1.2.2`.

| Version | Update server in the manifest |
|---|---|
| `1.2.3-fork.N` | none (`--feed-base` is refused) |
| `X.Y.Z-beta.N`, `X.Y.Z-rc.N` | `<feed base>/beta.xml` |
| `X.Y.Z` | `<feed base>/stable.xml` |

```bash
bash scripts/build/package.sh --commit=<commit> --version=1.3.0-beta.1 --feed-base=https://<host>/connector --out=<directory>
bash scripts/build/verify.sh <directory>/pkg_panopticon-1.3.0-beta.1.zip --commit=<commit> --version=1.3.0-beta.1 --feed-base=https://<host>/connector
bash scripts/build/feeds.sh --commit=<commit> --feed-base=https://<host>/connector --download-base=https://github.com/<owner>/<repo>/releases/download/v{version}/ --out=<feed directory> <package.zip>...
bash scripts/build/feeds.sh --commit=<commit> --feed-base=https://<host>/connector --download-base=https://github.com/<owner>/<repo>/releases/download/v{version}/ --check=<feed directory> <package.zip>...
```

The feed base is a plain HTTPS directory URL without trailing slash; the feeds lie directly below it. A build is a release build unless `--test-build` is given; only a test build accepts other bases than the approved one, including placeholder and reserved hosts such as `UPDATES.EXAMPLE`, and it refuses the approved one, so that a test package never looks like a release.

The packages are not next to the feeds: they are assets of GitHub releases. `--download-base` states where, and only `https://github.com/<owner>/<repo>/releases/download/<tag>/` is accepted, in release and test builds. `{version}` in the tag stands for the version of each package; without it all packages of one run lie in the same release. GitHub answers with a redirect to its asset host, which Joomla follows; Joomla compares the checksum of the feed with what it receives.

A release build only takes the repository stated in `APPROVED_DOWNLOAD_REPOSITORY` in `scripts/build/feed.php`, as `<owner>/<repository>` with exactly this spelling. The repository is `LuGistar/custosio-connect`. Without a valid name there, `package.sh` refuses to build a beta, release candidate or stable package and `feeds.sh` refuses to write or check release feeds. `--test-build` builds them for tests; its packages are marked `build: test` and are not accepted into a release feed. Test versions `1.2.3-fork.N` are not affected.

**Required step:** run `verify.sh` successfully for every package, with the same commit, version and feed base, before giving it to `feeds.sh`. `feeds.sh` refuses a package whose manifests do not declare exactly the update server of its channel, but it does not rebuild the package and therefore does not replace `verify.sh`.

`feeds.sh` reads each package and its `.build-info.txt` and writes `beta.xml` (the given prerelease and stable release, without tags) and, when a stable package is given, `stable.xml` (the stable release only, tag `stable`). The feeds are written anew, so name every package which is to stay offered: at most one prerelease and one stable release, always including the current stable release once there is one. Entries carry SHA-256, SHA-384 and SHA-512 and target Joomla `(5\.4|6\.2)`. `php_minimum` is omitted unless `--php-minimum=x.y.z` states a proven value. `--check` compares existing feeds, for example ones downloaded again from the host, with the packages. Withdrawing every release means removing the entries by hand. `stable.xml` is published only with the first stable release.

Joomla does not verify signatures of extension updates: whoever controls the feed host controls the offered packages.

## What the build does

It exports exactly the given commit (`git archive`, LF line endings), runs `composer install` without dependencies, scripts or plugins, and assembles the ZIP from an allow list per directory and file type (PHP in the code directories, INI in `language/`, SQL in `sql/`, the manifests, and the generated autoloader). Dot files, other file types and files named `config.php` or `configuration.php` in a packaged directory stop the build. This is a filter by path and name, not a content check: an unwanted file with a permitted name and type is packaged if it is committed. Versions and creation dates of all manifests and `version.php` are stamped from `--version` and the commit date; the manifests in the source keep the upstream values. Entries are sorted and carry the commit time, so the same commit, version and image give the same bytes. The output is the package and a `.build-info.txt` next to it; existing files are not overwritten. The build scripts in the working tree must equal those of the commit.

`verify.sh` rebuilds the package from the commit and compares entries (including nested ZIPs), all version locations and the bytes, checks the build-info and scans the package for upstream targets. The rebuild is the reference: it detects changes after the build, not a wrong build script or a manipulated image.

## Licence and notice files

The package carries `LICENSE.txt`, `NOTICE.md` and, with the Composer autoloader, `backend/vendor/composer/LICENSE`. `verify.sh` fails when one of them is missing.

A text file of a release must not contain a `TODO(release)` marker. While a text file copied into the package has one, `package.sh` refuses to build a beta, release candidate or stable package without `--test-build`. `SECURITY.md` is not packaged, so no check covers it.

## Checks

```bash
bash scripts/build/verify-selftest.sh --commit=<commit> --version=1.2.3-fork.N
bash scripts/build/static-check.sh [--commit=<commit>] [--self-test]
bash scripts/build/feed-selftest.sh --commit=<commit>
bash scripts/build/compare-upstream.sh <package.zip> <official pkg_panopticon-1.2.2.zip>
```

`verify-selftest.sh` takes the same `--feed-base` and `--test-build` as the build. `static-check.sh` tolerates only the exact lines and files listed in `scripts/build/static-allow.txt`.

## Differences from the official 1.2.2 package

`compare-upstream.sh` is a one-time proof that the build reproduces the upstream package. It applies only to the state before the first functional change of the fork; on later states it reports the changed files as unexplained, which is expected. It accepts only these differences, each normalised exactly:

| Entry | Difference |
|---|---|
| 5 component/plugin manifest entries | version and creation date |
| `pkg_panopticon.xml` | version, creation date, upstream update server declaration removed |
| `backend/version.php` | version and date |
| `vendor/autoload.php`, `autoload_real.php`, `autoload_static.php` | generated autoloader class suffix only |
| `vendor/composer/installed.php` | root package version (`dev-main` upstream, numeric here) and Git reference |
| `vendor/bin/` | empty directory entry of the upstream package is not created |

ZIP timestamps and therefore the archive hashes differ as well. Installation, upgrade from 1.2.2 and uninstallation in Joomla are tested by `tests/joomla/run.sh`.
