# Releasing Sagnis

This runbook describes how official Sagnis releases are cut with `.github/workflows/release.yml`, and how to recover safely if a run fails. It is designed for **`v1.0.0-alpha.1`** first and reusable for later versions.

> **Release-model migration warning (2026-12-23):** Do not run the legacy suffix-based workflow below to cut a new public release. The canonical rollout-branch model is [`versioning-and-release-strategy.md`](versioning-and-release-strategy.md). The first Alpha build is released from protected branch `alpha` using base product version + Build ID after foundation tickets **#103, #104, and #105** land and `MVP` returns to zero open issues. Sections below describe the pre-migration workflow and are updated by #104/#105.

Official releases are never cut from local manual ZIPs except as a disaster-recovery fallback. Do not push release tags manually and do not create releases from branches other than `main`.

---

## 1. Canonical conventions

### Canonical release ticket (`release` label)

- Each release has **exactly one** release-tracking issue:
  - Label: **`release`** (Sagnis green `#2F5D3A`, already created on `sagnis/sagnis-dev`).
  - Title style: `Release v<version>` (e.g. `Release v1.0.0-alpha.1`, currently **#67** for `alpha.1`).
  - **`milestone: none` — never put a `release` ticket into milestone `MVP` (or any gate milestone such as `beta.1` whose emptiness is a release prerequisite).** A release ticket inside its own gate milestone would permanently block its own release.
  - Body lists target version, compatibility baseline, pre-release gate checklist, and post-release checklist.
- The release workflow receives the ticket number explicitly via input **`release_issue`** (e.g. `67`).
- **Only after** the release is published (non-draft, correct `prerelease` flag) **and** public unauthenticated verification passes (asset download, SHA-256 match, ZIP integrity, tag commit check, and `release-check.php` discovery) does the `verify` job comment on `release_issue` (recording tag, release URL, target commit SHA, ZIP SHA-256, and workflow run URL) and **close `release_issue`**.
- **Fail-closed label guard:** before commenting or closing, `verify` checks that `inputs.release_issue` exists, is not a pull request, and carries the `release` label. If not, it exits non-zero without commenting or closing.
- **`release.yml` never closes issue #2 or any other gate issue or milestone.** Issue #2's alpha.1 verification checkboxes are a separate maintainer-reviewed gate; whether and when #2 is closed is a maintainer decision outside the release workflow. Never derive `release_issue` from #2 and never hardcode an issue number.

### Canonical release-notes file (`docs/releases/<version>.md`)

- Release notes live at **`docs/releases/<version>.md`** (for `alpha.1`: `docs/releases/1.0.0-alpha.1.md`) and are reviewed and merged into `main` **before** triggering a release.
- Input `version` is the version **without** leading `v` (e.g. `1.0.0-alpha.1`). Tag created is **`v${version}`** (`v1.0.0-alpha.1`); `sagnis_release_normalize_version()` in `src/wp-includes/sagnis/release-check.php` strips leading `v`.
- Release assets attached to the release are **exactly** these two files (exact names required by `release-check.php`):
  - `sagnis-${version}.zip` (produced by `bash tools/sagnis/package.sh "${version}"`; top-level directory `wordpress/`).
  - `sagnis-${version}.zip.sha256`
- `ci-artifacts` (rolling PR preview release from #4) is a separate prerelease and is never touched by release jobs and ignored by `sagnis_find_latest_sagnis_release()`.
- `prerelease` input is a boolean defaulting to `true` for alpha/beta/rc releases (keep `true` until the first stable `1.0.0`).
- `release-check.php` queries `https://api.github.com/repos/sagnis/sagnis-dev/releases?per_page=10` (never `/releases/latest`) and includes prereleases by default for `-alpha` installed versions.
- **Do not hardcode ZIP SHA-256 values into committed markdown.** At Draft creation the workflow appends a `Checksums (verified by release workflow)` block containing the verified build SHA-256 to the temporary notes file passed via `--notes-file`, leaving the committed `docs/releases/<version>.md` hash-free.

### Release-notes positioning and localization rules

- Position Sagnis as **"an enhancement layer on top of WordPress Core"**. Shipped subtraction (removed RSS dashboard widget/fetches, browser nags, wasteful calls home), core update control, and zero bundled plugin bloat are real changes — lead with what actually changes.
- Be honest about alpha status: `alpha.1` is an early alpha prerelease, **not production-ready**. Branding is a **side-effect** of shipping our own release package (or a user choice via `SAGNIS_BRANDING_MODE`), never the headline pitch.
- Never brag about stock WordPress features that are merely kept working (for example plugin/theme install from WordPress.org — describe as compatibility preserved).
- Roadmap items are labeled **roadmap**, never described as shipped:
  - `#48` multisite foundation and `#49` native multilingual content: `1.0` roadmap (not in `alpha.1`).
  - `#28` tracking latest stable WordPress promptly: ongoing roadmap direction.
  - Sagnis-authored locale catalogs (`#76`–`#78` under `#7`): `beta.1` scope (not in `alpha.1`).
- **Localization claims must match the actual build in the release notes.** Do not copy stale scope decisions forward blindly — localization scope moved multiple times during `MVP` planning. Verify the merged `MVP` state and test the final build before cutting.
  - For **`alpha.1`** (per maintainer domain-isolation model): `alpha.1` restores standard WordPress core language packs, UI localization, and installer language choice (#74) plus `sagnis` text-domain/loader support (#75) and scoped brand/URL replacement (#79) — described as **restoring a paused stock WordPress capability, never a Sagnis innovation**, with Sagnis branding preserved on branded strings. Sagnis's own strings use the `sagnis` text domain, so locales without a Sagnis translation catalog fall back to English source strings via **normal WordPress gettext behavior** (not a defect or limitation disclaimer). Sagnis-authored locale catalogs (#77, etc.) are `beta.1` scope.

---

## 2. One-time repository and environment settings

### 2.1 `release` environment on `sagnis/sagnis-dev` (approval gate)

`publish` runs with `environment: release` and `permissions: contents: write`. The environment must require maintainer review and restrict deployments to `main`.

Configured via API (can be audited/re-applied):

```bash
gh api users/ideag --jq .id   # 3252474

python3 - <<'PY'
import json, subprocess
body = {
    'reviewers': [{'type': 'User', 'id': 3252474}],
    'deployment_branch_policy': {'protected_branches': False, 'custom_branch_policies': True},
}
subprocess.run(
    ['gh', 'api', '-X', 'PUT', 'repos/sagnis/sagnis-dev/environments/release', '--input', '-'],
    input=json.dumps(body), text=True, check=True,
)
subprocess.run(
    ['gh', 'api', '-X', 'POST', 'repos/sagnis/sagnis-dev/environments/release/deployment-branch-policies',
     '-f', 'name=main'],
    check=True,
)
PY

# Verify reviewer rule and branch policy:
gh api repos/sagnis/sagnis-dev/environments/release --jq '.protection_rules'
gh api repos/sagnis/sagnis-dev/environments/release/deployment-branch-policies
```

`main` is allowed by the custom branch policy (`protected_branches: false`, custom policy `main`), so `main` deployments pass branch policy checks. In the UI: `sagnis/sagnis-dev` → **Settings → Environments → release**.

### 2.2 Actions SHA pinning and release tooling

- `sagnis-dev` enforces `sha_pinning_required: true` in Actions settings. Every `uses:` in `release.yml` is pinned to a full 40-character commit SHA:
  - `actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0` (`# v7.0.0`)
  - `actions/setup-node@48b55a011bda9f5d6aeb4c2d9c7362e8dae4041e` (`# v6.4.0`)
  - `actions/cache@27d5ce7f107fe9357f9df03efb73ab90386fccae` (`# v5.0.5`, audited in `package.yml`)
  - `actions/upload-artifact@043fb46d1a93c77aae656e7c1c64a875d1fc6a0a` (`# v7.0.1`, audited in `package.yml`)
- No third-party release action is used — release creation, editing, download-back, and tag peeling use `gh` CLI, `curl`, `jq`, and `php` already present on GitHub-hosted `ubuntu-latest` runners.
- Top-level `permissions: {}`. Job permissions are minimal:
  - `build`: `contents: write` (needed for `gh release create` / draft verification; `ref` check restricts to `refs/heads/main`).
  - `publish`: `contents: write` (`environment: release`).
  - `verify`: `contents: read`, `issues: write` (**only** job with `issues: write`).

### 2.3 Tag rulesets

`sagnis-dev` currently has a `main` branch ruleset and no tag rulesets, so `GITHUB_TOKEN` with job-level `contents: write` can create tag `v<version>` via `gh release create ... --target "$GITHUB_SHA"`. **If tag protection rulesets are added later, their bypass rules must allow GitHub Actions** (or a tag-creation bypass actor for this repo), otherwise draft creation fails with tag permission errors.

### 2.4 `sagnis/website` GitHub Actions PR permission (and fallback)

`update-release-links.yml` in `sagnis/website` declares job-level `permissions: contents: write, pull-requests: write` to push branch `chore/release-<version>-links` and open a PR with `gh pr create`.

At setup time (`2026-12`), attempting:

```bash
gh api -X PUT repos/sagnis/website/actions/permissions/workflow \
  -f default_workflow_permissions=read \
  -F can_approve_pull_request_reviews=true
```

returned **`409 Conflict: The organization does not allow GitHub Actions to create or approve pull requests`** — the block is at the **`sagnis` organization** level (org admin scope required to change by API).

**Manual dashboard toggle to enable automatic PR creation:**

1. GitHub organization `sagnis` → **Settings → Actions → General → Workflow permissions** → enable **"Allow GitHub Actions to create and approve pull requests"** and save.
2. Repository `sagnis/sagnis-dev` is unaffected; for `sagnis/website` also check **Settings → Actions → General → Workflow permissions** and confirm the same toggle is enabled (and verify `default_workflow_permissions` stays `read`).

Until that org/repo toggle is enabled, `update-release-links.yml` still **pushes the updated branch `chore/release-<version>-links`** safely (`--force-with-lease` on that dedicated branch only) and, when `gh pr create` fails due to permission policy, **prints the manual compare URL and exact `gh pr create` command to the step summary without failing the workflow**. You can also run `gh pr create --repo sagnis/website --base main --head chore/release-<version>-links` locally.

### 2.5 Optional `SAGNIS_WEBSITE_ACTIONS_TOKEN` secret (automatic website dispatch)

`verify` can automatically dispatch `update-release-links.yml` in `sagnis/website` after closing the release ticket:

- On `sagnis/sagnis-dev` → **Settings → Secrets and variables → Actions**, add repository secret **`SAGNIS_WEBSITE_ACTIONS_TOKEN`**: a narrow fine-grained PAT or GitHub App token scoped **only to `sagnis/website`** with **Actions: Read and write** (plus **Metadata: Read**, which GitHub includes automatically).
- If the secret is present, `verify` POSTs `actions/workflows/update-release-links.yml/dispatches` with `ref: main` and `inputs: { version, tag: "v..." }` (non-blocking — a dispatch failure logs a warning and prints the manual command).
- If absent, `verify` does **not** fail: it writes the exact one-line manual trigger command to `$GITHUB_STEP_SUMMARY` and the job log.

---

## 3. Pre-release checklist (non-`dry_run` runs)

Before triggering a real release for `<version>`:

1. **Canonical release ticket:** one open issue labeled `release` (e.g. **#67**) exists with **`milestone: none`** and contains the pre-release and post-release checklists. Note its number for `release_issue`.
2. **Gate milestone empty:** milestone `MVP` (or `beta.1`, etc., passed as `check_milestone`) has `open_issues == 0` and **zero open issues** when queried directly (`gh api 'repos/sagnis/sagnis-dev/issues?milestone=<num>&state=open&per_page=100'`). Confirm no remaining gate items are open (for `alpha.1`, confirm all MVP l10n tasks such as #74/#75/#79 and any other MVP issues — including #73 itself once shipped — are closed). Gate issue **#2**'s alpha.1 checkboxes remain checked; #2 itself is not required to be closed by `release.yml` and is never closed by it.
3. **Release notes merged:** `docs/releases/<version>.md` is merged on `main`, non-empty, and reviewed. Verify:
   - Version, compatibility baseline (`7.2.0` / `$wp_version` `'7.2'`), and alpha honesty are accurate.
   - **Localization wording matches the actual build** — for `alpha.1`, official core language packs, UI localization, and installer language choice are restored (framed as restoring a paused stock capability, not a Sagnis feature), and `sagnis`-domain strings follow normal gettext fallback to English source strings where no Sagnis catalog exists; Sagnis-authored catalogs are placed in `beta.1` scope.
   - **Pre-release localization smoke check on the build:** on a fresh test install of the packaged ZIP (e.g. in Playground), switch site language to an official WordPress locale pack and confirm (a) official core UI strings localize via the downloaded language pack, and (b) Sagnis branding on branded strings stays **Sagnis** and never reverts to `WordPress` branding. Note any Sagnis-domain strings without a catalog rendering their standard gettext English source fallback.
   - Multisite (#48) and multilingual content (#49) are labeled `1.0` roadmap, not shipped. Branding described as side-effect/choice. No hardcoded SHA-256 hex.
4. **Version constants match:** `SAGNIS_VERSION` in `src/wp-includes/sagnis/brand.php` equals `<version>` (and `tools/sagnis/package.sh` semver guard will reject mismatches).
5. **`main` HEAD and CI green:** target commit is current remote `main` tip and `package.yml` (`Test installable package`) concluded `success` on that exact commit SHA.
6. **One-time settings verified:** `release` environment has required reviewer and `main` branch policy; tag rulesets (if any) allow GitHub Actions.

---

## 4. Validating the pipeline safely with `dry_run: true`

`dry_run: true` runs the complete build/test/package/smoke half on `main` with **zero GitHub Releases, tag, or issue mutations** — safe to run before all `MVP` gate issues have merged:

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref main \
  -f version=1.0.0-alpha.1 \
  -f release_issue=67 \
  -f prerelease=true \
  -f dry_run=true
```

What `dry_run: true` does:

- Enforces `github.ref == 'refs/heads/main'`, semver format of `version`, `version == SAGNIS_VERSION`, `HEAD == remote main tip`, and green `package.yml` on that commit.
- Treats **milestone non-empty** (`check_milestone` default `MVP`) and **missing/empty release notes** gate-only checks as non-blocking `::warning::` annotations instead of failing, so pipeline validation works while other MVP items are still open. (`check_milestone=none` also disables the milestone check on any run.)
- Runs `npm ci` (npm `11.16.0` satisfying `devEngines`), `npm run test:sagnis` (all PHP suites, brand assets, patch verify, release workflow regression tests), pristine WordPress `7.2.0` clone asserted at commit `790d8bafc313b3d151e7bb8f0e87749a56c2038e` + `patches.sh check-apply --exact`, Gutenberg-locked `npm run build`, `package.sh <version>`, archive/checksum/version/zero-plugin checks, Playwright Chromium install, and **`node tests/release/smoke.mjs dist/sagnis-<version>.zip`**.
- Uploads the ZIP and `.sha256` as **workflow artifacts** (`sagnis-release-<version>-<run_id>`, 14-day retention) so the built archive can be inspected or downloaded from the run summary.
- **Skips all GitHub Release steps** (`if: ${{ !inputs.dry_run }}`), and `publish` and `verify` jobs are skipped (`needs` + `if: ${{ success() && !inputs.dry_run }}`). No draft is created, no tag is pushed, and no issue is commented on or closed.

To watch a run from CLI:

```bash
gh run list --repo sagnis/sagnis-dev --workflow release.yml --limit 5
gh run watch <run-id> --repo sagnis/sagnis-dev --exit-status --interval 15
```

---

## 5. Cutting a release (normal workflow)

Once the pre-release checklist passes (including `MVP` open count = 0):

```bash
gh workflow run release.yml --repo sagnis/sagnis-dev --ref main \
  -f version=1.0.0-alpha.1 \
  -f release_issue=67 \
  -f prerelease=true
```

What happens:

1. **`build` job:**
   - Enforces all strict gates (`version` semver & == `SAGNIS_VERSION`, `docs/releases/${version}.md` non-empty, `check_milestone` milestone 0 open issues, HEAD == `main` tip, `package.yml` success on commit).
   - Runs tests, pristine `check-apply --exact` at `790d8bafc313b3d151e7bb8f0e87749a56c2038e`, build, `package.sh`, archive checks, and `tests/release/smoke.mjs` on the ZIP. Uploads a workflow artifact of the package.
   - **Draft creation & verification:** creates `v${version}` as **draft** (`--draft`, `--prerelease` when `prerelease=true`) targeting `$GITHUB_SHA` with notes from `docs/releases/${version}.md` plus appended verified checksum block, and exactly the two expected assets. Then downloads them back via `gh release download` into an empty directory and verifies exactly 2 files, `sha256sum -c` / `shasum -a 256 -c`, byte-for-byte `cmp` against `dist/` output, `isDraft == true`, `isPrerelease` match, and tag ref commit (annotated tags peeled via `git/ref/tags` + `git/tags` until `object.type == commit`) equals `$GITHUB_SHA`.
2. **Human approval gate (`release` environment):**
   - Open the Draft release URL on GitHub and review notes and assets. **You may edit the release notes directly on the Draft page before approving** — `publish` does not overwrite notes.
   - In the GitHub Actions run page, click **Review deployments** → approve the `release` environment for the `publish` job. Only users listed in environment reviewers (`ideag`) can approve; deployments from non-`main` refs are rejected by branch policy.
3. **`publish` job:**
   - Re-verifies Draft still exists, `isDraft == true`, tag peeled commit equals `needs.build.outputs.commit`, and the two asset names are unchanged.
   - Runs `gh release edit "v${VERSION}" --draft=false --prerelease="${PRERELEASE_BOOL}"` and confirms `isDraft == false` and `isPrerelease` after publishing.
4. **`verify` job:**
   - Downloads ZIP and `.sha256` via **unauthenticated** `curl -fsSL` (no auth headers, `GH_TOKEN` unset), verifies checksum, `unzip -tq`, and hex digest == build output; verifies public release `draft: false` and tag commit via unauthenticated API.
   - Fetches unauthenticated `https://api.github.com/repos/sagnis/sagnis-dev/releases?per_page=10` and runs `php tests/release/verify-discovery.php` which calls `sagnis_find_latest_sagnis_release( $releases, true )` and asserts version, GitHub `zip_url`, `checksum_url`, and that `ci-artifacts` and drafts never win.
   - Checks `inputs.release_issue` has the `release` label (and is not a PR or issue #2), posts the verification comment, and **closes `release_issue` only**.
   - Dispatches `sagnis/website` `update-release-links.yml` if `SAGNIS_WEBSITE_ACTIONS_TOKEN` is set, or writes the manual command to the job summary.

---

## 6. Safe recovery from failed runs (idempotency)

Concurrency group is `release-${{ inputs.version }}` with `cancel-in-progress: false`, so runs for the same version never cancel each other mid-publish. **Never manually cancel an in-progress run between `publish` starting and `verify` finishing** — let it finish or inspect the release state first.

### Never touch non-draft releases or `ci-artifacts`

- `release.yml` **refuses** to run if tag `v<version>` already exists as a **non-draft** (`isDraft: false`) release. Published releases are never modified by automation. To fix a broken published release, follow maintainer-led incident procedure (never run `release.yml` to overwrite it).
- `release.yml` only ever deletes a draft after verifying `isDraft == true` and (for automatic re-runs) same target commit. It never touches `ci-artifacts`.

### Failure before Draft creation

No GitHub Release or tag was created. Fix the cause in a normal PR into `main`, merge it, and dispatch `release.yml` again from `main`. (Direct re-run of the old run's failed job reuses the same commit SHA; `HEAD == main` gate requires `main` still points at that commit.)

### Draft already exists from a failed run on the **same** commit

Automatic draft reuse is built in: on re-run, if `v<version>` is a **draft** and its peeled tag commit equals `GITHUB_SHA`, `build` runs `gh release delete "v${VERSION}" --yes` (**deletes only the draft release object; keeps the tag**) and recreates it cleanly with fresh assets and notes, then re-verifies download-back. Just **re-run the failed `build` job** (or re-dispatch from `main` if HEAD is unchanged).

### Draft exists on a **different** commit (e.g. new commits merged to `main`)

`build` fails safely with instructions rather than deleting a draft pointing at an unexpected commit. Verify first, then delete **only the draft** and re-dispatch on the new `main` HEAD:

```bash
# 1. Confirm it is still a draft and inspect its commit/URL:
gh release view v1.0.0-alpha.1 --repo sagnis/sagnis-dev --json isDraft,tagName,targetCommitish,url

# 2. Delete ONLY the draft (no --cleanup-tag: keeps the git tag for inspection if needed):
gh release delete v1.0.0-alpha.1 --repo sagnis/sagnis-dev --yes
```

If the tag itself also points to an abandoned commit and must move to a newer commit, only after confirming no published release uses it, delete the remote tag and let `gh release create` recreate it:

```bash
git ls-remote https://github.com/sagnis/sagnis-dev refs/tags/v1.0.0-alpha.1
# Only when you have confirmed above is a leftover draft-only tag you want removed:
git push https://github.com/sagnis/sagnis-dev :refs/tags/v1.0.0-alpha.1
```

Never run `git push` deleting tags on published versions or on `ci-artifacts`.

### Throwaway test tag cleanup (never for real releases)

If a maintainer ever performs an explicitly authorized draft-mode experiment on a throwaway tag like `v0.0.0-workflow-test`, remove both draft and test tag immediately afterwards:

```bash
gh release delete v0.0.0-workflow-test --repo sagnis/sagnis-dev --yes
git push https://github.com/sagnis/sagnis-dev :refs/tags/v0.0.0-workflow-test
```

Never apply those commands to `v1.0.0-alpha.1` once published (or any published tag) and never run them without explicit maintainer authorization. Note `dry_run: true` never creates tags or drafts at all and is the preferred validation mechanism.

### Failure in `publish` or `verify` after publish

- If `publish` succeeded (`isDraft == false`) but `verify` failed (e.g. transient CDN/API timeout): **do not delete the published release** and do not re-run `publish` (it correctly refuses non-drafts). Fix transient cause and **re-run only the failed `verify` job** in the GitHub Actions UI (`gh run rerun <run-id> --repo sagnis/sagnis-dev --failed` also re-runs failed jobs; `publish` is already `success` so it is skipped). `verify` is idempotent: public download checks re-run cleanly, and `gh issue comment` + `gh issue close` are safe to repeat (if already closed, it closes again harmlessly — to avoid duplicate comments when manually re-running a partially completed `verify`, check whether the verification comment was already posted first).

---

## 7. Fallback manual runbook (disaster recovery only)

Use only if GitHub Actions is unavailable and a release must still ship. Keep human review, draft-first publishing, and public verification.

```bash
VERSION="1.0.0-alpha.1"   # no leading v
REPO="sagnis/sagnis-dev"
TAG="v${VERSION}"
COMMIT="$(gh api repos/${REPO}/branches/main --jq .commit.sha)"

# 1. Clean isolated worktree at exact main commit (not a dirty checkout):
git clone https://github.com/${REPO}.git /tmp/sagnis-release-manual
cd /tmp/sagnis-release-manual
git checkout --detach "${COMMIT}"

# 2. Use npm >= 11.16.0 (package.json devEngines requires it).
npm install --global npm@11.16.0
npm --version
npm ci

# 3. Full Sagnis tests + pristine forward-apply check:
npm run test:sagnis
git clone --depth 1 --branch 7.2.0 --filter=blob:none --sparse https://github.com/WordPress/wordpress-develop.git /tmp/wp-develop-720
git -C /tmp/wp-develop-720 sparse-checkout set src
test "$(git -C /tmp/wp-develop-720 rev-parse HEAD)" = "790d8bafc313b3d151e7bb8f0e87749a56c2038e"
bash tools/sagnis/patches.sh check-apply /tmp/wp-develop-720 --exact

# 4. Build and package (semver guard checks SAGNIS_VERSION == VERSION):
npm run build
bash tools/sagnis/package.sh "${VERSION}"

# 5. Archive checks and pre-publish Playground smoke:
(cd dist && sha256sum -c "sagnis-${VERSION}.zip.sha256") || (cd dist && shasum -a 256 -c "sagnis-${VERSION}.zip.sha256")
unzip -tq "dist/sagnis-${VERSION}.zip"
npx playwright install --with-deps chromium
node tests/release/smoke.mjs "dist/sagnis-${VERSION}.zip"

# 6. Create DRAFT + prerelease (exact 2 assets):
gh release create "${TAG}" \
  "dist/sagnis-${VERSION}.zip" "dist/sagnis-${VERSION}.zip.sha256" \
  --repo "${REPO}" --target "${COMMIT}" --draft --prerelease \
  --title "Sagnis ${VERSION}" --notes-file "docs/releases/${VERSION}.md"

# 7. Download back into an empty directory and verify byte-for-byte:
mkdir /tmp/sagnis-manual-verify && gh release download "${TAG}" --repo "${REPO}" --dir /tmp/sagnis-manual-verify
(cd /tmp/sagnis-manual-verify && sha256sum -c "sagnis-${VERSION}.zip.sha256")
cmp "/tmp/sagnis-manual-verify/sagnis-${VERSION}.zip" "dist/sagnis-${VERSION}.zip"
gh release view "${TAG}" --repo "${REPO}" --json isDraft,isPrerelease,url

# 8. Human maintainer review on GitHub, THEN publish manually:
gh release edit "${TAG}" --repo "${REPO}" --draft=false --prerelease=true

# 9. Public unauthenticated verification (no GH_TOKEN):
DL="$(mktemp -d)"
curl -fsSL -o "${DL}/sagnis-${VERSION}.zip" "https://github.com/${REPO}/releases/download/${TAG}/sagnis-${VERSION}.zip"
curl -fsSL -o "${DL}/sagnis-${VERSION}.zip.sha256" "https://github.com/${REPO}/releases/download/${TAG}/sagnis-${VERSION}.zip.sha256"
(cd "${DL}" && sha256sum -c "sagnis-${VERSION}.zip.sha256") || (cd "${DL}" && shasum -a 256 -c "sagnis-${VERSION}.zip.sha256")
unzip -tq "${DL}/sagnis-${VERSION}.zip"
curl -fsSL "https://api.github.com/repos/${REPO}/releases?per_page=10" -o "${DL}/releases.json"
php tests/release/verify-discovery.php "${DL}/releases.json" "${VERSION}" "${REPO}"

# 10. Only after every check passes, manually comment on and close the release ticket
#     (verify it has the `release` label first — NEVER close #2):
gh issue view 67 --repo "${REPO}" --json labels
gh issue comment 67 --repo "${REPO}" --body "Sagnis ${TAG} shipped and manually verified: https://github.com/${REPO}/releases/tag/${TAG} (commit ${COMMIT})"
gh issue close 67 --repo "${REPO}"
```

---

## 8. Post-release website update and live `https://sagnis.org` verification

Release ticket closure happens when the **GitHub Release** itself ships and passes verification. Updating `https://sagnis.org` is the immediate follow-up step.

### Trigger website update

If `SAGNIS_WEBSITE_ACTIONS_TOKEN` is not configured (or auto-dispatch warned), run manually:

```bash
gh workflow run update-release-links.yml --repo sagnis/website -f version=1.0.0-alpha.1 -f tag=v1.0.0-alpha.1
```

`update-release-links.yml` in `sagnis/website`:

1. Fetches `https://api.github.com/repos/sagnis/sagnis-dev/releases/tags/v1.0.0-alpha.1` unauthenticated and **fails unless `draft: false`**.
2. Downloads `.zip.sha256` and writes `release.json` (`version`, `tag`, `released: true`, `zip_url`, `sha256`, `checksum_url`, `notes_url`, `sandbox_url`).
3. Rewrites only the marked release blocks in `index.html` (`<!-- release-cta:start -->` … `<!-- release-cta:end -->` and `<!-- release-status:start -->` … `<!-- release-status:end -->`): hero **Download Sagnis 1.0.0-alpha.1** button linking directly to `sagnis-1.0.0-alpha.1.zip`, **Try in Playground** sandbox link, **Release notes** and **SHA-256 checksum** links, and updated `#alpha-status` panel.
   - Playground sandbox URL uses a CORS-safe Blueprint: `preferredVersions: { wp: "7.2", php: "8.3" }`, `login: true`, `landingPage: "/wp-admin/about.php"`, and an `unzip` step with `zipFile: { resource: "url", url: "<zip_url>" }` and `extractToPath: "/"` (ZIP root `wordpress/` lands in Playground's `/wordpress` docroot).
4. Runs `npm ci`, `npm test` (which checks both pre-release and simulated released layouts), and a real Playwright run against `https://playground.wordpress.net` (up to ~180s timeout) verifying the sandbox boots Sagnis `1.0.0-alpha.1` (`About Sagnis` screen showing `1.0.0-alpha.1`) **before** opening any PR.
5. Pushes branch `chore/release-1.0.0-alpha.1-links` (force-push with lease only on that dedicated branch) and opens/updates a PR (or prints the manual compare URL fallback if org policy blocks Actions PR creation — see §2.4).

### Merge and verify live `https://sagnis.org`

1. Review and merge the website PR. Existing `pages.yml` deploys `main` to `https://sagnis.org` via GitHub Pages.
2. Verify the live site with a **browser User-Agent** (Cloudflare proxy in front of `sagnis.org` may return `403` to default `Python-urllib` or non-browser user agents):

```bash
UA="Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36"
ZIP_URL="https://github.com/sagnis/sagnis-dev/releases/download/v1.0.0-alpha.1/sagnis-1.0.0-alpha.1.zip"
SUM_URL="${ZIP_URL}.sha256"

# Fetch live homepage HTML with browser UA:
curl -fsSL -A "${UA}" https://sagnis.org/ -o /tmp/sagnis-home.html

# Confirm direct download, checksum, notes, and Playground sandbox hrefs are present:
grep -F "${ZIP_URL}" /tmp/sagnis-home.html
grep -F "${SUM_URL}" /tmp/sagnis-home.html
grep -F "https://github.com/sagnis/sagnis-dev/releases/tag/v1.0.0-alpha.1" /tmp/sagnis-home.html
grep -F "https://playground.wordpress.net/#" /tmp/sagnis-home.html

# Confirm hero download link and checksum URLs resolve HTTP 200 and SHA-256 matches:
curl -fsSL -A "${UA}" "${ZIP_URL}" -o /tmp/sagnis-live.zip
curl -fsSL -A "${UA}" "${SUM_URL}" -o /tmp/sagnis-live.zip.sha256
(cd /tmp && shasum -a 256 -c /tmp/sagnis-live.zip.sha256 2>/dev/null || shasum -a 256 /tmp/sagnis-live.zip)
# Or run sha256sum -c on a directory containing the exact filenames downloaded.
```

Also verify in a browser:

- Hero **Download Sagnis 1.0.0-alpha.1** downloads the ZIP and `.sha256` checksum matches.
- Release notes and `.zip.sha256` links open HTTP 200 pages.
- **Try in Playground** link boots Playground to `About Sagnis` showing `1.0.0-alpha.1`.
- Canonical logo traces unchanged, dark mode still correct, and zero horizontal overflow at mobile width (360px) — these are also checked automatically on the website PR by `pages.yml` (`npm test`).

Finally, post a follow-up comment on the release ticket (#67, even though it is already closed by the workflow — or on #67's thread) confirming live `sagnis.org` verification. Do **not** close or edit issue #2.
