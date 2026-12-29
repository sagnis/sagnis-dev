# Sagnis versioning, rollout channels, and upstream release strategy

**Status:** Canonical rollout and version-train model (first Alpha build `1.0.0-build.20261223202905` published; `1.0.0` train active; signed native updater #6 merged for next `1.0.0` Alpha build)
**Date:** 2026-12-23  
**Scope:** Sagnis product versioning, Alpha/Beta/Stable rollout branches, build identity, WordPress/Gutenberg integration, signed update discovery, release automation, and website publication.

This document is the canonical target architecture. The GitHub issue and milestone model was aligned to it on 2026-12-23; repository code and automation migrate to it in sequenced implementation tickets. Where current code differs, this document is authoritative and legacy release paths must not be used to cut new public releases.

## 1. Executive summary

Sagnis has two independent sources of change:

1. **Sagnis feature development**, which graduates through rollout rings:
   `main → Alpha → Beta → Stable`.
2. **WordPress Core and Gutenberg updates**, which arrive independently and are integrated separately into every supported branch, then released to all channels in a coordinated operation.

A channel is therefore **not part of the product version**. It is a subscription that controls which branch's verified build a site receives.

Three identifiers are kept separate:

- **Product version:** SemVer, such as `1.2.1`.
- **Build ID:** an immutable artifact identifier, such as `20261223142500` plus source commit metadata.
- **Channel:** `alpha`, `beta`, or `stable`, held in signed channel-pointer metadata rather than in the product version.

The same product version and, ideally, the exact same commit and ZIP artifact graduate between channels. Upstream updates do not wait for that graduation: the verified upstream delta is applied independently to every supported branch, with each branch receiving the appropriate major/minor/patch bump.

Sites follow their selected channel's signed pointer. Versions are compared within a channel's lineage, not as one global cross-channel ordering.

**Version-train rule (see §3.5, authoritative):** one base SemVer `X.Y.Z` is one version train. It starts on `main`, produces **multiple immutable Alpha builds** and **multiple Beta builds** (all carrying base `X.Y.Z` and distinct UTC Build IDs), and ends in **exactly one Stable release** `vX.Y.Z`. Iterative Alpha/Beta fixes never bump `SAGNIS_VERSION` inside an unreleased train.

## 2. Goals and non-goals

### Goals

- Let users choose how quickly they receive new Sagnis features.
- Deliver upstream security and maintenance updates promptly on every supported channel.
- Keep SemVer meaningful: a patch never contains an upstream minor or major change.
- Preserve each branch's Sagnis feature set when integrating upstream changes.
- Promote the exact tested artifact through rollout rings whenever possible.
- Keep WordPress and Gutenberg provenance explicit and independently auditable.
- Keep published artifacts immutable and support verified rollback.
- Retain human approval for every official publication; upstream automation never auto-tags or auto-publishes.

### Non-goals

- Encoding `alpha`, `beta`, or `stable` in `SAGNIS_VERSION`.
- Treating a numerically higher release on another channel as an automatic upgrade.
- Creating an LTS program or promising indefinite old-branch maintenance.
- Allowing WordPress.org core packages to overwrite Sagnis.
- Automatically merging upstream changes without review and branch-specific verification.

## 3. Core model

### 3.1 Branches and channels

| Branch | Audience | Publication rule |
| --- | --- | --- |
| `main` | Developers and CI | Development builds only; never an official site update offer |
| `alpha` | Alpha subscribers | Frequent verified builds; every head intended to be testable |
| `beta` | Beta subscribers | Builds that passed Alpha verification |
| `stable` | Stable subscribers | Only fully verified builds; every publication has a unique stable tag |
| `maint/X.Y` | Previous stable-minor users during support window | Critical maintenance/security changes only |

Sagnis has **no RC channel and no RC stage**. Channels and build stages are strictly `alpha`, `beta`, or `stable` (upstream WordPress's own RC tags remain ignored during upstream integration).

Channel subscriptions are exact:

- Alpha sites follow the Alpha pointer.
- Beta sites follow the Beta pointer.
- Stable sites follow the Stable pointer for their supported line.
- Moving between channels is an explicit administrator decision, not a side effect of an ordinary update.

### 3.2 Product version, build ID, and channel

A running installation exposes all three separately:

```text
Product version: 1.2.1
Build ID:        20261223142500
Source commit:   ea65f6d92429ea89cd0e348554345b89b60ada4a
Channel:         alpha
WordPress:       7.2.1 / source tag and full commit
Gutenberg:       full source commit and verified artifact digest
```

Recommended full prerelease artifact syntax:

```text
1.2.1-build.20261223142500
```

This is valid SemVer prerelease syntax, does not encode a channel, and permits multiple immutable builds of one prospective product version. The runtime product version remains `1.2.1`; Build ID is separate metadata. An alternative using `+build.<id>` is possible but is not recommended because SemVer ignores build metadata for precedence and `+` complicates URLs and tags.

Stable publication uses the plain, unique version:

```text
v1.2.1
```

A stable version has exactly one official artifact. Prerelease versions and Build IDs are never reused.

### 3.3 UI rendering and compact presentation

The canonical artifact version retains the full UTC build timestamp:

```text
1.2.1-build.20261223142500
```

Long-form versions are valuable in tags, assets, manifests, support, and diagnostics. They do not need to dominate ordinary UI. Rendering is derived from structured version metadata, never from arbitrary character truncation:

| Location | Recommended rendering |
| --- | --- |
| Updates card | `Sagnis 1.2.1` with an `Alpha`, `Beta`, or `Stable` badge; build details available in an expandable section |
| About page | `1.2.1` plus channel badge and optionally a short commit SHA |
| Admin footer | `Release 1.2.1 · Alpha`, `Release 1.2.1 · Beta`, or `Release 1.2.1 · Stable`, followed by the existing WordPress compatibility information |
| Stable installation | `Sagnis 1.2.1`; no build badge required |
| Website hero/download CTA | `Download Sagnis 1.2.1` with the current channel/stage shown separately |
| Rollback/build selector | Base version plus a human-readable build date/time or short SHA; full artifact version available in the details |
| Site Health, diagnostics, support export, WP-CLI verbose output | Full artifact version, Build ID, source commit, UTC build time, and WordPress/Gutenberg locks |
| GitHub tags, release assets, signed manifests, checksum instructions | Full canonical artifact version |

Implementation rules:

- The admin footer always denotes the effective update channel, including `Stable`. For example: `Release 1.2.1 · Alpha · WordPress 7.2.1 compatibility`.
- If the channel that supplied the installed build differs from the site's current update subscription, distinguish them rather than displaying a misleading single label: `Release 1.2.1 · Alpha build · Stable updates`. Record the installed build's originating channel (`channel_origin`, strictly `alpha|beta|stable`, never `rc`) in verified installation metadata; do not infer it from the product version. `sagnis_origin_channel()` reports only this raw originating channel; `sagnis_get_update_channel()` resolves the effective subscription (see §6.6) without recursion between these helpers or `sagnis_version_metadata()`.
- When neither `SAGNIS_UPDATE_CHANNEL` nor a valid saved `sagnis_update_channel` option is set, the Updates card and compact channel labels reflect the origin-derived default subscription and label it as a default (for example `Current default: Alpha`), explaining that offers come from that channel because the site was installed from it and can be overridden with an explicit save.
- Footer channel and stage labels use the `sagnis-admin` text domain and remain present in Sagnis, stock, and custom branding modes because they report functional update state rather than promotional branding.
- Keep `version`, `build_id`, `built_at`, `source_commit`, `channel`, and `stage` as structured fields.
- Use central formatters for base, contextual, and full rendering; do not scatter `substr()` calls through templates.
- Do not shorten by removing significant digits from the timestamp. Use the base version or a deliberately formatted date instead.
- Do not hide information needed to distinguish two builds behind a hover-only tooltip. Use visible secondary text or an accessible `<details>` disclosure.
- Localize human-readable dates and labels through the appropriate Sagnis text domain; the canonical artifact version itself remains ASCII and UTC-based.
- Full diagnostic strings must wrap safely without causing horizontal overflow at mobile widths, including 360px and RTL layouts.
- Stable promotion may omit the build badge in ordinary UI while retaining the same full Build ID and provenance in diagnostics and manifests.

### 3.4 Normal Sagnis feature graduation

Example before a normal graduation:

| Branch | Current state |
| --- | --- |
| `main` | `1.4.0` development |
| `alpha` | `1.3.0-build.20261220…` |
| `beta` | `1.2.0-build.20261218…` |
| `stable` | `1.1.0` |

After each ring accepts its next candidate:

| Branch | New state | Source |
| --- | --- | --- |
| `main` | Starts the next appropriately bumped development version | New development |
| `alpha` | `1.4.0-build.<new>` | Previous `main` |
| `beta` | `1.3.0-build.<same-or-promoted>` | Previous Alpha |
| `stable` | `1.2.0` | Previous Beta, tagged `v1.2.0` |

Rules:

- A version does not change merely because it moves between channels.
- Normal promotion uses the exact same commit and, wherever practical, byte-identical ZIP and SHA-256.
- `main` never merges directly into Stable.
- Beta changes are limited to stabilization and required fixes.
- A hotfix introduced on any branch is merged forward/back into every other relevant branch so fixes are not lost during later promotions.
- If an emergency train overtakes a prerelease candidate, that candidate may be superseded and rebased into a new build/version. Published prerelease artifacts remain immutable; stable versions are permanent promises.

### 3.5 Version-train lifecycle (canonical)

A **version train** is a single base product SemVer `X.Y.Z` (`SAGNIS_VERSION`) and its complete lifecycle from development on `main` through prerelease channels to its single Stable publication. This section supersedes any ambiguous wording elsewhere suggesting that every Alpha iteration, Beta promotion, or upstream patch on an unreleased train bumps `SAGNIS_VERSION`.

Lifecycle summary:

```text
main (new train X.Y.Z allocated on main; docs/releases/X.Y.Z.md shared notes)
   │  promotion PRs (multiple over train's life)
   ▼
alpha  (multiple immutable builds: vX.Y.Z-build.<UTC1>, vX.Y.Z-build.<UTC2>, …; prerelease: true)
   │  promotion PRs of verified candidates
   ▼
beta   (multiple builds of same base X.Y.Z: vX.Y.Z-build.<UTC3>, …; prerelease: true)
   │  final promotion PR + explicit maintainer release approval
   ▼
stable (exactly ONE official release for X.Y.Z: tag vX.Y.Z, prerelease: false; version closed forever)
   │
   ▼
main   (next change opens a NEW train: X.Y.(Z+1), X.(Y+1).0, or X+1.0.0)
```

Rules:

1. **Train allocation on `main`:** a new train's base SemVer `X.Y.Z` is allocated on `main` per change rules relative to the previous release train — feature changes bump minor (`X.(Y+1).0`), maintenance/security fix trains bump patch (`X.Y.(Z+1)`), breaking public compatibility changes bump major (`(X+1).0.0`). Upstream WordPress/Gutenberg baseline changes follow the upstream bump policy below and open a new target train when a new minor/major baseline train is required. Train code, `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php`, and shared train notes `docs/releases/<X.Y.Z>.md` land on `main` via reviewed PRs. `main` CI packages are **test builds only**, never official channel releases (`release.yml` refuses non-dry-run releases from `main`).
2. **Multiple Alpha builds per train:** `alpha` receives multiple immutable builds of the **same base version** over the train's life (`<base>-build.<UTC1>`, `<base>-build.<UTC2>`, …, tags `v<base>-build.<UTC>`, `prerelease: true`, pointer `channel: alpha`). Changes reach `alpha` via promotion PRs from `main`. Iterative Alpha fixes produce a **new Build ID** (new tag and new ZIP), **not** a bumped `SAGNIS_VERSION`.
3. **Multiple Beta builds per train:** `beta` likewise receives multiple builds of the same base version promoted from verified Alpha candidates via promotion PRs (`channel: beta`, `stage: beta`, `prerelease: true`, tag `v<base>-build.<UTC>`). Promotion never changes the base version and never appends `-alpha`, `-beta`, or `-rc` to `SAGNIS_VERSION`.
4. **Actual `release.yml` build identity behavior:** each `release.yml` run on `alpha` or `beta` builds the branch commit in that run and assigns a **fresh UTC Build ID** (`date -u +%Y%m%d%H%M%S`) and full artifact version `<base>-build.<UTC>`. Even when promoting a candidate whose features were already tested on Alpha, our branch-based `release.yml` produces its own branch build with a new Build ID (base version unchanged). Promoting a verified pointer target without rebuilding is supported by the pointer model (same immutable build manifest artifact can be referenced by another channel's signed pointer once explicitly authorized), but `release.yml` branch runs themselves always build their branch commit with a new UTC Build ID. Published artifacts and Build IDs are never reused or overwritten.
5. **Exactly one Stable release per base version:** `stable` publishes **one** official non-draft release per base `X.Y.Z`: plain tag `vX.Y.Z`, `prerelease: false`, artifact version `<base>`, assets `sagnis-<base>.zip` and `sagnis-<base>.zip.sha256` (plus the signed `manifest.json` and `channel-pointer.json` pair — see release asset conventions). Once `vX.Y.Z` exists as a non-draft GitHub release, version `X.Y.Z` is **closed forever**: never re-released, never rebuilt under the same tag on Stable. `release.yml` enforces this at build time: its Draft creation step checks `gh release view "${TAG}"` and exits 1 if `isDraft` is not `true` ("Release ${TAG} already exists as a NON-DRAFT release. Refusing to modify or replace published releases."); it only refreshes an existing Draft on the exact current commit. Repository ruleset `30358011` additionally blocks non-fast-forward updates and branch deletion on release branches.
6. **After Stable `X.Y.Z` ships, the next change opens a new train on `main` — only after back-to-`main` synchronization (§3.6):** first run the manual post-Stable sync PR (`vX.Y.Z` tag → `main`, ancestry check, and Alpha/Beta unmerged-commit audit in §3.6), then merge the version-train allocation PR on `main` bumping `SAGNIS_VERSION` — next maintenance/fix or servicing train `X.Y.(Z+1)`, next feature train `X.(Y+1).0`, breaking train `(X+1).0.0`. Never bump `SAGNIS_VERSION` on `main` while the current train is still open. That new train also propagates through multiple Alpha builds → multiple Beta builds → **one** new Stable release. This includes **post-Stable upstream WordPress/Gutenberg patches**: a WordPress `7.2.0 → 7.2.1` patch after Stable `v1.0.0` opens a new patch train on `main` (for example Sagnis `1.0.1` with `SAGNIS_VERSION = 1.0.1`), can be fast-tracked through rapid Alpha builds and Beta builds of `1.0.1`, and ends in **one** new Stable release `v1.0.1` — never a second release or rebuilt tag of `v1.0.0`.
7. **Unreleased active trains and upstream deltas:**
   - Upstream **patch** integration into an **unreleased active** `X.Y.Z` train stays inside the **same base version train**: it lands on `main` and propagates as new Alpha/Beta builds (new UTC Build IDs) with unchanged `SAGNIS_VERSION`, while signed manifest `change` metadata still records the upstream `patch` classification accurately.
   - Upstream **minor or major** baseline upgrades require deliberate new target train allocation on `main` (never smuggled into a patch or hidden inside a Beta promotion of an unrelated train). For prerelease trains, maintainers explicitly decide whether the active train's target baseline moves (re-allocating `SAGNIS_VERSION` on `main` only as an explicit maintainer re-baseline of that still-unreleased train, distinct from normal iteration or from opening the *next* train after Stable, which follows §3.6) or a new train is opened; committed train notes record the exact upstream tag/commit transition for every build.
8. **Shared notes vs immutable published notes:** `docs/releases/<base>.md` on `main` is the **shared train notes source** for all builds of base `<base>` (multiple Alpha builds, multiple Beta builds, and Stable). It may be updated via reviewed PRs on `main` **while the train is still prerelease** so later builds document real capabilities. It is **frozen at Stable publication** and never edited after Stable `v<base>` publishes. Separately, **published GitHub Release notes** on non-draft GitHub releases are immutable snapshots: `release.yml` copies `docs/releases/<base>.md` into a temporary Draft file and appends a build-identity/SHA-256 block, and never modifies non-draft release notes. First published Alpha `v1.0.0-build.20261223202905` keeps its historical published GitHub Release notes even though `docs/releases/1.0.0.md` on `main` now documents the whole `1.0.0` train including later signed builds.
9. **Per-artifact capability (`update_mode`):** two builds on the same base train can have different update capabilities. For example first Alpha `1.0.0-build.20261223202905` updates manually (`update_mode: manual`, no signed release assets), while later `1.0.0-build.<new>` builds support signed native updates (`update_mode: signed-native`, with `manifest.json` and `channel-pointer.json` assets). Clients discover capabilities via signed pointers/manifests; the website derives `update_mode` **per release record from actual release assets** (never from base version alone), and never rewrites old `1.0.0-build.20261223202905` copy to claim native updates.

### 3.6 Post-Stable synchronization back to `main` before opening a new train

**Question answered:** *How does `main` get all the changes from upper channels before starting a new train?*

1. **Normal rule — `main` is the source of all accepted code changes.** Channel branches (`alpha`, `beta`, `stable`) receive code via promotion merge PRs from lower branches (`main → alpha`, `alpha → beta` or reviewed candidate PRs, `beta → stable`); avoid direct code commits on channel branches. Merge commits created by promotions on channel branches do not introduce feature source that was not already on `main`. **Exception handling:** if a hotfix, notes adjustment, or release/build adjustment *is* committed directly on a channel branch (for example a Beta-only QA fix committed to `beta`, or a release-prep commit merged only into `alpha`/`stable`), it **must** be back-merged or cherry-picked via PR into `main` **before** (or as part of) the new-train preparation. Accepted fixes are never left living only on a channel branch.
2. **When to run post-Stable synchronization:** immediately after Stable `vX.Y.Z` is published and verified (or on an explicit maintainer decision to close an unreleased train). Steps:
   - **Sync PR `vX.Y.Z` tag → `main`:** open a PR merging the published Stable tag `vX.Y.Z` (or verified `stable` branch commit equal to that tag's commit) into `main`. This brings into `main` the exact release commit, any release-prep/notes changes merged into `stable`, and all fixes promoted forward into `stable` (plus earlier forward-merge topology). Resolve any merge conflicts by PR review without reverting accepted `main` or release fixes.
   - **Ancestry and CI gate:** after the sync PR merges, verify tag ancestry and green `main` CI:

     ```bash
     git fetch origin --tags
     git fetch origin main
     git merge-base --is-ancestor vX.Y.Z origin/main && echo "vX.Y.Z is an ancestor of origin/main"
     # Confirm latest origin/main commit has green package.yml CI:
     gh run list --repo sagnis/sagnis-dev --workflow package.yml --branch main --commit "$(git rev-parse origin/main)" --limit 5
     ```

   - **Audit Alpha/Beta commits not yet in `main`:** run and attach to the sync/closing PR (or a closing tracking comment) the commit lists present on `alpha` and `beta` but **not** in `main`:

     ```bash
     git fetch origin alpha beta
     git log --oneline origin/main..origin/alpha
     git log --oneline origin/main..origin/beta
     ```

     Do **not** blindly merge unreviewed or unpromoted experimental commits from `alpha`/`beta` into the next train. For each listed commit, explicitly decide and record: (a) intentional pending bugfix, docs/notes adjustment, or release adjustment → back-merge or cherry-pick via reviewed PR into `main` **before** train allocation; or (b) intentionally abandoned/superseded experiment → document explicitly in the sync report as **excluded** and why. Also account for promotion merge commits already represented by their source changes on `main` (`git cherry origin/main origin/alpha` / patch-id comparison is a helpful complement to distinguish merge topology from unmerged patches).
   - **Only after sync merges and CI passes, allocate the next train on `main`:** merge the **next version-train allocation PR on `main`** that changes `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php` from the closed base to the new base SemVer and creates a **new** `docs/releases/<new-base>.md` file (leaving `docs/releases/<X.Y.Z>.md` untouched). **Do NOT bump `SAGNIS_VERSION` on `main` for the next train while the current train is still open** — keeping `main`'s base version equal to the active train until its Stable closes and syncs prevents later back-merges from accidentally reverting a bumped base version (or producing version conflicts on `brand.php`).
   - **Freeze shared notes at Stable:** once Stable `vX.Y.Z` is published (non-draft), `docs/releases/X.Y.Z.md` becomes **frozen historical release notes on `main`** — never edit it for later trains. The next train creates its own `docs/releases/<new-base>.md`.
3. **Honest automation boundary (manual today):** today `release.yml`, protected branch rules (ruleset `30358011`), and `package.yml` implement **forward promotion**, branch-tip CI, and **Stable tag uniqueness / non-draft immutability**. The post-Stable `vX.Y.Z` tag → `main` sync PR, `git merge-base --is-ancestor` check, and Alpha/Beta unmerged-commit audit report are **manual maintainer runbook steps** documented here — **no automated post-Stable sync workflow exists today**. Future automation is suitable for #28 or a dedicated follow-up workflow once designed and tested; maintainers must run and record these steps manually for now.

## 4. Version-bump contract

### 4.1 Required bump

When allocating a **new** version train on `main` (§3.5) — or determining the base SemVer bump needed relative to the prior release train — compute the largest bump required by all changes entering that new train (this does **not** mean bumping `SAGNIS_VERSION` on each Alpha build of an already-open train):

```text
release bump = max(
  Sagnis change bump,
  WordPress change bump,
  Gutenberg change bump
)
```

| Change | Sagnis bump on every affected branch |
| --- | --- |
| Sagnis-only backward-compatible bug/security fix | Patch |
| Sagnis backward-compatible feature | Minor |
| Sagnis public compatibility break | Major |
| WordPress/Gutenberg patch-level maintenance or security release | Patch |
| WordPress/Gutenberg minor/feature release | Minor |
| WordPress/Gutenberg major or compatibility-breaking release | Major |

Consequences:

- An upstream patch may appear in a Sagnis patch.
- An upstream minor never appears in a Sagnis patch.
- An upstream major never appears in a Sagnis patch or minor.
- A Sagnis patch may include an upstream patch, so it does not necessarily mean the WordPress source tag is unchanged.
- The release notes and signed manifest always show the exact upstream transition, regardless of numeric bump.
- If upstream's marketing version and actual compatibility impact differ, maintainers classify the release conservatively and record the decision.

### 4.2 Upstream patch example

Before WordPress `7.2.0 → 7.2.1`:

| Branch | Before |
| --- | --- |
| `main` | `1.3.0` development |
| `alpha` | `1.2.0-build.A` |
| `beta` | `1.1.0-build.B` |
| `stable` | `1.0.3` |

After the coordinated upstream patch release:

| Branch | After | Sagnis feature lineage preserved |
| --- | --- | --- |
| `main` | `1.3.0` development with WP `7.2.1` | Yes; already on a new minor, so no extra bump required |
| `alpha` | `1.2.1-build.C` | Yes |
| `beta` | `1.1.1-build.D` | Yes |
| `stable` | `1.0.4` | Yes |

All four artifacts use WordPress `7.2.1` and its verified matching Gutenberg lock, but they do not contain identical Sagnis feature sets.

### 4.3 Upstream minor example

For WordPress `7.2 → 7.3`, versions move to the next coordinated minor generation:

| Branch | After |
| --- | --- |
| `main` | `1.4.0` development |
| `alpha` | `1.3.0-build.<new>` |
| `beta` | `1.2.0-build.<new>` |
| `stable` | `1.1.0` |

### 4.4 Upstream major example

For a compatibility-breaking upstream generation, the complete active matrix moves to a new major generation while preserving feature-line offsets:

| Branch | After |
| --- | --- |
| `main` | `2.3.0` development |
| `alpha` | `2.2.0-build.<new>` |
| `beta` | `2.1.0-build.<new>` |
| `stable` | `2.0.0` |

Version allocation is coordinated globally so a unique stable version never refers to two different feature sets. If a tentative prerelease version collides with a newly required stable generation, the prerelease line receives a new build/version before continuing; old artifacts are not renamed or overwritten.

## 5. Upstream integration pipeline

### 5.1 Detection

The #28 automation should:

- Poll authoritative upstream release tags at least every 30 minutes and support manual dispatch.
- Ignore upstream RC/beta tags unless a maintainer explicitly requests an experimental integration.
- Record the full immutable source tag and commit.
- Resolve the Gutenberg source commit and artifact digest associated with the target WordPress release.
- Deduplicate by upstream tag, target branch, and existing candidate PR.
- Classify the upstream change as patch, minor, or major for version planning.

Internal targets, not an initial public SLA:

- Detection within one hour.
- Clean maintenance/security candidate PRs within two hours.
- Urgent maintainer review and coordinated release as soon as verification permits.

### 5.2 Fan-out, not feature graduation

For every new upstream release, automation creates a candidate for each supported branch:

```text
upstream tag/commit
       ├── main integration PR
       ├── alpha integration PR
       ├── beta integration PR
       ├── stable integration PR
       └── maint/X.Y integration PRs during their support windows
```

“Cherry-pick onto every branch” means applying the **complete verified upstream release delta independently to each branch**. It does not mean blindly cherry-picking one Sagnis integration commit everywhere:

- The source WordPress tag/commit and Gutenberg lock must be identical across the coordinated release.
- Sagnis-owned feature code remains branch-specific.
- Numbered Sagnis core patches are regenerated and reviewed against the new pristine baseline on each branch.
- A clean `git apply` is not sufficient evidence that a patch retains its intended behavior.
- Upstream deletions, additions, and direct-edit conflicts are reviewed explicitly.

A three-way tree merge should use:

- old pristine upstream baseline as the base,
- the Sagnis branch as ours,
- the new pristine upstream tag as theirs.

Public branches are never rebased destructively.

### 5.3 Verification matrix

Every branch candidate must pass independently:

- Locked dependency installation and clean build.
- `patches.sh verify`.
- Forward patch application to the new pristine baseline with `--exact` comparison.
- Brand and scoped localization/token tests.
- All PHP suites and JavaScript/site checks applicable to the branch.
- Gutenberg source commit and artifact digest verification.
- ZIP integrity, version, Build ID, and zero-bundled-plugin checks.
- Fresh-install smoke.
- Upgrade smoke from that channel's currently published build.
- WordPress database-upgrade checks when `wp_db_version` changes.
- Preservation of `wp-config.php`, uploads, plugins, themes, and `wp-content/sagnis/branding/` custom themes.
- Confirmation that upstream WordPress.org core replacement remains blocked.

If a branch conflicts, automation stops short of merging and reports the exact files and failed checks. Maintainers resolve that branch explicitly. A coordinated release should advance all active channel pointers together after the required matrix passes; any emergency exception to atomic publication must be an explicit maintainer decision with the delayed channel documented.

### 5.4 Publication

A coordinated upstream release has:

- One parent integration/verification ticket describing the upstream transition.
- One canonical `release`-labeled, milestone-less ticket per published branch artifact, preserving the existing release-ticket rule.
- Separate immutable artifacts and signed build manifests for each branch/version/build.
- One coordinated website change that advances all active channel pointers together and updates documentation/download links.
- Human approval through the protected release environment before signing or publication.

Automation may prepare branches, PRs, artifacts, and verification evidence. It never auto-tags or publishes official releases.

## 6. Update discovery and site behavior

### 6.1 Signed artifacts and pointers

Recommended website layout:

```text
/updates/builds/<artifact_version>.json          immutable signed build manifest (verbatim manifest.json bytes)
/updates/channels/alpha.json                     signed Alpha pointer (verbatim channel-pointer.json bytes)
/updates/channels/beta.json                      signed Beta pointer (verbatim channel-pointer.json bytes)
/updates/channels/stable.json                    signed current Stable pointer (verbatim channel-pointer.json bytes)
/updates/channels/stable-<X.Y>.json              signed supported-line Stable pointer (verbatim channel-pointer.json bytes)
/updates/manual/<channel>.json                   legacy unsigned manual feed (never overwritten with signed envelopes)
/updates/index.json                              unsigned convenience index only
/updates/latest.json                             website/default-download alias only
```

Canonical client fetch URLs on the website are `https://sagnis.org/updates/channels/<pointer-key>.json` and `https://sagnis.org/updates/builds/<artifact_version>.json` (where `pointer.manifest_url` points directly).

Official published product releases carry exactly four assets: `sagnis-<artifact_version>.zip`, `sagnis-<artifact_version>.zip.sha256`, `manifest.json` (signed `release_manifest`), and `channel-pointer.json` (signed `channel_pointer`). Website publication copies the exact raw bytes of `manifest.json` and `channel-pointer.json` from the published release — it never signs, parses-and-reserializes, or otherwise re-encodes signed envelopes. Immutable build manifest files are never overwritten with different bytes.

Reserved non-product metadata mirror (fallback + renewal storage only, never product releases and never ZIPs) is the GitHub prerelease tagged `update-metadata` on `sagnis/sagnis-dev` (never `ci-artifacts`), publicly downloadable without authentication:

- Build manifest mirrors: `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<artifact_version>.json` (exact signed manifest bytes; immutable — never overwritten with different bytes).
- Current pointer mirrors: `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<pointer-key>-latest.json` where `<pointer-key>` is `alpha`, `beta`, `stable`, or `stable-<line>`.

Official release discovery ignores tags `update-metadata` and `ci-artifacts` and only considers official `v*` product tags. Installed clients fetch only their selected channel/line pointer. They never use `latest.json` as a cross-channel update authority. Default website CTA selection keeps Strict Stable > Beta > Alpha priority (and never regresses to an older build on another or the same channel), independently of signed pointers.

Client transport and URL rules:

- Pointer fetch uses HTTP GET via `wp_remote_get` with `timeout` default `8` bounded `2`–`15` via `sagnis.update_http_timeout`, `redirection: 2`, `reject_unsafe_urls: true`, `blocking: true`, `Accept: application/json`, optional `If-None-Match` when an ETag is cached for that exact URL, and `User-Agent: SagnisUpdateCheck/<base_version>` (no cookies, no request body, no site URL in headers or parameters).
- Fetch URLs are validated before any HTTP request: strict `https://`, no userinfo, query, fragment, or non-443 port, and host on the `sagnis.org` / `www.sagnis.org` allowlist (plus `sagnis.update_allowed_manifest_hosts` filtered entries; IP literals and `localhost` are stripped even if injected via filter). `github.com` is permitted only for the exact constructed `update-metadata` mirror URLs above; unsigned `api.github.com` responses are never accepted.
- Selected pointer key is `alpha`, `beta`, or `stable` for the effective channel. `stable` defaults deterministically to the `stable` pointer; the optional `sagnis.stable_line_pointer` filter can return a validated `X.Y` line string to read `stable-<X.Y>` (pointer key `stable-<X.Y>`), in which case `pointer.line` must equal `<X.Y>`. Sequence options and caches are keyed independently per pointer key.
- Pointer anti-replay rule per pointer key (`sagnis_last_seq_<pointer-key>` non-autoloaded integer option plus last accepted target fingerprint): lower sequence than last seen is always rejected; equal sequence is accepted only when `version`, `build_id`, and `artifact_version` are identical to the last accepted target (idempotent re-fetch / cache refresh); higher sequence is accepted and persisted only for signature-verified pointers matching the selected channel/stage/line. Force-check (`update_core` capability plus `sagnis-force-check` nonce) bypasses only the time cache TTL, never signature, sequence, or yank checks.
- Manifest fetch retrieves `pointer.manifest_url` and verifies it as `release_manifest` with `sagnis_update_verify_release_manifest`, requiring exact `version`, `build_id`, and `artifact_version` equality with the pointer. A validly signed manifest whose IDs mismatch the pointer fails closed immediately. On primary transport/HTTP or signature verification failure, fallback fetches the constructed `update-metadata/<artifact_version>.json` URL and re-runs full signature verification and exact ID matching.
- Verified envelopes and payloads are cached in a per-pointer-key site transient (`sagnis_signed_update_<pointer-key>`) with TTL `1800` seconds for positive available/up-to-date results and `1200` seconds for negative/unavailable results, filterable via `sagnis.update_cache_ttl` bounded to `60`–`86400` seconds. Every cache read re-runs signature, expiry, schema, exact ID-match, and sequence verification and cross-checks cached summaries; any tamper invalidates the cache and fails closed without offering a forged update. HTTP `304` responses re-use and re-verify cached envelopes rather than trusting them blindly.
- Never fall back to unsigned GitHub Releases API metadata or the legacy unsigned `/updates/manual/` feed for an offer.

### 6.2 Immutable build manifest

Each signed build manifest contains at least:

- `schema_version` and envelope `type`.
- Product `version` and unique `build_id`.
- Full source commit and artifact version.
- WordPress version, source repository, source tag, and full source commit.
- Gutenberg source commit and verified artifact digest.
- WordPress database schema version and minimum PHP/database requirements.
- Package URL, SHA-256, and byte size.
- Release-notes URL and artifact issuance time.
- Change classification for Sagnis, WordPress, and Gutenberg.

It does **not** permanently encode `alpha`, `beta`, or `stable`, because the same artifact may graduate between channels.

### 6.3 Signed channel pointer

Each channel pointer contains:

- `channel`: `alpha`, `beta`, or `stable`.
- `stage`: `alpha`, `beta`, or `stable` for UI and verification context (must match `channel`; there is no `rc` stage).
- Target build's immutable `manifest_url`, `version`, and `build_id`.
- Per-channel monotonic `sequence`.
- `issued_at` and `expires_at`.
- Supported-line information where applicable.
- Anti-replay and revocation policy.

Client rules:

- Verify pointer signature and type, then verify the referenced build manifest.
- Require the pointer's version and Build ID to match the manifest exactly.
- Accept updates only from the selected channel pointer or an explicitly authorized channel migration.
- Require a newer per-channel sequence and a different, newer Build ID; equal product versions may still have a newer build.
- Never use publication timestamp alone to select an update.
- Never regress a channel pointer's target build/version during an ordinary release.
- Re-verify signatures on cached envelopes at read time.
- Enforce PHP and database requirements before offering installation.
- Preserve the explicit `wp_db_version` rollback guard.

### 6.4 Yanks and minimum-safe policy

A single global `minimum_safe_version` is insufficient when several feature lineages and builds coexist.

Use:

- `yanked_builds`: immutable full artifact/build identifiers.
- Per-channel `minimum_safe_sequence` or equivalent minimum-safe build marker.
- `minimum_safe_version` only where a single stable lineage makes its meaning unambiguous.

Yanking never rewrites a signed build manifest or changes a published ZIP. It publishes fresher signed channel policy so clients refuse that build for both update and rollback.

### 6.5 Fourteen-day pointer freshness

The maintainer-selected 14-day pointer expiry requires renewal even when no product release occurs:

- Re-sign every active channel pointer at least every 7 days (cadence ≤7 days) with the same target build (`version`, `artifact_version`, `build_id`, `manifest_url`), a higher per-channel `sequence = max(time(), prev_sequence + 1)`, fresh `issued_at`, `expires_at = issued_at + 14 days`, and carried-forward policy (`yanked_builds` union across verified prior pointers and `minimum_safe_*` never silently cleared).
- `tools/release/refresh-channel-pointers.php` and `.github/workflows/refresh-channel-pointers.yml` implement renewal. Pointer renewal does not rebuild the ZIP, create a product tag/release, or close a product release ticket, and official published release assets are never modified.
- Signing remains behind the protected `release` environment and maintainer approval, with `SAGNIS_RELEASE_SIGNING_KEY` written to a `0600` temp file cleaned by `trap` and never exposed on argv.
- Renewed pointers are published first to the `update-metadata` mirror as `<pointer-key>-latest.json` (never `ci-artifacts`) and then synced verbatim to website `/updates/channels/<pointer-key>.json` via website `update-release-links.yml` `mode: refresh` (or `mode: sync`), which reads public mirror URLs without needing a cross-repo read secret. An expired GitHub Release asset alone is not an adequate fallback.
- When renewing an expired prior pointer, tooling verifies its pinned-key signature and full schema (ignoring only elapsed `expires_at` on the *old* pointer via the explicit rollover helper) before carrying sequence and yanks; the runtime verifier's expired-pointer rejection for clients is unchanged. If a fetched prior pointer fails signature verification, renewal aborts rather than resetting yanks or sequence.
- An expired pointer produces a clear unavailable/stale status and manual-release fallback, never acceptance of an unsigned offer or an automatic downgrade.

Pre-signing official builds (specifically `v1.0.0-build.20261223202905`) are signed retroactively from their **existing immutable ZIP** via `tools/release/backfill-release-manifest.php` and `backfill-release-manifest.yml` (`environment: release` approval), uploading only `<artifact_version>.json` to `update-metadata` and never modifying official release assets. Website `update-release-links.yml` `mode: backfill` then copies that signed manifest verbatim to `/updates/builds/<artifact_version>.json` without changing `latest.json`, default hero CTA, channel pointers, or manual feeds. Note that backfilling a signed manifest for the first Alpha enables signed **rollback target resolution** on newer clients; the already-installed first Alpha client itself remains a manual-only client (its installed code predates #94).

### 6.6 Channel defaulting and switching (#128 supersedes prompt-only default)

Effective channel resolution in `sagnis_get_update_channel()` follows this strict precedence:

1. **Valid `SAGNIS_UPDATE_CHANNEL` constant** (`alpha`, `beta`, or `stable`) wins over everything (managed hosting). An invalid constant value (including `rc`) is treated as unset and is never written anywhere; resolution continues to the next rule.
2. **Valid saved `sagnis_update_channel` option** (`alpha`, `beta`, or `stable`, stored non-autoloaded by an explicit admin save) always beats build origin. Once an administrator has explicitly saved a channel, later upgrades, manual ZIP installs, promotions, and origin changes never overwrite or recompute it on reads.
3. **Default from installed build's origin channel** (`channel_origin` from `sagnis_build_info()` merged with the validated `channel_origin` in the `sagnis_installed_build` option, strictly `alpha` | `beta` | `stable`; `rc` and other values are ignored as unknown). The origin default is filtered by `sagnis.default_update_channel` (return value validated against `alpha|beta|stable`, invalid values falling back to the raw origin) and derived **on the fly** — reads, admin page loads, and update checks **never** call `update_option('sagnis_update_channel', ...)` implicitly. `sagnis_update_channel_source()` reports `constant`, `option`, `origin`, or `unset` so UI copy can explain default vs explicit state.
4. **Unknown or missing origin channel** (e.g. local development build from `main` with `channel_origin = ''` or missing `build-info.php` origin metadata and no valid `sagnis_installed_build` option) resolves to `''` (**unset**) with `source = unset`. The Updates card shows the "choose a channel" prompt, renders zero update offers, and performs zero discovery HTTP. Never guess `stable` or `alpha` when origin is unknown.
5. **Outer `sagnis.update_channel` filter** is applied on the resolved value from steps 1–4 and its return value validated against `alpha|beta|stable`, falling back to the unfiltered resolved value when invalid.

`sagnis_raw_origin_channel()` reads `sagnis_build_info()` and `get_option('sagnis_installed_build')` directly (with a recursion-depth guard) and never calls `sagnis_version_metadata()` or `sagnis_get_update_channel()`; `sagnis_origin_channel()` returns only `alpha|beta|stable` or `''`. Official channel artifacts carry `channel_origin` in `build-info.php` and native install/verified upgrade flows (#95) record the originating channel into `sagnis_installed_build` on verified installs.

Changing channels or setting an explicit override is an explicit administrator migration/save:

- The channel selector form saves an explicit `sagnis_update_channel` option via `sagnis_save_update_channel()` with `manage_options` + `update_core` capability checks, strict `alpha|beta|stable` validation, and a verified `sagnis-update-channel` nonce. The selected `<option>` reflects the effective channel (including an origin default), with UI copy explaining whether the current channel is origin-defaulted, explicitly saved, constant-controlled, or unset.
- Cross-channel switching shows the current channel, target channel, target build, Sagnis feature differences, and WordPress baseline; verifies the target channel pointer and build manifest independently; and applies downgrade and database-schema safety checks. Per-pointer last-seen sequence counters (`alpha`, `beta`, `stable`, `stable-<X.Y>`) remain independent so switching channels never trips another channel's anti-replay counter.
- Never silently rewrite an explicitly saved channel preference during an ordinary update.

Because versions from different channels are not assumed to form one feature ordering, channel switching must not rely on `version_compare()` alone.

## 7. Automatic updates

Auto-updates remain opt-in and **off by default**.

- Automation never changes the selected channel.
- Alpha/Beta opt-in automation may install newer verified builds from that same channel.
- Stable opt-in automation is patch-only on the installed stable minor line.
- Stable minor and major feature-line upgrades require explicit confirmation.
- Since upstream patches map to Sagnis patches and upstream minors/majors map to Sagnis minors/majors, the stable patch-only rule is SemVer-coherent and does not hide upstream feature updates in a patch.
- Hash/signature, PHP, database, yank, and sequence checks apply equally to manual and automatic updates.

## 8. Stable support window

The maintainer-selected support policy is:

- Current stable minor: full maintenance and upstream integration.
- Previous stable minor: critical security/maintenance support for 90 days after the next stable minor ships.
- Prerelease branches: only the current active candidate is supported; historical builds remain downloadable but are not maintained.
- No LTS promise.

Previous-stable maintenance receives applicable upstream patch/security releases as Sagnis patches. Upstream minor/major feature generations are not backported into that old Sagnis minor; users must move to the current stable line for those. If upstream does not provide a required security fix for the previous line's baseline, the limitation must be disclosed and migration to the supported current line recommended.

Stable line-specific pointers ensure a `1.0.x` site can receive `1.0.4` without being forced onto `1.1.0`, while the UI may separately offer the explicit `1.1.x` feature upgrade.

## 9. Website and documentation rules

The website distinguishes:

- **Default public download:** latest stable once one exists; until then, the explicitly selected recommended prerelease.
- **Channel builds:** Alpha, Beta, Stable, and supported maintenance lines.
- **Build archive:** every published immutable artifact, with product version, Build ID, upstream versions, checksum, notes, and verification instructions.

The existing `release.json` may continue to drive the hero CTA, but it must gain channel/build/upstream metadata and must not be treated as the installed-client update protocol.

Every release/promotion prep includes:

- `SAGNIS.md` and versioning documentation updates.
- `docs/releasing.md` and the update/threat-model runbook.
- Accurate shared train notes `docs/releases/<version>.md` (updatable on `main` during prerelease builds of that train; frozen once Stable `v<version>` is published). Published GitHub Release notes snapshots are never edited.
- Website download, checksum, sandbox, channel, and build-manifest updates.
- Verification that no link points to an unpublished artifact.

Positioning remains unchanged: roadmap items are never described as shipped, restored stock WordPress functionality is not presented as innovation, and upstream version numbers are reported accurately.

## 10. Compatibility with current tickets and release plans

At the time this model was drafted, no public release had been cut; that historical assumption is now superseded by the published `1.0.0` Alpha builds. The model remains the canonical rule for future trains and requires its synchronization steps before opening a new train.

### 10.1 Immediate release chain

The historical names `1.0.0-alpha.1`, `alpha.2`, `alpha.3`, and `1.0.0-beta.1` did not implement this model; `alpha 1.0.0 3` is retained as a planning label for the completed Alpha gate and is not a product version.

Proposed mapping:

- Historical `MVP` scope → first Alpha build of product version `1.0.0` (completed; milestone #3 is now closed as `alpha 1.0.0 1`).
- #6 scope → the signed-native Alpha capability shipped in `1.0.0-build.20261223233242` and later builds.
- Updater-target/hardening scope → mapped at adoption to the then-current Alpha build `1.0.0-build.20261225121135` (Alpha 5, historical).
- Localization milestone → initial Sagnis-authored catalogs for `lt_LT`, `es_ES`, and `ar` shipped in Alpha 4 (`1.0.0-build.20261224224019`), with fuller string coverage iterating on Alpha/Beta.
- Stable `v1.0.0` → promotion only after the complete `1.0` feature and verification scope passes.

The milestone names themselves may remain as planning labels, but their version-bump instructions and release-ticket inputs must be rewritten.

### 10.2 Existing tickets

Ticket text and milestone descriptions were aligned on 2026-12-23 (historical model-adoption snapshot; the current published Alpha at time of writing is `1.0.0-build.20261229021425`, released under closed ticket #289):

- **#103, #104, #105 (historically in `MVP`):** sequenced versioning-foundation gates—identity/UI/baseline metadata, branch-aware release pipeline/manual channel feeds, and protected-branch/environment/dry-run proof. These are completed foundation work; the first Alpha gate is now the closed `alpha 1.0.0 1` milestone.
- **#67, #100, and #101:** completed milestone-less release tickets for the first, signed-native, and third-gate Alpha builds; #158 and #256 were also closed by post-publication verification. **#102** remains the planned first Beta-channel release ticket. Future Alpha releases require a new canonical ticket.
- **#92 (6A):** replace channel-in-version assumptions and global version-only policy with product version + Build ID verification, artifact types, exact pointer/manifest matching, per-channel sequence, and per-build yanks.
- **#93 (6B):** sign channel-independent build manifests; publish per-channel pointers; support coordinated multi-branch releases and 14-day pointer renewal.
- **#94 (6C):** replace stability-ceiling/global-latest behavior with exact channel/line subscriptions, persistent channel selection, explicit migration, Build ID comparison, and supported-line Stable pointers.
- **#95 (6D):** permit a newer Build ID with the same product version, reject cross-channel packages, and retain signature-before-unpack, DB-upgrade, preservation, and rollback requirements.
- **#96 (6E):** rewrite copy/release-prep duties around versions, builds, channels, upstream transitions, and this design document.
- **#97:** rewrite cross-release verification to cover both feature graduation and coordinated upstream fan-out on real published artifacts.
- **#98/#99:** replaced fixed `alpha.3`/`beta.1` version-bump instructions with build/promotion preparation and website/docs requirements; at model adoption the then-current Alpha gate had been exercised for published build `1.0.0-build.20261225121135`.
- **#28:** expand from a `main`-only rebase spike into the branch-matrix detector/integrator described above.

### 10.3 Code/workflow assumptions recorded at design drafting (historical baseline; superseded by merged #104, #128, #92–#95)

- `release.yml` currently releases only from `main`, derives no channel/build identity, and requires the version to match a suffix-based `SAGNIS_VERSION`.
- It hardcodes WordPress `7.2` and pristine commit `790d8baf…` in release verification; `package.yml` also hardcodes the pristine commit. These must move to reviewed machine-readable baseline metadata.
- Current discovery verification assumes the release being cut is the highest overall release and requires prerelease discovery even for a future stable version. That is incompatible with concurrent channels and stable publication.
- `release-check.php` currently infers prerelease inclusion from `-alpha`/`-beta`/`-rc` in the installed version and selects a global highest version. It needs channel/build-aware behavior before the first suffix-free prerelease.
- `package.sh`, release notes naming, asset checks, smoke fixtures, and website scripts must accept Build IDs and channel metadata.
- The website currently has one undifferentiated latest-release record and hardcoded alpha/WordPress copy; it needs channel-aware data and dynamic upstream version display.

## 11. Recommended implementation sequence

1. **Land this design document** in the repository, linked from `SAGNIS.md` and `docs/releasing.md` (issue model and milestone descriptions already aligned).
2. **Implement and merge #103, then #104** in isolated worktree PRs with maintainer merge approval: product version + Build ID + channel metadata, UI/baseline metadata, generalized release workflow, manual channel feeds, and manual release checker.
3. **Complete #105:** protected `alpha`/`beta`/`stable` branches, `release` environment deployment rules for release branches, promotion PRs, and successful dry-run proof on `alpha` with zero public release mutations.
4. **Historical first-Alpha gate:** `MVP` was confirmed empty (milestone #3 is now the closed `alpha 1.0.0 1` gate) before the first real Alpha release from branch `alpha` using release ticket **#67**. For the active train, use the current quoted gate title and ticket from `docs/releasing.md`.
5. **Cut the first suffix-free Alpha build** only with explicit maintainer approval, then promote and verify it.
6. **Implement the signed updater (#6)** against Build IDs and exact channel pointers.
7. **Implement upstream fan-out (#28)** and test a synthetic upstream patch/minor/major across every active branch before relying on it for a real security release.
8. **Exercise feature graduation and upstream servicing independently** on real artifacts, including rollback, yank, channel migration, stable maintenance-line, and pointer-renewal tests.

## 12. Acceptance scenarios

The design is functioning correctly when all of these hold:

1. **Feature graduation:** a build moves Alpha → Beta → Stable without changing product version or ZIP hash, and Stable receives one plain unique tag.
2. **Upstream patch:** the same WordPress patch baseline reaches Alpha, Beta, Stable, and supported maintenance lines together; each branch increments only its patch number and preserves its Sagnis features.
3. **Upstream minor:** every branch moves to its coordinated next minor; no patch artifact contains it.
4. **Upstream major:** every branch moves to its coordinated next major generation; no stable version is reused for another feature set.
5. **Channel preference:** an Alpha site never receives a Beta/Stable pointer merely because its version is numerically higher; changing channels requires explicit migration.
6. **Same-version builds:** two Alpha builds of one product version are distinguished by Build ID and sequence, and only the newer verified build is offered.
7. **Stable support:** a previous-minor site receives its line's patch while the current stable line receives its own patch.
8. **Yank/rollback:** a yanked build is refused for update and rollback without modifying its immutable manifest or ZIP; DB-unsafe rollback is blocked.
9. **Pointer renewal:** no-release renewal keeps update discovery fresh within the 14-day expiry without creating a product release.
10. **Supply chain:** no upstream automation can tag or publish without protected human approval, and all artifacts remain reproducible from pinned source/dependency metadata.
11. **UI presentation:** compact views derive the base version and channel/stage from structured metadata, the admin footer always shows the effective update channel (and distinguishes a differing build-origin channel), full build identity remains accessible in details/diagnostics, and no long version string causes horizontal overflow at 360px or in RTL layouts.
