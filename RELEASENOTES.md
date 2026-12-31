# Custosio Connect 1.3.0-beta.1

First version of the independent community fork of the Akeeba Panopticon Connector for Joomla, based on 1.2.2.
It is not affiliated with or endorsed by Akeeba Ltd. A beta is for test systems.

## Changes

* New name: Custosio Connect. Element names, API routes, database table and console command are unchanged, so an
  upgrade keeps settings and token.
* It needs a central application which recognises the connector independently of its display name, such as Custosio.
* Own update channel; the update site of the original package is removed on upgrade.
* Fixes to the core update, the file integrity check and the update information.

Changes in behaviour since 1.2.2 and known open items: `docs/fork/OPEN.md`.

## Requirements

* Joomla 4.0 to 6.2, PHP 7.2 to 8.6. The package refuses to install outside these ranges.
* Updates through the update channel are only offered to Joomla 5.4 and 6.2.
* Only what the test record of the release lists as passed counts as tested.

## Upgrading from 1.2.2

Back up the site and install the package over the old one. Do not uninstall first: uninstalling removes the
connector's database table.
