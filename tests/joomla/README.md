# Throwaway Joomla lab

Installs Joomla with its CLI installer in disposable containers, installs a connector package and checks it over HTTP.
No host ports, internal Docker network only, database and web root in memory, random passwords, everything removed on exit.

```bash
# Once, with network access: pull the digests listed in run.sh.
tests/joomla/run.sh --joomla=5.4.12 --php=8.3 --db=mariadb:11.4 --zip=/path/pkg_panopticon.zip [--phpunit=/path/phpunit-11.phar] [--upstream=/path/pkg_panopticon-1.2.2.zip] --version=<version of --zip> [--feed-base=<URL of its update channel>]
```

`--phpunit` additionally runs `tests/integration` (a PHPUnit phar; its SHA-256 is printed to the log).
The web container also serves HTTPS with a throwaway CA which only that container trusts (`tls.sh`); it acts as the
checksum source, and the name of the former public fallback resolves to it so that a request there would be seen.

`--upstream` additionally installs the official 1.2.2 package (its SHA-256 is checked), upgrades it to the package under test and uninstalls it again. Without it the upgrade is reported as NOT_RUN.
The exit code is non-zero if any check fails.

`core-origin.php` checks that core update information is read from the configured core update site, with an XML and a
TUF source.

## Update channel

```bash
tests/joomla/channel.sh --commit=<commit> --inputs=<directory with the 1.2.2 and fork.6 packages> --out=<new directory>
```

Needs `PANOPTICON_FORKBUILD_IMAGE` (see `docs/fork/BUILD.md`). Builds `1.3.0-beta.1`, `1.3.0-beta.2`, `1.3.0` and
`1.3.1-beta.1` for `https://updates.test/connector`, generates the feeds with package addresses below `https://github.com/pnptc-owner/pnptc-repo/releases/download/`, checks that a feed without a checksum is refused
and runs both Joomla versions twice: `run.sh --channel` and the connector checks with `1.3.0-beta.1`.
`run.sh --channel` starts an update server in a container of its own with a certificate of the throwaway CA; updates are
searched and installed through the Joomla backend (`channel.php`). The same server answers as `github.com` with a redirect to
`release-assets.githubusercontent.com`, where the package is served.

Not covered: a process which dies while Joomla unpacks or installs, failing database migrations, real core updates (they need the Joomla update servers; the request sequence runs against a local feed with a harmless file), PostgreSQL, connecting from the
central server, and positive Akeeba Backup / Admin Tools behaviour (licensed packages).
