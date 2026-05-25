---
name: Bug report
about: Something isn't working as expected
title: '[Bug] '
labels: bug
assignees: ''

---

## What happened

A clear description of what went wrong. If you got an error message, paste the full text.

## What you expected

What did you think would happen?

## Reproduction

Steps to reproduce the behavior. Ideally as a sequence of MCP calls:

1. Call `riot/...` with `{ ... }`
2. ...
3. Observe ...

## Environment

Run `riot/get-wp-config-state` and `riot/list-mu-plugins` and paste relevant parts here. At minimum:

- Plugin version (e.g. `1.9.1`):
- WordPress version (e.g. `6.9.4`):
- PHP version (e.g. `8.3.29`):
- Elementor version (e.g. `4.0.3`):
- MCP wrapper (e.g. `WordPress/mcp-adapter v1.2.0` or `Automattic/wordpress-mcp v0.x`):
- MCP client (e.g. `Claude Desktop`, `Cursor`, `Claude Code`):
- Host (e.g. `Kinsta`, `WP Engine`, `self-hosted VPS`):

## Debug log

If `WP_DEBUG` and `WP_DEBUG_LOG` are enabled, run `riot/read-debug-log` with `{ "lines": 50 }` and paste any entries that look related. If they're disabled, please enable them (see [docs/quickstart.md](../../docs/quickstart.md)) and reproduce.

## Additional context

Anything else worth knowing — recent plugin updates, unusual server config, whether the issue is intermittent, whether `riot/clear-cache opcache` makes it go away, etc.
