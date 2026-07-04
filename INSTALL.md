# Installing MCP Toolkit for Elementor + Connecting Claude Desktop

This guide takes you from a fresh WordPress site to Claude Desktop reading and editing your Elementor pages. Plan on about ten minutes.

## What you're installing

The toolkit registers 38 `riot/*` abilities (read pages, push validated Elementor layouts, snapshot/restore, diagnose without SSH) through WordPress's core Abilities API. It does **not** run an MCP server itself — you also install a small wrapper plugin that exposes those abilities over the Model Context Protocol, then point Claude Desktop at it.

So there are three moving parts: the toolkit plugin, an MCP wrapper plugin, and an Application Password for authentication.

## Prerequisites

| Requirement | Minimum | Notes |
|---|---|---|
| WordPress | 6.9 | Ships the Abilities API in core — earlier versions won't work |
| Elementor | Any current release | Free or Pro |
| PHP | 7.4 | 8.x recommended |
| Node.js | 18+ | Only on your local machine, for the Claude Desktop connection |

## Part 1 — Install in WordPress

### Step 1: Install the toolkit plugin

Upload the zip:

1. Download `mcp-toolkit-for-elementor-v1.9.13.zip` (or later) from the [GitHub releases page](https://github.com/reactiot/mcp-toolkit-for-elementor/releases).
2. In WP Admin go to **Plugins → Add New → Upload Plugin**.
3. Choose the zip, click **Install Now**, then **Activate Plugin**.

There's no settings page — on activation it registers the 38 `riot/` abilities and is ready. (FTP alternative: unzip and drop the `mcp-toolkit-for-elementor/` folder into `wp-content/plugins/`, then activate from the Plugins screen.)

### Step 2: Install an MCP wrapper plugin

The toolkit exposes abilities; the wrapper turns them into an MCP endpoint. Use **[WordPress/mcp-adapter](https://github.com/WordPress/mcp-adapter)** (recommended). `Automattic/wordpress-mcp` also works but is being deprecated — use the adapter for new installs.

Neither wrapper is on the WordPress.org directory, so install it manually: download its zip from GitHub and upload it the same way as Step 1 (**Plugins → Add New → Upload Plugin**), then activate. The adapter registers an MCP endpoint at `https://yoursite.com/wp-json/mcp/v1/`.

### Step 3: Create an Application Password

The MCP connection authenticates as a WordPress user via an Application Password (built into core — no extra plugin).

1. In WP Admin go to **Users → Profile** (or edit the target user under **Users → All Users**).
2. Scroll to **Application Passwords**.
3. Enter a name like `Claude MCP` and click **Add New Application Password**.
4. **Copy the password immediately** — WordPress shows it only once. It looks like `xxxx xxxx xxxx xxxx xxxx xxxx`; keep the spaces, they're part of the credential.

**Which user to use?** The MCP session inherits that user's capabilities:

- Read abilities (`riot/site-info`, `riot/list-pages`…) need `edit_posts`
- Write abilities (`riot/update-post-meta`, `riot/replace-in-page`…) need `edit_pages` + `edit_others_pages`
- Diagnostic abilities (`riot/read-debug-log`, `riot/get-wp-config-state`…) need `manage_options`

For full access, use an **Administrator** account.

## Part 2 — Connect Claude Desktop

### Step 4: Edit the config file

Open Claude Desktop → **Settings → Developer → Edit Config**, or edit the file directly:

- **macOS:** `~/Library/Application Support/Claude/claude_desktop_config.json`
- **Windows:** `%APPDATA%\Claude\claude_desktop_config.json`

Add an `mcpServers` entry (merge into the existing object if the file already has one):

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

Replace the three values with your site URL, WordPress **login name** (not email), and the Application Password from Step 3 — spaces included.

### Step 5: Restart and verify

Quit Claude Desktop completely and reopen it (MCP servers connect only at startup). In a new conversation, the `riot/*` tools should be available. Test with:

> Call `riot/site-info` and tell me what it returns.

A working response looks like:

```json
{
  "name": "My Site",
  "url": "https://your-site.com",
  "theme": "Hello Elementor 2.1.4",
  "wp_version": "6.9"
}
```

Then try `riot/list-pages` to confirm read access, and you're connected.

### Step 6 (optional): Your first safe edit

Always snapshot before writing, so you have a rollback point:

> Snapshot post 42 with `riot/snapshot-post` (label "before-test"), then rename its slug to "new-slug" with `riot/update-page-slug`, then read it back with `riot/get-page`.

If anything looks wrong, restore with `riot/restore-post-snapshot` using the snapshot id returned above.

## Troubleshooting

**401 Unauthorized / "API Error"** — The username must be the WordPress login name, not the email, and the Application Password must include its spaces.

**`riot/*` tools don't appear in Claude** — Fully restart Claude Desktop (they load at startup). Confirm both the toolkit and the wrapper plugin are active in WordPress. Check the config JSON is valid (a stray comma breaks the whole file).

**`riot/read-debug-log` returns `debug_log_disabled`** — Add to `wp-config.php`:

```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
```

**Page renders blank after an Elementor edit** — Almost always one of: double-quoted HTML attributes in widget `html` fields (use single quotes), literal newlines in HTML strings (strip them), or missing edit mode (call `riot/clear-elementor-cache` with `ensure_edit_mode=true`). The toolkit's `riot/validate-elementor-data` catches these before you write.

---

For the full ability reference see `docs/abilities.md`, and the safety/permission model in `docs/security.md`.
