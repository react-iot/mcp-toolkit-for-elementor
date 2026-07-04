# CLAUDE.md — context for AI assistants working in this repo

This file is loaded automatically by Claude Code (and other Claude-based tools) when working in this repository. It documents conventions, pitfalls, and hard-won wisdom from the build so you don't repeat known mistakes.

## What this plugin is

`mcp-toolkit-for-elementor.php` is a single-file WordPress plugin that registers 38 abilities under the `riot/` namespace via the WordPress Abilities API. An MCP server wrapper (e.g. `WordPress/mcp-adapter`) exposes those abilities as MCP tools to clients like Claude Desktop, Cursor, and Claude Code.

The plugin is structured into seven logical groups:
1. **Read abilities**: `site-info`, `list-pages`, `get-page`, `list-posts`, `get-menu`, `list-media`, `list-posts-by-type`, `search-all-posts`, `resolve-slug`.
2. **Write abilities**: `update-page-slug`, `replace-in-page`, `update-post`.
3. **Meta abilities**: `get-post-meta`, `update-post-meta`, `update-post-meta-bulk`.
4. **Elementor cache**: `clear-elementor-cache`.
5. **SSH-replacement diagnostics**: `read-debug-log`, `clear-cache`, `get-wp-config-state`, `filesystem-probe`, `cron-state`, `file-read`, `list-mu-plugins`.
6. **Safety + composite**: `snapshot-post`, `restore-post-snapshot`, `elementor-push`, `validate-elementor-data`.
7. **Discovery + content creation**: `elementor-widget-catalog`, `duplicate-post`, `update-option`, `create-page`.

Each ability registration follows the same pattern: `wp_register_ability('riot/<name>', array(label, description, category, input_schema, output_schema, permission_callback, meta, execute_callback))`. The category is always `riot-data`; the meta always includes `mcp.public => true`.

## Hard-won lessons from real build sessions

These are stable rules. Don't violate them when generating Elementor JSON or writing new abilities.

**Elementor JSON authoring rules:**
1. All HTML attributes inside widget `html` settings MUST use single quotes (`class='foo'` not `class="foo"`). Double-quoted attributes survive PHP JSON encoding but fail at decode time through the MCP→API→PHP escaping chain. The page renders blank with no visible error.
2. Strip all newlines from HTML strings before encoding. A literal `\n` passed inline gets stored as `backslash-n` and renders as a visible 'n' character.
3. Top-level Elementor containers must have padding zeroed out: `{"padding": {"unit":"px","top":"0","right":"0","bottom":"0","left":"0","isLinked":true}}`. Without this, Elementor's default ~10px padding shows as white gaps between dark sections.
4. Top-level containers must have ONLY `{"content_width":"full"}` plus the padding block. No `flex_direction` or `align_items` on the outer container — that causes blank-page rendering.
5. After every `_elementor_data` write, also: write `_elementor_css=""` to clear the CSS cache, and write `_elementor_edit_mode="builder"` to ensure Elementor renders from meta not `post_content`. Or use `riot/elementor-push` which handles all three plus a read-back in one call.

The `riot/validate-elementor-data` ability enforces rules 1–4. The `riot/elementor-push` composite handles rule 5. Both are documented in `docs/abilities.md`.

**Plugin coding conventions:**

- All shared helpers are top-level functions prefixed `riot_*` (e.g. `riot_error`, `riot_version_hash_post`, `riot_validate_safe_path`). They're defined at the top of the file, before `add_action('wp_abilities_api_init', ...)`.
- Errors use `riot_error( code, message, recovery_hint, extra_details )` — always include a `recovery_hint` telling the agent what to try next. This is surfaced in the MCP error envelope as `error.data.recovery_hint`.
- Writes that mutate Elementor data must call `riot_clear_elementor_for_post( $post_id )` (deletes `_elementor_css` and calls Elementor's `files_manager->clear_cache()`).
- Writes that touch posts return `version_hash` so chained writes can stay coherent without intervening reads. Use `riot_version_hash_post( $post_id, $meta_keys )` for the general case and `riot_elementor_version_hash( $post_id )` for the canonical 3-key Elementor hash.
- Optimistic concurrency: writes accept `expected_version` — call `riot_expected_version_check( $post_id, $expected, $meta_keys )` at the start of the execute callback; return its `WP_Error` if non-null.
- Idempotency: writes that should be replay-safe wrap their body in `riot_idem_wrap( $key, function () { ... } )`. The wrapper caches the result for 5 minutes (filterable via `riot/idempotency_ttl_seconds`).

**File safety:**

- `riot/file-read` is the only file-system reader. It validates paths through `riot_validate_safe_path()`, which rejects null bytes, parent-directory traversal, absolute paths, and symlink escape. Allowed roots: `wp-content/plugins`, `themes`, `mu-plugins`, `uploads`. Do NOT add `wp-config.php` or `wp-includes` to the allowed list — that's a security boundary, not an oversight.

## Things that will trip you up

**The version_hash coupling problem (fixed in v1.8.0-rc1).** Earlier versions exposed `version_hash` computed over whatever meta keys the caller requested. That meant hashes from `get-page` didn't match hashes from `elementor-push`. Fix: the canonical `elementor_version_hash` is always computed over `[_elementor_data, _elementor_css, _elementor_edit_mode]` regardless of input — use that as `expected_version` on Elementor writes.

**Opcache extension detection.** `extension_loaded('opcache')` returns `false` even when opcache is active because opcache is a Zend extension, not a regular PHP extension. Use `function_exists('opcache_get_status')` instead. This is fixed in v1.8.0-rc1+.

**Multiple MCP wrapper plugins.** The plugin registers its server instructions and prompts via three filter names: `wordpress_mcp_*`, `wp_mcp_*`, and `mcp_*`. Different wrappers consume different names. If you add new server-level fields, hook all three.

**Snapshots are real database rows.** `riot/snapshot-post` creates a `riot_snapshot` CPT entry. These accumulate. The TTL prune cron (`riot_snapshot_prune`) only runs daily and only if WP-Cron is firing. On sites where `DISABLE_WP_CRON=true`, you must trigger cron externally. Document this in user-facing copy.

**The Elementor v3 → v4 transition.** Container syntax differs significantly between Elementor 3.x (section/column hierarchy) and 4.x (flexbox containers). The validator's outer-container rules assume v4 containers. Generated widget JSON from v4-targeted code may not work on v3 installations.

**Always-deactivate-the-old-version when renaming.** v1.9 changed the slug from `blynd-content-abilities` to `mcp-toolkit-for-elementor`. They install as separate plugins. If both are active, you get both ability sets side by side (31 `blynd/*` + 38 `riot/*`) which works but is confusing. The v1.9 activation hook only clears the old cron schedule; it can't deactivate the old plugin.

## Project structure

```
.
├── mcp-toolkit-for-elementor.php   # The whole plugin in one file (~2,640 lines)
├── readme.txt                       # WP.org submission format
├── README.md                        # GitHub landing page
├── LICENSE                          # GPL v2
├── CHANGELOG.md                     # Version history
├── SECURITY.md                      # Vulnerability reporting
├── CONTRIBUTING.md                  # PR/issue guide
├── CLAUDE.md                        # ← this file
├── docs/
│   ├── quickstart.md                # Connect-Claude-in-5-minutes walkthrough
│   ├── abilities.md                 # All 38 abilities documented
│   ├── architecture.md              # How everything fits together
│   ├── security.md                  # Threat model + hardening
│   └── examples/                    # Real workflow recipes
└── .github/
    ├── ISSUE_TEMPLATE/
    │   ├── bug_report.md
    │   └── feature_request.md
    └── PULL_REQUEST_TEMPLATE.md
```

## When changing abilities

1. Update the ability's registration in `mcp-toolkit-for-elementor.php`.
2. Update its entry in `docs/abilities.md`.
3. Add a `## [Unreleased]` entry to `CHANGELOG.md`.
4. If the change is breaking, update the version-bump path (1.x.y → 2.0.0).
5. Run `phpcs --standard=WordPress` locally before committing.

## When adding a new ability

1. Pick a name under `riot/` that's verb-noun (`riot/snapshot-post`, not `riot/post-snapshotter`).
2. Follow the registration pattern of an existing similar ability.
3. Always include `permission_callback` — never expose an ability without a capability check.
4. Include `recovery_hint` in any `WP_Error` you return.
5. Add the ability to `docs/abilities.md` with description, input/output schema, example call, common pitfalls.
6. If it mutates state, decide whether it deserves `expected_version` and `idempotency_key` parameters. Most do.
