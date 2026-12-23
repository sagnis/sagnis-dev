# Releasing Sagnis

Official Sagnis releases use `.github/workflows/release.yml` and follow the canonical rollout-branch architecture in [`versioning-and-release-strategy.md`](versioning-and-release-strategy.md). Releases are **manual-dispatch only** and are never cut by pushing a tag.

> **Migration status:** `release.yml` now releases only from `alpha`, `beta`, and `stable` for non-dry runs and understands protected branch rules. Protected release branches and `release` environment branch policies are configured (#105 ruleset `30358011`). Before the first real release, #105 still requires the `main → alpha` promotion PR, branch-tip CI, dry-run proof on `alpha`, closing #105 to empty `MVP`, and explicit maintainer go-ahead.

## 1. Core conventions

### Branches, versions, and Build IDs

| Source branch | Channel | GitHub `prerelease` | Tag and ZIP asset version | Stage |
| --- | --- | --- | --- | --- |
| `alpha` | `alpha` | `true` (derived) | `<base>-build.<UTC>` | `alpha` |
| `beta` | `beta` | `true` (derived) | `<base>-build.<UTC>` | `beta` (strictly no `rc` stage) |
| `stable` | `stable` | `false` (derived) | `<base>` (plain, unique) | `stable` |
| `main` | Development | No official release allowed | CI/test builds only | N/A |

- Sagnis has **no RC channel and no RC stage**: `release.yml` `stage` choices are `auto` or `beta`, and signed pointers always have `stage` equal to `channel` (`alpha`, `beta`, or `stable`).
- Input `version` is the **base product SemVer** `X.Y.Z` (no leading `v`, no `-alpha`/`-beta` suffix, no `+build`). It must equal `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php`.
- Build ID is a UTC timestamp (`YYYYMMDDHHMMSS`) generated at build time. Pre-stable artifact version is `<base>-build.<UTC>`, so two Alpha builds of base `1.0.0` are immutable distinct artifacts.
- Official published product releases carry **exactly 4 assets**: `sagnis-<artifact_version>.zip`, `sagnis-<artifact_version>.zip.sha256`, `manifest.json` (signed `release_manifest`), and `channel-pointer.json` (signed `channel_pointer`). Stable uses plain artifact `<base>` (tag `v<base>`); pre-stable uses `<base>-build.<UTC>` (tag `v<base>-build.<UTC>`).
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
- `build` creates a Draft with `prerelease` derived from branch and **exactly two assets** (ZIP and `.zip.sha256`), downloads them back, and verifies byte-for-byte equality (`cmp`) and checksum. `build` never has `SAGNIS_RELEASE_SIGNING_KEY` and never signs manifests.
- Maintainer approval is required on GitHub `release` environment before `publish` runs. `publish` is the **only job** referencing `secrets.SAGNIS_RELEASE_SIGNING_KEY`. It re-verifies the Draft (`isDraft: true`, `targetCommitish` equal to the build commit, exact 2 initial assets) and downloads the Draft ZIP/checksum.
- Inside `publish`, the signing key is written to a temporary file under `umask 077`, `chmod 0600` (verified with `stat`), cleaned by an `EXIT` trap, and read by `tools/release/sign-manifest.php` via `--key=<path>` — never on argv or in logs. `publish` also verifies `build-info.php` `source_commit` matches the build commit and fetches previous signed pointers unauthenticated from `https://sagnis.org/updates/channels/<channel>.json` and `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<channel>-latest.json` to carry monotonic sequence and `yanked_builds` after verifying their signatures with pinned public keys (never trusting unsigned sequence/yanks).
- `sign-manifest.php` signs `manifest.json` (`release_manifest`) and `channel-pointer.json` (`channel_pointer`) with canonical JSON (`sagnis_update_canonical_json()`) and Ed25519 (`sodium_crypto_sign_detached()`), and immediately verifies both written files with `sagnis_update_verify_release_manifest` / `sagnis_update_verify_channel_pointer` against pinned public keys before reporting success.
- Still in `publish` while the release is **Draft**, both signed files are uploaded and all 4 Draft assets are downloaded back, checked for exact 4-file count and `cmp` byte equality, and signature-verified with pinned public keys via `tools/release/verify-envelope.php`. Only then does `gh release edit --draft=false` publish it. Tag ref `git/ref/tags/<tag>` is peeled **after** publish and checked against the build commit (preserving the untagged-Draft `targetCommitish` rule).
- `verify` downloads all 4 files and release metadata with **unauthenticated** `curl` (`GH_TOKEN`/`GITHUB_TOKEN` unset), verifies SHA-256, byte size, ZIP integrity, tag commit, `draft: false`, expected `prerelease` flag, both Ed25519 signatures and ID/channel/manifest consistency with pinned public keys (`verify-envelope.php`), and exact-channel manual discovery plus exact 4-asset URLs via `tests/release/verify-discovery.php` (`expect_signed=1`).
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

Never use tag `ci-artifacts` or `update-metadata` for product releases. `update-metadata` is a **reserved non-product prerelease tag** owned exclusively by the signed-metadata mirror workflows/tools (`backfill-release-manifest.yml`, `refresh-channel-pointers.yml`, and the `mirror-metadata` job of `release.yml`). It holds only JSON files — never ZIPs — and must be excluded from official release discovery (clients and discovery scripts only inspect `v*` product tags). Never reuse `ci-artifacts` for signed manifests or pointers. If a tag protection ruleset is added, it must allow the release workflow's controlled tag creation for `v*` release tags and the reserved `update-metadata` prerelease tag while preventing arbitrary tag mutation.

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

First Beta build (stage `beta`, strict `auto` or `beta` only) uses branch `beta`, ticket #102 and gate `beta.1`:

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref beta \
  -f version=<base-on-beta> \
  -f release_issue=102 \
  -f stage=beta \
  -f check_milestone=beta.1
```

Then:

1. Review the Draft release on GitHub before approving: it starts with only ZIP and `.zip.sha256` (`isDraft: true`, exact full build tag for prerelease, build identity block, and checksum). You may edit Draft notes before approval; `publish` does not overwrite them. Do **not** manually upload `manifest.json` or `channel-pointer.json` to the Draft — `publish` fails closed if initial Draft assets are not exactly the two build files.
2. In the Actions run page, click **Review deployments** and approve `release` (only reviewer `ideag`). `publish` signs both envelopes, verifies them on the 4-asset Draft before publishing, publishes, and verifies the tag commit. Do not cancel between `publish` and `verify`.
3. `verify` checks public 4-asset downloads, pinned-key signatures, discovery, and closes only `release_issue`; `mirror-metadata` independently mirrors the signed JSON files to `update-metadata` (and never modifies official release assets).
4. Trigger/review the website update. `release.yml` passes full tag, base version, and channel (`version`, `tag`, `channel` inputs to `update-release-links.yml`, which defaults to `mode=release`).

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

In #6 (#93/#94), signed build manifests and exact-channel pointers live alongside these feeds at `/updates/builds/` and `/updates/channels/` and power signed offers. Never change these manual feed formats in place to signed envelopes, or old clients would misparse them.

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

## 9. Signed manifests, channel pointers, and URL conventions

### 9.1 `release_manifest` (`manifest.json`) fields and facts

Every new official release signs a `release_manifest` envelope (`schema_version: 1`, `key_id: sagnis-primary-2026`, `payload`, `signature` over `sagnis_update_canonical_json(payload)`):

- `type: "release_manifest"`, `version` (base `SAGNIS_VERSION`, e.g. `1.0.0`), `artifact_version` (`1.0.0-build.<UTC>` or plain `<base>` on Stable), `build_id` (14-digit Build ID) — cross-checked against `wordpress/wp-includes/sagnis/build-info.php` inside the exact built ZIP.
- `sequence`: positive integer Unix issuance timestamp (defaults to current Unix time at signing; monotonic issuance via `sequence` input where needed).
- `issued_at`: UTC ISO `Y-m-d\TH:i:s\Z`. Immutable manifests **never** carry `expires_at` (or only null).
- `source_commit`: the release build commit SHA (40 lowercase hex, matching `build-info.php` and the tag commit).
- `wp_compat` (and `wp_version` equal to `wp_compat`) from `wordpress-baseline.json` (`php tools/sagnis/baseline.php version`), cross-checked with built `version.php` `$wp_version` (stripped of `-src`).
- `wp_source_tag`, `wp_source_commit` from `build-info.php` / `wordpress-baseline.json` (cross-checked equal).
- `gutenberg_commit`, `gutenberg_digest` (`sha256:<64 hex>`) from `build-info.php` / `package.json` lock (cross-checked equal).
- `wp_db_version` (positive int from `$wp_db_version` in built `version.php`) and `requires_php` (`$required_php_version` from built `version.php`, fallback baseline-verified value).
- `change`: object `{ "sagnis": ..., "wordpress": ..., "gutenberg": ... }` each `none|patch|minor|major`. Computed conservatively from the previous verified build manifest on the same channel lineage (base SemVer delta for `sagnis`; numeric `wp_source_tag` delta for `wordpress` — **upstream minor/major is never labeled patch**, and CLI overrides for `wordpress`/`gutenberg` can only raise, never lower, the computed bump). With no prior manifest (first release/backfill baseline) default is `patch` for each; explicit `WordPress change: minor` (or `Sagnis change: ...`, `Gutenberg change: ...`) directive lines in release notes can raise classification conservatively.
- `package_url`: exact canonical `https://github.com/sagnis/sagnis-dev/releases/download/<full-tag>/sagnis-<artifact_version>.zip`.
- `sha256`: lowercase 64-hex SHA-256 of the exact built ZIP (verified equal to `.zip.sha256` contents).
- `size`: exact ZIP byte size (integer > 0).
- `notes_url`: canonical GitHub release tag URL `https://github.com/sagnis/sagnis-dev/releases/tag/<full-tag>`.

Manifests are **channel-independent** (they never encode `channel` so an artifact can graduate Alpha → Beta → Stable).

### 9.2 `channel_pointer` (`channel-pointer.json`) fields and anti-replay policy

- `type: "channel_pointer"`, `channel` (`alpha`, `beta`, or `stable`) and `stage` equal to `channel` (strictly no `rc`).
- `version`, `artifact_version`, `build_id` identical to the signed `manifest.json` on the release.
- `manifest_url`: canonical `https://sagnis.org/updates/builds/<artifact_version>.json`.
- `sequence`: `max(time(), previous_verified_sequence + 1)` — strictly greater than any previously seen sequence for that channel pointer. Previous sequence and policy are read ONLY from **signature-verified** pointers fetched unauthenticated from website `/updates/channels/<pointer-key>.json` and/or the `update-metadata` mirror `<pointer-key>-latest.json` (never from unsigned JSON or `/updates/manual/`). A fetched HTTP-200 pointer with an invalid signature or schema **aborts signing** (no silent reset).
- `issued_at` now UTC and `expires_at = issued_at + 14 days`.
- `minimum_safe_sequence` (default 0, carried forward at least as high as prior), `yanked_builds` (union carried forward across all verified prior pointers for that channel so yanks are never silently cleared), and optional `minimum_safe_version` when present on prior pointers.
- Maintenance lines (when enabled) add `line: "X.Y"` on `stable` pointers; pointer key becomes `stable-<line>` instead of `stable`.

### 9.3 Website verbatim publication and fallback mirror URLs

Signed bytes are never re-encoded or pretty-printed after signing. Website workflows copy the **raw response bytes verbatim**:

- Release asset `manifest.json` → `https://sagnis.org/updates/builds/<artifact_version>.json` (immutable: if a file with different bytes already exists, the website updater **fails** and never overwrites it).
- Release asset `channel-pointer.json` → `https://sagnis.org/updates/channels/<channel>.json` (or `updates/channels/stable-<line>.json` for maintenance line pointers), written only when incoming sequence is `>=` existing sequence and target build/version does not regress on an ordinary release update.
- Unsigned manual feeds stay at `/updates/manual/{alpha,beta,stable}.json` for older clients. Default hero `release.json` CTA priority stays **Stable > Beta > Alpha**, then newest base version/build (`prerelease` derived from channel: `true` for alpha/beta, `false` for stable — matching GitHub's `prerelease` flag on those releases).

Public non-product mirror URLs (fallback + refresh, all on reserved prerelease tag `update-metadata`):

- Immutable build manifest mirrors: `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<artifact_version>.json` — byte-identical to official release asset `manifest.json` when mirrored, or signed backfill output for pre-signing builds. Never overwritten with different bytes (uploader never passes `--clobber` for build manifests).
- Current pointer mirrors: `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<pointer-key>-latest.json` where `<pointer-key>` is `alpha`, `beta`, `stable`, or `stable-<line>` (files are `alpha-latest.json`, `beta-latest.json`, `stable-latest.json`, etc.). Updated with `--clobber` **only** after verifying both the existing mirror pointer's signature/schema (rollover allows elapsed expiry for verification only) and that incoming verified sequence is strictly higher.

### 9.4 Pointer rollover policy for expired prior pointers

Client runtime verification (`sagnis_update_verify_channel_pointer`) always rejects expired pointers. Signing and refresh tools relax **only** the wall-clock expiry check when loading a *prior* pointer for renewal (`sagnis_release_verify_envelope(..., ['allow_expired' => true])`, and `verify-envelope.php --allow-expired` for local inspection): signature, pinned `key_id`, payload type, schema, `expires_at > issued_at`, positive sequence, channel/stage, and yank fields are still fully verified. A renewed pointer is then always verified with the strict non-expired runtime check before upload.

## 10. Backfill and pointer-refresh runbooks (maintainer execution only)

Neither workflow below is run during development or PR CI. Both require explicit maintainer approval on the protected `release` environment and use `SAGNIS_RELEASE_SIGNING_KEY` only inside that protected signing step.

### 10.1 Backfill the first published Alpha build

First published Alpha `v1.0.0-build.20261223202905` (base `1.0.0`, Build ID `20261223202905`, ZIP SHA-256 `fbb0d5d191bed1941e0dac6f69d49668bd256117fae5c45be162bcfb365d8960`) predates signing. After merging the #93 PRs:

1. Run the protected backfill workflow (explicit approval on `release` required). It downloads the **existing published ZIP** and `.zip.sha256` read-only, verifies SHA-256 against checksum and GitHub asset digest, reads authentic facts from ZIP `build-info.php` and `version.php`, signs a `release_manifest` (no rebuild, no expiry), verifies the signature with pinned public keys, and uploads **only** `1.0.0-build.20261223202905.json` to the `update-metadata` prerelease mirror (creating that reserved prerelease tag only if absent; never touching official release assets; refusing any different-byte overwrite):

   ```bash
   gh workflow run backfill-release-manifest.yml --repo sagnis/sagnis-dev \
     --ref main \
     -f tag=v1.0.0-build.20261223202905 \
     -f expected_sha256=fbb0d5d191bed1941e0dac6f69d49668bd256117fae5c45be162bcfb365d8960
   ```

   Or run locally with a `0600` key file (never pass the private key on argv or env):

   With the maintainer placing the real base64 primary secret key into a local `0600` file first (`chmod 0600`), the equivalent local CLI is:

   ```bash
   php tools/release/backfill-release-manifest.php \
     --tag=v1.0.0-build.20261223202905 \
     --expected-sha256=fbb0d5d191bed1941e0dac6f69d49668bd256117fae5c45be162bcfb365d8960 \
     --key=/secure/path/primary-secret.b64 \
     --out-dir=/tmp/sagnis-backfill
   ```

2. Sync the backfilled manifest verbatim to `sagnis.org/updates/builds/1.0.0-build.20261223202905.json` via the website workflow (`mode: backfill`). This copies mirror bytes verbatim to `/updates/builds/` and does **not** modify `release.json` hero CTA, `latest.json`, current signed channel pointers, or `/updates/manual/`:

   ```bash
   gh workflow run update-release-links.yml --repo sagnis/website \
     -f mode=backfill \
     -f artifact_version=1.0.0-build.20261223202905
   ```

3. Review and merge the resulting website PR. Client rollback for that build then resolves its canonical allowlisted URL `https://sagnis.org/updates/builds/1.0.0-build.20261223202905.json` (with mirror fallback `.../releases/download/update-metadata/1.0.0-build.20261223202905.json`).

Local dry-run / script pre-check for backfill (still requires the real signing key to produce a verifiable envelope, performs **zero** GitHub writes with `--dry-run=1`):

```bash
php tools/release/backfill-release-manifest.php --tag=<full-tag> --key=/secure/path/key.b64 --out-dir=/tmp/bf-check --dry-run=1
```

### 10.2 Refresh channel pointers (14-day expiry maintenance)

Pointers expire after 14 days. Run pointer refresh **at most 7 days apart** (the workflow also has a twice-weekly Mon/Thu cron schedule, which still pauses for `release` environment approval before signing). Renewal rebuilds no ZIPs, creates **no product tags or releases**, leaves official release assets untouched, and uploads only `<pointer-key>-latest.json` pointer files to `update-metadata`:

1. Run refresh (defaults to `alpha,beta,stable`, skipping channels that have no signed pointer yet):

   ```bash
   gh workflow run refresh-channel-pointers.yml --repo sagnis/sagnis-dev \
     --ref main \
     -f channels=alpha,beta,stable
   ```

   Approve `release` on the run page. The workflow attempts to dispatch website `mode=refresh` automatically when `SAGNIS_WEBSITE_ACTIONS_TOKEN` is set; otherwise (or to run manually) run:

   ```bash
   gh workflow run update-release-links.yml --repo sagnis/website \
     -f mode=refresh \
     -f channels=alpha,beta,stable
   ```

   (`mode: sync` on the website script is an alias of `refresh`.) Refresh mode fetches public `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<pointer-key>-latest.json` URLs unauthenticated (no cross-repo secret needed for reads), verifies structure and non-regression against existing website pointers, writes raw bytes verbatim into `updates/channels/<pointer-key>.json`, and opens a website PR. Also available in refresh mode: `manifests=<artifact1>,<artifact2>` to mirror immutable backfilled build manifests into `updates/builds/` verbatim (still never touching hero CTA or manual feeds).
