# Changelog

All notable changes to **MCP Toolkit for Elementor** are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/), and
this project adheres to [Semantic Versioning](https://semver.org/).

## [1.9.13] — 2026-05-28

### Added
- `riot/elementor-insert-widget`: structural insert (or replace) of a widget/container into an existing Elementor page by anchor element id. Five positions — `before`, `after`, `prepend_to_children`, `append_to_children`, `replace`. Auto-generates element ids for the inserted subtree, validates the modified tree via `riot/validate-elementor-data` before writing, and returns the new widget id, parent path, and updated `version_hash`. Replaces the pre-1.9.13 pattern of fetching, hand-editing, and pushing the whole tree.

## [1.9.12] — 2026-05-28

### Changed
- All post-targeting abilities now accept either `post_id` or `id` interchangeably, so agents no longer fail on the wrong key name.

### Fixed
- `riot/read-debug-log` now surfaces a `log_diagnostic` (PHP `error_log` path and any alternative logs) when the WP debug log is missing or empty, instead of returning nothing.

## [1.9.11] — 2026-05-28

### Added
- `allow_self_update` opt-in flag on `riot/install-plugin` and `riot/update-plugin`. Installing or updating this plugin over itself is refused by default; pass the flag to opt in (same mechanic as WP admin Plugins → Update Now on the active plugin).

## [1.9.10] — 2026-05-28

### Added
- `riot/delete-plugin`: uninstalls an installed plugin. Auto-deactivates first if active, requires `confirm=true` as a safety latch, and refuses to delete this plugin.

## [1.9.9] — 2026-05-28

### Changed
- Plugin install/unpack now tries the PHP `ZipArchive` extension first and falls back to the WP filesystem unzip, improving reliability on hosts with restricted filesystem methods.

## [1.9.8] — 2026-05-28

### Added
- `source="base64"` + `data=<base64-zip>` support on `riot/install-plugin` and `riot/update-plugin`, so a local plugin build can be deployed without hosting the zip at an external URL. Neither `url` nor `data` is required at the schema level; the source is resolved at runtime.

## [1.9.7] — 2026-05-28

### Added
- `riot/upload-media`: uploads an image (or other allowed media) into the media library from a URL or base64 blob. Optionally sets alt text, caption, title, description, attaches to a post, and/or sets it as the featured image. Returns the attachment id, public URL, mime, filesize, and generated thumbnail sizes.

## [1.9.6] — 2026-05-28 — Plugin management

### Added
- `riot/list-installed-plugins`: every installed (non-MU) plugin with file, name, version, active state, and update-available flag.
- `riot/install-plugin`: installs a plugin from a zip URL. Returns the resulting plugin file path; `overwrite=true` re-installs over an existing plugin.
- `riot/update-plugin`: updates an installed plugin from wp.org or a provided zip URL.

## [1.9.5] — 2026-05-28

### Added
- `raw` bytes-exact escape hatch on `riot/update-post-meta` — writes `meta_value` directly to `wp_postmeta` with no `wp_slash`, for cases where slashing would corrupt the payload.
- `riot/validate-elementor-data` can now validate the `_elementor_data` already stored on a post (pass `post_id`), avoiding a round-trip to fetch the tree first. Neither `data` nor `post_id` is strictly required; `data` wins if both are given.

## [1.9.4] — 2026-05-28

### Added
- `riot/render-probe`: fetches a page over HTTP loopback and reports `http_status`, `elementor_rendered`, `critical_error_detected`, `title`, `first_h1`, a `fatal_excerpt` when `WP_DEBUG_DISPLAY` is on, and `duration_ms`. Use after any Elementor write to close the loop in one call instead of switching to a browser tool.

### Changed
- Cache clearing routed through a shared helper covering the per-post HTML element cache, the per-post CSS file, and the global element-cache buster option.

## [1.9.2] — 2026-05-25

### Changed
- Hardened write path: `_elementor_data` JSON is validated before any write, reinforcing `_elementor_data` as the single source of truth for Elementor content.

## [1.9.1] — 2026-05-25

### Changed
- Added `Requires Plugins: elementor` to plugin header so WordPress 6.5+ auto-installs Elementor when missing.
- Updated `Author URI` to `https://www.reactiot.com.au` and `Plugin URI` to the React IoT product page.
- Description rewritten to clarify the WP Abilities API is now in WP core (6.9+) and the MCP wrapper is supplied by `WordPress/mcp-adapter` (recommended) or `Automattic/wordpress-mcp` (deprecated).

### Notes
- Header-only release. No code changes vs. 1.9.0.

## [1.9.0] — 2026-05-25 — Rebranded release

### Changed (breaking)
- **Plugin renamed**: `Blynd Content Abilities` → `MCP Toolkit for Elementor`. Slug `blynd-content-abilities` → `mcp-toolkit-for-elementor`. Old plugin must be deactivated before activating the new one.
- **Ability namespace**: every ability prefix `blynd/` → `riot/`. All 31 ability names updated. No back-compat aliases — call sites that hardcoded `blynd/*` must migrate.
- **Author**: `Blynd Data` → `React IoT`.
- **Snapshot CPT**: `blynd_snapshot` → `riot_snapshot`. Existing `blynd_snapshot` records become orphaned and must be cleaned manually (`DELETE FROM wp_posts WHERE post_type='blynd_snapshot'`).
- **Cron hook**: `blynd_snapshot_prune` → `riot_snapshot_prune`. Activation hook clears the legacy schedule automatically.
- **Transient prefix**: `blynd_idem_*` → `riot_idem_*`. Legacy transients expire naturally.
- **Internal helper functions**: 15 functions renamed from `blynd_*` to `riot_*` (no external visibility, but mentioned for completeness).

## [1.8.0-rc1] — 2026-05-25 — Phase 3 polish (last release under the Blynd brand)

### Added
- `blynd/elementor-widget-catalog`: dumps the registered Elementor widget registry with title, category, icon, and optional settings schema. 30-minute transient cache.
- `elementor_version_hash` field on `get-page`, `get-post-meta`, `elementor-push`, `snapshot-post`, and `restore-post-snapshot` responses. Always computed over the canonical 3-key set (`_elementor_data`, `_elementor_css`, `_elementor_edit_mode`) regardless of which meta keys the caller requested — agents can now pass it freely between Elementor-touching abilities as `expected_version`.
- `include` / `exclude` parameters on `get-page` for response projection. `exclude=["content_rendered"]` cuts roughly 10× the payload on Elementor pages.
- `ignore_case` parameter on `search-all-posts` (default `false` preserves v1.7 behaviour).

### Fixed
- Opcache detection: `extensions.opcache` in `get-wp-config-state` now reports correctly. Opcache is a Zend extension, so `function_exists('opcache_get_status')` is the right test rather than `extension_loaded('opcache')`.

## [1.8.0-beta] — 2026-05-25 — Phase 2: safety net + composite workflow

### Added
- `blynd/snapshot-post` / `blynd/restore-post-snapshot`: TTL-pruned `blynd_snapshot` CPT for capturing and restoring post + meta. Daily WP-Cron prune of expired entries.
- `blynd/elementor-push`: single-call composite that writes `_elementor_data`, clears the CSS cache, sets `_elementor_edit_mode=builder`, optionally validates first, optionally snapshots first, and reads back the stored tree with a new `version_hash`. Replaces the canonical 4-call write sequence.
- `blynd/validate-elementor-data`: pre-write linter for known authoring pitfalls (double-quoted HTML attributes, literal newlines in widget html, top-level containers with flex settings or non-zero padding, unknown widget types, duplicate/missing element ids).
- `expected_version` parameter on all write abilities for optimistic concurrency.
- `idempotency_key` parameter on `elementor-push`, `update-post-meta-bulk`, `snapshot-post`, `create-page`, `duplicate-post` for replay protection within a 5-minute window (filterable via `blynd/idempotency_ttl_seconds`).

## [1.8.0-alpha] — 2026-05-25 — Phase 1: SSH-replacement layer

### Added
- `blynd/read-debug-log`: tails `wp-content/debug.log` with line/level/match/since filters.
- `blynd/clear-cache`: invalidates object cache, transients (optional prefix), opcache, Elementor cache, theme cache, rewrite rules — any combination in a single call.
- `blynd/get-wp-config-state`: returns whitelisted constants and runtime state (PHP version, extensions, opcache stats, debug/cache/cron/filesystem constants). Never exposes secrets.
- `blynd/filesystem-probe`: checks writability and free space of common WP paths, reports resolved `FS_METHOD`.
- `blynd/cron-state`: lists scheduled events, reports `DISABLE_WP_CRON`, can run specific hooks on demand.
- `blynd/file-read`: reads whitelisted files under `wp-content/plugins`, `themes`, `mu-plugins`, `uploads`. Strict path validation against traversal and symlink escape.
- `blynd/list-mu-plugins`: lists must-use plugins and active drop-ins (object-cache.php, advanced-cache.php).
- `recovery_hint` field on every error response (via shared `blynd_error()` helper).
- `version_hash` field on `get-page` and `get-post-meta` responses.

## [1.7.0] — 2026-05-25

### Added
- `blynd/get-post-meta`: read complement to `update-post-meta`. Single key or bulk via `meta_keys`; JSON values auto-parsed.
- `blynd/update-post-meta-bulk`: multi-key writes in one call, per-key failure isolation.
- `blynd/clear-elementor-cache`: formal cache-clear with `scope=post|all|global` and `ensure_edit_mode` option.
- `blynd/resolve-slug`: maps URL slug or path to post ID across public post types.
- `blynd/get-page` extension: optional `meta_keys` parameter to fold meta reads into the page read.
- Registered MCP server instructions and prompts (build-elementor-page, push-elementor-page, fix-blank-elementor-page) via filter hooks for compatibility with multiple wrapper plugins.
- Improved `update-post-meta` `meta_value` description with key-specific behavior notes (Elementor data, CSS, edit mode, page template).

## [1.6.0] — Initial private release

- 15 abilities covering site-info, page/post read, post update, post duplication, post meta write, page slug update, page find/replace, search across `_elementor_data` and menu URLs, whitelisted option update (sitename, tagline, homepage, date/time), media list, menu read, page create.
