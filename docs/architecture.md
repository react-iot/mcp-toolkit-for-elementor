# Architecture — MCP Toolkit for Elementor

How the plugin is structured and why it works the way it does.

---

## Overview

MCP Toolkit for Elementor is a single PHP file (~2640 lines) that sits between two layers:

1. **Below it:** WordPress's Abilities API (shipping in core as of WP 6.9), which provides a structured way to register named, permission-gated, schema-described operations.
2. **Above it:** An MCP wrapper plugin (such as `WordPress/mcp-adapter`) that translates the Abilities API into the Model Context Protocol, making abilities callable by AI agents over HTTP.

The plugin itself contains no UI, no REST endpoints, no database tables beyond the snapshot CPT, and no external dependencies beyond WordPress + Elementor. Everything it does flows through `wp_register_ability()`.

```
AI Agent (Claude, Cursor, Claude Code)
        │  Model Context Protocol (JSON-RPC over HTTP)
        ▼
MCP Wrapper Plugin (WordPress/mcp-adapter)
        │  wp_abilities_api_init action
        │  wp_register_ability() / execute_callback
        ▼
MCP Toolkit for Elementor  ←  this plugin
        │
        ├─ WordPress core (posts, meta, options, cron)
        └─ Elementor (files_manager, widgets_manager, Plugin::$instance)
```

---

## WordPress Abilities API

The Abilities API was introduced in WordPress 6.9. It provides:

- `wp_register_ability( $name, $args )` — registers a named operation with a label, description, input schema (JSON Schema), output schema, permission callback, and execute callback.
- `wp_abilities_api_init` — the action hook on which abilities must be registered.
- `wp_abilities_api_categories_init` — the hook for registering ability categories (used for grouping in MCP clients).

All 38 abilities in this plugin are registered under the `riot/` namespace (e.g. `riot/get-page`, `riot/elementor-push`). The MCP wrapper exposes them to agents as MCP tools with the same names.

Each ability declares:

```php
wp_register_ability( 'riot/example', array(
    'label'               => 'Human-readable name',
    'description'         => 'What it does and when to use it',
    'category'            => 'riot-data',
    'input_schema'        => array( /* JSON Schema */ ),
    'output_schema'       => array( /* JSON Schema */ ),
    'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
    'meta'                => array( 'mcp' => array( 'public' => true ) ),
    'execute_callback'    => function ( $input ) { /* ... */ return $result; },
) );
```

The `meta => mcp => public` flag tells compatible MCP wrappers to expose this ability to connected agents.

---

## Permission Model

Three capability tiers govern the 38 abilities:

| Tier | WordPress capability required | Abilities |
|---|---|---|
| Read | `edit_posts` | site-info, list-pages, get-page, list-posts, get-menu, list-media, list-posts-by-type, search-all-posts, resolve-slug, get-post-meta, validate-elementor-data, elementor-widget-catalog |
| Write | `edit_pages` + `edit_others_pages` | update-page-slug, replace-in-page, update-post, update-post-meta, update-post-meta-bulk, clear-elementor-cache, snapshot-post, restore-post-snapshot, elementor-push |
| Admin | `manage_options` | read-debug-log, clear-cache, get-wp-config-state, filesystem-probe, cron-state, file-read |
| Publish | `publish_pages` | duplicate-post, create-page |
| Options admin | `manage_options` | update-option |
| Plugin activate | `activate_plugins` | list-mu-plugins |

An Administrator user satisfies all tiers. An Editor satisfies Read and Write but not Admin.

---

## Version Hashing and Optimistic Concurrency

Every read ability that returns mutable state also returns a `version_hash` — a SHA-1 digest of the post's `post_modified_gmt` plus any requested meta keys. Write abilities accept an `expected_version` parameter. If the hash computed at write time does not match the caller's expected value, the write is rejected with a `version_conflict` error and a `current_version_hash` in the response.

```
agent reads post  →  gets version_hash: "abc123"
                        (some external change happens)
agent writes post with expected_version: "abc123"
  →  current hash is now "def456"
  →  plugin returns version_conflict error with current_version_hash: "def456"
agent re-reads, reconciles, retries with "def456"
```

**Canonical Elementor hash (`elementor_version_hash`)**

Elementor state is spread across three meta keys: `_elementor_data`, `_elementor_css`, and `_elementor_edit_mode`. Any of these changing invalidates the effective rendered output. The `elementor_version_hash` field — present on all read and write responses that touch Elementor data — is always computed over exactly these three keys regardless of what else the caller requested. Use this hash (not `version_hash`) as `expected_version` on Elementor writes.

Implementation: `riot_version_hash_post( $post_id, $meta_keys )` → SHA-1 of `{ id, post_modified_gmt, meta: { key: value, ... } }`.

---

## Idempotency

Write abilities that create or duplicate content accept an optional `idempotency_key` string. The first call with a given key (scoped to the current WordPress user) executes and caches the result for 5 minutes. A replay within that window returns the cached result with `_idempotency_replay: true` added — no duplicate posts, no duplicate snapshots.

The TTL is filterable: `apply_filters( 'riot/idempotency_ttl_seconds', 300 )`.

Implementation: `riot_idem_wrap( $key, $fn )` — stores results as WordPress transients keyed by `riot_idem_{actor}_{md5(key)}`.

Abilities with idempotency support: `snapshot-post`, `update-post-meta-bulk`, `elementor-push`, `duplicate-post`, `create-page`.

---

## Snapshot CPT

Snapshots are stored as a private custom post type: `riot_snapshot`. Each snapshot post holds:

- **`post_content`** — JSON-encoded payload containing the source post's fields and meta at the time of capture.
- **`_riot_snapshot_source_post_id`** — the post being snapshotted.
- **`_riot_snapshot_label`** — human-readable note.
- **`_riot_snapshot_expires_at`** — datetime for TTL-based pruning.
- **`_riot_snapshot_version_hash`** — the version hash at capture time, so agents can detect drift between snapshot and current state.
- **`_riot_snapshot_meta_keys_captured`** — list of meta keys included.

**Pruning** runs daily via WP-Cron (`riot_snapshot_prune` event, registered on plugin activation). It deletes all `riot_snapshot` posts whose `_riot_snapshot_expires_at` is in the past, processing up to 200 per run. The default TTL is 7 days (cap 90).

Snapshot IDs are formatted as `snap_{post_id}` (e.g. `snap_1042`) so agents can pass them directly without a separate lookup step.

---

## Elementor Data Validator

`riot_validate_elementor_data( $data )` is a pure PHP function — no Elementor bootstrap required — that walks the element tree and checks for known authoring bugs. It returns:

```json
{
  "ok": true,
  "errors": [],
  "warnings": [],
  "stats": { "elements": 12, "widgets": 8, "containers": 4 }
}
```

**Error checks (block the write):**
- `double_quoted_html_attr` — HTML attributes inside widget `html` fields use double quotes instead of single quotes. This causes `json_decode()` failure in the MCP→API→PHP escaping chain.
- `literal_newline_in_html` — A literal `\n` or newline character inside a widget `html` field. Renders as a visible `n` character in the browser.
- `missing_element_id` — An element has no `id` field.
- `duplicate_element_id` — Two elements share the same `id`.
- `invalid_json` — The provided string is not valid JSON.

**Warning checks (pass through but advise):**
- `outer_container_missing_zero_padding` — Top-level container does not have padding zeroed. Elementor's default ~10px padding shows as white gaps between dark sections.
- `outer_container_has_flex` — Top-level container sets `flex_direction` or `align_items`. Causes blank page rendering in many Elementor configurations.
- `unknown_widget_type` — A widget type is not registered on this site. Will render as a placeholder.

The `riot/validate-elementor-data` ability exposes this function directly. `riot/elementor-push` runs it automatically before writing (pass `validate=false` to override).

---

## Composite Ability: elementor-push

`riot/elementor-push` replaces what was previously a 4-call sequence:

1. Write `_elementor_data`
2. Clear `_elementor_css`
3. Set `_elementor_edit_mode=builder`
4. Read back stored data to verify

With a single call that does all four atomically, plus optional pre-write validation and optional pre-write snapshot. The response includes the round-tripped `stored_data` (the tree as decoded from what was actually stored), a new `elementor_version_hash`, and a `snapshot_id` if `snapshot_before=true` was set.

---

## Error Envelope

All abilities return errors as `WP_Error` objects. The MCP wrapper surfaces these on the wire. The plugin uses a helper that adds a `recovery_hint` field to every error:

```php
riot_error( $code, $message, $hint, $extra )
```

Agents receive the hint as part of the error response, enabling self-directed recovery without human intervention. Example:

```json
{
  "code": "version_conflict",
  "message": "Post was modified since your last read.",
  "data": {
    "recovery_hint": "Re-read with riot/get-page or riot/get-post-meta, reconcile, and retry with the new version_hash.",
    "current_version_hash": "def456",
    "expected_version": "abc123"
  }
}
```

---

## File-Read Sandbox

`riot/file-read` restricts access to four roots under `wp-content/`:

- `wp-content/plugins`
- `wp-content/themes`
- `wp-content/mu-plugins`
- `wp-content/uploads`

Path validation runs through `riot_validate_safe_path()`, which rejects null bytes, absolute paths, `..` parent-traversal segments, and symlinks that resolve outside the allowed roots. `wp-config.php`, `wp-includes/`, and the filesystem root are explicitly excluded — the sandbox boundary is intentional and not configurable at runtime.

---

## MCP Server Instructions and Prompts

On connection, the MCP wrapper exposes server-level metadata to the agent:

- **Instructions** — a block of Elementor authoring rules (the six rules about single-quote attributes, newline stripping, zero padding, etc.) injected into the agent's context automatically.
- **Prompts** — three reusable prompt templates accessible via `prompts/list`: `build-elementor-page`, `push-elementor-page`, and `fix-blank-elementor-page`.

These are registered via WordPress filter hooks (`wordpress_mcp_server_instructions`, `wordpress_mcp_prompts`) against multiple plausible filter names so they work with both `WordPress/mcp-adapter` and `Automattic/wordpress-mcp`.
