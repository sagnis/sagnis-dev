# Sagnis Verified Compatibility certifications

This directory holds formal, version-scoped **Sagnis Verified Compatibility**
verification reports and the rules governing Sagnis compatibility badges.

They are separate from [`docs/plugin-compatibility.md`](../plugin-compatibility.md).
The compatibility matrix tracks known issues and tested configurations — being
listed there (or passing specific flows) is **not** a certification.

## Core certification principles

1. **Results-based and independent.** Sagnis certification is never guaranteed
   in advance and is never sold. Sponsored, donated, or NFR ("not for resale")
   review licenses and developer evaluation keys never influence outcomes:
   certification is issued only when every flow declared in the report's
   certification scope passes verification.
2. **Version- and edition-scoped.** Every report and badge names the exact plugin
   package version, edition (for example Lite vs Pro when relevant), and ZIP
   SHA-256 that was tested, along with the tested Sagnis/WordPress baseline, PHP
   and database engine versions, table-prefix layouts, and flows tested. A badge
   for one version or edition does not certify other versions or editions.
3. **Version-pinned badge pixels and filename.** Badges bake `Package version: X`
   into the SVG image itself and are stored at
   `https://sagnis.org/assets/badges/<slug>-<version>.svg`. This prevents a badge
   from being displayed beside an untested future package version.
4. **Reproducible public evidence.** Every report records package SHA-256,
   environment versions, tested flows and outcomes, and links to public CI run
   IDs/artifacts (or public run logs) from the run that produced the result.
5. **Secrets and proprietary code hygiene.** Reports and public issues never
   contain license keys, NFR tokens, private portal download URLs with embedded
   tokens, or backoffice links. Proprietary paid-plugin source excerpts and
   unified-diff patches are **not** published in public reports — defects and
   candidate patches for paid packages are shared privately with the vendor's
   engineering team first (typically 14–30 days for non-security bugs, longer via
   coordinated disclosure for security issues). Public reports describe test
   outcomes and our own test methodology only.
6. **Re-verification and withdrawal.** A certification applies only to the stated
   package version and environment. Sagnis may withdraw a certification if a
   report is found to be materially erroneous or falsified; withdrawal is
   recorded in this index and the report history. New package versions require a
   new verification run before receiving a new version-pinned badge.

## Certification index

| Plugin (edition) | Package version | Sagnis / WordPress | Database engines | Tested date | Verification report | Badge |
| --- | --- | --- | --- | --- | --- | --- |
| *None issued yet* | — | — | — | — | — | — |

Design specimen artwork (clearly watermarked `SPECIMEN — NOT A CERTIFICATION`,
never for vendor use) is published at
[`https://sagnis.org/assets/badges/sample-specimen.svg`](https://sagnis.org/assets/badges/sample-specimen.svg)
once deployed from `sagnis/website`.

## How a certification is issued

Only a human maintainer/reviewer may merge a certification report and badge.

1. **Obtain the package legitimately.** Download from WordPress.org for public
   plugins, or from the vendor's official customer portal using a genuine
   vendor-issued license key or vendor-granted NFR license. Never bypass license
   gates or use resold/third-party keys. Store keys only in a password manager or
   CI secret store — never in Git, issues, logs, or reports.
2. **Pin and hash the artifact.** Record exact package version and compute ZIP
   SHA-256. In CI, verify the SHA-256 before unpacking so later runs cannot
   silently swap the tested artifact.
3. **Run the declared test matrix on native databases.** Use native MySQL and/or
   MariaDB Docker services on GitHub Actions (never mocks for a certification).
   Test declared flows on stock default prefixes and on resolved non-default
   table-prefix layouts, including site 1 vs site 2 data isolation, URL/options
   correctness, and database state checks via direct SQL outside plugin caches.
   Save machine-readable JSON results as workflow artifacts.
4. **Check the certification bar.** Every flow declared in the report's scope must
   pass. If flows fail, do not issue a certification badge — document findings in
   the compatibility matrix and report them upstream (privately first for
   proprietary packages). If vendor fixes are required, re-test a new release
   before issuing a badge.
5. **Write the verification report.** Copy
   [`template.md`](template.md) to
   `docs/certifications/<slug>-<version>.md` and fill every field. Update the
   **Certification index** table above in the same PR. For plugins already in
   `docs/plugin-compatibility.md`, add a link to the report in that plugin's
   tracking cell (and update the matrix note if certification covers specific
   flows while other flows remain unverified).
6. **Generate and publish the version-pinned badge.** From `sagnis-dev` run:

   ```sh
   node tools/sagnis/build-certification-badge.mjs \
     --slug <slug> \
     --version <version> \
     --name "<Plugin Name (Edition)>" \
     --out <path-to-sagnis-website>/assets/badges/<slug>-<version>.svg
   ```

   Verify byte-identical output with:

   ```sh
   node tools/sagnis/build-certification-badge.mjs \
     --slug <slug> --version <version> --name "<Plugin Name (Edition)>" \
     --check --out <path-to-sagnis-website>/assets/badges/<slug>-<version>.svg
   ```

   Open a PR in `sagnis/website` adding `assets/badges/<slug>-<version>.svg` (the
   website's `assets/` tree is deployed automatically to GitHub Pages). Include
   the edition in `--name` (e.g. `Example Plugin Pro`, `Example Plugin Lite`) so a
   badge never blurs paid vs free editions.

7. **Deploy and verify live.** Merge the report PR and badge PR (only after all
   required CI checks pass), confirm the Pages deploy workflow succeeds on
   `website` `main`, and confirm unauthenticated HTTP `200` with an SVG content
   type at `https://sagnis.org/assets/badges/<slug>-<version>.svg` and public
   access to the report on GitHub.

## Badge usage terms (for vendors and plugin authors)

When Sagnis grants a certification, the vendor and plugin author are granted a
non-exclusive, royalty-free permission to display the official SVG badge **only**
under all of these conditions:

- **Link to the canonical report.** The badge must be hyperlinked to the
  canonical verification report on GitHub for the exact tested version (HTML
  and Markdown snippets are included in every report).
- **Exact version and edition match.** The badge may be shown only alongside the
  exact package version and edition named on the badge and in the linked report.
  Do not display it next to a "latest version" download button or marketing copy
  that implies future or untested versions are certified.
- **Unmodified artwork.** Display the official SVG file unmodified (no edited
  colors, text, or version labels). Do not use the `sample-specimen.svg` specimen
  artwork or any self-made badge containing "Sagnis" certification wording.
- **Scope honesty.** The badge may not be used to imply Sagnis guarantees plugin
  compatibility on all WordPress versions, all hosts, untested paid add-ons, or
  that Sagnis endorses the vendor's paid support, pricing, or unrelated products.
- **Withdrawal.** Sagnis may withdraw a certification if the underlying report is
  withdrawn or found materially erroneous. The vendor must remove a withdrawn
  badge within 30 days of written notice (immediately for any altered or
  misattributed badge).

Third-party badge embeds are static images and external links chosen by the
vendor; Sagnis does not track vendor sites with badge scripts.
