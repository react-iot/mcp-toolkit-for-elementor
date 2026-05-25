# Contributing to MCP Toolkit for Elementor

Thanks for your interest. This plugin exists because real Elementor build sessions kept hitting the same friction points; the contributions that help most are the ones grounded in actual usage.

## Ways to contribute

**Bug reports.** File an issue using the `Bug report` template. Include the plugin version (`riot/get-wp-config-state` output is ideal), what you tried, what happened, what you expected. Logs from `riot/read-debug-log` are gold.

**Feature requests.** File an issue using the `Feature request` template. Lead with the problem you hit, not the solution you imagine — the right solution often differs from the first idea, and "I had to do X to work around Y" is usually the most useful framing.

**Documentation fixes.** README typos, broken links, examples that don't work — PRs welcome and easy to review. Don't bother with an issue first.

**Code contributions.** Open an issue *before* you write significant code so we can discuss approach. Small focused PRs land faster than large ones.

**Compatibility reports.** "It works on PHP 8.1 + WP 6.9 + Elementor 3.21" or "It breaks on PHP 7.4 + Elementor Pro 4.0.3" with details — both are useful. We can't test every combination ourselves.

## Development setup

Local environment options (any of these works):
- `wp-env` (Node-based WordPress local environment)
- LocalWP (GUI, supports multiple PHP versions)
- Docker with the `wordpress` image

You'll need:
- WordPress 6.9 or later (Abilities API is in core)
- PHP 7.4+ (PHP 8.1+ recommended; CI runs against 7.4, 8.0, 8.1, 8.2, 8.3)
- Elementor (free is sufficient for most testing; Pro unlocks more widgets)
- An MCP server wrapper — `WordPress/mcp-adapter` (recommended) or `Automattic/wordpress-mcp` (deprecated)
- An MCP client to drive the abilities — Claude Desktop, Cursor, Claude Code, or any other

## Coding style

The plugin follows **WordPress core coding standards** (PHP):
- Tabs for indentation (not spaces).
- `Yoda conditions` (`if ( 'foo' === $bar )`).
- Snake_case for functions and variables, PascalCase for classes.
- Spaces inside parens: `function foo( $bar ) {` not `function foo($bar) {`.
- Hooks namespaced under `riot/...` and `riot_...`.
- All user-facing strings wrapped in `__()` / `_e()` with the `mcp-toolkit-for-elementor` text domain.

Run `phpcs --standard=WordPress` before submitting. The CI workflow enforces this.

## PR checklist

Before opening a pull request:

1. **Open an issue first** if the change is non-trivial. PRs that arrive unannounced and rewrite large surfaces are hard to land.
2. **Branch from `main`**. Name the branch descriptively: `fix/file-read-symlink-bypass`, `feat/widget-catalog-categories`, `docs/quickstart-typo`.
3. **Run `phpcs`** locally and fix any style violations.
4. **Update the relevant docs** (`docs/abilities.md` if you touched an ability, `CHANGELOG.md` with a one-line entry under `[Unreleased]`).
5. **Test against the supported PHP/WP matrix** if you can. CI catches regressions but local testing catches them faster.
6. **Add or update tests** for new behaviour. Pure helpers (validation rules, version hashing, path validation) have unit tests; abilities have integration tests against a `wp-env` instance.
7. **Write a clear PR description**: what changed, why, how to test, any breaking changes, links to the issue.

## What we'll push back on

Honest reasons we'll decline a PR even if it works:

- **Scope creep**: a fix for one bug that also rewrites three unrelated systems. Split it.
- **New external dependencies**: the plugin is a single PHP file with no runtime dependencies beyond WordPress core and Elementor. Adding a Composer dependency requires strong justification.
- **Breaking changes without a deprecation path**: backwards compatibility matters, especially now that the plugin is distributed publicly.
- **Optimizations without measurements**: "this is faster" needs a benchmark; "this might be faster" doesn't.
- **Style refactors disguised as feature PRs**: change code OR change style, not both in the same PR.
- **AI-generated PRs the contributor hasn't read**: we welcome AI-assisted contributions, but you must understand what you're submitting. Drive-by Claude-output PRs without review get closed.

## Code of conduct

Treat other contributors and maintainers with respect. No harassment, personal attacks, or bad-faith engagement. We follow the spirit of the Contributor Covenant; flagrant violations result in being blocked from the repo.

## License

By contributing, you agree your contributions are licensed under the same terms as the project (GPL v2 or later).
