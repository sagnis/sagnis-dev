<!--
Thanks for contributing to Sagnis! Pull requests are reviewed and merged on GitHub here (this is NOT an upstream WordPress Trac mirror).

Do NOT open pull requests for security vulnerabilities. Report them privately via GitHub Security Advisories:
https://github.com/sagnis/sagnis-dev/security/advisories/new

If this is an upstream WordPress core issue, see SAGNIS.md ("Reporting issues to WordPress upstream") and the `upstream` label. WordPress Trac tickets are only required when forwarding or coordinating an upstream core change, not for Sagnis-specific PRs.
-->

## Summary

<!-- What does this PR change, and why? -->

## Related issue

<!-- Link a Sagnis issue if one exists (e.g. Fixes #123 or Related to #123). For small documentation or typo fixes, write "None". -->

Fixes #

## Type of change

- [ ] Bug fix
- [ ] Feature / enhancement
- [ ] Core patch change (`patches/core/`)
- [ ] Documentation / website / workflow only
- [ ] Upstream sync (WordPress / Gutenberg baseline update)

## Testing performed

<!-- List automated tests and manual verification you ran (e.g. npm run test:sagnis, npm run build, npm run package:test, Playground preview check). -->

## Checklist

- [ ] Discussed in (or linked to) a Sagnis issue for non-trivial behavior or scope changes, or explained why one wasn't needed.
- [ ] `npm run test:sagnis` passes (or noted below if PHP CLI / dependencies were unavailable).
- [ ] Hooks and filters are used wherever practical; custom Sagnis hook tags use the `sagnis.` prefix and PHP function names use `sagnis_`.
- [ ] No direct edits to upstream WordPress files outside `patches/core/`. If core files were patched, patches were regenerated against a **pristine upstream baseline** (never `git diff` of a committed working tree), `npm run patches:verify` passes, and `patches/README.md` is updated.
- [ ] Plugin/theme compatibility contracts are preserved: `$wp_version` / `wp_get_wp_version()`, standard hook names, REST routes, capabilities, and database schema are not renamed or faked. (Never claim a fake upstream WordPress version.)
- [ ] Branding rules respected: bundled plugins remain zero, user-installed plugins/themes keep their upstream names and attribution, and custom `SAGNIS_BRANDING_MODE` themes never show Sagnis logos/links.
- [ ] GPL-2.0-or-later licensing and upstream copyright/third-party license notices are preserved.
- [ ] This PR contains **no security vulnerability fixes or proof-of-concepts** (those go through GitHub Security Advisories first).

## Additional notes / limitations

<!-- Screenshots for UI changes, known limitations, or follow-up work. -->

## Use of AI Tools

<!--
You are free to use artificial intelligence (AI) tooling to contribute, but you must disclose what tooling you are using and to what extent a pull request has been authored by AI. It is your responsibility to review and take responsibility for everything AI generates.

Example disclosure:

AI assistance: Yes
Tool(s): GitHub Copilot, ChatGPT
Model(s): GPT-5.1
Used for: Initial code skeleton and test suggestions; final implementation and tests were reviewed and edited by me.
-->

AI assistance:
