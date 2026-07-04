=== MCP Toolkit for Elementor ===
Contributors: reactiot
Tags: mcp, elementor, ai, claude, agent
Requires at least: 6.9
Tested up to: 6.9
Requires PHP: 7.4
Requires Plugins: elementor
Stable tag: 1.9.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Give AI agents (Claude, Cursor, Claude Code) safe, structured access to your Elementor site via the Model Context Protocol.

== Description ==

MCP Toolkit for Elementor exposes 38 abilities for AI agents to safely read, validate, edit, and recover Elementor pages on WordPress via the Model Context Protocol.

Connect Claude Desktop, Cursor, or Claude Code to your WordPress site and let AI agents work directly with your Elementor content — reading pages, pushing validated layouts, snapshotting before risky writes, and diagnosing issues without SSH access.

**Requires WordPress 6.9+** (which ships the WordPress Abilities API in core) and an MCP server wrapper such as [WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter).

= What AI agents can do =

**Read your site**
List pages, posts, and media. Fetch full page content including Elementor data. Search across all content. Resolve URLs to post IDs. Read navigation menus.

**Edit Elementor pages safely**
Push validated Elementor data in one call. The composite `riot/elementor-push` ability writes `_elementor_data`, clears the CSS cache, sets edit mode, and reads back the stored result to confirm the round-trip — all atomically. Or make a surgical change with `riot/elementor-insert-widget`, which inserts or replaces a single widget by anchor id (five positions) and validates the tree before writing.

**Verify the result**
After any write, `riot/render-probe` fetches the page over HTTP loopback and reports whether it rendered, whether WordPress served a critical-error page, and a fatal excerpt if one is present — closing the loop in one call instead of switching to a browser.

**Upload media and manage plugins**
Upload images from a URL or base64 with `riot/upload-media`, optionally setting alt text, caption, and featured image. List, install, update, and delete plugins with `riot/list-installed-plugins`, `riot/install-plugin`, `riot/update-plugin`, and `riot/delete-plugin` — install sources include wp.org, a zip URL, or a base64 blob for deploying local builds.

**Snapshot and restore**
Capture a full post snapshot before any risky write. Restore it in one call if something goes wrong. Snapshots auto-prune after a configurable TTL.

**Validate before writing**
`riot/validate-elementor-data` catches the most common Elementor authoring bugs before they reach the database: double-quoted HTML attributes that cause `json_decode()` failures, literal newlines in widget HTML, top-level containers missing zero padding, and containers with flex settings that cause blank page rendering.

**Diagnose without SSH**
Read the debug log with timestamp and level filters. Clear object cache, transients, opcache, and Elementor CSS cache. Inspect WP/PHP configuration constants. Probe filesystem permissions and disk space. Inspect WP-Cron state and trigger events manually. Read plugin and theme files. List must-use plugins and drop-ins.

**Discover and create**
Dump the Elementor widget catalog so agents can build well-formed widget JSON without trial-and-error. Duplicate any post type. Create new pages. Update whitelisted site options.

= Safety model =

All 38 abilities are gated on standard WordPress capabilities:

* Read abilities require `edit_posts`
* Write abilities require `edit_pages` + `edit_others_pages`
* Diagnostic abilities require `manage_options`
* Create/duplicate abilities require `publish_pages`
* Media upload requires `upload_files`
* Plugin management requires `install_plugins` (list/install), `update_plugins` (update), or `delete_plugins` (delete)

Plugin management is guarded: `riot/delete-plugin` needs `confirm=true` and auto-deactivates first, and installing, updating, or deleting this plugin over itself is refused unless you explicitly pass `allow_self_update=true`.

The file-read ability is sandboxed to `wp-content/plugins`, `themes`, `mu-plugins`, and `uploads` — `wp-config.php` and core files are always blocked.

Write abilities support optimistic concurrency via `expected_version` (SHA-1 hash) and idempotency keys to prevent duplicate writes on retry.

= MCP wrapper =

This plugin registers abilities via the WordPress Abilities API. It does not run an MCP server itself. You need a separate MCP wrapper plugin:

* **WordPress/mcp-adapter** (recommended) — [github.com/WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter)
* **Automattic/wordpress-mcp** (deprecated) — still functional, being phased out

Neither wrapper is on the WordPress.org plugin directory. Install them manually via zip upload.

= All 38 abilities =

**Reads:** riot/site-info, riot/list-pages, riot/get-page, riot/list-posts, riot/get-menu, riot/list-media, riot/list-posts-by-type, riot/search-all-posts, riot/resolve-slug

**Writes:** riot/update-page-slug, riot/replace-in-page, riot/update-post

**Meta:** riot/get-post-meta, riot/update-post-meta, riot/update-post-meta-bulk

**Cache:** riot/clear-elementor-cache

**Diagnostics:** riot/read-debug-log, riot/clear-cache, riot/get-wp-config-state, riot/filesystem-probe, riot/cron-state, riot/file-read, riot/list-mu-plugins, riot/render-probe

**Safety + composite:** riot/snapshot-post, riot/restore-post-snapshot, riot/elementor-push, riot/elementor-insert-widget, riot/validate-elementor-data

**Plugin management:** riot/list-installed-plugins, riot/install-plugin, riot/update-plugin, riot/delete-plugin

**Discovery + creation:** riot/elementor-widget-catalog, riot/duplicate-post, riot/upload-media, riot/update-option, riot/create-page

== Installation ==

1. Download the latest zip from the [GitHub releases page](https://github.com/reactiot/mcp-toolkit-for-elementor/releases).
2. In your WordPress admin go to Plugins > Add New > Upload Plugin.
3. Upload the zip and click Activate Plugin.
4. Install an MCP wrapper plugin (see Description above).
5. Create an Application Password in WP Admin > Users > Profile > Application Passwords.
6. Configure your MCP client (Claude Desktop, Cursor, Claude Code) with your site URL, username, and Application Password.

For a step-by-step walkthrough including Claude Desktop config, see the [quickstart guide](https://github.com/reactiot/mcp-toolkit-for-elementor/blob/main/docs/quickstart.md).

== Frequently Asked Questions ==

= Does this plugin work without Elementor? =

Partially. The read abilities, meta abilities, diagnostic abilities, and creation abilities all work independently of Elementor. The Elementor-specific abilities (elementor-push, validate-elementor-data, clear-elementor-cache, elementor-widget-catalog) require Elementor to be active.

= Which MCP clients are supported? =

Any client that supports the Model Context Protocol. Tested with Claude Desktop, Claude Code, and Cursor. The plugin also registers server-level instructions and three prompt templates (build-elementor-page, push-elementor-page, fix-blank-elementor-page) that compatible clients can expose to users.

= Do I need Elementor Pro? =

No. All 38 abilities work with the free version of Elementor. If you have Elementor Pro, the widget catalog (riot/elementor-widget-catalog) will include Pro widgets.

= Is this plugin safe to use on a production site? =

Yes, with the standard precautions. Use HTTPS — Application Passwords are HTTP Basic credentials. Create a dedicated WordPress user for MCP sessions so writes are attributable in the audit log. For write sessions, the authenticated user needs Editor or Administrator capabilities.

= What happens if an Elementor write goes wrong? =

Use riot/snapshot-post before any write. If the result is wrong, riot/restore-post-snapshot returns the page to exactly its pre-write state in one call, including re-asserting Elementor edit mode and clearing the CSS cache.

= Does riot/elementor-push validate data before writing? =

Yes, by default. It runs the same validation as riot/validate-elementor-data and rejects the write if errors are found (double-quoted HTML attributes, literal newlines, missing element IDs, etc.). Pass validate=false to override, though this is not recommended.

= What is the snapshot TTL and can I change it? =

The default TTL is 7 days, configurable per-snapshot via the ttl_days parameter (cap 90 days). Snapshots are pruned daily by a WP-Cron event. To keep a snapshot indefinitely, pass ttl_days=90 and note the snapshot_id — there is no "never expire" option by design.

= Can I use this with Automattic/wordpress-mcp? =

Yes. The plugin registers server instructions and prompts against multiple filter names so it works with both WordPress/mcp-adapter and Automattic/wordpress-mcp. The latter is being deprecated; migrate to WordPress/mcp-adapter when possible.

= What WordPress capabilities are required? =

Read abilities require edit_posts (Editor+). Write abilities require edit_pages + edit_others_pages (Editor+). Diagnostic abilities require manage_options (Administrator only). For full access, use an Administrator Application Password.

== Screenshots ==

1. Claude Desktop reading a page list and Elementor data via riot/list-pages and riot/get-page.
2. The riot/elementor-push response confirming a write, cache clear, and round-trip verification.
3. riot/read-debug-log returning filtered PHP error entries.
4. riot/snapshot-post capturing a pre-edit backup with TTL and size details.

== Changelog ==

= 1.9.13 =
* Added riot/elementor-insert-widget: structural insert or replace of a widget/container by anchor id (before, after, prepend/append to children, replace). Auto-generates element ids and validates the tree before writing.

= 1.9.12 =
* All post-targeting abilities now accept either post_id or id.
* riot/read-debug-log surfaces a log_diagnostic (error_log path and alternative logs) when the WP debug log is missing or empty.

= 1.9.11 =
* Added allow_self_update opt-in flag to riot/install-plugin and riot/update-plugin; self-install/update over this plugin is refused by default.

= 1.9.10 =
* Added riot/delete-plugin: uninstall a plugin (auto-deactivates first, requires confirm=true, refuses to delete this plugin).

= 1.9.9 =
* Plugin install/unpack tries the PHP ZipArchive extension first, then falls back to the WP filesystem unzip.

= 1.9.8 =
* Added base64 install source (source="base64" + data) to riot/install-plugin and riot/update-plugin for deploying local builds without external hosting.

= 1.9.7 =
* Added riot/upload-media: upload media from a URL or base64 blob with optional alt/caption/title and featured-image assignment.

= 1.9.6 =
* Added plugin management: riot/list-installed-plugins, riot/install-plugin, riot/update-plugin.

= 1.9.5 =
* Added a bytes-exact raw write path to riot/update-post-meta (bypasses wp_slash).
* riot/validate-elementor-data can now validate the _elementor_data stored on a post via post_id.

= 1.9.4 =
* Added riot/render-probe: HTTP-loopback render check reporting render status, critical-error detection, and fatal excerpt after a write.
* Cache clearing routed through a shared helper (per-post HTML element cache, per-post CSS file, global element-cache buster).

= 1.9.2 =
* Hardened write path: _elementor_data JSON is validated before any write.

= 1.9.1 =
* Renamed all ability names and internal helpers from `blynd/` to `riot/` namespace.
* Renamed plugin to "MCP Toolkit for Elementor" and author to "React IoT".
* Added migration hook on activation to clear stale blynd_snapshot_prune cron schedule.
* All 31 abilities verified working end-to-end on WordPress 6.9 with WordPress/mcp-adapter.

= 1.9.0 =
* Added riot/resolve-slug: map URL slug or hierarchical path to post ID without knowing the post type.
* Added ignore_case parameter to riot/search-all-posts.
* Added include/exclude field projection to riot/get-page to cut payload on Elementor pages.
* Fixed elementor_version_hash to always compute over the same three meta keys regardless of caller context.

= 1.8.0 =
* Added SSH-replacement diagnostic layer: riot/read-debug-log, riot/clear-cache, riot/get-wp-config-state, riot/filesystem-probe, riot/cron-state, riot/file-read, riot/list-mu-plugins.
* Added safety + composite layer: riot/snapshot-post, riot/restore-post-snapshot, riot/elementor-push, riot/validate-elementor-data.
* Added optimistic concurrency (expected_version) to all write abilities.
* Added idempotency keys to snapshot-post, update-post-meta-bulk, elementor-push, duplicate-post, create-page.
* Added riot_error() helper with recovery_hint field surfaced to agents via MCP error envelope.
* Registered MCP server instructions (Elementor authoring rules) and three prompt templates via filter hooks.

= 1.7.0 =
* Added riot/get-post-meta, riot/update-post-meta, riot/update-post-meta-bulk.
* Added riot/clear-elementor-cache with scope=post/all/global and ensure_edit_mode option.
* Added riot/resolve-slug (initial implementation).
* Added riot/list-posts-by-type.
* Added riot/search-all-posts.
* Added version_hash and elementor_version_hash to all read responses.

= 1.6.0 =
* Added riot/update-post (generic post field updater).
* Added riot/update-option with option whitelist.

= 1.5.0 =
* Added riot/create-page, riot/duplicate-post.
* Added riot/elementor-widget-catalog.

= 1.0.0 =
* Initial release with 9 read abilities and 2 write abilities.

== Upgrade Notice ==

= 1.9.13 =
Adds 7 new abilities since 1.9.1 (38 total): render-probe, media upload, plugin management (list/install/update/delete), and elementor-insert-widget. No breaking changes to existing ability names.

= 1.9.1 =
Renames all abilities from blynd/ to riot/ namespace. Update any saved MCP configurations, scripts, or agent prompts that reference blynd/* ability names. The plugin migration hook clears the old blynd_snapshot_prune cron schedule automatically on activation.
