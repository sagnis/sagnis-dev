# Security Policy

Sagnis is a downstream WordPress distribution and is currently on a pre-release Alpha rollout track toward Beta and Stable. We take security reports seriously and coordinate fixes privately before public disclosure.

> **Conduct reports are separate:** For community behavior / Code of Conduct concerns, use the private reporting channel and `[Conduct]` title prefix in [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md). Never publish conduct reports as security advisories.

## Reporting a Vulnerability

**Report suspected vulnerabilities privately via GitHub Security Advisories:**

<https://github.com/sagnis/sagnis-dev/security/advisories/new>

Please **do not open public GitHub issues, pull requests, or discussions** for unresolved vulnerabilities. Do not post proof-of-concept details in public comments or upstream WordPress issues.

### What to include

To help us triage quickly, please provide:

- **Sagnis version and Build ID** (base version and Build ID from Site Health or `sagnis_version_metadata()` — e.g. base `1.0.0` and Build ID `20261223142500` / artifact `1.0.0-build.20261223142500`), plus **channel** (`alpha`, `beta`, or `stable`).
- **WordPress compatibility version** (`wp_get_wp_version()` or `$wp_version`).
- **Environment:** PHP version, database (MySQL/MariaDB) version, web server, operating system, and whether the site is multisite.
- **Impact:** what an attacker can do, required privileges or user interaction, and affected configuration.
- **Reproduction steps and proof-of-concept material** sufficient for a maintainer to reproduce the issue on a test install.
- Whether the issue also reproduces on **unmodified upstream WordPress** (if known), and any relevant Sagnis settings or installed plugins.

## Supported Versions

Sagnis tracks product version (`X.Y.Z`), Build ID, and rollout channel (`alpha`, `beta`, `stable`) separately — see [docs/versioning-and-release-strategy.md](docs/versioning-and-release-strategy.md). Sagnis has **no RC channel or stage**.

Security fixes target the current active build on each supported channel/line, not historical build archives:

| Version / channel line | Supported |
| --- | --- |
| Current Stable minor line (latest published verified build on the Stable channel) | Yes — full security and maintenance once Stable publishes |
| Previous Stable minor line | Critical security/maintenance support for **90 days after the next Stable minor ships** (per versioning doc §8); users should plan to move to the current Stable line |
| `alpha` prerelease channel — **latest published build on that channel** | Yes (prerelease) |
| `beta` prerelease channel — **latest published build on that channel** | Yes (prerelease) |
| `main` branch | Supported for development review — security fixes are authored here for release builds; `main` is not a production update offer |
| Superseded Alpha/Beta builds, older test builds from arbitrary commits, or self-modified distributions | No — update to the current build on your channel or switch to a supported channel |

How security updates are delivered:
- Fixes ship in **new verified Sagnis release builds** published on [GitHub Releases](https://github.com/sagnis/sagnis-dev/releases) (and linked from [sagnis.org](https://sagnis.org)), each with SHA-256 checksums and signed release manifests on builds including the signed-update system (#6).
- Builds including signed native updates (#6) support verified native updates on the selected channel and explicit rollback with DB-schema guard. Older builds — including the first published Alpha `1.0.0-build.20261223202905` — update via **manual verified ZIP upgrades** with SHA-256 checksum verification, preserving `wp-content/` and `wp-config.php`. Composer-managed installations update via their Composer workflow once Composer packages are available (#117–#120).
- **Prerelease channels receive frequent builds:** sites on `alpha` or `beta` must stay on the current active build of their selected channel to receive security fixes. Sagnis does not maintain historical Alpha/Beta builds.

## Response, Triage, and Coordinated Disclosure

- **Acknowledgment goal:** within **5 business days** of receiving a report.
- **Status updates:** at least every **14 days** while a report remains open and unresolved.
- **Coordinated disclosure target:** default target of **90 days** from report to public disclosure, adjusted by agreement with the reporter for critical fixes, upstream coordination, or active exploitation.
- **Where triage happens:** GitHub Private Vulnerability Reporting and Security Advisories. Sensitive fixes use temporary **private advisory forks** so code is not exposed in public branches or CI logs before the fix is ready.
- **When advisories are published:** only after a fix and a clear upgrade path (native verified update where available and manual verified ZIP instructions, as applicable) for affected installations are available.
- **CVEs:** when appropriate and with the reporter's consent, we use GitHub's CVE-request feature for published advisories.
- **Triage model:** advisories are triaged by project security maintainers under the repository's protected `main` branch and required package/build checks.

## Sagnis Defects vs. Upstream WordPress / Gutenberg Defects

Sagnis builds on WordPress core and a pinned Gutenberg build artifact. We distinguish defects introduced by Sagnis from defects in upstream components.

- A report is treated as **upstream-only** (and may be redirected to the upstream project) only when **both** are true:
  1. It reproduces on the **unmodified** affected upstream project, and
  2. **No Sagnis code, configuration, packaging, or distribution behavior** changes its exploitability, preconditions, or impact.
- **Official private upstream channels:**
  - **WordPress core:** the official [WordPress security program](https://wordpress.org/about/security/) (WordPress's coordinated reporting channel on HackerOne). Never disclose unresolved vulnerabilities in public WordPress.org Trac tickets, forums, or GitHub issues.
  - **Gutenberg and third-party dependencies:** use that project's documented security reporting channel or private vulnerability reporting.
- **Reporter consent:** if a report arrives through a Sagnis private advisory, we will **ask for your consent** before sharing your identity or your report details with upstream maintainers.
- **Sagnis involvement:** if Sagnis modifications affect the issue's exploitability or impact, we retain responsibility in the Sagnis process and coordinate with upstream maintainers rather than redirecting you away or leaving the report unowned.
- **Upstream remediation tracking:** even when a root cause is upstream, we track upstream remediation and Sagnis exposure, and ship a fixed Sagnis release with clear upgrade instructions when needed.
- **After public disclosure:** Sagnis advisories reference the upstream advisory or CVE rather than creating duplicate attribution, and do not publish non-public upstream details.
- **No Sagnis action needed:** if a report is confirmed upstream-only and requires no Sagnis-specific change, we close Sagnis triage with a neutral explanation that avoids exposing sensitive details.

## Build and Dependency Vulnerabilities

Build-time npm dependencies and release-tooling security triage follow [docs/dependency-security.md](docs/dependency-security.md). Vulnerabilities that affect Sagnis builds or shipped bundles are still reported privately via GitHub Security Advisories, never in public issues.

## Rewards and Reporter Credit

- Sagnis currently has **no bug-bounty program and makes no monetary reward commitment**.
- We are glad to credit reporters in published advisories and release notes **when requested and appropriate**, and will obtain consent before publishing attribution details.
