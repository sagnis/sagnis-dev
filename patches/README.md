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

| Patch | Files touched | Why a direct edit is needed |
| --- | --- | --- |
| `0001-load-sagnis-bootstrap.patch` | `src/wp-settings.php` | WordPress has no upstream hook that runs early enough to load distribution hooks before login/installer headers and core update actions without loading a plugin or mu-plugin drop-in. The main `bootstrap.php` require stays after `default-filters.php` (and before multisite init and `pluggable.php`) — **Early Bootstrap v1** load point unchanged — so Sagnis hooks load everywhere including uninstalled sites and login. Adds one narrow pre-object-cache `require` of `sagnis/ms-layout.php` immediately after `wp_set_wpdb_vars()` (before `wp_start_object_cache()`) to restore persisted Multisite constants before `WP_Object_Cache` / object-cache drop-ins initialize (see #300). Contract documented in [`docs/bootstrap.md`](../docs/bootstrap.md). |
| `0002-brand-about-page-hook.patch` | `src/wp-admin/about.php` | `about.php` has no action/filter inside its page body; it hard-codes WordPress release copy and external `s.w.org` images. The patch wraps the existing body in an `sagnis.replace_about_body` filter and fires `sagnis.render_about_body` when replaced, keeping `admin-header.php` and `admin-footer.php` intact. Sagnis renders its content in `src/wp-admin/sagnis/about.php`. |
| `0003-sample-comment-email-hook.patch` | `src/wp-admin/includes/upgrade.php` | `wp_install_defaults()` inserts `$wpdb->insert()` directly with hard-coded non-translated email `'wapuu@wordpress.example'`, bypassing `wp_insert_comment()` and its pre-insert filters. One filter (`sagnis.sample_comment_email`) lets Sagnis replace it cleanly without SQL rewriting. |
| `0004-info-page-hooks.patch` | `src/wp-admin/privacy.php`, `src/wp-admin/contribute.php` | Like `about.php`, the About-nav Privacy and Get Involved pages have no hooks inside their page body and hard-code WordPress.org privacy claims and community content. Wraps each existing body in `sagnis.replace_about_privacy_body` / `sagnis.replace_about_contribute_body` filters firing `sagnis.render_about_privacy_body` / `sagnis.render_about_contribute_body` actions, rendered in `src/wp-admin/sagnis/info-pages.php`. |
| `0005-brand-install-docs.patch` | `src/readme.html`, `wp-config-sample.php` | `readme.html` is static HTML with no PHP hooks and `wp-config-sample.php` is the upstream sample config. Keeps their Sagnis content and comment branding tracked as a patch (note: `wp-config-sample.php` uses CRLF line endings, preserved in the patch). |
| `0013-editable-site-domain-path.patch` | `src/wp-admin/network/site-new.php` | Core's Add Site form hard-codes a single-label input and builds domain/path from network prefix or suffix internally with no field filter. Replaces the fixed-prefix form block and server-side address construction with a delegation to Sagnis's `site-creation.php` module (editable Domain and Path inputs, validation before writes, actionable form errors). |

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
`[OK]` or `[CONFLICT]` per patch cumulatively and reports `X/5` cleanly applied without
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
4. Any custom `apply_filters()` or `do_action()` tag introduced via a core patch must use the **`sagnis.`** prefix (e.g. `sagnis.replace_about_body`, not `sagnis_replace_about_body`); the same `sagnis.` prefix applies to any Sagnis-defined JavaScript hooks introduced later via `@wordpress/hooks` (`applyFilters` / `doAction`). PHP callback function names keep the `sagnis_` prefix. Update `src/`, patch `+` lines (or full regenerated diff), and the table above together, then verify with `check-apply --exact`.

| `0007-remove-post-via-email.patch` | Writing settings, POP3 entry points, and related schema/formatting files | Removes the unsupported Post via Email feature while retaining ordinary PHPMailer mail delivery and leaving legacy options untouched for migration/compatibility inspection. |

| `0008-remove-admin-ajax-entrypoint.patch` | Front controllers and `wp-admin/admin-ajax.php` | Removes the physical AJAX entry point; Sagnis routes the historical URL through its compatibility REST dispatcher. |
