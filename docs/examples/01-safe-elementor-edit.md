# Example 01 — Safe Elementor Edit

**Goal:** Modify an Elementor page's content with a full safety net: snapshot before, validate before write, verify after, restore if needed.

This is the recommended pattern for any Elementor write. It takes five calls but eliminates the risk of an unrecoverable blank page.

---

## The Sequence

```
1. riot/get-page          →  read current state + elementor_version_hash
2. riot/snapshot-post     →  capture recoverable backup
3. riot/validate-elementor-data  →  lint the new tree before touching the page
4. riot/elementor-push    →  write + cache clear + verify round-trip
5. riot/get-page          →  confirm live state (optional but recommended)
```

If step 4 or 5 shows a problem: `riot/restore-post-snapshot` → back to pre-edit state in one call.

---

## Step-by-Step

### 1. Read the current state

```json
{
  "ability": "riot/get-page",
  "input": {
    "id": 42,
    "meta_keys": ["_elementor_data", "_elementor_edit_mode", "_wp_page_template"],
    "exclude": ["content_rendered"]
  }
}
```

From the response, save:
- `elementor_version_hash` — pass this as `expected_version` in step 4.
- `meta._elementor_data` — your starting point for edits.

### 2. Snapshot before touching anything

```json
{
  "ability": "riot/snapshot-post",
  "input": {
    "post_id": 42,
    "label": "before-hero-section-edit",
    "ttl_days": 14,
    "idempotency_key": "snap-42-hero-20260525"
  }
}
```

Save the returned `snapshot_id` (e.g. `snap_1087`). You will need it if the restore path is required.

### 3. Build and validate your new tree

Construct your updated `_elementor_data` array. Then validate it before writing:

```json
{
  "ability": "riot/validate-elementor-data",
  "input": {
    "data": [ /* your updated element tree */ ]
  }
}
```

A passing response looks like:

```json
{
  "ok": true,
  "errors": [],
  "warnings": [],
  "stats": { "elements": 14, "widgets": 9, "containers": 4 }
}
```

If `ok` is `false`, fix the listed errors before proceeding. Common fixes:

- `double_quoted_html_attr` → change `class="foo"` to `class='foo'` in all widget `html` fields.
- `literal_newline_in_html` → collapse HTML to a single line.
- `outer_container_missing_zero_padding` → add `{"padding": {"unit":"px","top":"0","right":"0","bottom":"0","left":"0","isLinked":true}}` to all top-level containers.

Warnings (zero-padding, flex on outer containers) should also be fixed — they predict rendering problems even though they do not block the write.

### 4. Push the new tree

```json
{
  "ability": "riot/elementor-push",
  "input": {
    "post_id": 42,
    "data": [ /* your validated element tree */ ],
    "expected_version": "abc123def456",
    "validate": true,
    "snapshot_before": false,
    "return_state": true,
    "idempotency_key": "push-42-hero-20260525"
  }
}
```

Notes:
- `expected_version` is the `elementor_version_hash` from step 1. If someone else edited the page between your read and write, this call returns `version_conflict` rather than silently overwriting their work.
- `validate: true` (the default) re-runs the linter server-side. Belt and braces.
- `return_state: true` returns `stored_data` — the tree as decoded from what was actually stored. Verify it matches what you sent.
- `snapshot_before: false` because we already snapshotted in step 2.

A successful response includes:

```json
{
  "executed": true,
  "post_id": 42,
  "elementor_edit_mode": "builder",
  "elementor_css_cleared": true,
  "elementor_version_hash": "newHash789",
  "stored_data": [ /* round-tripped tree */ ]
}
```

### 5. Verify the live page (optional but recommended)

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

Confirm `meta._elementor_edit_mode` is `"builder"` and `meta._elementor_data` matches your intended tree.

---

## Restore Path

If the page looks wrong after writing — blank, broken layout, missing sections — restore immediately:

```json
{
  "ability": "riot/restore-post-snapshot",
  "input": {
    "snapshot_id": "snap_1087",
    "dry_run": true
  }
}
```

Review `would_restore_fields` and `would_restore_meta`, then execute:

```json
{
  "ability": "riot/restore-post-snapshot",
  "input": {
    "snapshot_id": "snap_1087",
    "dry_run": false
  }
}
```

The restore clears Elementor cache and re-asserts `_elementor_edit_mode=builder` automatically. The page returns to exactly its pre-edit state.

---

## Why `elementor-push` Instead of Direct Meta Writes

Writing `_elementor_data` directly via `update-post-meta` works, but you must manually also clear `_elementor_css` and set `_elementor_edit_mode=builder` in separate calls, and there is no built-in validation or round-trip verification. `elementor-push` does all of this atomically. Use direct meta writes only when you need fine-grained control (e.g. writing only `_elementor_css` to clear cache without touching data).

---

## Elementor Authoring Rules (Summary)

These rules apply to every element tree you write. Violating any of the first two causes a blank page with no visible error.

1. HTML attributes in widget `html` fields must use single quotes: `class='foo'` not `class="foo"`.
2. No literal newlines inside widget `html` strings. Collapse to a single line.
3. Top-level containers must have padding zeroed: `{"unit":"px","top":"0","right":"0","bottom":"0","left":"0","isLinked":true}`.
4. Top-level containers must not include `flex_direction` or `align_items`.
5. After every `_elementor_data` write: clear `_elementor_css` and set `_elementor_edit_mode=builder`. `elementor-push` does this automatically.
6. Always verify with `riot/get-post-meta` or `elementor-push`'s `return_state` before declaring success.
