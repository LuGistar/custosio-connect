# Custosio Connect for Joomla!

> **This is an unofficial community fork. It is not affiliated with, endorsed by, or supported by Akeeba Ltd.**
>
> The upstream Akeeba Panopticon and its connectors have been discontinued by their authors. Please do not contact Akeeba Ltd about this fork; see [SECURITY.md](SECURITY.md) for security reports. Released packages are on the [releases page of this repository](https://github.com/LuGistar/custosio-connect/releases) and take their updates from `updates.luluksa.de`. Test builds made from this source are not releases.

Custosio Connect is based on the [Akeeba Panopticon Connector](https://github.com/getpanopticon/panopticon-connector) by Akeeba Ltd.

It connects a Joomla site to [Custosio](https://custosio.luluksa.de/), a self-hosted tool to manage several CMS sites. Licence and origin: [NOTICE.md](NOTICE.md).

The extension elements, the API routes, the database table and the console command keep the name `panopticon` for compatibility. Upgrading from the original connector 1.2.2 replaces it; do not uninstall it first.

## Requirements

* Joomla 4.0 to 6.2, inclusive
* PHP 7.2 through 8.6, inclusive
* (Optional) Akeeba Backup Professional 9.x or 10.x — to enable backup features (untested)
* (Optional) Admin Tools Professional 7.x — to enable security features (untested)

## Build instructions

See [docs/fork/BUILD.md](docs/fork/BUILD.md). The build needs Git, Docker and a local build image; it does not use Phing or the Akeeba Build Tools.

## Configuration

### Allow Remote Extension Installation

The connector includes an option to allow or disallow remote extension installation from Custosio. This option is found in the component's Options page (Components > Custosio Connect > Options).

When set to **Yes** (the default), Custosio can remotely install extensions on the site using the mass extension installation feature. When set to **No**, the site will refuse remote installation requests and report the status as "Disabled" in the installation summary.

## License

Akeeba Panopticon Connector for Joomla! 4, 5, and 6

Copyright (C) 2023-2026  Nikolaos Dionysopoulos / Akeeba Ltd

This program is free software: you can redistribute it and/or modify it under the terms of the GNU Affero General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU Affero General Public License for more details.

You should have received a copy of the [GNU Affero General Public License](LICENSE.txt) along with this program.  If not, see <https://www.gnu.org/licenses/>.
