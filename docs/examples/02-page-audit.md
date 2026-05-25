# Example 02 — Page Audit

**Goal:** Survey the site's pages and Elementor content to identify broken patterns — stale URLs, missing edit mode flags, double-quoted attributes, pages not in Elementor builder mode.

This is a read-only workflow. No writes occur.

---

## The Sequence

```
1. riot/list-pages              →  inventory all published pages
2. riot/search-all-posts        →  find pages containing a specific string
3. riot/get-page (per page)     →  inspect Elementor state on suspect pages
4. riot/get-post-meta (per page)→  check _elementor_edit_mode and _wp_page_template
```

---

## Step-by-Step

### 1. Get the full page inventory

```json
{
  "ability": "riot/list-pages",
  "input": { "per_page": 200 }
}
```

This returns all published pages with `id`, `title`, `slug`, `link`, and `parent`. Build a mental map of the site structure. Note any pages with suspicious slugs (auto-generated numeric slugs, duplicate-sounding titles, orphaned parents).

### 2. Search for a known problem string

If you know what you are looking for — a stale domain name, an old class name, a hardcoded URL — search across all content at once:

```json
{
  "ability": "riot/search-all-posts",
  "input": {
    "search": "old-domain.com",
    "post_types": "page,post,elementor_library",
    "ignore_case": true
  }
}
```

The response lists every matching post and which fields matched (`post_content`, `_elementor_data`, `_menu_item_url`). This tells you exactly where a find-and-replace is needed before you run it.

### 3. Inspect Elementor state on suspect pages

For each page you want to examine:

```json
{
  "ability": "riot/get-page",
  "input": {
    "id": 42,
    "meta_keys": [
      "_elementor_data",
      "_elementor_edit_mode",
      "_wp_page_template",
      "_elementor_css"
    ],
    "exclude": ["content_rendered"]
  }
}
```

Key things to check in the response:

**`meta._elementor_edit_mode`**
Should be `"builder"` for any Elementor-built page. If it is empty or missing, WordPress serves `post_content` instead of Elementor's data — the page looks like a blank or unstyled page even though the Elementor data is intact.

**`meta._elementor_css`**
Should be empty or absent. A non-empty value means Elementor's CSS cache is stale and has not been regenerated. Run `riot/clear-elementor-cache` with `scope=post` to fix.

**`meta._wp_page_template`**
Common values:
- `"default"` — standard theme template with header and footer.
- `"elementor_canvas"` — Elementor full-screen (no header/footer). Correct for landing pages.
- `"elementor_header_footer"` — Elementor header and footer, no theme chrome.
- Empty — falls back to theme default.

**`meta._elementor_data`**
The decoded element tree. Scan for:
- Containers at the root level that have `flex_direction` or `align_items` set — these cause blank page rendering.
- Widget `html` fields containing double-quoted attributes.

### 4. Bulk check edit mode across all pages

To check `_elementor_edit_mode` across many pages without reading full content, use `get-post-meta` directly:

```json
{
  "ability": "riot/get-post-meta",
  "input": {
    "post_id": 42,
    "meta_keys": ["_elementor_edit_mode", "_wp_page_template", "_elementor_css"]
  }
}
```

Repeat for each page ID from step 1. Pages where `_elementor_edit_mode` is not `"builder"` are candidates for `riot/clear-elementor-cache` with `ensure_edit_mode: true`.

---

## Common Findings and Fixes

**Finding: `_elementor_edit_mode` is empty on several pages**

These pages may be rendering blank or falling back to `post_content`. Fix in bulk with:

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

Or fix all pages at once with a site-wide cache clear followed by individual `_elementor_edit_mode` writes via `update-post-meta`.

**Finding: `search-all-posts` returns pages with old domain in `_elementor_data`**

Run `replace-in-page` per affected page with `dry_run: true` first:

```json
{
  "ability": "riot/replace-in-page",
  "input": {
    "id": 42,
    "search": "old-domain.com",
    "replace": "new-domain.com",
    "dry_run": true
  }
}
```

Verify `total_matches` and `counts`, then run without `dry_run`. Always snapshot first.

**Finding: Elementor library templates (`elementor_library`) contain stale content**

Search within `elementor_library` post type specifically:

```json
{
  "ability": "riot/search-all-posts",
  "input": {
    "search": "Copyright 2024",
    "post_types": "elementor_library"
  }
}
```

Then inspect and update the matching templates.

---

## Reading the Widget Catalog for Audit Context

If you find widget types in `_elementor_data` that you don't recognise, check whether they are registered:

```json
{
  "ability": "riot/elementor-widget-catalog",
  "input": { "include_settings_schema": false }
}
```

Compare `widgetType` values in the page's element tree against the catalog's `name` field. Unregistered types render as Elementor placeholder boxes and indicate a missing plugin or a renamed widget.
