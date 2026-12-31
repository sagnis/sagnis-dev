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

## Native multilingual content and interface locales

Native multilingual content publishing (#49) ships **starting in Alpha 11 builds on the `1.0.0` train** (it is not included in Alpha 10 `1.0.0-build.20261231084507` or earlier builds). Content languages and Sagnis interface languages are two deliberately separate mechanisms — do not conflate them:

- **Interface localization (Sagnis-authored UI strings):** Sagnis UI strings use the `sagnis` and `sagnis-admin` text domains, separate from WordPress core's `default` domain. Bundled Sagnis interface catalogs exist for `lt_LT` (Lithuanian), `es_ES` (Spanish), and `ar` (Arabic, RTL) from Alpha 4 (#76–#78). For any other locale — including `de_DE` (German) or `fr_FR` (French) — or for individual untranslated msgids, Sagnis-authored interface strings fall back to their English source strings via normal gettext fallback (`sagnis_i18n_t` and `gettext`). Core-authored interface strings use official WordPress core packs for the active admin/user locale.
- **Content multilingual publishing (per-language sites):** each content language is a separate WordPress Multisite blog with its own posts table and its own per-blog `WPLANG` option. Provisioning a language site downloads the official WordPress core language pack for that `WPLANG` (non-fatal warning + English core string fallback if download fails). Per-site `WPLANG` drives core `get_locale()`, `<html lang>` (`language_attributes()`), and `WP_Locale` dates/months/plurals/core strings on that blog's front-end. Adding German or French content sites therefore installs official **core** packs for dates/months/core strings; it **does not** author or bundle Sagnis `sagnis`/`sagnis-admin` interface translations for German or French, so Sagnis-specific admin UI labels remain English on those locales unless a reviewed Sagnis catalog is later bundled for them.

Runbooks for content multilingual publishing and ecosystem boundaries: [`docs/multilingual.md`](multilingual.md) and [`docs/multilingual-compatibility.md`](multilingual-compatibility.md).

### Cookie SSO scope, domains, and Playground suitability

- **Main-domain subdomains** (for example `fr.langtest.test` under `langtest.test`, or `de.example.com` under `example.com`) share scoped login cookies via `COOKIE_DOMAIN` set to `.<network-domain>` when `SUBDOMAIN_INSTALL` is `false` and `COOKIE_DOMAIN` is not explicitly defined beforehand. Cookies are port-agnostic per RFC, so non-standard development ports on the main host and its subdomains share the SSO session. Administrators hosting untrusted apps on sibling subdomains can opt out with `add_filter( 'sagnis.multilingual_subdomain_cookie_sso', '__return_false' )` to keep cookies host-only.
- **Custom domains** (for example `brandb.test` or `example.fr`) receive host-only login cookies (`COOKIE_DOMAIN` stays empty / no `Domain` attribute on auth cookies), so logged-in users sign in once per custom domain for wp-admin. Public front-end pages, switcher links, and `hreflang` URLs never require login and always carry full absolute hosts.
- **Playground / SQLite suitability:** on Playground the loopback host is typically `127.0.0.1:<port>` (an IP literal), where subdirectory topology (`/de/`) is the native default and works immediately without DNS or hostname mapping. Subdomain topology on an IP-literal or `localhost` network host is rejected cleanly before any site creation with `WP_Error` `sagnis_multilingual_invalid_topology` (use subdirectory topology in Playground).
