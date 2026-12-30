# DokuWiki autonshome plugin

Redirect logged-in non-admin users from the wiki root start page (or its translated equivalent) to their sole ACL-accessible namespace start page, after subtracting configurable per-group and per-user excluded namespaces.

## Features

* **Generic ACL-based namespace routing**: inspects the user's effective DokuWiki ACL permissions (`>= AUTH_READ`) top-down across `data/pages/`—supporting deny-by-default (`* @ALL 0`), allow-by-default (`* @user 1`), `%USER%` / `%GROUP%` wildcards, nested readable roots under denied parents (e.g. `clients:acme`), and automatic collapsing of readable sub-namespaces into their parent.
* **Per-group and per-user excluded namespaces**: configure rules matching `@ALL`, `@group`, or `username` (via DokuWiki's native `auth_isMember()`) to exclude common namespaces such as `shared`, `wiki`, or `playground`; all matching rules combine by union.
* **Root start page only**: triggers solely on `$conf['start']` (and root-level translations such as `en:start`) during `show` requests—deep links, excluded namespaces (`shared:*`), non-`show` actions (`login`, `profile`, `edit`, `admin`, `search`), anonymous visitors, and administrators are unaffected.
* **[Translation plugin](https://www.dokuwiki.org/plugin:translation) aware**: strictly follows the current page's translation language (`en:start` → `en:<ns>:start`, default `start` → `<ns>:start`), falls back to the default-language start page if the translated start page does not exist, skips language container roots, and verifies target page readability before redirecting.
* **Built for current DokuWiki**: targets PHP 8.2+ and modern DokuWiki extension APIs.

## Installation

Install from URL in the Extension Manager:

`https://github.com/tracyhatemice/dokuwiki-plugin-autonshome/zipball/main`

## Configuration

All settings are in the Configuration Manager under *Autonshome*:

| Setting | Default | Meaning |
|---------|---------|---------|
| `excluded_namespaces` | *(empty)* | Multi-line per-group / per-user namespace exclusion rules (one per line). Blank lines and `#` comments are ignored. |
| `use_translation` | on | Integrate with the Translation plugin when installed (match translated root start pages and redirect to the matching translation of the target start page). |
| `max_depth` | `16` | Maximum logical namespace depth scanned when discovering a user's accessible namespaces (`1–64`). Translation language prefixes (e.g. `en`, `zh`) do not count towards this depth. |

### Rule syntax (`excluded_namespaces`)

```text
<subjects> = <namespaces>
```

* **`<subjects>`**: comma-separated list of `@ALL`, `@group`, and `username` tokens—the exact syntax accepted by DokuWiki's `auth_isMember()` (same as `$conf['superuser']` and `$conf['manager']`).
* **`<namespaces>`**: comma- and/or whitespace-separated **logical** namespace IDs (without language prefixes). Excluding a namespace excludes its entire subtree and applies across all translations (`shared` excludes `shared`, `shared:docs`, and `en:shared`).

### Example rules

```text
# Exclude shared/default namespaces for everyone
@ALL = shared, wiki, playground

# Exclude extra namespaces for specific groups or users
@alpha = public, announcements
alice, @dev, @Domain Users = sandbox, clients:internal
```

## Development

Everything runs in Docker; PHP is not needed on the host. The DokuWiki checkout (default `../../dokuwiki`, override with `DOKUWIKI_PATH`) and the [dev plugin](https://www.dokuwiki.org/plugin:dev) (default `../dokuwiki-plugin-dev`, override with `DEV_PLUGIN_PATH`) are mounted read-only and copied into the containers, so nothing is written to them. The `wiki` service mounts an offline Translation helper stub by default (override with `TRANSLATION_PLUGIN_PATH` to test against a real checkout).

```bash
docker compose run --rm test                  # unit & integration tests (args go to phpunit)
docker compose run --rm dev check             # code style checks (dokuwiki-plugin-dev); also: fix, ...
docker compose up -d wiki                     # dev wiki on http://127.0.0.1:8406/ (admin/admin)
docker compose run --rm smoke                 # end-to-end HTTP checks against the dev wiki
docker compose down -v                        # remove containers and the wiki volume
```

Run as `UID=$(id -u) GID=$(id -g) docker compose …` if your user is not `1000:1000`.
