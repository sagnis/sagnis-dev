# Releasing Sagnis

Official Sagnis releases use `.github/workflows/release.yml` and follow the canonical rollout-branch and version-train architecture in [`versioning-and-release-strategy.md`](versioning-and-release-strategy.md) (§3.5). Signed native update security, verification, yank, rollback, and key runbooks are in [`core-updates.md`](core-updates.md). Releases are **manual-dispatch only** and are never cut by pushing a tag.

> **Status:** `release.yml` releases only from `alpha`, `beta`, and `stable` for non-dry runs and enforces protected branch rules. Protected release branches and `release` environment policies are configured (#105 ruleset `30358011`). The first Alpha build `v1.0.0-build.20261223202905` (base `1.0.0`, ticket #67, gate `alpha 1.0.0 1`, originally `MVP` at release time) is already published and historical; its notes on GitHub are manual-only and never edited. The `1.0.0` version train is active: current published Alpha `v1.0.0-build.20261231084507` (Alpha 10: security, performance, core-patch, structure, and simplification review gate on top of the Alpha 9 Multisite foundation) has 4 signed assets and live signed Alpha metadata at `https://sagnis.org/updates/channels/alpha.json`. Subsequent Alpha/Beta builds on `1.0.0` use `main → alpha` (or `beta`) promotion PRs and fresh canonical `release` tickets.

## 1. Core conventions

### Branches, versions, and Build IDs

| Source branch | Channel | GitHub `prerelease` | Tag and ZIP asset version | Stage |
| --- | --- | --- | --- | --- |
| `alpha` | `alpha` | `true` (derived) | `<base>-build.<UTC>` | `alpha` |
| `beta` | `beta` | `true` (derived) | `<base>-build.<UTC>` | `beta` (strictly no `rc` stage) |
| `stable` | `stable` | `false` (derived) | `<base>` (plain, unique) | `stable` |
| `main` | Development | No official release allowed | CI/test builds only | N/A |

- Sagnis has **no RC channel and no RC stage**: `release.yml` `stage` choices are `auto` or `beta`, and signed pointers always have `stage` equal to `channel` (`alpha`, `beta`, or `stable`).
- Input `version` is the **base product SemVer** `X.Y.Z` (no leading `v`, no `-alpha`/`-beta` suffix, no `+build`). It must equal `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php`. Within an unreleased version train, `SAGNIS_VERSION` stays fixed across multiple Alpha and Beta builds; only Build ID changes.
- Build ID is a UTC timestamp (`YYYYMMDDHHMMSS`) generated at build time. Pre-stable artifact version is `<base>-build.<UTC>`, so two Alpha builds of base `1.0.0` are immutable distinct artifacts.
- Official published product releases carry **exactly 4 assets**: `sagnis-<artifact_version>.zip`, `sagnis-<artifact_version>.zip.sha256`, `manifest.json` (signed `release_manifest`), and `channel-pointer.json` (signed `channel_pointer`). Stable uses plain artifact `<base>` (tag `v<base>`); pre-stable uses `<base>-build.<UTC>` (tag `v<base>-build.<UTC>`).
- `package.sh` also embeds `wp-includes/sagnis/build-info.php` in the ZIP staging copy. It records base version, Build ID, artifact version, build time, source commit, channel origin, and WordPress/Gutenberg locks without editing tracked `src/`.
- WordPress source commit, tag, and compatibility version come from **`wordpress-baseline.json`** (via `tools/sagnis/baseline.php`), not hardcoded workflow strings. The initial pristine commit is `790d8bafc313b3d151e7bb8f0e87749a56c2038e` (tag `7.2.0`, compatibility `7.2`). Gutenberg `sha` and `digest` remain locked in `package.json` and verified by build tooling.

### Version-train lifecycle on `main`, `alpha`, `beta`, and `stable` (canonical §3.5)

- **New train opens on `main`:** base `X.Y.Z` is allocated on `main` relative to the prior release train (feature minor, patch maintenance/security, major breaking; upstream minor/major policy per versioning doc). Code, `SAGNIS_VERSION`, and shared notes `docs/releases/<X.Y.Z>.md` land via PRs. `main` CI packages are test builds only; `release.yml` refuses non-dry-run releases from `main`.
- **`alpha` has multiple immutable builds of `X.Y.Z`:** promotion PRs `main → alpha`, then `release.yml` on `alpha` builds `vX.Y.Z-build.<UTC1>`, `vX.Y.Z-build.<UTC2>`, … each with a fresh UTC Build ID, `channel: alpha`, and `prerelease: true`. Iterative Alpha fixes produce a new Build ID, never a bumped base version.
- **`beta` has multiple builds of `X.Y.Z`:** promotion PRs from verified Alpha candidates (`main`→`beta` per rollout flow), `release.yml` on `beta` builds fresh UTC Build IDs `<base>-build.<UTC>` with `channel: beta`, `stage: beta`, `prerelease: true`. Promotion never adds a suffix to `SAGNIS_VERSION`. Branch `release.yml` runs always build the branch commit with a new Build ID (they do not copy Alpha ZIP bytes unless promoting a signed pointer target directly outside `release.yml`).
- **`stable` has exactly ONE release per base version:** plain tag `vX.Y.Z`, `prerelease: false`, artifact `X.Y.Z`, ZIP `sagnis-X.Y.Z.zip`. Once non-draft `vX.Y.Z` exists, that version is closed forever. `release.yml` explicitly refuses existing non-draft tags: its Draft step runs `gh release view "${TAG}"` and exits 1 with `already exists as a NON-DRAFT release` unless `isDraft` is `true` (and existing Drafts on other commits are also refused).
- **After Stable `vX.Y.Z`:** run the post-Stable synchronization back to `main` (§ below) before opening the new train on `main` (`X.Y.(Z+1)` patch/servicing, `X.(Y+1).0` feature, breaking major), then repeat Alpha builds → Beta builds → one Stable release. Post-Stable upstream patches (e.g. WP `7.2.0 → 7.2.1`) open a **new patch train on `main`** (new base `X.Y.(Z+1)`) and get their own Alpha/Beta builds → one Stable patch release — never a second release of `vX.Y.Z`.
- **Unreleased active train upstream deltas:** upstream patch integration during an active unreleased train stays on the same base version (new Build IDs on Alpha/Beta, `change` metadata still `patch`); upstream minor/major baseline upgrades require deliberate new target train allocation.

### Closing a train: syncing `stable` / `vX.Y.Z` and upper-branch fixes back to `main` (manual runbook)

- **`main` is the source of all accepted code:** channel branches get promotions via merge PRs; avoid direct commits on `alpha`/`beta`/`stable`. Promotion merge commits on channel branches do not carry new feature source absent from `main`. If a hotfix, build, or notes adjustment **is** committed directly on a channel branch (e.g. Beta QA hotfix on `beta`), it **must** be back-merged or cherry-picked via PR to `main` before/as part of new-train preparation — never left only on a channel branch.
- **Immediately after Stable `vX.Y.Z` publishes and verifies (or explicit maintainer decision to close an unreleased train):**
  1. Open a **sync PR merging published tag `vX.Y.Z` (or verified `stable` commit equal to that tag) into `main`**. This pulls the exact release commit, any release-prep/notes changes on `stable`, and all fixes promoted forward into `stable` into `main`.
  2. After sync PR merges, require ancestry check success and green `main` `package.yml` CI:

     ```bash
     git fetch origin --tags main alpha beta
     git merge-base --is-ancestor vX.Y.Z origin/main
     gh run list --repo sagnis/sagnis-dev --workflow package.yml --branch main --commit "$(git rev-parse origin/main)" --limit 5
     ```

  3. Run and attach the unmerged-commit report for `alpha` and `beta` vs `main` to the sync PR or closing comment:

     ```bash
     git log --oneline origin/main..origin/alpha
     git log --oneline origin/main..origin/beta
     # Helpful patch-equivalence view to separate pure promotion merges from real unmerged diffs:
     git cherry origin/main origin/alpha
     git cherry origin/main origin/beta
     ```

     **Never blindly merge unpromoted experimental commits from Alpha/Beta into the new train.** Explicitly back-merge/cherry-pick only intentional pending bugfixes or notes adjustments via reviewed PRs into `main`, and document any intentionally abandoned commits in the report as **excluded** (with reason).
  4. **Only after the sync PR merges and `main` CI is green**, merge the next **version-train allocation PR on `main`**: bump `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php` to the new base SemVer and create a **new** `docs/releases/<new-base>.md`. **Do not bump `SAGNIS_VERSION` on `main` while the current train is still open** — doing so risks later back-merges from channel branches reverting or conflicting with the bumped version.
  5. `docs/releases/X.Y.Z.md` is frozen historical on `main` once Stable `vX.Y.Z` is published — never edit it for later trains.
- **Manual vs automated honesty:** `release.yml` and branch rules implement forward promotion and Stable tag uniqueness. The manual-only `Post-Stable Main Sync` workflow validates the published tag, reports Alpha/Beta-only commits, and opens a reviewed sync PR; it never merges, tags, releases, or pushes directly to `main`.

### Canonical release ticket (`release` label, milestone: none)

- One open issue labeled **`release`**, with **no milestone**, per official release.
- Current planning-gate tickets:
  - **#67** — completed first Alpha build (closed by `verify`; gate milestone #3 renamed from `MVP` to **`alpha 1.0.0 1`**).
  - **#100** — completed second/signed-native Alpha build (closed by `verify`; gate milestone #5 renamed from `alpha.2` to **`alpha 1.0.0 2`**).
  - **#177** — Alpha 5 build on the `1.0.0` train (`alpha 1.0.0 5` planning gate; **closed after verification**).
  - **#256** — completed Alpha 8 build (`1.0.0-build.20261228121011`, `alpha 1.0.0 8` planning gate; closed by `verify`).
  - **#283 / #287 / #289** — completed follow-up Alpha Multisite Playground fix builds on the `1.0.0` train (all closed by `verify`).
  - **#325** — completed Alpha 9 build (`1.0.0-build.20261230104441`, closed by `verify`).
  - **#363** — completed Alpha 10 build (`1.0.0-build.20261231084507`, closed by `verify`; gate `alpha 1.0.0 10`). Current published Alpha is `1.0.0-build.20261231084507` (from #363). For future builds always open a fresh `release` ticket rather than reusing a closed ticket.
  - **#102** — first Beta-channel build (`beta.1` planning gate).
- Milestone names (`alpha 1.0.0 1`, `alpha 1.0.0 2`, `alpha 1.0.0 3`, `beta.1`, or future renamed gates) are **planning labels**, not product versions. Completed gates are closed on GitHub and renamed to the `alpha 1.0.0 <N>` pattern. Because `alpha 1.0.0 <N>` titles contain spaces, always quote the `gh` `-f` argument as `-f "check_milestone=<active-gate-title>"`. `release.yml` `check_milestone` input defaults to `'none'` (never silently uses a closed/old milestone name); pass the active gate explicitly for real releases and gate dry runs.
- Pass the ticket number explicitly as `release_issue`. `release.yml` refuses `0`, `#2`, pull requests, and issues missing the `release` label.
- **Only the `verify` job** comments on and closes `release_issue`, after non-draft publication and public verification. Exactly one `gh issue close` exists in the workflow and closes only `"${RELEASE_ISSUE}"`. It never closes #2, #97, or any gate issue.
- Do not add a `release` ticket to its own gate milestone: its emptiness check would self-block forever.

### Shared release notes file

- Shared train notes live at **`docs/releases/<base>.md`** (active `1.0.0` train: [`docs/releases/1.0.0.md`](docs/releases/1.0.0.md)) and must exist and be non-empty before a non-`dry_run` release.
- **Committed shared notes vs published GitHub Release notes (never confuse them):**
  - `docs/releases/<base>.md` on `main` is the **train-level shared notes source** for all builds of base `<base>` (multiple Alpha builds, Beta builds, and final Stable). While the train is still **prerelease**, maintainers may update it via reviewed PRs on `main` (for example adding signed native updates for later `1.0.0` builds while clearly noting first Alpha `1.0.0-build.20261223202905` was manual-only).
  - At each release build, `release.yml` copies `docs/releases/<base>.md` to a temporary `NOTES_OUT` file and appends a temporary **Build identity and verified checksum** block (channel, stage, base, artifact version, Build ID, source commit, WordPress tag/commit, Gutenberg commit/digest, and ZIP SHA-256) only in the Draft notes. `SAGNIS.md`/notes markdown never hardcode release ZIP SHA-256 digests.
  - **Already published GitHub Release notes are immutable and are never modified.** `release.yml` never edits non-draft releases (and refuses existing non-draft tags outright); its notes snapshot on `v1.0.0-build.20261223202905` remains the manual-only historical text forever even when `docs/releases/1.0.0.md` on `main` evolves.
- Shared `docs/releases/<base>.md` is **frozen at Stable publication** (`v<base>` non-draft): from that moment it is frozen historical notes on `main` and is **never edited for later trains**. The next train creates its own new `docs/releases/<new-base>.md` after the post-Stable sync PR merges. (In addition, `release.yml` never edits published GitHub Release notes on non-draft releases.)

### Channel changelogs

Channel changelogs are maintained separately from train-level release notes:

- [`docs/changelogs/alpha.md`](changelogs/alpha.md) records every published
  Alpha build, including iterative builds on the same base version.
- [`docs/changelogs/beta.md`](changelogs/beta.md) records only published Beta
  builds and Beta-specific stabilization.
- [`docs/changelogs/stable.md`](changelogs/stable.md) records only Stable
  releases and their user-facing release summaries.

The `Unreleased` section of the target channel changelog is a required
pre-release process node. Before **every** Alpha, Beta, or Stable release:

1. Review merged changes since the previous release on that channel.
2. Update the target channel's `Unreleased` section with user-visible changes.
3. Move those entries out of `Unreleased` into a single new section for the
   build being cut. Because `release.yml` assigns the UTC Build ID only when the
   run starts, use a clear placeholder or scope heading such as
   `## Alpha 10 build on the 1.0.0 train (build ID assigned at release time)`
   (or `## Beta 1 ...`). Already-published sections must use the exact published
   format `## <artifact_version> — <YYYY-MM-DD>` (for example
   `## 1.0.0-build.20261231084507 — 2026-12-31`) so they are never treated as
   unfinalized candidates.
4. Include the changelog update in the release-prep PR and verify that it
   matches the release scope.

**Enforced by `release.yml` (not memory):**

- **Pre-release gate (`build` job `gates` step):** for `alpha`, `beta`, and
  `stable` channels, `release.yml` runs
  `php tools/release/finalize-changelog.php --check-prep --file=docs/changelogs/<channel>.md`.
  Real (non-dry-run) releases **fail before building or drafting** if the
  channel changelog is missing/empty, if `## Unreleased` still contains bullet
  entries, or if there is no unambiguous unfinalized target section to record
  the build (multiple non-published sections require exactly one placeholder
  heading such as `build ID assigned at release time`). `dry_run=true` downgrades
  these failures to warnings. The gate also warns when `docs/releases/<base>.md`
  still contains `assigned at release time` or `later Alpha builds on this
  train` phrasing — update that shared notes block before dispatch (or edit
  Draft notes during the approval review) so published notes describe the right
  current build.
- **Post-release finalization (`changelog-sync` job):** after `verify` passes
  public verification of a non-dry-run `alpha`/`beta`/`stable` release,
  `changelog-sync` runs on `main` (`continue-on-error: true`, never touching the
  release tag or published assets, never running on dry runs). It runs
  `tools/release/finalize-changelog.php` with the exact `artifact_version` and
  the Build ID's UTC date to rewrite the target section heading to
  `## <artifact_version> — <YYYY-MM-DD>`, pushes branch
  `chore/changelog-<tag>`, and opens a PR to `main` (idempotent — it skips PR
  creation when the exact build heading already exists, so it never clobbers
  later pending sections). **Maintainers must review and merge that auto-opened
  changelog PR on `main` after its required checks pass.** If organization
  settings block Actions from creating PRs, the job pushes the branch anyway
  and writes the compare URL plus exact manual `gh pr create` command to the
  workflow run summary and a `::warning::` annotation. `main` then carries the
  finalized section into subsequent promotions to release branches.

Do not use one channel's changelog as a substitute for another's. A promotion
may carry the relevant user-visible change forward, but the receiving channel
must still have its own entry.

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
2. Target gate milestone (e.g. `alpha 1.0.0 3` or `beta.1`) has **zero open issues** by counter and direct query.
3. Source branch (`alpha`, `beta`, or `stable`) contains the release-prep commit merged via approved PR and has green `package.yml` on its tip.
4. `version` input is the exact base `SAGNIS_VERSION` on that branch, `docs/releases/<base>.md` exists and is non-empty, and the target channel changelog has been updated. In `docs/releases/<base>.md`, promote the scope of the build being cut into the `Current published` block (moving the previous build to a Historical block) **before** dispatching `release.yml` — the Draft notes snapshot `docs/releases/<base>.md` verbatim and published notes are immutable.
5. The target channel changelog was reviewed, moved out of `Unreleased` into one unfinalized build section (placeholder heading allowed; `release.yml` `gates` enforces empty `Unreleased` bullets and `--check-prep` passes locally with `php tools/release/finalize-changelog.php --check-prep --file=...`), and included in the release-prep PR:
   - Alpha → [`docs/changelogs/alpha.md`](changelogs/alpha.md)
   - Beta → [`docs/changelogs/beta.md`](changelogs/beta.md)
   - Stable → [`docs/changelogs/stable.md`](changelogs/stable.md)
6. Release notes match real merged scope and policy:
   - later signed builds of the `1.0.0` train (from the signed-updates Alpha build after #6/#96): Ed25519-signed channel pointers and build manifests, exact channel subscriptions with origin-derived default, native 1-click verified updates and DB-schema-guarded rollback, manual verified ZIP + `.zip.sha256` fallback always available, offline `verify-manifest.php`, Sagnis auto-updates opt-in OFF by default (Stable patch-only on same minor), WordPress.org core replacement/version checks/auto-updates blocked, plugin/theme updates from WordPress.org independent, zero plugins bundled, and native `sodium` recommended with bundled `sodium_compat` fallback (Playground supported);
   - first published Alpha `v1.0.0-build.20261223202905` (historical, already published — do not rewrite its published notes): manual verified channel ZIP/checksum links only; shared train notes must clearly distinguish this first manual build from later signed builds of base `1.0.0`;
   - localization: stock core language packs restored (never claimed as Sagnis innovation), `sagnis` and `sagnis-admin` domains, scoped brand tokens on `gettext` translations, normal English source fallback when a Sagnis catalog is absent (Sagnis catalogs are initially shipped for `lt_LT`, `es_ES`, and `ar`, with normal English fallback);
    - roadmap items (#368 template post autosync and #28 upstream auto tracking) remain labeled roadmap, never claimed shipped; native multilingual content publishing (#49) ships **starting in Alpha 11 builds on the `1.0.0` train** (never claim it in Alpha 10 `1.0.0-build.20261231084507` or earlier builds, and keep interface `sagnis`/`sagnis-admin` catalogs distinct from per-blog `WPLANG` content locales); the Multisite foundation is shipped on fresh native and Playground/SQLite installs since Alpha 8 (current build `1.0.0-build.20261231084507` includes its Playground fixes and Alpha 9/10 hardening), and initial Sagnis locale catalogs for `lt_LT`, `es_ES`, and `ar` **are** shipped since Alpha 4 (#6 signed updates **are** shipped on this train from `1.0.0-build.20261223233242` onward).
7. Run localization smoke on the built package: switch to a locale with an official WordPress pack and verify core UI translates while Sagnis branding and domain fallbacks behave as documented.
8. A new canonical release ticket must be open with `release` label and `milestone: none` for each future release (`#67`, `#100`, `#177`, `#256`, and `#289` are historical closed Alpha tickets). Never pass `#2`, `#97`, a closed release ticket, or a pull request as `release_issue`.

## 4. Safe pipeline dry runs

Dry runs never create a tag, Draft release, published release, issue comment, or issue close. They upload the ZIP and `.sha256` as workflow artifacts for 14 days.

Main development dry run (allowed on `main`, uses active train base `1.0.0` and a supplied release ticket without closing anything or requiring milestone gate pass — `dry_run=true` makes gate failures warnings only):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref main \
  -f version=1.0.0 \
  -f release_issue=<open-release-ticket> \
  -f dry_run=true \
  -f check_milestone=none
```

Future Alpha planning-gate dry run on `alpha` after promotion, using the active gate and a new release ticket (`version=1.0.0` stays fixed on this train; quote milestone titles with spaces):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=1.0.0 \
  -f release_issue=<open-release-ticket> \
  -f dry_run=true \
  -f "check_milestone=<active-gate-title>"
```

Watch a run:

```bash
gh run list --repo sagnis/sagnis-dev --workflow release.yml --limit 5
gh run watch <run-id> --repo sagnis/sagnis-dev --exit-status --interval 15
```

## 5. Real release run (explicit maintainer approval only)

First Alpha (`v1.0.0-build.20261223202905`, ticket `#67`) is already published and closed — never re-run it or pass `#67` or closed `#100` as `release_issue`.

Future signed Alpha build on the `1.0.0` train (new release ticket and active gate, base `version=1.0.0` unchanged while the train remains open, `--ref alpha` — tag and Build ID are generated by the workflow as `v1.0.0-build.<UTC>` with `prerelease: true`):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref alpha \
  -f version=1.0.0 \
  -f release_issue=<open-release-ticket> \
  -f dry_run=false \
  -f "check_milestone=alpha 1.0.0 5"
```

Historical completed Alpha invocations (never re-run — tickets closed and milestones renamed/closed): first Alpha used `release_issue=67` (`MVP`, now `alpha 1.0.0 1`); second Alpha used `release_issue=100` (`alpha.2`, now `alpha 1.0.0 2`).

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
3. `verify` checks public 4-asset downloads, pinned-key signatures, discovery, and closes only `release_issue`; `mirror-metadata` independently mirrors the signed JSON files to `update-metadata` (and never modifies official release assets). The non-blocking `changelog-sync` job then opens a changelog PR on `main` (`chore/changelog-<tag>`) finalizing the published build heading — merge it after checks pass (or follow the manual `gh pr create` command in the run summary if Actions PR creation was blocked).
4. Trigger/review the website update. `release.yml` `verify` job attempts automatic dispatch of website `update-release-links.yml` with `version` (base, `1.0.0`), `tag` (exact full published tag, e.g. `v1.0.0-build.<UTC>`), and `channel` (`alpha`), `mode` defaulting to `release` on the website workflow. If dispatch token is absent/fails or for manual runs, run with the **exact full tag from workflow output** (never guess the UTC digits — read from the workflow summary, GitHub Releases page, or `gh release list`):

   ```bash
   # Find exact published full tag for base 1.0.0 (example value shown; use real tag):
   gh release list --repo sagnis/sagnis-dev --limit 5

   gh workflow run update-release-links.yml --repo sagnis/website \
     -f mode=release \
     -f version=1.0.0 \
     -f tag=v1.0.0-build.<exact-UTC-from-workflow> \
     -f channel=alpha
   # Optional: add -f require_signed=true to fail unless manifest.json + channel-pointer.json are present (expected for post-#6 releases).
   ```

   Review and merge the website PR. Signed assets are published verbatim to `updates/builds/<artifact_version>.json` and `updates/channels/alpha.json`, unsigned manual feed `updates/manual/alpha.json` is updated for legacy clients, and website `release.json` gets `update_mode: signed-native` when the current hero release has both signed assets (current build `1.0.0-build.20261231084507` is `signed-native`; historical first Alpha entries in manual feeds keep manual capability). Also ensure pre-signing manifest backfill (§10.1 — first Alpha `1.0.0-build.20261223202905` backfill is already complete and live) and pointer freshness (§10.2) are maintained.

## 6. Website channel feeds and links

Pre-signing clients read **unsigned manual download feeds** (distinct from signed `/updates/channels/` pointers):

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

> Full security architecture, threat model, Sodium backends, sequence/yank rules, rollback DB guard, and telemetry table: [`docs/core-updates.md`](core-updates.md).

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

### 10.1 Backfill the first published Alpha build (completed — kept as runbook reference)

**Completed:** first Alpha `v1.0.0-build.20261223202905` signed manifest backfill has been run and merged; its verbatim signed manifest is live at `https://sagnis.org/updates/builds/1.0.0-build.20261223202905.json` and `update-metadata/1.0.0-build.20261223202905.json` and verified offline with `verify-manifest.php`. Keep this procedure as reference for any pre-signing builds.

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

   Approve `release` on the run page — until unattended refresh via #143 follow-up automation exists, a maintainer must approve the scheduled Mon/Thu runs (or trigger this run manually) within the ≤7-day window so `alpha` (and later `beta`/`stable`) pointers never expire after 14 days. The workflow attempts to dispatch website `mode=refresh` automatically when `SAGNIS_WEBSITE_ACTIONS_TOKEN` is set; otherwise (or to run manually) run:

   ```bash
   gh workflow run update-release-links.yml --repo sagnis/website \
     -f mode=refresh \
     -f channels=alpha,beta,stable
   ```

   (`mode: sync` on the website script is an alias of `refresh`.) Refresh mode fetches public `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<pointer-key>-latest.json` URLs unauthenticated (no cross-repo secret needed for reads), verifies structure and non-regression against existing website pointers, writes raw bytes verbatim into `updates/channels/<pointer-key>.json`, and opens a website PR. Also available in refresh mode: `manifests=<artifact1>,<artifact2>` to mirror immutable backfilled build manifests into `updates/builds/` verbatim (still never touching hero CTA or manual feeds).
