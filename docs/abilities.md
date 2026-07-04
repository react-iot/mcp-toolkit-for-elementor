# Ability Reference — MCP Toolkit for Elementor

All 38 abilities exposed by MCP Toolkit for Elementor v1.9.13, grouped by category.

**How to read this reference:**
- **Input** tables list every accepted parameter. `*` marks required fields.
- **Output** describes the top-level fields returned on success.
- **Common pitfalls** are things that have caused real failures in practice.
- Ability names are prefixed `riot/` — pass them exactly as shown to your MCP client.

---

## Reads

### riot/site-info

Returns the site name, tagline, URLs, active theme, and WordPress version. No input required. Useful as a first call to confirm the connection is working and identify the site.

**Input:** none

**Output:**

| Field | Type | Notes |
|---|---|---|
| name | string | Site title (`blogname`) |
| tagline | string | Site tagline (`blogdescription`) |
| url | string | Home URL |
| admin_url | string | WordPress admin URL |
| theme | string | Active theme name + version |
| wp_version | string | WordPress version string |

**Example call:**
```json
{ "ability": "riot/site-info" }
```

**Common pitfalls:** None. This ability has no failure modes beyond authentication.

---

### riot/list-pages

Returns published pages sorted by menu order then title. Use to get a full page inventory before targeting a specific page by ID.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| per_page | integer | 50 | Cap 200 |

**Output:** Array of page objects, each with `id`, `title`, `slug`, `link`, `parent`.

**Common pitfalls:** Only returns `publish` status pages. Draft or private pages require `riot/list-posts-by-type` with `post_status` set explicitly.

---

### riot/get-page

Returns the full content of a single page. This is the primary read ability for Elementor work — it returns `elementor_version_hash`, which is the correct hash to pass as `expected_version` on Elementor writes.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| id * | integer | — | Post ID |
| meta_keys | array of strings | — | Extra meta keys to include under `meta` in the response. JSON values auto-parsed. |
| include | array of strings | — | Return only these top-level fields. Mutually exclusive with `exclude`. |
| exclude | array of strings | — | Omit these top-level fields. Pass `["content_rendered"]` to cut ~10× payload on Elementor pages. |

**Output:**

| Field | Type | Notes |
|---|---|---|
| id | integer | Post ID |
| title | string | Post title |
| slug | string | URL slug |
| link | string | Permalink |
| excerpt | string | Post excerpt |
| content_raw | string | Raw `post_content` |
| content_rendered | string | Filtered HTML. Omit with `exclude` on Elementor pages — it's expensive. |
| template | string | Page template slug |
| featured_image | string | Featured image URL |
| meta | object | Present when `meta_keys` supplied |
| version_hash | string | SHA-1 over post + requested meta keys |
| elementor_version_hash | string | SHA-1 over `_elementor_data`, `_elementor_css`, `_elementor_edit_mode`. Use this as `expected_version` on Elementor writes. |

**Example — efficient Elementor read:**
```json
{
  "ability": "riot/get-page",
  "input": {
    "id": 42,
    "meta_keys": ["_elementor_data", "_elementor_edit_mode"],
    "exclude": ["content_rendered"]
  }
}
```

**Common pitfalls:** Passing `_elementor_data` in `meta_keys` without `exclude: ["content_rendered"]` returns both the raw Elementor JSON and the rendered HTML — the combined payload can exceed 500KB on complex pages.

---

### riot/list-posts

Returns published blog posts sorted by date descending. Equivalent to the WordPress front page blog feed.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| per_page | integer | 20 | Cap 100 |

**Output:** Array with `id`, `title`, `slug`, `date`, `link`.

---

### riot/get-menu

Returns navigation menu items. Without a `location`, returns all registered menu locations.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| location | string | — | Theme location slug (e.g. `primary`, `footer`). Omit for all locations. |

**Output:** Object keyed by location slug, each value an array of menu items with `id`, `parent`, `title`, `url`, `order`.

**Common pitfalls:** Location slugs are theme-defined. Use without `location` first to discover available slugs.

---

### riot/list-media

Returns media library attachments.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| per_page | integer | 50 | Cap 200 |

**Output:** Array with `id`, `title`, `alt`, `url`, `mime_type`.

---

### riot/list-posts-by-type

List posts of any registered post type, including non-public types like `elementor_library`. Accepts comma-separated status values.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_type * | string | — | Any registered post type slug |
| per_page | integer | 50 | Cap 200 |
| post_status | string | `publish,draft,private` | Comma-separated list |

**Output:** Array with `id`, `title`, `slug`, `post_type`, `post_status`, `date`, `elementor_type` (populated for `elementor_library` entries).

**Example — list all Elementor templates:**
```json
{
  "ability": "riot/list-posts-by-type",
  "input": { "post_type": "elementor_library" }
}
```

---

### riot/search-all-posts

Full-content search across `post_content`, `_elementor_data`, and navigation menu URLs. Use to find which pages contain a specific string (URL, class name, widget type) before a bulk replace.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| search * | string | — | Search string |
| post_types | string | `page,post,elementor_library,wp_block,nav_menu_item` | Comma-separated post types |
| ignore_case | boolean | false | Case-insensitive match |

**Output:**

| Field | Type | Notes |
|---|---|---|
| search | string | Echo of input |
| post_types | array | Post types searched |
| total_posts | integer | Number of matching posts |
| results | array | Each entry: `id`, `post_type`, `post_title`, `post_status`, `fields` (which fields matched) |

**Common pitfalls:** The search is a database LIKE query, not full-text. Very short search strings (1-2 chars) can return large result sets. Elementor data is searched both as raw JSON and with forward slashes escaped (`\/`) to handle both storage formats.

---

### riot/resolve-slug

Map a URL slug or full path to a post ID. Returns `matched: false` rather than an error when nothing is found, so agents can branch cleanly. Start here when you only have the URL, not the post ID.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| slug | string | Single slug, no slashes. Mutually exclusive with `path`. |
| path | string | Full URL path. Hierarchical pages (`/parent/child`) resolved. |
| post_types | string | Comma-separated post types to search. Defaults to all public types. |

**Output (matched):**

| Field | Type | Notes |
|---|---|---|
| matched | boolean | true |
| post_id | integer | WordPress post ID |
| post_type | string | |
| title | string | |
| slug | string | |
| link | string | Permalink |
| status | string | Post status |

**Output (not matched):** `{ matched: false, post_id: null, query: { slug, path, post_types } }`

---

## Writes

### riot/update-page-slug

Rename a page's URL slug. Flushes rewrite rules after the change so the new URL resolves immediately.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| id * | integer | Page post ID |
| slug * | string | New slug (sanitized via `sanitize_title`) |
| expected_version | string | Optional. SHA-1 from a prior `get-page` read. Rejected with `version_conflict` if stale. |

**Output:** `id`, `old_slug`, `old_link`, `new_slug`, `new_link`, `version_hash`.

**Common pitfalls:** Only works on `page` post type. For other post types, use `riot/update-post` (which does not flush rewrite rules).

---

### riot/replace-in-page

Case-sensitive find-and-replace across `post_title`, `post_content`, `post_excerpt`, and `_elementor_data` in a single post. Supports `dry_run` to preview match counts before committing.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| id * | integer | — | Post ID (any post type) |
| search * | string | — | String to find |
| replace * | string | — | Replacement string |
| dry_run | boolean | false | Report counts without writing |
| expected_version | string | — | Optional optimistic concurrency |

**Output:** `id`, `dry_run`, `total_matches`, `counts` (per-field match counts), `written`.

**Recommended workflow:** Always run with `dry_run: true` first, verify `counts`, then run without `dry_run`.

**Common pitfalls:** The search is literal string replacement — not regex. To replace across multiple posts, call `search-all-posts` first to find all affected IDs, then call `replace-in-page` per post.

---

### riot/update-post

Generic post-field updater. Works on any post type by ID. For slug changes use `update-page-slug` instead (it also flushes rewrites).

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| id * | integer | Post ID |
| post_title | string | |
| post_content | string | kses filtering bypassed — `<style>` and custom markup preserved |
| post_status | string | `publish`, `draft`, `private`, `pending`, `trash` |
| post_parent | integer | |
| post_excerpt | string | |
| menu_order | integer | |
| post_password | string | |
| expected_version | string | Optional optimistic concurrency |

At least one field besides `id` must be supplied.

**Output:** `id`, `changed` (array of field names updated), `title`, `status`, `link`, `version_hash`.

---

## Meta

### riot/get-post-meta

Read one or multiple post meta values in a single call. JSON-shaped values (including `_elementor_data`) are automatically decoded to native arrays — pass `raw: true` to get the raw stored string.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| post_id * | integer | |
| meta_key | string | Single key. Mutually exclusive with `meta_keys`. |
| meta_keys | array of strings | Multiple keys. Returns a `meta` object map. |
| raw | boolean | Disable JSON auto-parsing. Default false. |

**Output (single key):** `post_id`, `meta_key`, `meta_value`, `is_json`, `exists`, `version_hash`, `elementor_version_hash`.

**Output (multiple keys):** `post_id`, `meta` (object), `version_hash`, `elementor_version_hash`.

**Common pitfalls:** Always use `meta_keys` (plural) when reading multiple values — one call is faster and returns a single `elementor_version_hash` that reflects all keys.

---

### riot/update-post-meta

Set or delete a single post meta value. Pass `meta_value: null` to delete the key. For `_elementor_data`, pass `is_json: true` and a compact JSON string, or use `riot/elementor-push` which handles encoding correctly.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| post_id * | integer | |
| meta_key * | string | |
| meta_value | any | Omit or pass `null` to delete. For `_elementor_data`: compact JSON string with `is_json: true`. |
| is_json | boolean | Store `meta_value` as raw JSON string (correct for `_elementor_data`). Default false. |
| expected_version | string | Optional optimistic concurrency |

**Output:** `post_id`, `meta_key`, `action` (`update` or `delete`), `is_json`, `stored_value`, `version_hash`.

**Key-specific behaviour:**

- `_elementor_data`: clears Elementor CSS cache automatically after write.
- `_elementor_css`: pass empty string `""` to invalidate CSS cache.
- `_elementor_edit_mode`: pass `"builder"` to ensure Elementor renders from `_elementor_data`.
- `_wp_page_template`: use `"default"` for standard template, `"elementor_canvas"` for no header/footer.

**Common pitfalls:** Writing `_elementor_data` alone is not enough — you must also clear `_elementor_css` and set `_elementor_edit_mode=builder`. Use `riot/elementor-push` or `riot/update-post-meta-bulk` to do all three atomically.

---

### riot/update-post-meta-bulk

Set or delete multiple meta values in a single call. The preferred way to write Elementor data — write `_elementor_data`, `_elementor_css`, and `_elementor_edit_mode` atomically. Per-key failures are reported in `failed` without aborting the rest.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| post_id * | integer | |
| meta * | object | `{ "meta_key": value }`. `null` value deletes the key. Arrays/objects are JSON-encoded server-side. |
| expected_version | string | Optional optimistic concurrency |
| idempotency_key | string | Replay protection within 5 min |

**Output:** `post_id`, `updated` (array of keys), `deleted` (array of keys), `failed` (array of `{ key, reason }`), `version_hash`.

**Example — atomic Elementor write:**
```json
{
  "ability": "riot/update-post-meta-bulk",
  "input": {
    "post_id": 42,
    "meta": {
      "_elementor_data": [ /* your element tree array */ ],
      "_elementor_css": "",
      "_elementor_edit_mode": "builder"
    }
  }
}
```

---

## Elementor Cache

### riot/clear-elementor-cache

Clear Elementor's generated CSS cache for a single post or site-wide. Optionally re-asserts `_elementor_edit_mode=builder`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_id | integer | — | Required when `scope=post` |
| scope | string | `post` (if post_id given) else `all` | `post`, `all`, or `global` |
| ensure_edit_mode | boolean | false | When `scope=post`: also set `_elementor_edit_mode=builder` |

Scope values:
- `post` — deletes `_elementor_css` meta for one post and cleans post cache.
- `all` — deletes `_elementor_css` for every post + clears the `elementor_css` transient.
- `global` — same as `all` plus calls Elementor's `files_manager->clear_cache()`.

**Output:** `scope`, `post_id`, `cleared` (array of what was cleared), `touched_posts`.

---

## SSH-Replacement Diagnostics

These seven abilities replace the most common reasons an agent would need SSH access to diagnose a WordPress site.

### riot/read-debug-log

Read the tail of `wp-content/debug.log` with filtering. Returns whether logging is enabled — useful to diagnose silent failures.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| lines | integer | 200 | Last N lines. Cap 5000. |
| since_timestamp | string | — | ISO 8601. Only entries after this time. |
| level | string | `all` | `error`, `warning`, `notice`, `deprecated`, `strict`, or `all` |
| match | string | — | Case-insensitive substring filter |
| max_bytes | integer | 524288 | Hard payload cap (default 512KB) |

**Output:** `log_enabled`, `log_path`, `log_writable`, `log_size_bytes`, `lines_returned`, `lines_truncated`, `entries` (array of `{ timestamp, level, message }`).

**Common pitfalls:** Returns `debug_log_disabled` error if `WP_DEBUG_LOG` is not set in `wp-config.php`. Add `define('WP_DEBUG', true); define('WP_DEBUG_LOG', true);` to enable.

---

### riot/clear-cache

Invalidate one or more WordPress cache layers in a single call.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| layers | array of strings | `object`, `transients`, `opcache`, `elementor`, `theme`, `rewrite_rules`, or `all` |
| transient_prefix | string | When `transients` is in layers, only flush transients matching this prefix |

**Output:** `cleared` (array of `{ layer, ok, ... }`), `skipped` (array of `{ layer, reason }`).

Layer details:
- `object` — calls `wp_cache_flush()`
- `transients` — deletes all `_transient_*` rows from `wp_options` (or prefix-matched subset)
- `opcache` — calls `opcache_reset()`; skipped if OPcache not available
- `elementor` — calls `files_manager->clear_cache()`; skipped if Elementor not active
- `theme` — calls `wp_clean_themes_cache()`
- `rewrite_rules` — calls `flush_rewrite_rules(false)`

---

### riot/get-wp-config-state

Return whitelisted PHP and WordPress runtime state. Never exposes DB credentials, auth keys, or API keys.

**Input:** none

**Output:** Nested object with:
- `php`: version, memory_limit, max_execution_time, post_max_size, upload_max_filesize, extensions (zip, imagick, gd, curl, mbstring, mysqli, pdo_mysql, intl, simplexml, opcache)
- `wp`: version, is_multisite, site_url, home_url
- `constants`: WP_DEBUG, WP_DEBUG_LOG, WP_DEBUG_DISPLAY, WP_CACHE, DISABLE_WP_CRON, FS_METHOD, WP_AUTO_UPDATE_CORE, WP_MEMORY_LIMIT, WP_MAX_MEMORY_LIMIT, DISALLOW_FILE_MODS, DISALLOW_FILE_EDIT
- `opcache`: enabled, memory_usage_pct, hit_rate_pct, cached_scripts

---

### riot/filesystem-probe

Check writability and free disk space of common WordPress paths before attempting operations that require write access.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| paths | array of strings | Labels: `uploads`, `plugins`, `themes`, `mu-plugins`, `content`. Defaults to all five. |

**Output:** `fs_method_resolved`, `credentials_prompt_required`, `paths` (array of `{ label, abs, exists, writable, free_bytes }`).

**Common pitfalls:** `credentials_prompt_required: true` means WordPress would show a filesystem credentials form — typically means `FS_METHOD` is not set to `direct` and SSH/FTP credentials are required for file operations.

---

### riot/cron-state

Inspect WP-Cron: list scheduled events, check if cron is disabled, or trigger a specific hook immediately.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| action | string | `list` | `list`, `status`, or `run` |
| hook | string | — | Filter to specific hook. Required when `action=run`. |

**Output (list):** `cron_disabled`, `next_due_in_seconds`, `event_count`, `events` (array of `{ hook, next_run, next_run_in_seconds, schedule, args_hash, interval }`).

**Output (run):** `action`, `hook`, `events_run`.

**Common pitfalls:** `cron_disabled: true` means `DISABLE_WP_CRON` is set — events accumulate but never fire until triggered externally. Use a real cron job (`wget` or `curl` hitting `wp-cron.php`) on production sites.

---

### riot/file-read

Read a file from within `wp-content/plugins`, `wp-content/themes`, `wp-content/mu-plugins`, or `wp-content/uploads`. Strict sandbox — see [docs/security.md](security.md) for full boundary details.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| path * | string | — | Relative to ABSPATH. E.g. `wp-content/plugins/elementor/elementor.php` |
| max_bytes | integer | 262144 | Read cap (256KB default) |
| encoding | string | `utf-8` | `utf-8` or `base64` (for binary files) |

**Output:** `path`, `size_bytes`, `truncated`, `encoding`, `content`.

**Common pitfalls:** `wp-config.php` is always blocked. Paths outside the four allowed roots are blocked. The 256KB cap means large minified files will be truncated — increase `max_bytes` if needed, up to available memory.

---

### riot/list-mu-plugins

List must-use plugins and active drop-ins (`object-cache.php`, `advanced-cache.php`, etc.). MU plugins are invisible from the standard Plugins screen and frequently override behaviour on managed hosts.

**Input:** none

**Output:** `mu_plugin_dir`, `plugins` (array of `{ file, name, version, description, author }`), `drop_ins` (array of `{ file, name, version }`).

---

### riot/render-probe

Fetch a page over HTTP loopback and report whether it renders correctly. Use after any Elementor write to close the loop in one call instead of switching to a browser tool. Requires `edit_posts`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_id | integer | — | Preferred — resolves the permalink automatically |
| url | string | — | Any URL on this site (alternative to `post_id`) |

**Output:** `http_status`, `body_length`, `elementor_rendered` (was an `.elementor` container present?), `critical_error_detected` (was the WP "There has been a critical error" template served?), `title`, `first_h1`, `fatal_excerpt` (first 300 chars of a visible fatal trace when `WP_DEBUG_DISPLAY` is on), `duration_ms`.

**Common pitfalls:** Pass either `post_id` or `url`. `fatal_excerpt` is only populated when `WP_DEBUG_DISPLAY` is enabled.

---

## Safety + Composite

### riot/snapshot-post

Capture a post's current state (post fields + meta) into a recoverable snapshot. Returns a `snapshot_id` usable with `restore-post-snapshot`. Always call this before a risky write.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_id * | integer | — | |
| label | string | — | Human-readable note (e.g. `"before homepage redesign"`) |
| include_meta_keys | array of strings | all meta | Restrict snapshot to specific meta keys |
| ttl_days | integer | 7 | Auto-prune horizon. Cap 90. |
| idempotency_key | string | — | Replay protection within 5 min |

**Output:** `snapshot_id`, `post_id`, `label`, `created_at`, `expires_at`, `size_bytes`, `meta_keys_captured`, `version_hash`, `elementor_version_hash`.

**Common pitfalls:** Snapshots expire. If you need a long-lived backup, pass `ttl_days: 90`. Do not rely on snapshots as a substitute for proper database backups.

---

### riot/restore-post-snapshot

Atomically restore a post from a snapshot. Clears Elementor cache and re-asserts `_elementor_edit_mode=builder` if Elementor meta was captured. Supports `dry_run` to preview without writing.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| snapshot_id * | string | — | `snap_<id>` returned by `snapshot-post` |
| dry_run | boolean | false | Preview restore without writing |

**Output (dry_run):** `executed: false`, `snapshot_id`, `post_id`, `would_restore_fields`, `would_restore_meta`, `version_hash_before`, `snapshot_version_hash`.

**Output (executed):** `executed: true`, `snapshot_id`, `post_id`, `restored_meta_keys`, `version_hash_before`, `version_hash_after`, `elementor_version_hash`, `elementor_cache_cleared`.

**Recommended workflow:** Always do `dry_run: true` first to confirm you have the right snapshot, then run without `dry_run`.

---

### riot/validate-elementor-data

Pre-write linter for `_elementor_data`. Catches the most common authoring bugs before they cause a blank page. Run this before every Elementor write (or use `riot/elementor-push` which runs it automatically).

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| data * | array or string | The element tree as a decoded array (preferred) or raw JSON string |

**Output:** `ok` (boolean), `errors` (array), `warnings` (array), `stats` (`{ elements, widgets, containers, sections, columns }`).

**Error codes:**

| Code | Meaning | Fix |
|---|---|---|
| `double_quoted_html_attr` | HTML attribute uses `class="foo"` instead of `class='foo'` | Use single-quote attributes throughout |
| `literal_newline_in_html` | Newline inside widget `html` field | Strip newlines before encoding |
| `missing_element_id` | Element has no `id` field | Generate a 7-char hex ID |
| `duplicate_element_id` | Two elements share an `id` | Regenerate IDs |
| `invalid_json` | Input string is not valid JSON | Fix JSON encoding |

**Warning codes:**

| Code | Meaning |
|---|---|
| `outer_container_missing_zero_padding` | Top-level container padding not zeroed — causes white gaps |
| `outer_container_has_flex` | Top-level container has `flex_direction` or `align_items` — causes blank page |
| `unknown_widget_type` | Widget type not registered on this site |

---

### riot/elementor-push

The recommended way to write Elementor page data. Single call that writes `_elementor_data`, clears the CSS cache, sets `_elementor_edit_mode=builder`, optionally validates, optionally snapshots, and reads back the stored tree.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_id * | integer | — | |
| data * | array or string | — | Element tree. Pass as native array (preferred) or JSON string with `data_format: "raw_json"` |
| data_format | string | `array` | `array` or `raw_json` |
| validate | boolean | true | Run validator before writing. Rejected on errors; warnings pass. |
| snapshot_before | boolean | false | Capture snapshot before writing |
| snapshot_label | string | `pre-elementor-push` | Label for the pre-write snapshot |
| ensure_edit_mode | boolean | true | Set `_elementor_edit_mode=builder` after write |
| clear_css_cache | boolean | true | Clear `_elementor_css` after write |
| return_state | boolean | true | Include round-tripped `stored_data` in response |
| expected_version | string | — | Optimistic concurrency — use `elementor_version_hash` from a prior read |
| idempotency_key | string | — | Replay protection within 5 min |

**Output:** `executed`, `post_id`, `snapshot_id`, `validation`, `elementor_edit_mode`, `elementor_css_cleared`, `version_hash`, `elementor_version_hash`, `stored_data` (the round-tripped tree, confirms what was actually stored).

**This is the correct Elementor write workflow:**
```
riot/get-page          →  read current state, get elementor_version_hash
riot/validate-elementor-data  →  lint your new tree (optional if using elementor-push with validate=true)
riot/elementor-push    →  write, clear cache, verify round-trip in one call
```

**Common pitfalls:** If `validate=true` (default) and your data has double-quoted HTML attributes or literal newlines, the write is rejected before any change is made. This is intentional. Fix the validation errors and retry.

---

### riot/elementor-insert-widget

Insert (or replace) a widget/container into an existing Elementor page by anchor element id — a surgical alternative to fetching, editing, and pushing the whole tree. The modified tree is validated via `riot/validate-elementor-data` before any write; validation failure aborts. Requires `edit_pages` + `edit_others_pages`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| post_id * (or id) | integer | — | Target Elementor page |
| anchor_id * | string | — | Element id to position relative to |
| position * | string | — | `before`, `after`, `prepend_to_children`, `append_to_children`, `replace` |
| widget * | array | — | The widget/container node to insert |
| expected_version | string | — | Optimistic concurrency (`elementor_version_hash`) |
| idempotency_key | string | — | Replay protection within 5 min |

**Positions:** `before` (sibling before anchor), `after` (sibling after anchor), `prepend_to_children` (first child of anchor container), `append_to_children` (last child of anchor container), `replace` (overwrite anchor entirely).

**Output:** `new_widget_id`, `parent_path`, `version_hash`. Element ids are auto-generated for the inserted widget and any children that lack one.

**Common pitfalls:** `prepend_to_children` / `append_to_children` require the anchor to be a container. Validation runs before the write, so a malformed widget aborts with the standard validation payload.

---

## Plugin Management

### riot/list-installed-plugins

Returns every installed (non-MU) plugin with `file`, `name`, `version`, active state, and whether an update is available. Use `riot/list-mu-plugins` for must-use plugins and drop-ins. Requires `install_plugins`.

**Input:** none

**Output:** `plugins` (array of `{ file, name, version, active, update_available }`).

---

### riot/install-plugin

Install a plugin from a zip URL (`source="url"`) or a base64-encoded zip blob (`source="base64"`). WP unpacks into `wp-content/plugins` and returns the resulting plugin file path (the identifier used by `update-plugin`). Requires `install_plugins`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| source | string | — | `url` or `base64`; resolved at runtime |
| url | string | — | Zip URL when `source="url"` |
| data | string | — | Base64-encoded zip when `source="base64"` (v1.9.8) |
| overwrite | boolean | false | Re-install over an existing plugin (e.g. deploy a new CI build) |
| allow_self_update | boolean | false | Opt in to overwrite this plugin over itself (v1.9.11) |

**Output:** `plugin` (resulting file path), `installed`, `overwritten`.

**Common pitfalls:** Installing over this plugin (`mcp-toolkit-for-elementor`) is refused unless `allow_self_update=true`. On restricted hosts the unpack tries `ZipArchive` first, then the WP filesystem unzip (v1.9.9).

---

### riot/update-plugin

Update an installed plugin. Three modes: (1) wp.org — pass `plugin` only; (2) zip URL — pass `plugin` + `url`; (3) base64 — pass `plugin` + `source="base64"` + `data` (v1.9.8) to deploy a local build without external hosting. Requires `update_plugins`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| plugin * | string | — | Plugin file path, e.g. `elementor/elementor.php` |
| url | string | — | Zip URL (overwrite-install mode) |
| source | string | — | `url` or `base64` |
| data | string | — | Base64-encoded zip when `source="base64"` |
| allow_self_update | boolean | false | Opt in to update this plugin in place (v1.9.11) |

**Output:** `plugin`, `updated`, `from_version`, `to_version`.

**Common pitfalls:** Self-update of this plugin is refused unless `allow_self_update=true` (same mechanic as WP admin Plugins → Update Now on the active plugin).

---

### riot/delete-plugin

Uninstall an installed plugin. Auto-deactivates first if active. Requires `confirm=true` as a safety latch. Requires `delete_plugins`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| plugin * | string | — | Plugin file path |
| confirm * | boolean | — | Must be `true` to fire |

**Output:** `plugin`, `deactivated`, `deleted`.

**Common pitfalls:** Refuses to delete this plugin — use the WP admin Plugins screen for that. Plugins that register an uninstall hook will run it; their data may or may not be removed depending on the plugin's implementation.

---

## Discovery + Creation

### riot/elementor-widget-catalog

Dump the Elementor widget registry. Use this to discover available widget types and their settings schemas before building `_elementor_data` JSON — eliminates trial-and-error with widget type names.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| include_settings_schema | boolean | false | Include each widget's declared controls. Large payload. |
| categories | array of strings | all | Filter to widgets in specific category slugs (e.g. `basic`, `general`, `pro`) |
| refresh | boolean | false | Bypass the 30-min cache |

**Output:** `widget_count`, `widgets` (array of `{ name, title, icon, category, settings_schema? }`), `from_cache`, `elementor_version`.

**Common pitfalls:** Returns `elementor_not_active` error if Elementor is not active. Results are cached for 30 minutes — pass `refresh: true` after installing new widgets or Elementor Pro.

---

### riot/duplicate-post

Clone any post into a new draft. Copies `post_content`, `post_excerpt`, `post_type`, and all post meta including `_elementor_data`, `_wp_page_template`, and featured image. Safe default: new post is `draft` status.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| source_id * | integer | — | ID of the post to clone |
| new_title | string | `{source title} (Copy)` | |
| new_slug | string | — | Auto-generated if omitted |
| new_status | string | `draft` | `publish`, `draft`, `private`, or `pending` |
| idempotency_key | string | — | Strongly recommended — without it, retries create duplicate posts |

**Output:** `source_id`, `new_id`, `title`, `slug`, `status`, `post_type`, `link`, `edit_link`, `version_hash`.

**Common pitfalls:** Always pass `idempotency_key`. A network timeout followed by a retry without an idempotency key creates two clones.

---

### riot/update-option

Set a WordPress site option. Restricted to a fixed whitelist of safe options — cannot write arbitrary `wp_options` rows.

**Allowed options:** `blogname`, `blogdescription`, `page_on_front`, `show_on_front`, `page_for_posts`, `default_category`, `date_format`, `time_format`, `start_of_week`, `timezone_string`.

**Input:**

| Parameter | Type | Notes |
|---|---|---|
| option * | string | Must be in the allowed list |
| value * | any | New value |

**Output:** `option`, `old_value`, `new_value`, `updated`.

**Common pitfalls:** Attempting to set any option not in the whitelist returns a `forbidden_option` error with the full allowed list. To set `page_on_front`, also set `show_on_front: "page"`.

---

### riot/create-page

Create a new WordPress page. Bypasses kses filtering so `<style>` blocks and custom markup are preserved. Defaults to `publish` — pass `post_status: "draft"` if you want to review before publishing.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| title * | string | — | Page title |
| content * | string | — | Page body HTML. `<style>` preserved. |
| slug | string | — | Derived from title if omitted |
| post_status | string | `publish` | `publish`, `draft`, `private`, `pending` |
| template | string | — | Page template slug, e.g. `elementor_canvas`, `elementor_header_footer` |
| idempotency_key | string | — | Strongly recommended |

**Output:** `id`, `title`, `slug`, `link`, `status`, `template`, `edit_link`, `version_hash`.

**Common pitfalls:** This creates a standard WordPress page (`post_content`-based). To create an Elementor-powered page, follow with `riot/elementor-push` using the returned `id`. Always pass `idempotency_key` — retries without it create duplicate pages.

---

### riot/upload-media

Upload an image (or other allowed media file) into the WP media library from a URL or a base64-encoded blob. Optionally sets alt text, caption, title, description, attaches the attachment to a post, and/or sets it as the post's featured image. Requires `upload_files`.

**Input:**

| Parameter | Type | Default | Notes |
|---|---|---|---|
| source * | string | — | A URL (fetched via `download_url`) or a base64-encoded blob |
| filename | string | — | Target filename; derived when omitted |
| alt_text | string | — | Image alt text |
| caption | string | — | Media caption |
| title | string | — | Media title |
| description | string | — | Media description |
| attach_to_post | integer | — | Attach the resulting attachment to this post |
| set_featured | boolean | false | Set as `attach_to_post`'s featured image |
| allow_non_image | boolean | false | Accept non-image upload types (PDF, video, etc.) |

**Output:** `id`, `url`, `mime`, `filesize`, and the standard thumbnail `sizes` WP generated.

**Common pitfalls:** Image MIME types are allowed by default; pass `allow_non_image=true` for other registered types. `set_featured` requires `attach_to_post`.
