# Example 03 — Bulk Snapshot Before a Site-Wide Operation

**Goal:** Snapshot every page on the site before a bulk operation (find-and-replace across all pages, global template change, plugin upgrade). Gives you per-page rollback points without SSH or database access.

---

## When to Use This

- Before a domain migration (`search-all-posts` + `replace-in-page` across 50 pages).
- Before changing a global Elementor template or kit setting.
- Before any operation where multiple pages will be touched and you want per-page recovery.

---

## The Sequence

```
1. riot/list-pages           →  get all page IDs
2. riot/snapshot-post        →  snapshot each page (loop)
3. ... perform bulk operation ...
4. riot/restore-post-snapshot →  restore any pages that broke (if needed)
```

---

## Step-by-Step

### 1. Get all page IDs

```json
{
  "ability": "riot/list-pages",
  "input": { "per_page": 200 }
}
```

If you also want to snapshot posts or Elementor library templates, supplement with:

```json
{
  "ability": "riot/list-posts-by-type",
  "input": {
    "post_type": "elementor_library",
    "per_page": 200
  }
}
```

Collect the `id` values from both responses into a single list.

### 2. Snapshot each page

For each page ID, call `snapshot-post` with a consistent label and a long enough TTL to cover your operation plus recovery window. Use `idempotency_key` per page so retries are safe.

```json
{
  "ability": "riot/snapshot-post",
  "input": {
    "post_id": 42,
    "label": "pre-domain-migration-2026-05-25",
    "ttl_days": 30,
    "include_meta_keys": [
      "_elementor_data",
      "_elementor_edit_mode",
      "_elementor_css",
      "_wp_page_template"
    ],
    "idempotency_key": "bulk-snap-42-domain-migration-20260525"
  }
}
```

Record each returned `snapshot_id` alongside its `post_id`. Keep this mapping — you will need it for the restore path.

Example mapping to maintain:

```
post_id  snapshot_id   title
42       snap_1087     Home
56       snap_1088     About
71       snap_1089     Services
...
```

**TTL guidance:** Set `ttl_days` to at least `operation_window + 7`. For a domain migration you expect to verify over a week, use `ttl_days: 14` minimum. Cap is 90.

**Targeting Elementor meta only:** Passing `include_meta_keys` restricts the snapshot to those keys, making it smaller and faster. Omit `include_meta_keys` entirely to capture all meta (full backup, larger payload).

### 3. Perform the bulk operation

With snapshots in place, proceed with your bulk operation. For a domain migration:

```json
{
  "ability": "riot/replace-in-page",
  "input": {
    "id": 42,
    "search": "https://old-domain.com",
    "replace": "https://new-domain.com",
    "dry_run": false
  }
}
```

Repeat per page. After each replace, check the returned `counts` to confirm the expected number of matches were replaced.

After all pages are updated, clear the site-wide Elementor cache:

```json
{
  "ability": "riot/clear-cache",
  "input": { "layers": ["elementor", "object", "transients"] }
}
```

### 4. Verify and restore where needed

Spot-check several pages by reading them back:

```json
{
  "ability": "riot/get-page",
  "input": {
    "id": 42,
    "meta_keys": ["_elementor_data"],
    "exclude": ["content_rendered"]
  }
}
```

Confirm the old domain no longer appears in `meta._elementor_data`.

If a page looks broken or the replace went wrong:

```json
{
  "ability": "riot/restore-post-snapshot",
  "input": {
    "snapshot_id": "snap_1087",
    "dry_run": true
  }
}
```

Review `would_restore_meta`, then execute without `dry_run`.

---

## Scaling Considerations

For sites with many pages the snapshot loop is sequential — one call per page. On a 100-page site this takes roughly 100 round trips. Each snapshot is stored as a `riot_snapshot` CPT post in the database. At typical Elementor page sizes (50–200KB of JSON), 100 snapshots add roughly 5–20MB to the database. This is normal and the daily cron prune will clean them up after `ttl_days`.

If the operation window is tight, restrict snapshots to Elementor meta only (`include_meta_keys` as shown above) to reduce payload size and write time.

---

## Snapshot Inventory

To list existing snapshots for a post (there is no dedicated list ability — query via post meta):

```json
{
  "ability": "riot/search-all-posts",
  "input": {
    "search": "pre-domain-migration-2026-05-25",
    "post_types": "riot_snapshot"
  }
}
```

This returns snapshot posts whose title contains your label string. Use the returned IDs to confirm your snapshot mapping is complete before starting the bulk operation.
