# Sagnis localization

Sagnis preserves the standard WordPress core language-pack flow and keeps its own strings in the `sagnis` and `sagnis-admin` domains. Core packs write only the `default` domain; they do not overwrite Sagnis catalogs.

## Alpha 4 catalog set

The first Sagnis-authored catalogs are bundled for:

- `lt_LT` — Lithuanian
- `es_ES` — Spanish
- `ar` — Arabic (RTL)

These are initial catalogs, not a claim that every Sagnis string is translated. A missing entry or unsupported locale falls back to the English source string through normal gettext behavior. Core UI localization remains restored WordPress capability, not a Sagnis innovation.

## Building trusted packs

Catalog sources are the reviewed `languages/catalogs/<domain>-<locale>.po` files. Build runtime catalogs and distribution packs with:

```bash
php tools/i18n/build-language-packs.php
php tools/i18n/build-language-packs.php --check
```

The command writes bundled `sagnis-<locale>.mo` and `sagnis-admin-<locale>.mo` files under `src/wp-includes/sagnis/languages/`, plus a pack ZIP and sidecar manifest under `languages/packs/`. Each pack contains only the two `.mo` files and `manifest.json`; the manifest records the Sagnis version, WordPress compatibility baseline, locale, byte sizes, and SHA-256 hashes. The release workflow's signed release assets provide the distribution authenticity boundary; the pack manifest detects corruption and accidental mismatch.

Pack contents are domain-isolated, traversal-free, and never contain PHP or core executable files. After the containing release has passed its signed release verification, Sagnis installs a pack with `sagnis_install_language_pack()`; it verifies the manifest and every catalog hash, stages privately, copies both domains atomically into `WP_LANG_DIR`, and restores the previous catalogs if either write fails. Missing or invalid catalogs leave the site on its existing locale and English fallback.

## Verification

```bash
for f in tests/sagnis/issue{76,77,78}-tests.php; do php "$f"; done
php tools/i18n/make-pot.php --check
# Add --localization to the packaged release smoke for core-pack, RTL, and fallback checks.
node tests/release/smoke.mjs --localization dist/sagnis-<artifact-version>.zip
```

Initial catalog translations should be reviewed for terminology, placeholders, plural forms, RTL layout, and attribution before adding more locales.
