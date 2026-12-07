# Development and release process

The project uses trunk-based development. There is no `develop` branch.

## Changes

1. Branch from `main`: `feature/…`, `fix/…`, or `docs/…`.
2. Open a pull request to `main`. Every change goes through review, and the
   `hostedai_whmcs_autotests` regression suite must pass against a sandbox with the branch
   deployed.
3. Merge to `main`. `main` may hold unreleased changes, so customers install from release
   tags, never from `main`.

## Release

1. Release PR (or the last commit of the feature PR):
   - set `HOSTEDAI_MODULE_VERSION` in `modules/servers/hostedai/hostedai.php`;
   - move `CHANGELOG.md` → `[Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`;
   - add `docs/release-notes/X.Y.Z.md`.
2. After merge: tag `vX.Y.Z` on `main` and publish a GitHub Release from that tag, with
   the release-notes file as its description.
3. Upgrade steps for administrators live in the release notes and in
   `docs/ADMINISTRATOR_GUIDE.md`.

## Versioning

[Semantic Versioning](https://semver.org/):
- **patch** — fixes and hardening;
- **minor** — new features;
- **major** — breaking changes.

A patch release may still require upgrade steps; the release notes list them.
