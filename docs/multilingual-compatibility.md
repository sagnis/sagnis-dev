# Multilingual REST, WXR, and plugin/theme compatibility (Alpha 11, #338)

Sagnis native multilingual models every language as a standard WordPress Multisite site (blog) with its own posts table, postmeta table, taxonomy tables, options, menus, and `WPLANG` locale. Translation relationships live in a network-global link table (`translation_links`), mirrored onto linked posts by a single `_sagnis_translation_group` postmeta key for WXR portability.

**Build scope and companions:** native multilingual content publishing (#49, including #338 integrations) ships starting in **Alpha 11 builds on the `1.0.0` train** — not in Alpha 10 (`1.0.0-build.20261231084507`) or earlier builds. See the companion [multilingual model, topology, `hreflang`, switcher, fallback, and 301 lifecycle runbook](multilingual.md) (`docs/multilingual.md`) and [`docs/localization.md`](localization.md) for per-site `WPLANG` core packs versus Sagnis `sagnis`/`sagnis-admin` interface catalogs.

Module: `src/wp-includes/sagnis/multilingual-integrations.php` (loaded from `bootstrap.php` after `multilingual.php`/`multilingual-links.php`). Adding fields or reconciliation performs **zero** custom XML tags and **zero** core file patches.

---

## 1. REST API contract

### Per-language REST bases on all three topologies

WordPress core REST routing resolves each language blog naturally from its own `siteurl`/`home` and `ms-settings.php` site lookup:

| Topology | Root / English (blog 1) REST base | Language blog REST base |
| --- | --- | --- |
| Subdirectory (`path`) | `https://example.com/wp-json/wp/v2/posts` | `https://example.com/de/wp-json/wp/v2/posts` |
| Subdomain | `https://example.com/wp-json/wp/v2/posts` | `https://de.example.com/wp-json/wp/v2/posts` |
| Custom domain | `https://example.com/wp-json/wp/v2/posts` | `https://example.fr/wp-json/wp/v2/posts` |

- `rest_url()` on a given blog returns that blog's REST root. For subdirectory blogs `siteurl` is `https://example.com/de`, so core `rest_url()` returns `https://example.com/de/wp-json/`. Equivalently from outside blog context: `get_home_url( $blog_id, '/wp-json/' )` for path/domain blogs (or `rest_url()` inside a `switch_to_blog` block).
- Each blog has its own numeric post ID space (`wp_00002_posts.ID` on a width-5 network). Post ID `10` on the English blog and post ID `10` on `/de/` are unrelated unless linked in the translation link table. Always pair `blog_id` with `post_id` from `sagnis_translations`.
- Root route discovery (`GET /de/wp-json/`) keeps core namespaces and routes unchanged. Sagnis legacy AJAX routing only touches `admin-ajax.php` paths — it never rewrites `wp-json` URLs.
- Sagnis's security-visibility user-enumeration restrictions are untouched; no hidden usernames or non-public data are exposed by these fields.

### Additional fields: `sagnis_language` and `sagnis_translations`

Both fields are registered on `rest_api_init` (priority 10) for all linkable post types returned by `sagnis_multilingual_get_linkable_post_types()` (default `post` and `page`, filterable via `sagnis.multilingual_linkable_post_types`; CPTs added via that filter also receive the fields if REST-enabled).

Both fields have `schema['readonly'] => true`, `context => array( 'view', 'edit' )`, and **omit `update_callback`**. In core's REST controller, a field with `update_callback === null` is never written on `POST` or `PUT` — sending `sagnis_language` or `sagnis_translations` in a request body is silently ignored and cannot alter link groups. Link mutations go only through #336's capability- and nonce-checked admin handlers or the link service.

`POST` requests with these fields **do not auto-link** posts across blogs in Alpha 11.

#### `sagnis_language` (object, read-only)

For a blog registered in the multilingual registry:

```json
{
  "sagnis_language": {
    "locale": "de_DE",
    "site_group": "default"
  }
}
```

For a blog **not** registered in the registry (e.g. an unrelated non-language subsite), the field still returns the same consistent object shape:

```json
{
  "sagnis_language": {
    "locale": "fr_FR",
    "site_group": ""
  }
}
```

Here `locale` is the blog's `WPLANG` option normalized via `sagnis_multilingual_normalize_locale()` (with raw trimmed value fallback for non-allowlisted locales); `WPLANG` of `''` or `false` maps to `'en_US'`, and `site_group` is always `''`.

#### `sagnis_translations` (object, read-only)

A map **keyed by canonical locale** (`de_DE`, `fr_FR`, …) of linked sibling posts that are:

- In the **same `site_group`** as the requested blog (cross-group links/clusters are never returned).
- Linked to the requested post in `translation_links` and **excluding the requested `(blog_id, post_id)` itself**.
- Currently having `post_status === 'publish'` — **published-only in both `view` and `edit` contexts** in Alpha 11 (for anonymous and public page-cache safety). Linked drafts, pending, private, or trashed counterparts are **never** listed (neither their IDs nor their URLs appear). Because only one blog per `site_group` may carry a given locale in the registry, locale keys never collide.

Non-empty example on an English post:

```json
{
  "sagnis_language": {
    "locale": "en_US",
    "site_group": "default"
  },
  "sagnis_translations": {
    "de_DE": {
      "blog_id": 2,
      "post_id": 20,
      "url": "https://example.com/de/2026/12/31/example-title/",
      "status": "publish"
    }
  }
}
```

Each entry has exactly `blog_id` (integer), `post_id` (integer), `url` (absolute permalink string on the target language site), and `status` (string `'publish'`).

**Empty value is `{}` (JSON object), never `[]`:** when there are no published sibling translations (unlinked post, singleton link cluster, or siblings only in draft/trash), the callback returns `new stdClass()`, so the serialized JSON is:

```json
"sagnis_translations": {}
```

Both non-empty associative arrays and empty `stdClass` pass core's `rest_validate_value_from_schema()` for `type: 'object'`.

#### Collection query behavior (N+1 prevention)

`multilingual-integrations.php` hooks `the_posts` (priority 20, 2 args) and primes a per-request static cache **only** when `REST_REQUEST` is true and the query is the main query (`is_main_query()`, or a query object without that method). Non-REST front-end and admin queries pay zero cost.

For a main REST collection page, priming runs:

1. One `sagnis_multilingual_batch_get_translations()` batch lookup (2 link-table queries plus at most 1 direct prefixed `posts` status query per distinct sibling blog — independent of whether the page has 2 or 20 posts, using zero blog switches).
2. Grouped permalink resolution via `sagnis_multilingual_call_for_blog_urls()` once per distinct target language blog (at most one `switch_to_blog` per distinct target blog for the whole page, with full state restore in `finally`).

Each item's `get_callback` then reads only the static cache (zero SQL queries and zero blog switches per item). Single-item endpoints where `the_posts` did not run fall back to a single bounded `sagnis_multilingual_get_translations()` call memoized for repeat reads. The static cache is cleared on `rest_api_init` and on every external `switch_blog` action so internal `switch_to_blog` + `rest_do_request` calls never see another blog's cached entries.

#### Disabling the additional fields

To disable both Sagnis REST fields (for example if custom code already registers `sagnis_language` or `sagnis_translations` field names):

```php
add_filter( 'sagnis.multilingual_rest_fields_enabled', '__return_false' );
```

### Core settings `language`, auth, and nonces

- Core registers `WPLANG` with `'show_in_rest' => array( 'name' => 'language' )` in `src/wp-includes/option.php`, exposed on `GET /wp-json/wp/v2/settings` (`GET /de/wp-json/wp/v2/settings` for the German blog). Core's settings controller requires the `manage_options` capability **on that blog** — anonymous or subscriber requests receive a `401`/`403` error.
- The value returned for `language` follows core's `register_setting` default and option value: `'de_DE'` on a German blog and `'en_US'` on default English blogs (core registered `'default' => 'en_US'` applies even though the raw `WPLANG` option may be `''` or unset on an English blog — canonical `sagnis_language.locale` is `'en_US'` either way). Sagnis does not change the settings route, core route names, or core schema fields.
- Authentication is unchanged: cookie authentication requires a valid REST nonce (`X-WP-Nonce` with `wp_rest` action). Core's standard behavior is unchanged: a cookie request **without** a nonce is downgraded to an anonymous user by `rest_cookie_check_errors()` and fails protected writes with `401`/`403` (for example `rest_cannot_create` on `POST /posts`), while a cookie request with an **invalid** nonce fails with `rest_cookie_invalid_nonce`. Application Passwords and other core auth mechanisms work normally per language site URL.

---

## 2. WXR export/import contract

### Export (`Tools → Export` / `export_wp()`)

Core `export_wp()` in `src/wp-admin/includes/export.php` is completely unmodified and unhooked by Sagnis — WXR XML format, namespaces (`xmlns:wp`), `<wp:wxr_version>`, and standard tags are 100% standard WordPress.

Because `_sagnis_translation_group` is ordinary postmeta on linked posts and core's `wxr_filter_postmeta()` skips **only** `_edit_lock`, the cluster UUID is exported automatically as a standard postmeta node:

```xml
<wp:postmeta>
  <wp:meta_key><![CDATA[_sagnis_translation_group]]></wp:meta_key>
  <wp:meta_value><![CDATA[<cluster-uuid>]]></wp:meta_value>
</wp:postmeta>
```

Export each language blog separately (e.g. `https://example.com/de/wp-admin/export.php` for German content).

### WordPress Importer is not bundled

Sagnis bundles **zero** plugins (`package.sh` and release workflows enforce this). `WP_Importer` (core base class) exists in `src/wp-admin/includes/class-wp-importer.php`, but `WP_Import` (`wordpress-importer`) does **not** ship in Sagnis ZIPs.

To import WXR files, an administrator opens `Tools → Import` on the **target language site's** admin (for example `/de/wp-admin/import.php` on a subdirectory German site, or `https://example.fr/wp-admin/import.php` on a custom-domain language site), installs the official **WordPress Importer** plugin from WordPress.org as usual, and uploads that language's `.xml` export.

For automated integration testing only, our native test harness downloads pinned official **wordpress-importer `0.9.7`** from `https://downloads.wordpress.org/plugin/wordpress-importer.0.9.7.zip` into a temporary directory outside `src/` and outside the packaged ZIP, verifies SHA-256 **`d1b4d5c516351a5433fd98a58e1ff965c7822048d63de38840b6c7c506f422a6`** before unzipping, and runs `$importer->import( $file, array( 'rewrite_urls' => false ) )`. It is never committed to the repository or bundled into any Sagnis package.

### Sequential two-upload reconciliation

WordPress Importer 0.9.7 preserves `_sagnis_translation_group` meta through its `is_valid_meta_key()` check (which skips only attachment file/metadata and `_edit_lock` keys) and fires `do_action( 'import_post_meta', $post_id, $key, $value )` immediately after `add_post_meta()` with the **new local post ID**. Imported posts therefore always receive **new** local post IDs on the target blog — WXR import never overwrites existing posts with matching IDs unless forced by other tools.

Sagnis hooks three core importer actions (in-memory only during import, zero per-meta SQL/option writes and zero echoed output):

- `import_start` (priority 1, 0 args): sets an in-memory active flag and clears the collected map.
- `import_post_meta` (priority 10, 3 args): records `collected[ (int) $post_id ] = trim( $value )` **only** when active and `$key === '_sagnis_translation_group'` and `$value` is a string. Other meta keys (`_thumbnail_id`, custom fields, etc.) are ignored.
- `import_end` (priority 20, 0 args): snapshots and clears the map in `try/finally` (clearing the active flag), runs `sagnis_multilingual_reconcile_wxr_groups( $map )` wrapped in exception handling, and stores a short-lived (5-minute) summary transient `sagnis_multilingual_wxr_summary_<user_id>` for the current user (skipped when user ID is `0`).

#### Why link-table rows are authoritative and 1-row clusters stay inert

`translation_links` is the only source of link truth at runtime; postmeta is a 1:1 WXR mirror maintained via `sagnis_multilingual_sync_post_mirror()`.

After upload 1 (e.g. English imported into target blog A), the link table has **one row** `(cluster_uuid, site_group, blog_A, post_A)` and its matching mirror postmeta. Because there is no sibling on another blog yet, `get_translations()` / `sagnis_translations` return **`0` siblings (`{}`)** — the singleton cluster is inert. Sagnis never dissolves or garbage-collects singleton clusters on import, so upload 1's row cannot vanish under upload 2.

#### Exact target UUID resolution per raw meta value

For current blog in `site_group = $G` (unregistered current blogs return a zero summary and leave link rows **and** postmeta completely untouched; nonexistent post IDs are skipped cleanly):

- Take `$u = strtolower( trim( $raw ) )` and batch-read existing `site_group` values for candidate valid UUIDs from `translation_links` in one query.
- Keep `$u` as the target UUID **if** `wp_is_uuid( $u )` is true **and** (`$u` has no existing link rows OR all existing rows for `$u` have `site_group === $G`). Original UUIDs from the source cluster are therefore preserved for same-group imports.
- Otherwise (non-UUID/invalid raw string, or an existing UUID already belonging to a **different `site_group`** — cross-group collision), compute a deterministic UUID-v4-format remap:

  ```php
  $h     = md5( 'sagnis-wxr-remap:' . (int) get_current_network_id() . '|' . $G . '|' . (string) $raw );
  $h[12] = '4';
  $h[16] = '8';
  $mapped = substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
  ```

  The result passes both `wp_is_uuid( $mapped )` and `wp_is_uuid( $mapped, 4 )`, is stable across **separate sequential uploads** with no mapping table or option state, and never merges with the other group's original cluster.

Then posts are processed in ascending local post ID order:

- Already linked to `$target_uuid` (idempotent): mirror normalized to `$target_uuid` via `sagnis_multilingual_sync_post_mirror()` and counted in `posts_linked` (no new row inserted).
- Already linked to a **different** cluster UUID: `skipped_collisions` incremented; the existing link row **and its matching mirror** are left untouched (never moved or deleted).
- Not linked yet: `sagnis_multilingual_link_post_to_cluster( $target_uuid, $G, $blog_id, $pid, 'manual', array() )` runs. On success it inserts the link row and refreshes postmeta mirrors transactionally (`posts_linked` incremented). On `WP_Error` (for example the target cluster already has a row on blog A in slot `(group_uuid, blog_A)` — such as re-importing the same file into the same target blog a second time): existing link rows are never overwritten, the newly imported post's raw `_sagnis_translation_group` mirror is deleted via `sagnis_multilingual_sync_post_mirror( $blog_id, $pid, null )`, and `skipped_collisions` is incremented.
- Posts that exist on the current blog with a **non-linkable `post_type`** (outside `sagnis.multilingual_linkable_post_types`) get no link row and have their mirror removed via `sagnis_multilingual_sync_post_mirror( ..., null )`, counted in `mirror_cleaned`.

Upload 2 (e.g. German into target blog B) with the same original UUID `$U` finds cluster `$U` rows all in the same `site_group = $G` (or the same deterministic remapped cluster UUID when imported into a *different* `site_group` where `$U` collided), inserts `(U, blog_B)` into the free `(group_uuid, blog_B)` slot, and both blogs immediately see each other via `sagnis_translations` and `get_translations()`.

#### Mirror invariant and summary notice

Every path maintains the **postmeta ↔ link-table 1:1 invariant** for affected registry blogs:

- Every link row `(blog_id, post_id)` has exactly one `_sagnis_translation_group` postmeta row whose `meta_value` equals the row's `group_uuid`.
- Except on non-registry blogs (untouched by design), every `_sagnis_translation_group` postmeta row belongs to a post with a matching link row for that exact UUID. (A pre-existing link row in a *different* cluster keeps its own matching mirror; its mirror is never deleted.)

Summary array keys (all integers):

| Key | Meaning |
| --- | --- |
| `posts_linked` | Input candidate posts linked to their resolved target cluster after reconcile (counted once per input post, including idempotent already-linked-to-target rows). |
| `skipped_collisions` | Posts skipped because their resolved cluster/blog slot was occupied, they were already linked to a different cluster, or the link service returned `WP_Error` (their own raw mirror is removed unless they had a pre-existing different link row). |
| `mirror_cleaned` | Existing input posts with non-linkable `post_type` whose imported `_sagnis_translation_group` mirror was removed. |

After `import_end`, visiting `Tools → Import` (`import.php`, current screen base `'import'` or `$pagenow === 'import.php'`) as a user with `import` or `manage_options` capability displays a one-time dismissible info notice (`<div class="notice notice-info is-dismissible">`) and immediately deletes the transient so it never re-displays:

> Sagnis multilingual links: %d posts linked, %d skipped due to existing slots, %d link mirrors cleaned.

Counts are cast to `(int)` and passed through `esc_html()`. Only `import_start`/`import_post_meta`/`import_end` core hooks are used — zero custom WXR XML tags or exporter filters are added.

### Content inline links, attachments, and media

Standard WordPress WXR semantics apply (not altered by #338):

- Import `rewrite_urls` defaults to `false` and does not rewrite inline body links/images pointing to the source domain. Inline links inside `post_content` to source URLs stay as stored in the WXR (standard WordPress behavior — Sagnis does not rewrite body HTML URLs to target-language URLs in Alpha 11).
- The importer's **“Download and import file attachments”** checkbox (`process_attachment`) controls whether media attachments are sideloaded to the target blog's media library. Attachment post types are not linkable (`sagnis.multilingual_get_linkable_post_types()` excludes `attachment`), so attachments are never linked into translation clusters.
- Post IDs in content or featured image `_thumbnail_id` meta are standard WXR meta: featured images only resolve if their corresponding attachments were imported and mapped by WP Importer. Sagnis's Duplicate feature (#336) likewise does not auto-clone media across blogs.

---

## 3. Plugin and theme behavior on language blogs

Language blogs are ordinary WordPress Multisite blogs, so stock Multisite plugin/theme activation semantics apply unchanged. Sagnis provisioning never silently network-activates plugins.

### Network activation vs per-blog activation

- **Network-activated plugins** run on every language blog automatically (`wp-content/plugins/` plugins listed in network `active_sitewide_plugins` site option).
- **Per-site activated plugins** run only on the blogs where they are activated (per-blog `active_plugins` option in each blog's `wp_<prefix>_options` table).
- **Guidance for shared CPT/taxonomy/meta plugins:** if a custom post type, custom taxonomy, or content meta plugin is required on German, French, and English sites alike (e.g. a `book` CPT linked across languages), **network-activate** it — or explicitly activate it on each language blog. If activated only on blog 1, its CPT/taxonomy is not registered on `/de/` (stock WordPress behavior).

### Sagnis `plugin-activation-policy.php` clarification

Sagnis's activation-scope policy does **not** disable per-site plugins on subsites:

- `sagnis_plugin_activation_policy_activated()` returns immediately when `! $network_wide` — single-site activations are never touched.
- Its `option_active_plugins` filter only removes single-site list duplicates for plugins tracked in its policy state (plugins that are **already network-activated**). Core's `active_sitewide_plugins` still loads those plugins at runtime, so they keep running on every language blog.

### Per-blog CPTs, taxonomies, menus, options, and permalinks

Core switches `$wpdb` table prefixes and options on `switch_to_blog` / site resolution. On Sagnis width-5+ table layouts (`ms-layout.php` + `wpdb_blog_prefix` filter), blog 1 uses `<base>00001_` and blog N uses `<base>0000N_` distinct prefixes, so:

- **Posts and postmeta** are isolated per blog; the same slug (e.g. `about`) can exist on blog 1 and blog 2 without collision (`https://example.com/about/` vs `https://example.com/de/about/` — note main site post URL structure may include `/blog/` by default, see below — while custom domains separate by host).
- **Taxonomies and terms** (`terms`, `term_taxonomy`, `term_relationships`) are per-blog tables. A `genre` term created on the German blog is written to `sagnis_00002_terms` and never appears in blog 1's term queries.
- **Nav menus** are `nav_menu` taxonomy terms plus per-blog `nav_menu_locations` / `theme_mods` options — creating a menu on a language blog never changes blog 1's menus.
- **Options and rewrite rules** (`permalink_structure`, `rewrite_rules`, `active_plugins`, `theme_mods_<stylesheet>`) are per-blog and cached per-blog (never leaking across `switch_to_blog`).

**Default permalink structure difference on fresh networks:** on a fresh WordPress subdirectory network, the **main site** defaults to `/blog/%year%/%monthnum%/%day%/%postname%/` (multisite main-blog default), whereas newly provisioned language subsites are explicitly given `/%year%/%monthnum%/%day%/%postname%/` by Sagnis provisioning. So an English blog 1 post may live at `https://example.com/blog/2026/.../slug/` while the linked German post lives at `https://example.com/de/2026/.../slug/` — this is expected stock WordPress behavior, and administrators can adjust each blog under **Settings → Permalinks** independently (saving flushes that blog's `rewrite_rules` only). Sagnis never flushes rewrite rules across other blogs.

### Themes on language blogs

Provisioning sets `template` and `stylesheet` from blog 1's theme and ensures the theme is allowed in network `allowedthemes` so core permits it on subsites. Theme selection is **per language blog**: an administrator can switch themes per language site via **Appearance → Themes** in that language blog's admin, or keep a shared inherited theme. Starter sample content is cleaned on newly provisioned language blogs (see #335).

See also [`docs/plugin-compatibility.md`](plugin-compatibility.md) for the general Sagnis plugin compatibility policy and the summary cross-link section.

---

## 4. Third-party multilingual and SEO plugin coexistence

### Content-multilingual plugins (conflict guidance)

Sagnis native multilingual **replaces** the content-multilingual model of plugins such as **Polylang, Polylang Pro, WPML (SitePress), Weglot, TranslatePress, and GTranslate**. Those plugins model languages as per-post taxonomies/meta on one site and hook `home_url`, `locale`, rewrite rules, `WP_Query`, and routing filters assuming they own language URL generation. Running them to manage the same content on Sagnis native per-blog language sites will conflict with per-site language URLs, locales, and canonical routing.

**Do not run plugin-based content multilingual models to manage the same content on Sagnis native language blogs.** If a plugin is only used for UI strings or unrelated non-content purposes, test thoroughly — Sagnis cannot guarantee compatibility when such plugins hook content queries, locale, or home URLs.

**Informational Network Admin warning:** `multilingual-integrations.php` hooks `network_admin_notices` (priority 10) and renders `<div class="notice notice-warning"><p>…</p></div>` only when **all** of these hold:

- `is_network_admin()` is true, `$_GET['page']` is a string equal to `'sagnis-multilingual'` after `wp_unslash()`/`sanitize_key()`, and the user has `manage_network` capability.
- At least one of the six candidate basenames (`polylang/polylang.php`, `polylang-pro/polylang.php`, `sitepress-multilingual-cms/sitepress.php`, `weglot/weglot.php`, `translatepress-multilingual/index.php`, `gtranslate/gtranslate.php`) is active for the network or active on the main blog (`is_plugin_active_for_network()` or `is_plugin_active()`).

The warning lists the matched plugin basenames (escaped with `esc_html()`), explains the per-site vs plugin content model conflict, and links to Network Admin Plugins (`network_admin_url( 'plugins.php' )` escaped with `esc_url()`). It is purely informational: it **never** calls `deactivate_plugins()`, writes zero options, and stores zero dismissal meta state.

### SEO plugins (Yoast SEO, Rank Math, etc.) and canonical/hreflang ownership

- **Per-blog SEO metadata and sitemaps work naturally:** SEO plugins storing post meta or generating per-blog XML sitemaps run inside each language blog's own context and options, so titles, descriptions, and per-blog sitemaps operate on that language blog's posts normally.
- **Canonicals:** Sagnis does not emit its own `<link rel="canonical">` tags — canonical handling stays with core's `rel_canonical()` or your SEO plugin (never duplicated by Sagnis).
- **Cross-language `hreflang`:** SEO plugins' built-in cross-language `hreflang` features are **not** aware of Sagnis's cross-blog translation link table (and often assume their own single-site language model). Sagnis outputs native cross-blog `hreflang` itself via the routing/output layer in **#337**, gated by the `sagnis.multilingual_hreflang_enabled` filter introduced there.
  - Default recommended setup: let Sagnis emit multilingual `hreflang` and **disable** any cross-language `hreflang` output in your SEO plugin (or any other plugin) so tags are never duplicated.
  - If you intentionally use an SEO/plugin-provided `hreflang` solution instead, disable Sagnis's via `add_filter( 'sagnis.multilingual_hreflang_enabled', '__return_false' )` (#337) — do not enable both simultaneously.

---

## 5. Known Alpha 11 limitations (non-goals for Alpha 11)

Matching #49 Alpha 11 scope and non-goals:

- **No machine or AI translation** of content — Sagnis links and routes existing human-authored content only.
- **No automatic cross-blog linking on REST `POST`/`PUT`** — REST fields are read-only; linking is manual via admin (#336) or WXR reconciliation / Duplicate (#336), with template autosync tracked separately (#368).
- **No auto-linking from WXR inline URLs or cross-group links** — links never cross `site_group` boundaries: REST fields only list same-group published siblings, and WXR cross-group UUID collisions remap into the target group's own cluster UUID rather than touching the other group.
- **No media, attachment, or taxonomy-term cloning on Duplicate** (#336) or automatic media cross-linking on WXR import — media follows standard WP Importer semantics and per-blog media libraries.
- **No cross-group translation maps in REST fields or `hreflang`** — translation clusters and hreflang belong strictly to one `site_group`.
- **No DNS or TLS automation** — custom domains for language sites must be pointed at the server and issued SSL certificates by the site owner/server administrator (reachability checks are read-only diagnostics).
- **No cross-domain cookie SSO on custom domains** — custom-domain language sites (e.g. `example.fr`) are distinct cookie hosts, so a user logs in once per custom domain. Main-domain subdomains (`de.example.com` under `example.com`) can share a scoped `COOKIE_DOMAIN` SSO cookie (unless filtered off by `sagnis.multilingual_subdomain_cookie_sso`).
- **Published-only `sagnis_translations` in Alpha 11** — even authenticated `edit` context responses omit draft/private/pending counterpart URLs and IDs for cache and leak safety; editors see counterpart management in #336's admin UI instead.
- **Inline body URLs not rewritten on import** — absolute links embedded in post content HTML to the source domain remain unchanged unless edited or handled by standard import tooling.
