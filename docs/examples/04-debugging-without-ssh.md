# Example 04 — Debugging Without SSH

**Goal:** Diagnose a broken or misbehaving WordPress site using only MCP abilities — no SSH, no FTP, no server access. Covers the most common failure scenarios: blank pages, PHP errors, caching problems, cron failures, and filesystem permission issues.

---

## The Diagnostic Stack

```
riot/get-wp-config-state   →  PHP + WP environment baseline
riot/read-debug-log        →  PHP errors and warnings
riot/filesystem-probe      →  write permission + disk space
riot/cron-state            →  WP-Cron scheduled events
riot/clear-cache           →  flush caches without server access
riot/list-mu-plugins       →  hidden must-use plugins and drop-ins
riot/file-read             →  inspect plugin/theme source files
```

---

## Scenario A — Page Renders Blank After an Elementor Edit

This is the most common failure. The page loads (no 500 error) but shows nothing.

**Step 1: Check edit mode and CSS cache**

```json
{
  "ability": "riot/get-post-meta",
  "input": {
    "post_id": 42,
    "meta_keys": ["_elementor_edit_mode", "_elementor_css", "_elementor_data"]
  }
}
```

Check:
- `_elementor_edit_mode` must be `"builder"`. If empty or missing, WordPress is serving `post_content` instead of Elementor data.
- `_elementor_css` should be empty. A non-empty value means a stale CSS file is being served.

Fix both in one call:

```json
{
  "ability": "riot/clear-elementor-cache",
  "input": {
    "post_id": 42,
    "scope": "post",
    "ensure_edit_mode": true
  }
}
```

**Step 2: Validate the stored Elementor data**

```json
{
  "ability": "riot/validate-elementor-data",
  "input": {
    "data": [ /* paste _elementor_data value from step 1 */ ]
  }
}
```

If `ok: false`, the errors tell you exactly what is wrong. Common findings on a blank page:
- `double_quoted_html_attr` — rebuild the affected widget `html` fields with single-quote attributes.
- `outer_container_has_flex` — remove `flex_direction` and `align_items` from top-level containers.

**Step 3: Write a minimal test payload**

If validation passes but the page is still blank, confirm the write pipeline itself works by pushing a trivially simple tree:

```json
{
  "ability": "riot/elementor-push",
  "input": {
    "post_id": 42,
    "data": [
      {
        "id": "test001",
        "elType": "container",
        "settings": {
          "content_width": "full",
          "padding": {"unit":"px","top":"0","right":"0","bottom":"0","left":"0","isLinked":true}
        },
        "elements": [
          {
            "id": "test002",
            "elType": "widget",
            "widgetType": "text-editor",
            "settings": {"editor": "Pipeline test — if you see this, the write is working."},
            "elements": []
          }
        ]
      }
    ],
    "validate": true,
    "snapshot_before": true,
    "snapshot_label": "pre-pipeline-test"
  }
}
```

If this renders correctly, the write pipeline is healthy and the problem is in your original data. Restore the snapshot and fix the data.

---

## Scenario B — PHP Errors Causing Silent Failures

Abilities return errors, but PHP notices and warnings from third-party plugins may interfere without surfacing clearly.

**Step 1: Confirm debug logging is on**

```json
{
  "ability": "riot/get-wp-config-state",
  "input": {}
}
```

Check `constants.WP_DEBUG` and `constants.WP_DEBUG_LOG`. Both must be `true`. If not, add to `wp-config.php`:

```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
```

**Step 2: Read the debug log**

```json
{
  "ability": "riot/read-debug-log",
  "input": {
    "lines": 500,
    "level": "error",
    "match": "elementor"
  }
}
```

Filter by `level` and `match` to narrow to relevant entries. Common findings:

- `PHP Fatal error: Call to undefined function` — a plugin or theme is calling a function from another plugin that is not active.
- `PHP Warning: Cannot modify header information` — output before headers, often caused by a BOM or whitespace before `<?php`.
- `PHP Notice: Undefined index` — usually harmless but can indicate a missing ACF field or changed meta key name.

**Step 3: Cross-reference with mu-plugins**

Managed hosting often injects must-use plugins that intercept requests or override functions. These are invisible in the standard Plugins screen.

```json
{
  "ability": "riot/list-mu-plugins",
  "input": {}
}
```

If a drop-in like `object-cache.php` or `advanced-cache.php` is active and the debug log shows cache-related errors, the drop-in may be the culprit.

---

## Scenario C — Cache Serving Stale Content

Content was updated but the site is still showing old output.

**Step 1: Identify which caches are active**

```json
{
  "ability": "riot/get-wp-config-state",
  "input": {}
}
```

Check:
- `constants.WP_CACHE` — if `true`, a page cache plugin (W3TC, WP Super Cache, etc.) is active.
- `constants.opcache` / `opcache.enabled` — PHP opcode cache is running.
- `php.extensions.opcache` — confirms OPcache is loaded.

**Step 2: Clear all cache layers**

```json
{
  "ability": "riot/clear-cache",
  "input": {
    "layers": ["all"]
  }
}
```

This hits object cache, all transients, OPcache (if available), Elementor CSS files, theme cache, and rewrite rules in one call. Check the `skipped` array in the response — layers listed there were not available (e.g. OPcache not enabled).

**Step 3: Confirm OPcache was actually cleared**

Read the config state again after clearing:

```json
{
  "ability": "riot/get-wp-config-state",
  "input": {}
}
```

Check `opcache.cached_scripts` — it should drop to 0 (or near 0) immediately after `opcache_reset()`. If it is unchanged, OPcache reset may require elevated PHP permissions that are not available in web context. In this case, a PHP-FPM reload via server management is required.

---

## Scenario D — Scheduled Tasks Not Running

A plugin's scheduled event (Elementor CSS regeneration, WooCommerce cleanup, etc.) appears to never fire.

**Step 1: Check cron state**

```json
{
  "ability": "riot/cron-state",
  "input": { "action": "list" }
}
```

Check:
- `cron_disabled: true` — `DISABLE_WP_CRON` is set. Events queue but never fire. A real server cron job hitting `wp-cron.php` is required.
- `next_due_in_seconds` — a very large value (hours or days overdue) means cron has not been triggered by any page load.
- `events` — look for your expected hook. If it is missing from the list, the plugin that registers it may not be active.

**Step 2: Trigger the event manually**

For a specific hook that is overdue:

```json
{
  "ability": "riot/cron-state",
  "input": {
    "action": "run",
    "hook": "riot_snapshot_prune"
  }
}
```

The response shows `events_run: 1` if the hook fired. Check the debug log immediately after for any errors from the triggered event.

---

## Scenario E — Filesystem Permission Errors

Plugin installs or file operations fail with cryptic errors.

**Step 1: Probe filesystem**

```json
{
  "ability": "riot/filesystem-probe",
  "input": {
    "paths": ["uploads", "plugins", "themes", "content"]
  }
}
```

Check each path's `writable` field. `free_bytes` shows available disk space — a full disk is a common silent failure cause on cheap shared hosting.

**Step 2: Check FS_METHOD**

From the same response, `fs_method_resolved` shows WordPress's detected filesystem access method:
- `direct` — WordPress writes files directly. No credentials needed.
- `ssh2` or `ftpext` — WordPress needs SSH/FTP credentials to write files. This will cause plugin installs to show a credentials form.

`credentials_prompt_required: true` means any plugin install or file operation through WordPress admin will pause and ask for FTP/SSH credentials. On managed hosts, setting `FS_METHOD = 'direct'` in `wp-config.php` often resolves this if the filesystem is actually writable.

**Step 3: Inspect a specific plugin file**

If a plugin is misbehaving, inspect its main file:

```json
{
  "ability": "riot/file-read",
  "input": {
    "path": "wp-content/plugins/my-plugin/my-plugin.php",
    "max_bytes": 8192
  }
}
```

Read the plugin header to confirm version, check for obvious syntax issues, or verify a constant is defined. Remember the sandbox only allows reads from `plugins`, `themes`, `mu-plugins`, and `uploads` — not from `wp-config.php` or `wp-includes`.
