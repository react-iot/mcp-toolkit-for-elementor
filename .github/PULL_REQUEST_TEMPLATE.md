## Summary

What does this PR do? One or two sentences.

## Related issue

Closes #...

(If this PR isn't tied to an issue, explain why — for trivial fixes that's fine; for non-trivial changes, open an issue first to discuss approach.)

## Type of change

- [ ] Bug fix (no breaking change)
- [ ] New feature (no breaking change)
- [ ] Breaking change (existing behavior modified)
- [ ] Documentation update
- [ ] Repo plumbing (CI, templates, config)

## Manual test plan

How can a reviewer verify this works? Be specific. Ideal format:

1. Install the plugin from this branch.
2. Call `riot/...` with `{ ... }`.
3. Expect ...
4. ...

## Automated tests

- [ ] I added or updated unit tests for pure helpers
- [ ] I added or updated integration tests for ability changes
- [ ] N/A — this PR doesn't touch code

## Documentation

- [ ] Updated `docs/abilities.md` if the ability surface changed
- [ ] Updated `CHANGELOG.md` with an `[Unreleased]` entry
- [ ] Updated `README.md` / `readme.txt` if user-facing copy changed
- [ ] Updated `CLAUDE.md` if conventions or pitfalls changed
- [ ] N/A — no doc changes needed

## Breaking changes

If this is a breaking change, describe:
- What breaks
- How users migrate
- Whether the old behavior can be preserved via a parameter

## Checklist

- [ ] I ran `phpcs --standard=WordPress` and addressed style violations
- [ ] I tested on PHP 8.1+ (the recommended target)
- [ ] I tested with Elementor active (and ideally with it inactive, if my change touches non-Elementor abilities)
- [ ] My commit messages are clear and atomic
