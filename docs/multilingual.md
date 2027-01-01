# Sagnis native multilingual runbook

This runbook documents Sagnis's native per-blog multilingual model from #335 and its front-end language URLs, SEO (`hreflang`), language switcher, fallback, and inactive-language routing from **#337** (`src/wp-includes/sagnis/multilingual-routing.php`, loaded cross-context via `src/wp-includes/sagnis/bootstrap.php` immediately after `multilingual.php`).

**Build scope:** native multilingual content publishing (#49) ships starting in **Alpha 11 builds on the `1.0.0` train** — it is not included in Alpha 10 (`1.0.0-build.20261231084507`) or earlier builds. See also the companion [REST, WXR, and plugin/theme compatibility runbook](multilingual-compatibility.md) (`docs/multilingual-compatibility.md`) and the distinction between content `WPLANG` locales and Sagnis interface catalogs in [`docs/localization.md`](localization.md).

## 1. Topology and native per-blog URL rules

Each language is its own Multisite blog with its own `wp_blogs` `domain`/`path` and its own `home`/`siteurl` options, resolved natively by core Multisite (`ms-load.php` / `ms-site.php`):

- **Subdirectory:** `https://example.com/` (default language) and `https://example.com/de/` (German).
- **Subdomain:** `https://de.example.com/` (requires wildcard DNS / vhost configuration for the main domain).
- **Custom domain:** `https://example.fr/` (fully separate host name).

Sagnis adds **no** `home_url`, `site_url`, `option_home`, or `pre_option_siteurl` filters for languages and **never** rewrites permalinks or query parsing. Cross-language links are produced only by explicit helper lookups (`sagnis_multilingual_get_blog_home_url`, `sagnis_multilingual_get_blog_permalink`, `sagnis_multilingual_get_translations`) and are **always absolute URLs** — on a custom domain such as `example.fr`, a root-relative `/de/...` link would point to the wrong host, so switcher and `hreflang` markup never emits root-relative cross-language URLs.

`WP_HOME`/`WP_SITEURL` and Sagnis `pre_option_home`/`siteurl` main-site overrides (`installer.php`) only affect blog 1 and never touch `/de/` subdirectory blogs. Verified `sagnis_domain_mapping` blogmeta is never written for language blogs, so `urls.php` domain mapping filters stay inert for them.

### Pure language listings (no cross-language post mixing)

`WP_Query` on blog 2 queries only blog 2's posts table (`wp_00002_posts` or its width-0 `base_2_` equivalent via `wpdb` prefix). Archive, category, tag, date, search, and feed pages on `/de/` therefore naturally list **only German posts** and English pages list only English posts. #337 adds **zero** `pre_get_posts` hooks and **no** SQL `UNION` merging — native per-blog pagination and counts stay untouched.

### Cross-domain switcher & session note

Language switcher links are ordinary `<a href="...">` GET links (never POST forms). On main-domain subdomains (`de.example.com`), #335's cookie SSO domain computation (`COOKIE_DOMAIN` scoped to `.<network-domain>` on the main domain and its subdomains) keeps logged-in editors authenticated across hostnames; it can be disabled via `sagnis.multilingual_subdomain_cookie_sso`. On custom domains (`example.fr`), public front-end content never requires login and visitors are unaffected; logged-in editors only need a separate wp-admin login on the custom domain (browsers keep cookies host-only across different domains). Cross-domain 301 redirects use `wp_safe_redirect()` (enforcing `allowed_redirect_hosts`); #335's `allowed_redirect_hosts` filter callback allowlists active registry language domains.

## 2. SEO: `hreflang`, `x-default`, canonical, `<html lang>`, sitemaps

### `hreflang` scope and rules

Sagnis prints `<link rel="alternate" hreflang="..." href="..." />` tags on `wp_head` at **priority 5** (named callback `sagnis_multilingual_print_hreflang`) only when **all** of the following hold:

1. Front-end non-admin and non-REST request (`! is_admin()`, `REST_REQUEST` not truthy).
2. `sagnis.multilingual_hreflang_enabled` filter result is truthy (default `true`).
3. `is_singular()` is true **and** `get_post_type()` is in `sagnis_multilingual_get_linkable_post_types()` (`post` and `page` by default, filterable via `sagnis.multilingual_linkable_post_types`). A static front page (`is_front_page() && is_page()`) qualifies; posts index (`is_home()`), category/tag/date archives, search results, 404s, and feeds emit **no** Sagnis `hreflang` tags.
4. Current blog has a language registry entry (`sagnis_multilingual_get_language_by_blog( get_current_blog_id() )`) with `active === true`, and its `site_group` contains **at least 2 active languages**.

Blogs not in the registry (e.g. unrelated manually created sites) emit **zero** multilingual `hreflang`, switcher auto-output, or inactive redirects.

**Exact set of links emitted on a qualifying singular view:**

- **Self:** current blog's `locale` → `get_permalink( $post_id )` (the current language blog's post permalink).
- **Published active counterparts only:** one entry per other **active** language in the **same `site_group`** that has a linked counterpart with `post_status === 'publish'`. Link data comes from `sagnis_multilingual_get_translations(..., array( 'include_self' => false, 'published_only' => true, 'with_urls' => true ) )` and is additionally intersected with the active-language `blog_id` map of the current `site_group` (defense in depth: inactive languages or cross-group blog IDs never appear, even if stale or malformed link rows exist). Reciprocal URLs are symmetric across languages.
- **Never homepage URLs for missing post translations (critical distinction from the switcher):** if a German post translation does not exist (missing link, draft, pending, future, private, or trashed counterpart), Sagnis does **not** emit `hreflang="de-DE"` pointing to `/de/`. Pointing `hreflang` at a language homepage claims that homepage is the German translation of this specific article — an SEO error. The switcher UI uses homepage fallback for human navigation, whereas `hreflang` only advertises genuine translated counterparts.
- **Locale format:** BCP-47 style `str_replace( '_', '-', $locale )` (`de_DE` → `de-DE`, `lt_LT` → `lt-LT`, `ar` → `ar`, `en_US` → `en-US`), escaped with `esc_attr`, URLs escaped with `esc_url`.

**`x-default` — exact 3-tier priority order:**

1. URL of the linked published counterpart in the group's `default_locale` (`sagnis_multilingual_get_group_default_locale( $group )`), if included among active published siblings on this post.
2. Else, if current post's own language `locale` **already equals** `default_locale` (this *is* the default-language post), use **current post's own permalink** — never point `x-default` at a homepage when the default-language article is right here.
3. Else, group default-language homepage URL (`sagnis_multilingual_get_blog_home_url( sagnis_multilingual_get_group_default_blog_id( $group ), '/' )`).

`x-default` is always placed last after locale alternates.

**Filters and URL safety:**

- `sagnis.multilingual_hreflang_enabled` (`bool $enabled = true`) — return `false` to disable Sagnis's output cleanly when an SEO plugin emits its own `hreflang` (e.g. configured by #338).
- `sagnis.multilingual_hreflang_links` (`array $links`) — map of `hreflang` → absolute URL before HTML escaping. After the filter, `sagnis_multilingual_sanitize_hreflang_links( array $links )` silently drops entries unless the key is `'x-default'` or matches `/^[a-z]{2,3}(?:-[A-Za-z]{2,4})?$/` **and** the URL is a non-empty string with `wp_parse_url()` array `host` non-empty and `scheme` `http` or `https` (case-insensitive). This rejects `javascript:`, `data:`, protocol-relative, and root-relative URLs even from a buggy filter. `x-default` is moved back to the end after filtering. The sanitizer is pure string/URL parsing and **never** calls `wp_http_validate_url()` (no per-link DNS lookups).

### Canonical, robots, `<html lang>`, and XML sitemaps

- **Canonical:** core `rel_canonical` on `wp_head` outputs exactly one `<link rel="canonical">` per singular page derived from the current language blog's own permalink. #337 emits **zero** canonical tags and registers **zero** filters on `wp_get_canonical_url`, `redirect_canonical`, or canonical hooks. On a German page the canonical is the German permalink (never the English URL).
- **Robots / `blog_public`:** provisioned language blogs get `public = 1` → `blog_public = 1`, so stock `wp_robots` emits no `noindex` unless an admin explicitly changes that blog's Search Engine Visibility setting.
- **`<html lang>`:** core `language_attributes()` derives `lang` from per-blog `get_locale()` (`WPLANG` on that blog: `de-DE` on German blog, `en-US` on English blog — not `wp-config.php` or blog 1 leakage). Sagnis leaves this behavior unchanged.
- **Core XML sitemaps:** Sagnis adds **zero** `wp_sitemaps_enabled` filters. Core sitemaps run stock per blog at `/wp-sitemap.xml` (or `/de/wp-sitemap.xml` on subdirectory blogs), listing only that blog's posts via that blog's `home_url`.

## 3. Language switcher API, block, shortcode, and auto-placement

### Public keep-set template functions

#### `sagnis_multilingual_switcher_items( $args = array() )` — data builder (keep-set)

Public keep-set function returning a plain array of item arrays. Each item has **exactly** these 6 keys and types:

| Key | Type | Meaning |
| --- | --- | --- |
| `blog_id` | `int` | Target language blog ID (always an active language in current blog's group). |
| `locale` | `string` | Canonical locale (`de_DE`). |
| `label` | `string` | Native language label from `sagnis_multilingual_get_locale_label()` (`Deutsch`, `English`, …). |
| `url` | `string` | Absolute URL to link to. |
| `is_current` | `bool` | `true` when this item's `blog_id` equals `get_current_blog_id()`. |
| `is_fallback` | `bool` | `true` when `url` fell back to a homepage/posts index due to missing singular translation; `false` for genuine translation/current post and for non-singular homepage links. |

Arguments (merged over defaults via `wp_parse_args`):

- `'include_current' => true` — include the current language item.
- `'site_group' => ''` — accepted for forward compatibility; **hard group boundary:** always resolves to current blog's `site_group` and ignores attempts to pass another group on front-end requests. Switcher data can never leak another site's group languages or domains. Returns `array()` if the current blog is not in the registry.
- `'current_post_id' => 0` — optional positive post ID override (CLI/tests). When `0`, on a singular view of a linkable post type uses `get_queried_object_id()`.

URL resolution:

- **Singular context:** current language item links to current post permalink (`is_fallback => false`). Target language with a linked published counterpart links to that counterpart's absolute permalink (`is_fallback => false`). Missing non-current target applies the fallback mode below (`homepage` default, `omit`, `archive`).
- **Non-singular context** (home, posts index, archives, search, 404, feeds): all active group languages link to **each language's own homepage** (`is_fallback => false`) — Sagnis never guesses cross-blog category/tag/archive term mappings.
- Returns `array()` when the current blog's group has **fewer than 2 active languages** (a 1-language switcher is meaningless).
- Filter `sagnis.multilingual_switcher_items` (`$items, $args, $current_lang`) runs before final validation; items whose filtered `url` is not an absolute `http(s)` URL with a host are dropped, and the list is re-indexed (`array_values`).

#### `sagnis_multilingual_render_switcher( $args = array() )` — HTML renderer (keep-set)

Returns an escaped HTML string and **never echoes** (`ob_get_length()` unchanged). Returns `''` when `sagnis_multilingual_switcher_items()` returns fewer than 2 items.

Markup contract (no flags — flags represent countries, not languages; text labels only, keyboard-accessible without JS):

```html
<nav class="sagnis-language-switcher" aria-label="Languages">
	<ul class="sagnis-language-switcher-list">
		<li class="sagnis-language-switcher-item is-current"><a href="https://example.com/..." hreflang="en-US" lang="en-US" aria-current="page">English</a></li>
		<li class="sagnis-language-switcher-item"><a href="https://example.com/de/..." hreflang="de-DE" lang="de-DE">Deutsch</a></li>
	</ul>
</nav>
```

`aria-label` uses `esc_attr( __( 'Languages', 'sagnis' ) )` (visitor-facing `sagnis` domain). `href` uses `esc_url`, `hreflang`/`lang` BCP-47 codes and `label` text are escaped with `esc_attr`/`esc_html`. Current item (when included) carries `is-current` class on `<li>` and `aria-current="page"` on `<a>`.

### Dynamic block and shortcode (registered on `init` via named callback)

- **Dynamic block `sagnis/language-switcher`:** registered via `register_block_type( 'sagnis/language-switcher', array( 'api_version' => 3, 'attributes' => array( 'showCurrent' => array( 'type' => 'boolean', 'default' => true ) ), 'render_callback' => 'sagnis_multilingual_render_block_switcher' ) )`. No JS build step, `block.json` asset pipeline, or JavaScript dependency. Front-end rendering via block render callback works immediately; `showCurrent` maps to `include_current`. **Editor UX note (honest limitation):** a pure PHP dynamic block without a compiled editor script shows a generic block placeholder in the editor canvas; server-side previews render through the REST `block-renderer` endpoint (cross-context module loading ensures `render_callback` is loaded there too). Use a Shortcode block or footer placement for fully WYSIWYG placement in classic themes without any block editor preview dependency.
- **Shortcode `[sagnis_language_switcher]`:** registered via `add_shortcode( 'sagnis_language_switcher', 'sagnis_multilingual_shortcode_switcher' )`. Supports optional `show_current="1"` (default) or `show_current="0"` (`'0'`/`0`/`false` exclude current language). Attributes are allowlisted with `shortcode_atts`.

### Automatic placement (`sagnis_multilingual_switcher_auto` network sitemeta)

Default value `'footer'` so switcher works out of the box on unmodified themes without menu edits. Allowlist: `'footer' | 'menu' | 'none'` (invalid stored values fall back to `'footer'`):

- **`'footer'` (default):** `wp_footer` priority 20 (`sagnis_multilingual_footer_switcher`) echoes `sagnis_multilingual_render_switcher()` at most once per request (static guard prevents double print). Runs only on non-admin, non-feed, non-REST requests where current blog is an active registry language with ≥2 active group languages. Non-destructive — creates zero DB menu items.
- **`'menu'`:** `wp_nav_menu_items` filter priority 20, accepted args 2 (`sagnis_multilingual_nav_menu_switcher`) appends `<li class="menu-item sagnis-language-menu-item">` entries (with the same escaped absolute links and `aria-current`) to classic menus in theme location `'primary'`, or the location returned by `sagnis.multilingual_switcher_menu_location` (default `'primary'`). Other locations and non-string `$items` pass through unchanged. **Block theme note:** block-based Navigation (`wp_navigation` posts / Navigation block) does not fire `wp_nav_menu_items`; on block themes using block Navigation, place `sagnis/language-switcher` or keep `'footer'`/`'none'`.
- **`'none'`:** zero automatic output — only manual block, shortcode, or PHP API calls render the switcher.

### Untranslated switcher fallback modes (`sagnis_multilingual_fallback_mode` network sitemeta)

Default `'homepage'`, allowlist `'homepage' | 'omit' | 'archive'`, applied on singular switcher views when a target active group language has no linked published counterpart:

- `'homepage'` (default): link to that target language's own homepage `sagnis_multilingual_get_blog_home_url( $target_blog_id, '/' )` — never the untranslated source URL and never another language's domain (`is_fallback => true`).
- `'omit'`: omit untranslated languages from switcher items for that singular view (non-singular views still link all languages to homepages; current language item is never omitted by fallback).
- `'archive'`: link to target language's posts index URL via `sagnis_multilingual_get_posts_index_url( $target_blog_id )` — `page_for_posts` permalink via `sagnis_multilingual_get_blog_permalink` when target blog `show_on_front === 'page'` and `page_for_posts > 0` (read without blog switching via `get_blog_option`), otherwise target blog home URL (`is_fallback => true`).

Filter `sagnis.multilingual_fallback_mode` (`string $mode, array $context` where `$context` has `'blog_id'` target blog ID, `'post_id'` source singular post ID, and `'target_language'` target language entry array) can override the mode per target/context; results outside the allowlist fall back to `'homepage'`.

## 4. Inactive language URLs and 301 redirects

Deactivating a language in the registry sets `'active' => false` on its language entry (via #335-C `sagnis_multilingual_set_language_active`). Its `wp_blogs` row (`deleted=0`, `archived=0`, `spam=0` unchanged), `home`/`siteurl` options, posts, and link table rows remain intact — deactivation is non-destructive.

Effects across the network:

1. **On other active language blogs:** deactivated language disappears from `hreflang` alternates and switcher items (`sagnis_multilingual_get_languages( array( ..., 'active_only' => true ) )`).
2. **On the deactivated blog itself:**
   - Its own front-end `hreflang` output and automatic footer/menu switcher are omitted (current blog `active` check).
   - Front-end public URLs **301-redirect** on `template_redirect` at **priority 1** (`sagnis_multilingual_maybe_redirect_inactive_language`) — before core `redirect_canonical` at priority 10 — avoiding double/canonical redirect chains:
     - On `is_singular()` with a linkable post type and a linked **published** counterpart in the group's `default_locale` → `wp_safe_redirect( $counterpart_url, 301 )` then `exit`.
     - Otherwise (no such counterpart, non-singular home/archive/category/tag/search/404, non-linkable post type) → group default-language homepage (`sagnis_multilingual_get_blog_home_url( $default_blog_id, '/' )`) with 301. Archive URLs go to default-language home because archive equivalence is not mapped in Alpha 11.
   - Redirect destination host allowlisting is handled by #335's `allowed_redirect_hosts` filter (active registry domains, e.g. `example.com`).

**Safety guards on the 301 callback (never bounce these):**

- `is_admin()` or `REST_REQUEST` defined true (note `/de/wp-admin/` and `/de/wp-login.php` do not fire front-end `template_redirect` anyway, so super-admin editing and login on an inactive blog stay reachable).
- Non-`GET`/`HEAD` `REQUEST_METHOD` (POST/PUT/etc. never redirected).
- `is_preview()` (logged-in editors previewing drafts on an inactive language are not bounced to the default site).
- Loop guard: computed destination is compared with the current full request URL after normalization (lowercase scheme/host, trailing-slash-insensitive path). If equal (or destination empty), returns without redirecting or exiting.
- Default blog ID `<= 0` or empty destination → bail without redirect.

## 5. Network admin settings card (owned by #337, zero #336 edits)

`multilingual-routing.php` registers two admin-only hooks inside `if ( is_admin() )`:

- `sagnis.multilingual_admin_settings_cards` (priority 10) → `sagnis_multilingual_render_routing_settings_card()` renders `<div class="card sagnis-multilingual-routing-card">` with a **standalone `<form method="post">`** to `admin_url( 'admin-post.php' )`, hidden `action=sagnis_multilingual_switcher_settings`, `wp_nonce_field( 'sagnis-multilingual-switcher-settings', '_wpnonce' )`, and two `<select>` fields (`switcher_auto`, `fallback_mode`) showing currently saved values. Renders nothing unless `current_user_can( 'manage_network' )`. Because #336 fires the action outside its own `<form>` elements at the bottom of the Network Admin Multilingual page, this card's form never nests inside another form. Admin card strings use the `'sagnis-admin'` text domain with literal strings only.
- `admin_post_sagnis_multilingual_switcher_settings` (priority 10) → `sagnis_multilingual_handle_switcher_settings()` checks `manage_network` (403 `wp_die` otherwise), requires POST (405 otherwise), verifies `check_admin_referer( 'sagnis-multilingual-switcher-settings' )`, validates both submitted values against their strict allowlists (invalid input falls back to `'footer'` and `'homepage'`), updates only `sagnis_multilingual_switcher_auto` and `sagnis_multilingual_fallback_mode` via `update_site_option()`, clears per-request routing option memoization, and calls `wp_safe_redirect( network_admin_url( 'settings.php?page=sagnis-multilingual' ) )` then `exit`.

## 6. Hooks owned by #337 and hook registrations

All Sagnis custom hooks use `sagnis.*` dot tags with PHPDoc `@param` docblocks and named function callbacks on registration (zero closures on hooks).

### Custom filters

| Filter tag | Arguments (in order) | Default / return contract |
| --- | --- | --- |
| `sagnis.multilingual_hreflang_enabled` | `bool $enabled` | Default `true`; falsey disables Sagnis `hreflang`. |
| `sagnis.multilingual_hreflang_links` | `array $links` | Map `hreflang => absolute URL`; sanitized afterward. |
| `sagnis.multilingual_fallback_mode` | `string $mode, array $context` | `'homepage' \| 'omit' \| 'archive'`; invalid → `'homepage'`. |
| `sagnis.multilingual_switcher_items` | `array $items, array $args, array $current_lang` | Item arrays; URLs re-validated to http(s) absolute afterward. |
| `sagnis.multilingual_switcher_menu_location` | `string $location` | Default `'primary'` (only used in `'menu'` placement). |

### Core and Sagnis hook registrations

| Hook tag | Named callback | Priority | Accepted args | Context |
| --- | --- | --- | --- | --- |
| `wp_head` | `sagnis_multilingual_print_hreflang` | 5 | 0 | Eager (self-gates admin/REST). |
| `init` | `sagnis_multilingual_register_switcher_endpoints` | 10 | 0 | Eager. |
| `wp_footer` | `sagnis_multilingual_footer_switcher` | 20 | 0 | Eager (self-gates admin/feed/REST). |
| `wp_nav_menu_items` | `sagnis_multilingual_nav_menu_switcher` | 20 | 2 | Eager (self-gates admin). |
| `template_redirect` | `sagnis_multilingual_maybe_redirect_inactive_language` | 1 | 0 | Eager (self-gates admin/REST/method). |
| `sagnis.multilingual_admin_settings_cards` | `sagnis_multilingual_render_routing_settings_card` | 10 | 0 | `is_admin()` only. |
| `admin_post_sagnis_multilingual_switcher_settings` | `sagnis_multilingual_handle_switcher_settings` | 10 | 0 | `is_admin()` only. |

Helper functions that are not on the frozen public keep set but are available for internal/testing composition: `sagnis_multilingual_hreflang_code()`, `sagnis_multilingual_sanitize_hreflang_links()`, `sagnis_multilingual_is_http_url()`, `sagnis_multilingual_get_posts_index_url()`, `sagnis_multilingual_get_switcher_auto_mode()`, `sagnis_multilingual_resolve_fallback_mode()`, `sagnis_multilingual_render_block_switcher()`, `sagnis_multilingual_shortcode_switcher()`.

## 7. Performance and query budget

- **Module load:** includes register only the fixed hooks above (plus `require_once` of `multilingual.php`/`multilingual-links.php` which also only register hooks) — **0 SQL queries and 0 option reads/writes at include time**.
- **Unconfigured single-language network** (no stored `sagnis_multilingual_registry` option; in-memory default registry has blog 1 only):
  - `sagnis_multilingual_get_registry()` memoizes in a static per-request variable and calls `get_site_option( 'sagnis_multilingual_registry' )` at most once per request (object cache / `wp_cache_get` handles underlying DB reads).
  - Routing `sitemeta` options (`sagnis_multilingual_switcher_auto`, `sagnis_multilingual_fallback_mode`) are memoized per request via `sagnis_multilingual_get_routing_site_option()`, so repeated calls/renders in one request issue **0 additional `get_site_option()` calls** after first read.
  - Because `wp_head` exits before `sagnis_multilingual_get_translations()` (group has 1 active language) and footer/switcher item builders return empty without querying links, a simulated request running `init` + `wp_head` + `wp_footer` executes **0 link-table/post SQL queries** and emits **zero** Sagnis `hreflang` or switcher HTML. Canonical and `<head>` markup remain byte-identical to Sagnis-disabled stock behavior (measured via 0 Sagnis canonical tags and 0 `home_url`/canonical filters).
- **Multilingual singular views:** `sagnis_multilingual_get_translations()` executes 2 indexed queries on the network-global `translation_links` table plus **1 batched `IN (...)` post-status query per distinct blog** present in the link cluster (constant in number of posts per blog — no per-post N+1 loop; bounded by `2 + distinct_cluster_blogs`), and resolves URLs in at most 1 `switch_to_blog` batch per distinct blog (memoized in the #335 URL static cache). Permalink URLs for current post and homepage URLs for fallback do not add link-table queries. Switcher lookup runs once per singular request (not per switcher item).

## 8. Sagnis UI catalog fallback note

Visitor-facing switcher `aria-label` (`'Languages'`) uses the `'sagnis'` text domain. Sagnis ships `.pot` templates and `.mo` loader support, but normal WordPress gettext falls back to the English source string where no translated `sagnis` catalog (e.g. `sagnis-de_DE.mo`) exists — consistent with `docs/architecture.md`. Native language labels (`Deutsch`, `Français`, …) come from `sagnis_multilingual_get_locale_label()` and are language-native regardless of UI catalog presence. Admin settings card strings use `'sagnis-admin'`.

## 9. Packaged end-to-end verification (#339)

`tests/release/multilingual-smoke.mjs` runs against the actual packaged test ZIP (`bash tools/sagnis/package.sh test` → `dist/sagnis-test.zip`) with Playwright Chromium:

```bash
node tests/release/multilingual-smoke.mjs --zip=dist/sagnis-test.zip --report=/tmp/multilingual-e2e.json
# Optional single-leg iteration: --only=native, --only=playground, --only=upgrade (or --only=native,mysql).
```

- **Native MySQL 8.4 and MariaDB 11.4 legs:** Docker containers with random loopback ports and random root passwords, single-worker `php -S` with `router.php` subdirectory Multisite rewrites and `Connection: close` (never `PHP_CLI_SERVER_WORKERS`), and `WP_TEMP_DIR` isolated per environment for parallel language-pack downloads. Network main domain is installed as `langtest.test:<port>` via explicit HTTP `Host` headers so `DOMAIN_CURRENT_SITE` and `wp_blogs.domain` include the port; Chromium uses `args: ['--host-resolver-rules=MAP *.test 127.0.0.1']` (no `/etc/hosts` or root needed). UI provisioning covers all three topologies (`/de/` path, `fr.langtest.test` subdomain, `brandb.test` custom domain), cookie SSO (`.langtest.test` domain cookies vs host-only custom-domain cookies), non-super-admin editor block-editor flows, classic CPT `book` external-form metabox flows, cross-group negative checks with `en_US`+`de_DE` in both groups, `hreflang`/`x-default`/canonical/`<html lang>`/German month checks, fallback and placement modes, sitemaps, REST fields, deactivation 301/reactivation, and real WXR export/import round-trip with SHA-256-pinned `wordpress-importer` 0.9.7 kept outside `src/` and outside the ZIP.
- **Playground/SQLite leg vs native parity:** Playground boots the same packaged ZIP via `@wp-playground/cli` using the project `tests/release/smoke.mjs` blueprint (`--mount-dir-before-install`, `do-not-attempt-installing`, install over HTTP `install.php`, then restart without launcher `--define` Multisite flags to prove persistence). Because Playground's loopback URL host is an IP literal (`127.0.0.1:<port>`), the Playground leg exercises **subdirectory topology (`/de/`)** rather than subdomains or custom domains (subdomain topology on IP hosts is rejected cleanly by design), and asserts per-blog `get_locale()` (`de_DE` vs `en_US`), reciprocal `hreflang`/`x-default`, per-language canonical, absolute loopback switcher links with port, language-pack fallback tolerance on PHP.wasm networking, and non-destructive deactivation 301/reactivation. On SQLite, per-blog table prefixes follow the SQLite drop-in's prefix mapping rather than native width-5 MySQL `sagnis_00001_` physical names, while `WPLANG` and link relationships remain identical in behavior.
- **Alpha 10 upgrade and rollback legs:** published Alpha 10 `1.0.0-build.20261231084507` is downloaded over HTTPS with both its release `.sha256` asset and pinned SHA-256 verified before unzip, installed fresh on native MySQL and MariaDB with two root posts, and upgraded to the packaged Alpha 11 ZIP by replacing `wp-admin/`, `wp-includes/`, and root files while keeping `wp-config.php` (SHA-256 byte-identical) and `wp-content/` intact (`wp_upgrade()` plus browser `/wp-admin/upgrade.php` check). Rollback boots a clean Alpha 10 file tree against a separate cloned database snapshot taken *after* Alpha 11 created language blogs, link rows, registry sitemeta, and `_sagnis_translation_group` mirrors — asserting Alpha 10's own `db_version`, zero fatals/warnings on front-end, `/de/` blog content, login, and Network Admin screens, and non-destructive link/meta preservation. On failure the runner writes JSON failure details plus screenshots/HTML snapshots for artifact upload and always cleans up its own containers and processes.
