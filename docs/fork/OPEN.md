# Behaviour changes and known limitations

## Changes in behaviour since 1.2.2

- Upgrading removes the update site of the upstream package. Test versions `1.2.3-fork.N` declare no replacement; beta, release candidate and stable packages record the own feed.
- Uninstalling removes the connector's database table.
- The answer to an API request which ends in a PHP error is generic; details are in the site log `plg_system_panopticon.php`. The central application no longer shows them when testing a connection.
- The core update routes accept only plain `.zip` package names inside the temporary directory, and only `http(s)` download addresses.
- A finished chunked core update download answers with `check`: `true` when the size and every SHA-256, SHA-384 and SHA-512 known to Joomla match; `false` when the size or a hash differs, and the file is then removed; The hashes are read from the update source again when the download finishes. When none are known then, the answer depends on the source: with TUF (Joomla 5.1 and later, unless the update source is an XML feed) this is a failure, `false`, and the central application falls back to the single request download, which Joomla checks itself; without TUF it is `null`, which means not verified and does not stop the update.
- Core file checksums need an `https` base URL from the central application. There is no default source: without it the connector answers 412 and contacts nobody. A list which cannot be downloaded or is not valid is answered with 424. A central application without a configured URL therefore gets an error from this connector.
- Core files which are missing, unreadable or not regular files are reported as modified. Symbolic links are followed, also out of the site root.
- The extension list asks the update servers on every request. Only the `timeout` parameter (hours, at most 24) allows cached information; the cache time configured in Joomla is not applied to this route. While an update server cannot be reached its updates are missing from the answer.
- Upgrading also removes unused update site entries which carry an upstream URL.

Test versions use the scheme `1.2.3-fork.N`: in `version_compare` a `1.2.2-fork.N` would sort below the upstream `1.2.2`.

## Behaviour of Joomla seen with the update channel

- An update whose checksum does not match leaves the downloaded package and the unpacked directory in the temporary directory.
- A disabled update site is not asked and stays disabled, also when a package is installed by hand which moves it from `beta.xml` to `stable.xml`. Joomla only warns that some update sites are disabled.
- The update list shows the update without an info URL.

## Known limitations

- After a real core update, a post-update call without a package name may leave the downloaded package in the temporary directory.
- In the single request download mode, updates from sources which redirect to another file name stop. The central application uses the chunked mode by default.
- The PostgreSQL install and uninstall scripts were run on SQL level only (PostgreSQL 17); a complete Joomla site on PostgreSQL has not been tested.
- The tests in `tests/integration/` still expect the upstream build tools and a remote test host; do not run them unchanged.
- The integration with licensed Akeeba Backup Professional and Admin Tools Professional is untested.
