# Sagnis core patches

Direct modifications to any existing upstream WordPress file (templates and static
files under `src/` or root `wp-config-sample.php`) are kept minimal and **always**
tracked here as numbered patches — never committed directly to an upstream file
without a matching patch in `patches/core/`. Sagnis-owned files and directories
(`src/wp-includes/sagnis/`, `src/wp-admin/sagnis/`, `branding/`, `tools/`, `tests/sagnis/`)
are tracked normally in git. The bulk of Sagnis runtime branding lives in
`src/wp-includes/sagnis/` and `src/wp-admin/sagnis/` and is attached through
WordPress hooks and filters.

**All patches are generated directly against the pristine upstream WordPress baseline**
(`WordPress/wordpress-develop` at commit `790d8bafc313b3d151e7bb8f0e87749a56c2038e` / tag
`7.2.0`) — never against an intermediate Sagnis commit or draft state. (An earlier
revision of `0002` contained a diff between two Sagnis draft states and therefore did
not apply forward onto clean upstream WordPress; #50 fixed it and added a CI
forward-application check to prevent that class of error permanently.)

## Patches

Patch numbers are **never renumbered** when a patch is retired or merged — retired
numbers simply leave gaps (`0009` is retired). Every `.patch` file in `patches/core/`
must appear in the table below, and every patch listed must exist (enforced by
`tests/sagnis/brand-tests.php`).

| Patch | Files touched | Why a direct edit is needed (and runtime module owner) |
| --- | --- | --- |
| `0001-load-sagnis-bootstrap.patch` | `src/wp-settings.php` | WordPress has no upstream hook that runs early enough to load distribution hooks before login/installer headers and core update actions without loading a plugin or mu-plugin drop-in. `bootstrap.php` is required after `default-filters.php` (and before multisite init and `pluggable.php`) — **Early Bootstrap v1** load point unchanged. Adds one narrow pre-object-cache `require` of `sagnis/ms-layout.php` immediately after `wp_set_wpdb_vars()` (before `wp_start_object_cache()`) to restore persisted Multisite constants before `WP_Object_Cache` / object-cache drop-ins initialize (#300). Contract in [`docs/bootstrap.md`](../docs/bootstrap.md). Owner: `src/wp-includes/sagnis/bootstrap.php`, `ms-layout.php`. |
| `0002-brand-about-page-hook.patch` | `src/wp-admin/about.php` | `about.php` has no action/filter inside its page body and hardcodes WordPress release copy/images. Wraps existing body in `sagnis.replace_about_body` filter and `sagnis.render_about_body` action (leaving default body untouched when not filtered). Upstream proposal investigation: `sagnis/upstream-work` issue #29. Owner: `src/wp-admin/sagnis/about.php`. |
| `0003-sample-comment-email-hook.patch` | `src/wp-admin/includes/upgrade.php` | `wp_install_defaults()` writes the sample comment via raw `$wpdb->insert()` with non-translated `'wapuu@wordpress.example'`, bypassing `wp_insert_comment` and `gettext`. A 1-line `sagnis.sample_comment_email` filter cannot be replaced by a runtime hook. Upstream investigation: `sagnis/upstream-work` #30. Owner: `src/wp-includes/sagnis/sample-data.php`. |
| `0004-info-page-hooks.patch` | `src/wp-admin/privacy.php`, `src/wp-admin/contribute.php` | Like `about.php`, these pages have no body hooks and hardcode WordPress.org content. Wraps each body in `sagnis.replace_about_privacy_body` / `sagnis.replace_about_contribute_body` filters and render actions. Upstream investigation: `sagnis/upstream-work` #29. Owner: `src/wp-admin/sagnis/info-pages.php`. |
| `0005-brand-install-docs.patch` | `src/readme.html`, `wp-config-sample.php` | `readme.html` is static HTML and `wp-config-sample.php` is upstream sample config — neither has runtime hooks. Tracks Sagnis copy, links, and default table prefix (`sagnis_`); CRLF line endings in `wp-config-sample.php` are preserved. |
| `0006-remove-update-services.patch` | `src/wp-admin/includes/schema.php`, `upgrade.php`, `network/site-settings.php`, `options-writing.php`, `options.php`, `src/wp-includes/comment.php`, `default-filters.php`, `formatting.php`, `ms-default-filters.php` | Closed ticket #178 intentionally **removes Update Services options, `generic_ping`/`privacy_ping_filter` functions, and configuration hooks from shipped core source** (contract-tested for source-string absence by `issue178-tests.php`, not merely hidden at runtime). Deleting them via a core patch keeps `ping_sites`/`generic_ping` out of `src/`; pingbacks/trackbacks remain (`issue178-tests.php` asserts this). |
| `0007-remove-post-via-email.patch` | Modified: `schema.php`, `network/site-settings.php`, `options-writing.php`, `options.php`, `formatting.php`, `ms-default-filters.php`, `taxonomy.php`; deleted: `src/wp-mail.php`, `src/wp-includes/PHPMailer/POP3.php`, `src/wp-includes/class-pop3.php` | Closed ticket #179 intentionally **deletes the `wp-mail.php` and POP3 entry points and removes mailserver option strings from shipped source** (contract-tested by `issue179-tests.php` for file absence and string absence). Ordinary `wp_mail()`/PHPMailer delivery stays intact. (JS/CSS hunks removed in #332 cruft trim; `$ltr_fields` and option rows stay trimmed to keep #179 string-absence contract.) |
| `0008-remove-admin-ajax-entrypoint.patch` | Deletes `src/wp-admin/admin-ajax.php` only | Sagnis ships no physical `admin-ajax.php` (#194): historical requests reach `index.php` and 307-redirect to `/wp-json/sagnis/v1/legacy-ajax`, dispatched inside the REST route callback (where `DOING_AJAX`/`WP_ADMIN` are scoped after routing). Front controllers are unpatched upstream files. Requires web-server front-controller rewrite for nonexistent pretty URLs — see [`docs/admin-ajax-migration.md`](../docs/admin-ajax-migration.md). Owner: `src/wp-includes/sagnis/legacy-ajax.php`. |
| `0010-site-table-prefix-hooks.patch` | `src/wp-admin/includes/upgrade.php`, `src/wp-includes/class-wpdb.php` | Two concerns: (1) `do_action( 'wp_before_install_schema' )` immediately before `make_db_current_silent()` in `wp_install()` — no upstream hook fires before initial fresh-install schema creation (`wp_install` action and `after_populate_network` run after), needed to prepare/persist padded table layout before `dbDelta` (upstream investigation: `sagnis/upstream-work` #28). (2) `wpdb_blog_prefix` filter in `wpdb::get_blog_prefix()` — core has no prefix filter (existing upstream proposal: `sagnis/upstream-work` #6, Core Trac #51779 / PR #17226). Runtime listeners: `src/wp-includes/sagnis/installer.php` and `ms-layout.php`. (`install.php` hunk retired in #332: runtime `plugins_loaded` `sagnis_run_before_install_schema_once` covers it.) |
| `0011-mixed-address-resolver.patch` | `src/wp-includes/ms-settings.php` | Multisite domain/path resolution runs in `ms-settings.php` before `site_url()` options and without plugin hooks at that exact point. Delegates early to `sagnis_resolve_request_site()` (`resolver.php`): when mappings exist, resolves `WP_Site` or fails closed (404); when no domain mappings exist, returns `null` after a single batched query so core's normal multisite lookup runs unchanged. Owner: `src/wp-includes/sagnis/resolver.php`. |
| `0012-installer-multisite-capabilities.patch` | `src/wp-admin/install.php` | Calls `sagnis_initialize_multisite_on_install( new WP_User( $result['user_id'] ), true )` right after `wp_install()` on the HTTP `install.php` flow as a drop-in safety net for replacement `wp_install()` implementations. (The `upgrade.php` hunk was retired in #332 in favor of runtime `wp_install` action wrapper `sagnis_initialize_multisite_from_wp_install` at priority 100, which passes `$allow_sqlite = true`; patch filename kept per never-rename policy.) Owner: `src/wp-includes/sagnis/installer.php`. |
| `0013-editable-site-domain-path.patch` | `src/wp-admin/network/site-new.php` | Core Add Site form hardcodes a single-label input with fixed network prefix/suffix and no field hook for editable Domain + Path or inline form errors. Delegates submission handling to `sagnis_handle_network_add_site()` (validation, duplicate/reserved-path checks, identifier preflight before writes) and renders fields via `sagnis_render_new_site_address_fields()` so form HTML lives in Sagnis PHP, not in the core patch. Owner: `src/wp-includes/sagnis/site-creation.php`. |
| `0014-site-table-identifier-preflight.patch` | `src/wp-includes/ms-site.php` | `wp_insert_site()` has no short-circuit validation filter after `wp_prepare_site_data()` and before `$wpdb->insert` — `pre_wp_insert_site` lets Sagnis veto creation with `WP_Error` on 64-character table identifier overflow before any `wp_blogs` row or site tables are written (#252). Uses intentional core-style generic hook name as upstream candidate (`sagnis/upstream-work` #27). Owner: `src/wp-includes/sagnis/site-table-limits.php`. |

Installer, configuration setup, and database upgrade templates are **not**
patched. Their `_e()` strings go through the `gettext` filter, and
`wp_admin_css( 'install', true )` prints the registered `install` handle through
`WP_Styles`, where `style_loader_tag` lets Sagnis append its stylesheet after
`install.css`. See `src/wp-includes/sagnis/installer.php`.

## Commands

Round-trip consistency check (all patches reverse cleanly from `src/` to baseline and
re-apply forward to reproduce our tracked files):

```bash
bash tools/sagnis/patches.sh verify
# or via npm:
npm run patches:verify
```

Apply patches to a clean source tree (idempotent — already-applied patches are skipped):

```bash
bash tools/sagnis/patches.sh apply
```

Forward-application check against a **pristine, unpatched** `wordpress-develop`
checkout (what CI runs on every PR; `--exact` also asserts byte-identical output to
our tracked files on the pinned baseline):

```bash
bash tools/sagnis/patches.sh check-apply /path/to/clean/wordpress-develop --exact
```

Non-gating rebase probe against a **newer** upstream tag or `trunk` checkout (prints
`[OK]` or `[CONFLICT]` per patch cumulatively and reports `N/M` cleanly applied (dynamic counts against current `patches/core/*.patch` list) without
modifying the upstream directory and exiting 0):

```bash
bash tools/sagnis/patches.sh rebase-probe /path/to/newer/wordpress-develop
```

When updating a direct edit:

1. Edit the target file under `src/` (or root `wp-config-sample.php`) and copy your
   updated files aside, or edit directly in place.
2. Regenerate the patch against a **pristine unpatched baseline**, not `git diff` of the
   working tree (working-tree changes are already committed, so plain `git diff` is
   empty and produces broken diffs between Sagnis revisions). To regenerate cleanly
   from a clean upstream checkout at `/path/to/clean/wordpress-develop` (where root
   `wp-config-sample.php` and `src/...` match our patch paths):
   - Create a temp directory containing the patch's target files copied from the clean
     upstream checkout, preserving relative paths (`src/...`, `wp-config-sample.php`).
   - Copy our updated target files over the corresponding paths in that temp dir.
   - Run `git diff --no-index` (or `git init && git add && git commit` before copying
     our updated files, then `git diff`) between the pristine and updated files so
     `---` / `+++` headers are `a/src/...` / `b/src/...` (and `a/wp-config-sample.php`
     / `b/wp-config-sample.php`), and save to `patches/core/NNNN-name.patch`.
   - Preserve CRLF bytes in `wp-config-sample.php` (patch `0005` already preserves it).
3. Run `bash tools/sagnis/patches.sh verify` and `bash tools/sagnis/patches.sh check-apply /path/to/clean/wordpress-develop --exact` plus `php -l` on touched PHP files.
4. Custom `apply_filters()` or `do_action()` tag names introduced via a core patch: Sagnis-specific hooks use the **`sagnis.`** prefix (e.g. `sagnis.replace_about_body`, never `sagnis_*` underscore tags); deliberately upstream-compatible core hooks reuse core naming conventions (`wpdb_blog_prefix`, `pre_wp_insert_site`, `wp_before_install_schema` — documented in the table above). The `sagnis.` prefix also applies to Sagnis-defined JavaScript hooks via `@wordpress/hooks`. PHP callback function names keep the `sagnis_` prefix. Update `src/`, regenerate the patch against pristine baseline, and update the **Patches table above** in the same PR (the table↔files parity test in `brand-tests.php` enforces this), then verify with `check-apply --exact`.

