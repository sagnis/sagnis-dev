# Releasing Sagnis

Official Sagnis releases use `.github/workflows/release.yml` and follow the canonical rollout-branch architecture in [`versioning-and-release-strategy.md`](versioning-and-release-strategy.md). Releases are **manual-dispatch only** and are never cut by pushing a tag.

> **Migration status:** `release.yml` now releases only from `alpha`, `beta`, and `stable` for non-dry runs and understands protected branch rules. Protected release branches and `release` environment branch policies are configured (#105 ruleset `30358011`). Before the first real release, #105 still requires the `main → alpha` promotion PR, branch-tip CI, dry-run proof on `alpha`, closing #105 to empty `MVP`, and explicit maintainer go-ahead.

## 1. Core conventions

### Branches, versions, and Build IDs

| Source branch | Channel | GitHub `prerelease` | Tag and ZIP asset version | Stage |
| --- | --- | --- | --- | --- |
| `alpha` | `alpha` | `true` (derived) | `<base>-build.<UTC>` | `alpha` |
| `beta` | `beta` | `true` (derived) | `<base>-build.<UTC>` | `beta` or `rc` (from `stage` input) |
| `stable` | `stable` | `false` (derived) | `<base>` (plain, unique) | `stable` |
| `main` | Development | No official release allowed | CI/test builds only | N/A |

- Input `version` is the **base product SemVer** `X.Y.Z` (no leading `v`, no `-alpha`/`-beta` suffix, no `+build`). It must equal `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php`.
- Build ID is a UTC timestamp (`YYYYMMDDHHMMSS`) generated at build time. Pre-stable artifact version is `<base>-build.<UTC>`, so two Alpha builds of base `1.0.0` are immutable distinct artifacts.
- Stable uses tag `v<base>` exactly once with assets `sagnis-<base>.zip` and `.zip.sha256`. Pre-stable assets are `sagnis-<base>-build.<UTC>.zip` and `.zip.sha256`.
- `package.sh` also embeds `wp-includes/sagnis/build-info.php` in the ZIP staging copy. It records base version, Build ID, artifact version, build time, source commit, channel origin, and WordPress/Gutenberg locks without editing tracked `src/`.
- WordPress source commit, tag, and compatibility version come from **`wordpress-baseline.json`** (via `tools/sagnis/baseline.php`), not hardcoded workflow strings. The initial pristine commit is `790d8bafc313b3d151e7bb8f0e87749a56c2038e` (tag `7.2.0`, compatibility `7.2`). Gutenberg `sha` and `digest` remain locked in `package.json` and verified by build tooling.

### Canonical release ticket (`release` label, milestone: none)

- One open issue labeled **`release`**, with **no milestone**, per official release.
- Current planning-gate tickets:
  - **#67** — first Alpha build (`MVP` gate).
  - **#100** — next Alpha build (`alpha.2` planning gate, includes #6).
  - **#101** — following Alpha build (`alpha.3` planning gate).
  - **#102** — first Beta-channel build (`beta.1` planning gate).
- Milestone names `MVP`, `alpha.2`, `alpha.3`, and `beta.1` are **planning labels**, not product versions.
- Pass the ticket number explicitly as `release_issue`. `release.yml` refuses `0`, `#2`, pull requests, and issues missing the `release` label.
- **Only the `verify` job** comments on and closes `release_issue`, after non-draft publication and public verification. Exactly one `gh issue close` exists in the workflow and closes only `"${RELEASE_ISSUE}"`. It never closes #2, #97, or any gate issue.
- Do not add a `release` ticket to its own gate milestone: its emptiness check would self-block forever.

### Shared release notes file

- Release notes live at **`docs/releases/<base>.md`** (first Alpha line: [`docs/releases/1.0.0.md`](docs/releases/1.0.0.md)) and must be merged before a non-`dry_run` release.
- They describe the product version candidate truthfully. The workflow appends a temporary **Build identity and verified checksum** block (channel, stage, base, artifact version, Build ID, source commit, WordPress tag/commit, Gutenberg commit/digest, and ZIP SHA-256) only in the Draft notes.
- **Never hardcode SHA-256 digests in committed markdown** and never overwrite notes of a published version. Stable promotion uses stable-approved notes; historical published release notes stay unchanged.

## 2. Safety model and one-time settings

### What the workflow enforces

- Only `workflow_dispatch`; manual-only from a chosen branch ref. Non-`main` releases allowed only on `alpha`, `beta`, or `stable`; `main` is explicitly refused when `dry_run=false`.
- `version` strict base SemVer and exact match to `SAGNIS_VERSION`. Suffix-bearing versions are also rejected by `package.sh`.
- Gate milestone (`check_milestone`) has both `open_issues == 0` and an empty direct open non-PR issue query for non-dry runs. In `dry_run=true`, non-empty milestone and missing notes are warnings only.
- Checked-out commit equals `GITHUB_SHA`, remote tip of the source branch, and a commit with a successful `package.yml` (`Test installable package`) run **on that branch**. `package.yml` runs on pushes and PRs to `main`, `alpha`, `beta`, and `stable`.
- `test:sagnis`, pristine patch forward-application against canonical baseline, immutable Gutenberg digest check, ZIP integrity, base and build-info checks, zero-bundled-plugin check, and `tests/release/smoke.mjs` must all pass.
- Draft release is created with `prerelease` derived from branch and **exactly two expected assets**. Assets are downloaded back and verified byte-for-byte (`cmp`) and by checksum; tag ref is peeled to the exact build commit.
- Maintainer approval is required on GitHub `release` environment before `publish` flips the Draft to non-draft. `publish` re-verifies Draft state, tag commit, and exact two-asset set.
- `verify` downloads assets and release metadata with **unauthenticated** `curl` (`GH_TOKEN`/`GITHUB_TOKEN` unset), verifies SHA-256, ZIP integrity, tag commit, `draft: false`, expected `prerelease` flag, and exact-channel discovery rules via `tests/release/verify-discovery.php`.
- Top-level `permissions: {}`. `issues: write` is restricted to `verify`, which closes only the validated release ticket. Actions are pinned by full 40-character commit SHA.

### `release` GitHub Environment

The environment is named **`release`** and must have:

- Required reviewer: `ideag` (GitHub user ID `3252474`).
- Custom deployment branch policies currently allow `main` (existing policy ID `72283333`), `alpha` (ID `72355428`), `beta` (ID `72355430`), and `stable` (ID `72355431`). `main` policy remains for dry-run/legacy compatibility, but `release.yml` itself rejects `main` for non-dry-run releases. Future `maint/*` lines get explicit policies only when those branches are created.

Audit with:

```bash
gh api repos/sagnis/sagnis-dev/environments/release --jq '.protection_rules'
gh api repos/sagnis/sagnis-dev/environments/release/deployment-branch-policies
```

### Branch protections and CI

Protected branches `alpha`, `beta`, and `stable` are active and verified `protected: true`. Repository ruleset **30358011** (`Release branches (alpha, beta, stable)`) enforces:

- no deletion and no non-fast-forward updates;
- pull requests required (merge/squash/rebase allowed, matching `main` review settings);
- required status check **`Build and verify ZIP`** with `strict_required_status_checks_policy: true`;
- no bypass actors.

The separate `main` ruleset (`30244165`) is unchanged. Do not push directly to release branches; merge promotion PRs with maintainer approval after their required checks pass.

### Tag rulesets and reserved tags

Never use tag `ci-artifacts` or `update-metadata`. If a tag protection ruleset is added, it must allow the release workflow's controlled tag creation for `v*` release tags while preventing arbitrary tag mutation.

### Website GitHub Actions PR permission and optional dispatch token

Organization policy may block GitHub Actions from creating PRs (`409 Conflict`). Until an org admin enables **Organization → Settings → Actions → General → Allow GitHub Actions to create and approve pull requests** (plus repository setting if needed), `sagnis/website` `update-release-links.yml` still pushes its dedicated branch and prints a manual compare URL in the job summary without failing.

Optional secret `SAGNIS_WEBSITE_ACTIONS_TOKEN` on `sagnis-dev` enables automatic `workflow_dispatch` to `sagnis/website` after verification. Use a narrow fine-grained PAT or GitHub App token scoped **only to `sagnis/website`** with **Actions: Read and write** (plus Metadata read). If absent or dispatch fails, the run prints the exact manual command in `$GITHUB_STEP_SUMMARY`.

## 3. Pre-release checklist

1. Foundation tickets **#103–#105** are closed for the first Alpha (and equivalent #105 branch setup remains valid for later channels).
2. Target gate milestone (`MVP`, `alpha.2`, `alpha.3`, or `beta.1`) has **zero open issues** by counter and direct query.
3. Source branch (`alpha`, `beta`, or `stable`) contains the release-prep commit merged via approved PR and has green `package.yml` on its tip.
4. `version` input is the exact base `SAGNIS_VERSION` on that branch and `docs/releases/<base>.md` exists and is non-empty.
5. Release notes match real merged scope and policy:
   - first Alpha: manual verified channel ZIP/checksum links, upstream wp.org core replacement blocked, Sagnis auto-updates off, zero plugins bundled;
   - localization: core language packs restored (not a new innovation), `sagnis` and `sagnis-admin` domains, scoped brand tokens on `gettext` translations, normal English source fallback when a Sagnis catalog is absent;
   - roadmap items (#48, #49, #28, #6 until shipped) labeled roadmap, never claimed shipped; no stock-feature bragging and branding described as side-effect/choice.
6. Run localization smoke on the built package: switch to a locale with an official WordPress pack and verify core UI translates while Sagnis branding and domain fallbacks behave as documented.
7. Release ticket (`#67` for first Alpha) is open with `release` label and `milestone: none`; #2 is not passed as `release_issue`.

## 4. Safe pipeline dry runs

Dry runs never create a tag, Draft release, published release, issue comment, or issue close. They upload the ZIP and `.sha256` as workflow artifacts for 14 days.

First Alpha branch dry run (use on `alpha` once #105 promotes it):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=1.0.0 \
  -f release_issue=67 \
  -f dry_run=true \
  -f check_milestone=MVP
```

Main development dry run (allowed on `main`):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref main \
  -f version=1.0.0 \
  -f release_issue=67 \
  -f dry_run=true \
  -f check_milestone=none
```

Later planning-gate example (run from `alpha` after prep allocates the new base):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=<allocated-base> \
  -f release_issue=100 \
  -f dry_run=true \
  -f check_milestone=alpha.2
```

Watch a run:

```bash
gh run list --repo sagnis/sagnis-dev --workflow release.yml --limit 5
gh run watch <run-id> --repo sagnis/sagnis-dev --exit-status --interval 15
```

## 5. Real release run (explicit maintainer approval only)

For first Alpha (`#67`), after MVP is empty and `alpha` branch contains release-prep:

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=1.0.0 \
  -f release_issue=67 \
  -f dry_run=false \
  -f check_milestone=MVP
```

Later Alpha example with release ticket #100 and planning gate `alpha.2` (replace `<base>` with allocated base on `alpha`):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=<base> \
  -f release_issue=100 \
  -f check_milestone=alpha.2
```

First Beta build (stage `beta` default, or `rc` for an RC promotion) uses branch `beta`, ticket #102 and gate `beta.1`:

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref beta \
  -f version=<base-on-beta> \
  -f release_issue=102 \
  -f stage=beta \
  -f check_milestone=beta.1
```

Then:

1. Review the Draft release on GitHub (`isDraft: true`, exact full build tag for prerelease, exact asset names, build identity block, and checksum). You may edit Draft notes before approval; `publish` does not overwrite them.
2. In the Actions run page, click **Review deployments** and approve `release` (only reviewer `ideag`). Do not cancel between `publish` and `verify`.
3. `publish` publishes the release and `verify` checks public assets/discovery and closes only `release_issue`.
4. Trigger/review the website update. `release.yml` passes full tag, base version, and channel.

## 6. Website channel feeds and links

Pre-#6 clients read **unsigned manual download feeds** (distinct from future signed #6 pointers):

- `https://sagnis.org/updates/manual/alpha.json`
- `https://sagnis.org/updates/manual/beta.json`
- `https://sagnis.org/updates/manual/stable.json`

These feeds contain only public release facts (channel, base version, artifact version, Build ID, tag, ZIP/checksum/notes URLs, SHA-256, WP lock metadata). Website updater refuses draft releases and requires exact full-artifact ZIP and `.zip.sha256` assets, then verifies the resulting Playground sandbox in a real browser before pushing a website PR.

Manual command (always use the **exact full published tag** and **channel**; `version` is the base):

```bash
gh workflow run update-release-links.yml --repo sagnis/website \
  -f version=<base> \
  -f tag=<full-tag> \
  -f channel=<alpha|beta|stable>
```

Example for an Alpha build whose full tag is `v1.0.0-build.20261223142500`:

```bash
gh workflow run update-release-links.yml --repo sagnis/website \
  -f version=1.0.0 -f tag=v1.0.0-build.20261223142500 -f channel=alpha
```

Website update rules:

- Alpha/Beta updates update only their own channel feed and do not overwrite a Stable default hero CTA. Beta may update a non-stable default prerelease hero when it is a newer build.
- Stable updates update the Stable feed and default hero `release.json` CTA.
- Historical entries remain in bounded `builds` arrays for manual rollback references.
- A maintainer reviews and merges the website PR; `pages.yml` deploys `dist/`, which includes `updates/manual/*.json`.

In #6 (#93/#94), signed build manifests and exact-channel pointers move to `/updates/builds/` and `/updates/channels/` and replace unsigned offers. Never change these manual feed formats in place to signed envelopes, or old clients would misparse them.

## 7. Failure recovery (idempotency)

Concurrency group `release-<source-branch>-<version>` has `cancel-in-progress: false`. Never manually cancel while `publish` or `verify` is running.

### Non-draft releases are never modified or deleted by workflow

`release.yml` refuses to alter or delete a non-draft release or any published tag. If a published release has a defect, follow an explicit maintainer incident decision (yank policy or new fixed release); do not overwrite its ZIP.

### Failure before Draft

No tag or Draft exists. Merge the fix via PR (if code/workflow changed) and run again from current branch tip. Note re-running an old failed `build` job keeps its original commit and fails the branch-tip check once branch `HEAD` advances.

### Draft exists on the same commit

For pre-stable releases each run normally has a new UTC Build ID, so tag collision is rare. For stable `v<base>`, if a Draft exists on the exact same commit after a failed run, `build` verifies `isDraft` and tag commit and deletes **only the Draft entry** (keeps tag), then recreates cleanly. Re-run the failed build job.

### Draft exists on a different commit

The workflow fails safely and refuses to delete it. Inspect it:

```bash
gh release view <full-tag> --repo sagnis/sagnis-dev --json isDraft,tagName,targetCommitish,url
```

Only after confirming it is a Draft from an abandoned run and with explicit maintainer authorization, delete just the Draft (`gh release delete <full-tag> --yes`, without tag deletion). Leave published tags and `ci-artifacts` untouched.

### `publish` succeeded but `verify` failed

Do **not** delete the release or re-run `publish` (which refuses non-drafts). Fix any transient network cause and re-run failed jobs (`gh run rerun <run-id> --repo sagnis/sagnis-dev --failed`); successful `build`/`publish` remain skipped. Public checks are repeatable. Before manually repeating comment/close, check whether the verification comment was already posted.

## 8. Disaster-recovery manual fallback

Use only if GitHub Actions itself is unavailable, and only with explicit maintainer approval. Preserve Draft-first review, exact release-ticket label checks, public checksum verification, and immutable published assets. Never use this path for routine releases. Run build from a clean isolated worktree of the exact release branch commit with npm `>=11.16.0`, set `SAGNIS_BUILD_ID` to UTC `YYYYMMDDHHMMSS` and `SAGNIS_BUILD_CHANNEL` to `alpha` or `beta` (empty/stable behavior on stable), package `<base>-build.<UTC>` (or `<base>` on stable), create the Draft with only those two assets, verify download-back and tag commit, then obtain human review before publishing. Never edit `main` or protected release branches directly for this fallback.
