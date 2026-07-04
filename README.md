# MCP Toolkit for Elementor

> Give AI agents (Claude, Cursor, Claude Code) safe, structured access to your Elementor-powered WordPress site — no SSH required.

MCP Toolkit for Elementor is a WordPress plugin that registers **38 abilities** under the `riot/` namespace via the WordPress Abilities API (built into WP 6.9+). An MCP server wrapper such as [WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter) exposes those abilities as MCP tools to any MCP-aware AI client.

Agents can then read pages, validate and push Elementor data, insert widgets by anchor, snapshot posts before risky writes, restore from snapshots, upload media, install and update plugins, render-probe a page after a write, and diagnose the site without SSH — all through structured tool calls with built-in safety guards.

---

## Who it is for

- **Developers** building AI-assisted content workflows on WordPress + Elementor
- **Agencies** managing multiple Elementor sites who want to delegate routine edits to an AI agent
- **Solo builders** who use Claude Desktop or Cursor to edit their own site and want the agent to have reliable, safe write access

---

## Prerequisites

| Requirement | Version |
|---|---|
| WordPress | 6.9 or later (ships the Abilities API in core) |
| Elementor | Any recent version (free or Pro) |
| PHP | 7.4 or later |
| MCP wrapper | [WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter) (recommended) |

> **Note on the MCP wrapper.** This plugin registers abilities; it does not run an MCP server itself. You need a separate wrapper plugin that implements the MCP transport layer. `WordPress/mcp-adapter` is the current recommended option. `Automattic/wordpress-mcp` also works but is being deprecated. Neither is on the WP.org directory, so install them manually.

---

## Installation

### From the zip (manual)

1. Download `mcp-toolkit-for-elementor-v1.9.13.zip` from the [Releases](../../releases) page.
2. In WP Admin → Plugins → Add New → Upload Plugin, upload the zip.
3. Activate **MCP Toolkit for Elementor**.
4. Install and activate your chosen MCP wrapper plugin.

### From WP.org (once listed)

Search for "MCP Toolkit for Elementor" in WP Admin → Plugins → Add New.

---

## Quickstart — connecting Claude Desktop in 5 minutes

1. **Create an Application Password** in WP Admin → Users → Profile → Application Passwords. Name it "Claude" and copy the password.
2. **Edit `claude_desktop_config.json`** (find it via Claude Desktop → Settings → Developer):

```json
{
  "mcpServers": {
    "my-wordpress-site": {
      "command": "npx",
      "args": ["-y", "@wordpress/mcp-adapter@latest"],
      "env": {
        "WORDPRESS_SITE_URL": "https://your-site.com",
        "WORDPRESS_USERNAME": "your-admin-username",
        "WORDPRESS_APP_PASSWORD": "xxxx xxxx xxxx xxxx xxxx xxxx"
      }
    }
  }
}
```

3. **Restart Claude Desktop.** You should see the `riot/*` tools available.
4. **Test:** Ask Claude: *"Call riot/site-info and tell me what it returns."*

See [docs/quickstart.md](docs/quickstart.md) for the full walkthrough including Cursor and Claude Code setup.

---

## Abilities

### Reads (9)

| Ability | What it does |
|---|---|
| `riot/site-info` | Returns site name, tagline, URLs, active theme, WP version |
| `riot/list-pages` | Lists published pages with id, title, slug, link, parent |
| `riot/get-page` | Full page detail — raw content, rendered HTML, featured image, template, meta |
| `riot/list-posts` | Lists published posts |
| `riot/get-menu` | Returns navigation menu items by location |
| `riot/list-media` | Lists media library items |
| `riot/list-posts-by-type` | Lists posts of any registered post type |
| `riot/search-all-posts` | Searches post_content, _elementor_data, and menu URLs |
| `riot/resolve-slug` | Maps a URL slug or path to a post ID |

### Writes (3)

| Ability | What it does |
|---|---|
| `riot/update-page-slug` | Renames a page's URL slug |
| `riot/replace-in-page` | Case-sensitive find/replace across post fields + Elementor data |
| `riot/update-post` | Updates post fields (title, content, status, parent, etc.) |

### Meta (3)

| Ability | What it does |
|---|---|
| `riot/get-post-meta` | Reads one or many meta values (JSON auto-parsed) |
| `riot/update-post-meta` | Sets or deletes a single meta value |
| `riot/update-post-meta-bulk` | Sets or deletes multiple meta values in one call |

### Elementor cache (1)

| Ability | What it does |
|---|---|
| `riot/clear-elementor-cache` | Clears Elementor CSS cache per-post or site-wide |

### SSH-replacement diagnostics (8)

| Ability | What it does |
|---|---|
| `riot/read-debug-log` | Reads wp-content/debug.log with filters and timestamp range |
| `riot/clear-cache` | Clears object cache, transients, opcache, Elementor, theme, rewrite rules |
| `riot/get-wp-config-state` | Returns safe WP/PHP config constants (no credentials) |
| `riot/filesystem-probe` | Checks writability and free space of WP paths |
| `riot/cron-state` | Lists and optionally runs WP-Cron events |
| `riot/file-read` | Reads files under wp-content (plugins/themes/mu-plugins/uploads) |
| `riot/list-mu-plugins` | Lists must-use plugins and drop-ins |
| `riot/render-probe` | Fetches a page over HTTP loopback and reports render status, critical-error detection, and any fatal excerpt — close the loop after a write |

### Safety + composite (5)

| Ability | What it does |
|---|---|
| `riot/snapshot-post` | Captures a post + meta into a recoverable snapshot |
| `riot/restore-post-snapshot` | Restores a post from a snapshot |
| `riot/elementor-push` | Single-call: write + validate + cache clear + edit-mode + read-back |
| `riot/elementor-insert-widget` | Inserts or replaces a widget by anchor id (5 positions), validated before write |
| `riot/validate-elementor-data` | Pre-write linter for _elementor_data trees |

### Plugin management (4)

| Ability | What it does |
|---|---|
| `riot/list-installed-plugins` | Lists installed (non-MU) plugins with version, active state, and update-available flag |
| `riot/install-plugin` | Installs a plugin from a zip URL or base64 blob; `overwrite=true` re-installs |
| `riot/update-plugin` | Updates an installed plugin from wp.org, a zip URL, or a base64 blob |
| `riot/delete-plugin` | Uninstalls a plugin (auto-deactivates first; requires `confirm=true`) |

### Discovery + creation (5)

| Ability | What it does |
|---|---|
| `riot/elementor-widget-catalog` | Dumps the Elementor widget registry with titles, categories, icons |
| `riot/duplicate-post` | Clones any post type including all meta |
| `riot/upload-media` | Uploads media from a URL or base64 blob; optionally sets alt/caption and featured image |
| `riot/update-option` | Updates whitelisted site options (name, tagline, homepage settings) |
| `riot/create-page` | Creates a new WordPress page |

---

## Documentation

- [docs/quickstart.md](docs/quickstart.md) — Connect Claude Desktop in 5 minutes
- [docs/abilities.md](docs/abilities.md) — All 38 abilities with schemas and examples
- [docs/architecture.md](docs/architecture.md) — How the plugin works internally
- [docs/security.md](docs/security.md) — Safety model and permission boundaries
- [docs/examples/](docs/examples/) — Real workflow recipes

---

## Security

Write abilities require the `edit_pages` + `edit_others_pages` WordPress capabilities. Diagnostic abilities require `manage_options`. Media upload requires `upload_files`. Plugin-management abilities require the matching core capabilities — `install_plugins` (list/install), `update_plugins` (update), and `delete_plugins` (delete) — and installing, updating, or deleting this plugin over itself is refused unless explicitly opted in. The Application Password you create scopes all access to the capabilities of that user account. See [docs/security.md](docs/security.md) for the full safety model.

To report a vulnerability, see [SECURITY.md](SECURITY.md).

---

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

---

## License

GPL v2 or later. See [LICENSE](LICENSE).

---

## Links

- [React IoT](https://www.reactiot.com.au)
- [WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter)
- [WordPress Abilities API](https://developer.wordpress.org/apis/abilities/)
