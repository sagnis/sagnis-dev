# Sagnis Compatibility Verification Report: <Plugin Name> (<Edition>) <version>

<!--
Copy this file to docs/certifications/<slug>-<version>.md for a passing
certification only. Remove all HTML comments in the published report. Never
include license keys, NFR tokens, private download URLs with tokens, backoffice
links, or proprietary source code patches in this file.
-->

| Field | Value |
| --- | --- |
| Plugin and edition | <Exact plugin name and edition, e.g. Lite / Pro / Free> |
| Vendor / author | <Vendor name and official website URL> |
| Package version | <Exact package version, matching badge text> |
| Package ZIP SHA-256 | `<64-character lowercase hex SHA-256>` |
| Official package source | <WordPress.org release page URL or vendor official portal product name — no tokenized URLs> |
| Test authorization | <Public release download, or vendor-granted NFR review license (key stored privately — never written here)> |
| Verification date (UTC) | <YYYY-MM-DD> |
| Verified by | <Human verifier name>, on behalf of Sagnis (`<contact email, e.g. hello@sagnis.org>`) |
| Sagnis / WordPress baseline | <Sagnis release tag or build commit, and WordPress version e.g. 7.2> |
| PHP runtime | <e.g. 8.3.x> |
| Database engines | <e.g. MySQL 8.4.x, MariaDB 11.4.x — exact versions from CI logs> |
| Test environment | <GitHub Actions `ubuntu-latest` Docker services / other native CI environment> |
| Table-prefix layouts tested | <Stock default `wp_`/`wp_2_`; non-default resolved prefix description> |
| Canonical report URL | `https://github.com/sagnis/sagnis-dev/blob/main/docs/certifications/<slug>-<version>.md` |
| Official badge image URL | `https://sagnis.org/assets/badges/<slug>-<version>.svg` |

## Certification scope and outcome

**Outcome:** **VERIFIED COMPATIBLE** on all flows declared below for the exact
package version and environment recorded above.

| Tested flow / check | Stock default prefixes | Non-default resolved prefixes | Result & evidence notes |
| --- | --- | --- | --- |
| Fresh install / plugin activation | Pass | Pass | <notes> |
| <Flow 2, e.g. backup / export> | Pass | Pass | <notes> |
| <Flow 3, e.g. restore / import> | Pass | Pass | <notes> |
| Site 1 vs site 2 data & table isolation | Pass | Pass | <notes> |
| URL / `home` / `siteurl` / serialized option integrity | Pass | Pass | <notes> |
| SQL errors (WP `debug.log` / `$wpdb->last_error`) | 0 errors | 0 errors | <notes> |

## Test runs and reproducible evidence

- CI workflow and run links: <public GitHub Actions run URLs and conclusion>
- Machine-readable artifacts: <artifact names containing JSON results and logs>
- Public test harness reference: <path and commit in `sagnis/sagnis-dev` if public harness exists>

## Untested boundaries (not covered by this certification)

- <Untested paid add-ons, untested engines/backends, untested network sizes or URL structures (subdomain vs subdirectory), untested migration directions, or Pro-only features outside scope.>

## Re-verification and withdrawal

This certification applies only to package version **<version>** (<Edition>) on the
environment above. It is not a guarantee for newer versions or other editions.
Re-verification can be requested from Sagnis (`<contact email>`) or by running the
referenced public harness on a new package release. Badge display is governed by
the [Sagnis Verified Compatibility badge usage terms](README.md#badge-usage-terms-for-vendors-and-plugin-authors).
Any withdrawal of this certification is recorded in
[`docs/certifications/README.md`](README.md).

## Official badge for this version (copy after merge and deploy)

HTML:

```html
<a href="https://github.com/sagnis/sagnis-dev/blob/main/docs/certifications/<slug>-<version>.md"><img src="https://sagnis.org/assets/badges/<slug>-<version>.svg" alt="Verified on Sagnis: <Plugin Name> (<Edition>) <version>" width="440" height="88"></a>
```

Markdown:

```markdown
[![Verified on Sagnis](https://sagnis.org/assets/badges/<slug>-<version>.svg)](https://github.com/sagnis/sagnis-dev/blob/main/docs/certifications/<slug>-<version>.md)
```
