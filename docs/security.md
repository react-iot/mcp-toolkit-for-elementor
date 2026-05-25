# Security Model — MCP Toolkit for Elementor

This document explains what each ability can do, what it cannot do, and why the capability requirements are set where they are. For reporting a vulnerability, see [SECURITY.md](../SECURITY.md).

---

## Authentication

Every MCP request is authenticated via WordPress Application Passwords — HTTP Basic over HTTPS. The session inherits exactly the WordPress capabilities of the authenticated user. There is no separate plugin-level access control; the WordPress permission system is the authority.

**Implication:** always use HTTPS. Sending Basic credentials over plain HTTP exposes the Application Password.

Application Passwords are scoped: you can create one per client and revoke it individually from the WordPress user profile page. If a client is compromised, revoke its password without affecting others.

---

## Capability Tiers

### Read tier — `edit_posts`

Abilities: `site-info`, `list-pages`, `get-page`, `list-posts`, `get-menu`, `list-media`, `list-posts-by-type`, `search-all-posts`, `resolve-slug`, `get-post-meta`, `validate-elementor-data`, `elementor-widget-catalog`.

These abilities return data only. No writes, no side effects. The `edit_posts` capability is held by Editor and Administrator roles. It is intentionally not restricted to Administrator because read-only audit and inspection tasks are low-risk and frequently useful for non-admin users.

**What they can expose:** post content (including private and draft posts), meta values, menu structure, media URLs, site name and admin URL. An agent with read access can see everything an Editor can see in the WordPress admin.

**What they cannot do:** modify any data, read `wp-config.php`, read arbitrary files, or access data outside the WordPress database.

### Write tier — `edit_pages` + `edit_others_pages`

Abilities: `update-page-slug`, `replace-in-page`, `update-post`, `update-post-meta`, `update-post-meta-bulk`, `clear-elementor-cache`, `snapshot-post`, `restore-post-snapshot`, `elementor-push`.

These abilities modify post content and meta. The combined capability requirement (`edit_pages` AND `edit_others_pages`) means the session user must be able to edit any page, not just their own. This maps to Editor and Administrator roles.

**What they can do:** rewrite page content, Elementor layouts, page slugs, post status, and any post meta key. `restore-post-snapshot` can revert a post to any previously captured state.

**What they cannot do:** delete posts permanently, modify user accounts, change plugin or theme files, or access `wp-config.php`.

**Safeguards built in:**
- **Optimistic concurrency** — every write ability accepts `expected_version`. A stale hash causes a `version_conflict` rejection before any write occurs.
- **Snapshots** — `snapshot-post` captures full post state before a risky operation. `restore-post-snapshot` reverses it. `elementor-push` supports `snapshot_before=true` as an inline safety net.
- **Validation** — `elementor-push` runs `riot_validate_elementor_data()` by default and rejects writes that would cause blank-page failures.
- **Idempotency** — duplicate calls with the same `idempotency_key` return the cached result rather than creating duplicate content.

### Admin tier — `manage_options`

Abilities: `read-debug-log`, `clear-cache`, `get-wp-config-state`, `filesystem-probe`, `cron-state`, `file-read`, `update-option`.

These abilities expose system state or perform site-wide operations. `manage_options` is held only by Administrators.

**Why `manage_options` for diagnostics?**

The debug log can contain stack traces with file paths, database query details, and plugin internals. `get-wp-config-state` exposes PHP version, memory limits, and defined constants. `filesystem-probe` reports absolute paths on disk. This information is safe in an Administrator's hands but would be a meaningful information-disclosure risk if available to Editor-level sessions.

**Why `manage_options` for `clear-cache`?**

Flushing OPcache, all transients, or the Elementor global kit cache are site-wide operations that affect every visitor. Restricting them to Administrator prevents an Editor-level session from accidentally (or maliciously) causing a cache stampede on a high-traffic site.

### Publish tier — `publish_pages`

Abilities: `duplicate-post`, `create-page`.

Creating new published content is gated on `publish_pages` rather than the write tier because it produces publicly visible output. An Editor has `publish_pages` by default; an Author does not.

---

## File-Read Sandbox

`riot/file-read` is the most sensitive read ability. It exposes raw file contents from the server filesystem. The sandbox is strict:

**Allowed roots:**
- `wp-content/plugins`
- `wp-content/themes`
- `wp-content/mu-plugins`
- `wp-content/uploads`

**Always blocked, regardless of input:**
- `wp-config.php` — contains database credentials and auth keys.
- `wp-includes/` — WordPress core files; no legitimate agent use case.
- `/etc/`, `/var/`, or any path outside `wp-content/` — blocked by the allowed-roots check after `realpath()` resolution.
- Parent-traversal (`..` segments) — rejected syntactically before `realpath()`.
- Null bytes — rejected before any filesystem call.
- Symlinks that resolve outside the allowed roots — rejected after `realpath()` comparison.
- Absolute paths — rejected syntactically.

The 256KB default read cap (`max_bytes`) prevents an agent from inadvertently pulling a multi-megabyte log file or minified bundle into its context window in one call.

---

## What `get-wp-config-state` Does and Does Not Return

This ability is specifically designed to be useful for diagnostics without exposing credentials. It returns:

**Returns:** PHP version, memory limit, max execution time, loaded extensions, WordPress version, site URL, home URL, multisite flag, and a fixed list of constants: `WP_DEBUG`, `WP_DEBUG_LOG`, `WP_DEBUG_DISPLAY`, `WP_CACHE`, `DISABLE_WP_CRON`, `FS_METHOD`, `WP_AUTO_UPDATE_CORE`, `WP_MEMORY_LIMIT`, `WP_MAX_MEMORY_LIMIT`, `DISALLOW_FILE_MODS`, `DISALLOW_FILE_EDIT`.

**Never returns:** `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `DB_HOST`, `AUTH_KEY`, `SECURE_AUTH_KEY`, any salts, any API keys, or any constant not in the explicit whitelist.

---

## update-option Whitelist

`riot/update-option` is restricted to a hard-coded list of options. It cannot write arbitrary `wp_options` rows:

```
blogname, blogdescription, page_on_front, show_on_front,
page_for_posts, default_category, date_format, time_format,
start_of_week, timezone_string
```

Options that control plugin behaviour, security keys, user roles, or anything not in this list are rejected with a `forbidden_option` error. The whitelist is defined in the plugin source and cannot be extended at runtime without a code change.

---

## Snapshot Storage

Snapshots are stored as private `riot_snapshot` posts in the WordPress database. They are:

- Not publicly queryable (`publicly_queryable: false`).
- Not visible in REST API responses.
- Not included in sitemaps or search results.
- Readable only by users who can query private posts of type `riot_snapshot`.

Snapshot payloads include all captured post meta, which may contain sensitive data (ACF fields, user-submitted content stored in meta, etc.). Treat snapshot retention as you would treat database backups. The default TTL is 7 days. Reduce it via the `ttl_days` parameter on `snapshot-post` if your compliance requirements demand shorter retention.

---

## Risk Summary by Operation Class

| Operation class | Can it publish content? | Can it read credentials? | Can it delete data? | Requires |
|---|---|---|---|---|
| Read | No | No | No | edit_posts |
| Elementor write | Yes (existing pages) | No | No (snapshot available) | edit_pages + edit_others_pages |
| Snapshot / restore | Indirectly (restore) | No | No | edit_pages + edit_others_pages |
| Diagnostic reads | No | No (see whitelist) | No | manage_options |
| Cache clear | No | No | No (cache only) | manage_options |
| File read | No | No (wp-config.php blocked) | No | manage_options |
| Create / duplicate | Yes | No | No | publish_pages |
| update-option | Indirectly (front page) | No | No | manage_options |

---

## Recommendations

**Use a dedicated WordPress user for MCP sessions.** Create an Administrator account named something like `mcp-agent`. This makes audit log entries attributable and lets you revoke access by deactivating that user without touching other accounts.

**Rotate Application Passwords periodically.** Treat them like API keys. Generate a new one per client, per environment.

**Run behind HTTPS.** Application Passwords sent over plain HTTP are equivalent to sending your password in plaintext.

**Limit the write tier to sessions that need it.** If an agent's task is read-only (audit, content review), create its Application Password on an Editor user, not an Administrator. It will not have access to `read-debug-log`, `file-read`, or `clear-cache`.

**Monitor `_edit_last` meta.** WordPress sets `_edit_last` to the user ID on every post update. MCP writes appear here alongside human edits, giving you an audit trail of which user account made each change.
