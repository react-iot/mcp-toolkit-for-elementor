# Quickstart — MCP Toolkit for Elementor

Get an AI agent reading and editing your Elementor pages in under ten minutes.

---

## Prerequisites

| Requirement | Minimum version | Notes |
|---|---|---|
| WordPress | 6.9 | Ships the Abilities API in core |
| Elementor | Any current release | Free or Pro |
| MCP wrapper | — | See step 2 |
| PHP | 7.4 | 8.x recommended |

---

## Step 1 — Install the plugin

**Option A — Upload zip**

1. Download `mcp-toolkit-for-elementor-v1.9.13.zip` from the [GitHub releases page](https://github.com/reactiot/mcp-toolkit-for-elementor/releases).
2. In your WordPress admin go to **Plugins → Add New → Upload Plugin**.
3. Upload the zip and click **Activate Plugin**.

**Option B — Manual FTP**

Unzip and upload the `mcp-toolkit-for-elementor/` folder to `wp-content/plugins/`, then activate from the Plugins screen.

After activation the plugin registers 38 abilities under the `riot/` namespace. No settings page — everything is configured through your MCP client.

---

## Step 2 — Install an MCP wrapper

The plugin exposes abilities via WordPress's Abilities API. You need an MCP wrapper that bridges that API to the Model Context Protocol. Two options:

**WordPress/mcp-adapter (recommended)**
The official WordPress MCP adapter. Install from [github.com/WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter). Follow its README — it registers an MCP endpoint at `https://yoursite.com/wp-json/mcp/v1/`.

**Automattic/wordpress-mcp (deprecated)**
Still functional but being phased out. Use `WordPress/mcp-adapter` for new installs.

Neither wrapper is on WP.org, so install via zip upload or Composer.

---

## Step 3 — Create an Application Password

The MCP client authenticates with HTTP Basic using a WordPress Application Password. Application Passwords are built into WordPress core (no extra plugin needed).

1. In WordPress admin go to **Users → Profile** (or **Users → All Users → Edit** for the target user).
2. Scroll to **Application Passwords**.
3. Enter a name like `Claude MCP` and click **Add New Application Password**.
4. Copy the generated password immediately — WordPress won't show it again.

**Which user?** The capabilities of the MCP session match the capabilities of this user:

- Read-only abilities (`riot/site-info`, `riot/list-pages`, etc.) require `edit_posts`.
- Write abilities (`riot/update-post-meta`, `riot/replace-in-page`, etc.) require `edit_pages` + `edit_others_pages`.
- Diagnostic abilities (`riot/read-debug-log`, `riot/get-wp-config-state`, etc.) require `manage_options`.

For a full-capability session, use an **Administrator** user.

---

## Step 4 — Configure your MCP client

### Claude Desktop

Edit `~/Library/Application Support/Claude/claude_desktop_config.json` (macOS) or `%APPDATA%\Claude\claude_desktop_config.json` (Windows):

```json
{
  "mcpServers": {
    "my-wordpress-site": {
      "command": "npx",
      "args": [
        "-y",
        "@wordpress/mcp-adapter",
        "--site-url", "https://yoursite.com",
        "--username", "your-wp-username",
        "--app-password", "xxxx xxxx xxxx xxxx xxxx xxxx"
      ]
    }
  }
}
```

Replace `https://yoursite.com`, `your-wp-username`, and the app password with your values. The password should include the spaces WordPress inserts — they are part of the credential.

Restart Claude Desktop after saving.

### Claude Code / Cursor

Add the server to your project's `.mcp.json` or your global MCP config using the same parameters. Refer to your client's MCP documentation for the exact format.

---

## Step 5 — Run your first ability

Open a new Claude Desktop conversation. The MCP server connects automatically on startup. Try:

> "Use riot/site-info to tell me about this WordPress site."

You should see a response like:

```json
{
  "name": "My Site",
  "tagline": "Just another WordPress site",
  "url": "https://yoursite.com",
  "admin_url": "https://yoursite.com/wp-admin/",
  "theme": "Hello Elementor 2.1.4",
  "wp_version": "6.9"
}
```

If that works, try listing your pages:

> "List all pages on the site using riot/list-pages."

Then fetch the content of one:

> "Get the full content of page ID 42 using riot/get-page. Include _elementor_data in meta_keys."

---

## Step 6 — Make your first safe edit

Before any write, snapshot the post so you have a rollback point:

```
riot/snapshot-post  →  post_id: 42, label: "before-quickstart-test"
```

Then make a small change — rename the page slug:

```
riot/update-page-slug  →  id: 42, slug: "new-slug"
```

Verify it:

```
riot/get-page  →  id: 42
```

If anything looks wrong, restore:

```
riot/restore-post-snapshot  →  snapshot_id: "snap_<id from step above>"
```

---

## Troubleshooting

**"API Error" or 401 Unauthorized**
Check that the Application Password was copied with spaces intact and that the username is the WordPress login name (not email).

**Abilities not appearing in Claude**
Restart Claude Desktop — MCP servers connect at startup. Also confirm the wrapper plugin is active on the WordPress site.

**`riot/read-debug-log` returns `debug_log_disabled`**
Add these lines to `wp-config.php`:
```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
```

**Page renders blank after Elementor edit**
This is almost always one of three causes:
1. Double-quoted HTML attributes in widget `html` fields — use single quotes.
2. Literal newlines inside HTML strings — strip them.
3. Missing `_elementor_edit_mode=builder` — call `riot/clear-elementor-cache` with `ensure_edit_mode=true`.

See [docs/security.md](security.md) for the full safety model and [docs/abilities.md](abilities.md) for complete ability reference.
