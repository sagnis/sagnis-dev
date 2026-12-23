Bundled Sagnis text-domain .mo catalogs (#75)

Runtime catalogs for two Sagnis text domains live here in standard WordPress naming:
- sagnis-<locale>.mo         — 'sagnis' text domain (outside / visitor-facing strings)
- sagnis-admin-<locale>.mo   — 'sagnis-admin' text domain (admin panel / installer strings)

Source .pot templates are maintained in the repository under languages/:
- languages/sagnis.pot
- languages/sagnis-admin.pot
Generate/verify them with: php tools/i18n/make-pot.php (or --check for CI).

WordPress also allows dropping .mo overrides in wp-content/languages/ (WP_LANG_DIR),
which take precedence over bundled copies. Locales without a Sagnis .mo file fall back
to English source strings via normal WordPress gettext behavior. Sagnis-authored
locale translations are planned for beta.1 (#77).
