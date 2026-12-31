# AGENTS.md: Panopticon Connector (unofficial community fork)

Custosio Connect, the Joomla connector of Custosio. Not affiliated with Akeeba Ltd.

## Rules

`AGENTS.upstream.md` preserves the original upstream guidance unchanged. It describes the code and its conventions; its build instructions and its remote test host no longer apply. Do not weaken tests or checks to make them pass.

## Additional rules for this repository

- Do not rename `com_panopticon`, `pkg_panopticon`, the `panopticon` plugin elements, the namespaces, the route prefix `v1/panopticon/`, the database table, the console command or the configuration keys.
- Keep copyright notices, the AGPL license and attribution.
- Releases and publishing only with the owner's approval. Never add an update server or download target that does not exist.
- Build and check packages only as described in `docs/fork/BUILD.md`.
- Known limitations: `docs/fork/OPEN.md`. Report security problems privately (`SECURITY.md`); never describe unfixed problems in files or commit messages.
