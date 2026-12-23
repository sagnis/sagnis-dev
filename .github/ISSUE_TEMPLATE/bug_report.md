---
name: Bug report
about: Report something broken or behaving unexpectedly in Sagnis
labels: bug
---

<!--
Do NOT use this form to report security vulnerabilities. Report them privately via GitHub Security Advisories:
https://github.com/sagnis/sagnis-dev/security/advisories/new

Before submitting, please search open and closed issues to check for duplicates.
-->

## Summary

<!-- What went wrong? One or two sentences. -->

## Environment

- **Sagnis version / Build ID:** <!-- e.g. base 1.0.0, Build ID 20261223142500 (artifact 1.0.0-build.20261223142500), or test package commit SHA — shown in Site Health -->
- **Channel:** <!-- alpha / beta / stable, or not sure / test build (shown in Site Health and admin footer) -->
- **WordPress compatibility version:** <!-- e.g. 7.2 ($wp_version / wp_get_wp_version()) -->
- **Install source:** <!-- Official release ZIP / CI artifact / npm run build + package:test / Playground preview -->
- **Installation type:** <!-- Fresh install / upgraded from another build; single-site or multisite -->
- **PHP version:** <!-- e.g. 8.3 -->
- **Database:** <!-- MySQL or MariaDB version -->
- **Web server / OS:** <!-- e.g. nginx on Ubuntu 24.04, Apache, Playground -->
- **SAGNIS_BRANDING_MODE (if set):** <!-- sagnis (default), stock, or custom slug -->

## Steps to reproduce

1. <!-- Step 1 -->
2. <!-- Step 2 -->
3. <!-- Step 3 -->

## Expected behavior

<!-- What should have happened? -->

## Actual behavior

<!-- What happened instead? Include exact error messages or screenshots where helpful. -->

## Does it reproduce on stock WordPress?

<!-- Important for routing: please test unmodified WordPress on the same compatibility version (e.g. 7.2) with the same plugins/theme if possible. -->

- [ ] Reproduces on unmodified upstream WordPress (likely an upstream bug — see note below)
- [ ] Only happens with Sagnis (Sagnis-specific defect)
- [ ] Unknown / not tested

<!-- If it reproduces on stock WordPress AND Sagnis does not change its behavior, we may track forwarding it to WordPress Trac via the "Upstream WordPress issue candidate" template. -->

## Active plugins, theme, and mu-plugins

<!-- List installed plugins/theme (and any drop-ins such as object-cache.php or db.php), or write "none". Include anything custom in wp-content/. -->

## Logs and additional context

<!-- Relevant PHP error log entries, browser console errors, Site Health info (redact passwords, salts, tokens, and personal data), and anything else useful. -->
