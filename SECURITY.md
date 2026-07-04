# Security Policy

## Supported versions

Only the most recent minor release of **MCP Toolkit for Elementor** receives security fixes. Older versions are not patched. Upgrade promptly when a new release lands.

| Version | Supported |
|---------|-----------|
| 1.9.x   | Yes       |
| < 1.9   | No        |

## Reporting a vulnerability

**Do not file a public GitHub issue for security vulnerabilities.** Public disclosure before a fix is available puts every site using the plugin at risk.

Use one of these private channels:

1. **GitHub Security Advisories** (preferred). Open a private advisory at the repository's Security tab → `Report a vulnerability`. This creates a private discussion visible only to maintainers and gives us a coordinated channel to push a fix.

2. **Email**: `security@reactiot.com.au`. Include:
   - The plugin version affected (`get-wp-config-state` output is fine).
   - A clear description of the vulnerability and its impact.
   - Reproduction steps if known.
   - Your name and an optional PGP key for encrypted follow-up.

We aim to acknowledge reports within 72 hours and ship a fix within 14 days of confirmation for high-severity issues. Credit is given in the changelog unless you prefer anonymity.

## Scope and threat model

The plugin exposes 38 abilities that AI agents can invoke against your WordPress site. Each ability is gated by a WordPress capability check (`current_user_can(...)`). The agent inherits the permissions of the WordPress user whose Application Password it authenticated with. So:

- An **Administrator** account can drive the entire surface (read, write, snapshot, restore, file-read, debug-log, etc.).
- An **Editor** account can use reads and most writes that touch posts they own, but cannot touch `update-option`, `file-read`, or other `manage_options`-gated abilities.
- A **Subscriber** account can do nothing useful — `edit_posts` is the lowest bar for any ability.

If you do not want agents to have full admin capability on your site, **create a dedicated WP user with the minimum role required for your use case** and generate the Application Password against that user. Do not use your primary admin account.

### Specific risk surfaces worth understanding

`riot/file-read` is sandboxed to four roots: `wp-content/plugins`, `themes`, `mu-plugins`, `uploads`. Path validation rejects null bytes, parent-directory references, absolute paths, and symlink escape. Requires `manage_options`. It cannot read `wp-config.php`, the `wp-includes` directory, or anything outside `wp-content/`. If you find a way around this, that's a security issue — report privately.

`riot/update-option` is whitelist-driven and only accepts ten safe options (sitename, tagline, homepage settings, date/time format, etc.). Requires `manage_options`. Adding to the whitelist requires a code change.

`riot/get-wp-config-state` returns only whitelisted constants (`WP_DEBUG`, `WP_DEBUG_LOG`, `FS_METHOD`, etc., plus PHP runtime info). It will never expose `DB_PASSWORD`, `AUTH_KEY`, salts, or any other secret. If you find a constant in the output that you consider sensitive and it's not documented as exposed, that's a bug — report it.

`riot/snapshot-post` captures post + meta into a `riot_snapshot` CPT entry stored in your database. Snapshots are visible to anyone with the `edit_post` capability on snapshots (functionally: administrators and the original snapshotter). If you snapshot a post containing sensitive content (passwords in custom fields, etc.), the snapshot inherits that sensitivity.

`riot/replace-in-page`, `riot/update-post`, `riot/update-post-meta`, `riot/update-post-meta-bulk`, `riot/elementor-push` all mutate post data. The plugin enforces capability checks but does NOT enforce content validation beyond `riot/validate-elementor-data` for Elementor JSON. A misbehaving agent can produce structurally valid but semantically broken content. Use `riot/snapshot-post` before risky operations.

### Not in scope

These are NOT security issues:

- The plugin exposes administrative capabilities. That's the entire point. If you don't want an agent to do something an admin can do, don't give the agent admin credentials.
- A misconfigured WordPress install (debug mode in production, file permissions wide open, etc.). Configure your WordPress install properly.
- Vulnerabilities in upstream dependencies (Elementor, the WP Abilities API, the MCP wrapper). Report those to their respective maintainers.
- Social-engineering against the human running the agent ("trick the user into telling Claude to delete the homepage"). That's a process problem, not a plugin problem.

## Hardening recommendations

If you're running this plugin on a production-adjacent site:

- Run agents as a **dedicated WP user** with the minimum role required, not your primary admin account.
- Rotate Application Passwords on a schedule. WP Admin → Users → your user → Application Passwords lets you revoke a single token without affecting others.
- Keep the per-user-per-ability blocklist short and intentional. Don't expose `update-option`, `file-read`, or `update-post-meta` to agents unless you actually need them.
- Enable `WP_DEBUG_LOG` (with `WP_DEBUG_DISPLAY=false`) so `riot/read-debug-log` is useful for spotting unintended behaviour.
- Snapshot before destructive operations. Use `idempotency_key` on every retryable write so transient network errors don't cause duplicate writes.
- Periodically inspect the `riot_snapshot` CPT for entries the agent created and didn't clean up. Set short `ttl_days` (default 7, cap 90) on captures.

## Disclosure policy

Once a fix is released:

- We publish a CVE for high-severity issues (CVSS 7.0+) where the WordPress.org plugin team is notified.
- We credit the reporter in the changelog and (with permission) in the release announcement.
- We do not embargo low-severity fixes — they ship in the next regular release.
