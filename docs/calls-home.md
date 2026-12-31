# WordPress.org calls home and outbound data policy

Sagnis's beta policy is to **keep the WordPress.org plugin and theme ecosystem working** (see issue #2) while **eliminating unnecessary or identifying calls home** to WordPress.org (issue #11). Replacing WordPress.org update and translation infrastructure with Sagnis-operated services is tracked separately in #6 and #7.

All behavior described here is implemented hooks-first with **zero upstream core file patches**:

- `src/wp-includes/sagnis/calls-home.php` — HTTP User-Agent and header sanitization on `*.wordpress.org`, strict plugin/theme update-check payload minimization (wp.org-only items, Version only; plugin body adds response-shape `all=true`) + `http_response` response normalization, narrow `pre_http_request` endpoint blocks, local PHP version policy transient, minimized translation API payloads (`locale`, `wp_version`, `version`, `slug` for plugins/themes) with `core` language packs and installer language selection restored (#74), core language-pack content guard on `upgrader_source_selection`, and Import-screen-only gating for the importers API.
- `src/wp-admin/sagnis/admin-calls-home.php` — dashboard meta-box removal (`dashboard_primary`, `dashboard_browser_nag`), empty news feed filters, and Site Health test replacements (`site_status_tests`, `site_status_test_result`, and two Sagnis REST probe routes).
- `src/wp-includes/sagnis/core-updates.php` — WordPress.org core update boundary policy (`/core/version-check` block at `pre_http_request` priority 10, empty `update_core` transient offers, WordPress.org core auto-update filters forced false, blocked upstream core release ZIPs). Sagnis's own signed channel updates live in `update-manifest-client.php`, `release-check.php`, and `core-upgrader.php`.

## Hooks and priority order

- `identity.php` prepends `Sagnis/<version>; ` to `WordPress/…` User-Agents on `http_request_args` priority `10` (unchanged, still used on non-WordPress.org requests).
- `calls-home.php` runs `http_request_args` and `http_headers_useragent` at priority **`20`**, **after** `identity.php`, and for hosts equal to `wordpress.org` or ending in `.wordpress.org` replaces the User-Agent with:

  ```text
  Sagnis/<sagnis_version()> (WordPress/<compatibility_version> compat)
  ```

  This string contains **no `home_url()`, `site_url()`, or any other URL**. Any `User-Agent` header in `$args['headers']` on those hosts is rewritten to the same string, and `wp_install` / `wp_blog` headers (case-insensitive) are removed. Non-WordPress.org User-Agents (including custom plugin User-Agents) are never modified by this filter.
- `pre_http_request` blocking in `calls-home.php` runs at priority **`20`**, after `core-updates.php`'s priority `10` core version-check blocker. It never returns a non-false `$pre` value if an earlier filter already handled the request, and it never blocks:
  - `/plugins/update-check`
  - `/themes/update-check`
  - `/plugins/info`
  - `/themes/info`
  - plugin/theme package downloads on `downloads.wordpress.org` (`/plugin/…`, `/theme/…`) or plugin/theme translation packages (`/translation/plugin/…`, `/translation/theme/…`).

## Eliminated or blocked WordPress.org requests

| Endpoint / URL | Why it is unnecessary on Sagnis | How it is eliminated |
| --- | --- | --- |
| `api.wordpress.org/core/version-check/…` | Beta core updates come from verified Sagnis release ZIPs, not upstream WordPress.org replacement ZIPs (#6). | `pre_http_request` block and `pre_site_transient_update_core` in `core-updates.php` (pre-existing); `wp_version_check` cron unscheduled. |
| `api.wordpress.org/core/checksums/1.0/` | Sends `version` and `locale`; upstream MD5 checksums do not match Sagnis's intentionally modified core files and must never be used to judge Sagnis integrity (#6). | Narrow `pre_http_request` block on `/core/checksums`. Site Health's `background_updates` test (the caller that fetched checksums via `WP_Site_Health_Auto_Updates::test_all_files_writable()`) is replaced via `site_status_tests` so the fetch is never even attempted. |
| `api.wordpress.org/events/1.0/` | Community Events telemetry: client IP, latitude/longitude, location search strings, timezone, locale, and a `home_url` User-Agent. | Narrow `pre_http_request` block on `/events/` (covers dashboard AJAX and any direct calls); `dashboard_primary` meta box removed on `wp_dashboard_setup` priority 99 so dashboard page loads never render or trigger the widget. |
| `https://wordpress.org/news/feed/` and `https://planet.wordpress.org/feed/` | Loading or refreshing the dashboard "Events and News" widget fetches RSS server-side from WordPress.org. | `dashboard_primary` removed from all dashboard screens (site, network, user); `dashboard_primary_feed` and `dashboard_secondary_feed` filtered to `''`; narrow `pre_http_request` blocks on `/news/feed` (wordpress.org/www.wordpress.org) and `/feed` (planet.wordpress.org). |
| `api.wordpress.org/core/serve-happy/1.0/` | Leaks server `php_version` in the query string and `home_url` in User-Agent. | Replaced by a **local PHP version policy** via `pre_site_transient_php_check_<md5(PHP_VERSION)>` so `wp_check_php_version()` never performs HTTP. Narrow `pre_http_request` block on `/core/serve-happy` as a backstop. |
| `api.wordpress.org/core/browse-happy/1.1/` | Sends the visitor's full browser User-Agent and site URL to nag about browser upgrades. | Narrow `pre_http_request` block on `/core/browse-happy` makes `wp_check_browser_version()` return `false` before transport; `dashboard_browser_nag` meta box removed; `browse-happy-notice` filtered to `''`. |
| `api.wordpress.org/translations/core/1.0/` and `downloads.wordpress.org/translation/core/…` (restored in #74) | Needed to list, download, and update official core UI language packs. Official packs contain `.mo`/`.po`/translation `.json` files only and never overwrite Sagnis's `sagnis`-domain `.mo` files; Sagnis `gettext` overrides also run after `.mo`. | **Allowed** with minimized body (`wp_version`, sanitized `locale`, `version`; no `extra` site URL) and non-URL Sagnis User-Agent. `upgrader_source_selection` guard rejects core language packs containing non-translation file types or symlinks before copy into `wp-content/languages`. Upstream core **PHP** packages and `/core/version-check/` remain blocked separately in `core-updates.php`. |
| `api.wordpress.org/core/importers/1.1/` (outside the Import screen) | Popular importers metadata is not needed on background checks, cron, or non-Import admin pages. | Allowed **only** when `is_admin()`, not cron (`wp_doing_cron()`), not AJAX (`wp_doing_ajax()`), script basename is `import.php`, and `current_user_can( 'import' )`. Blocked at `pre_http_request` otherwise. |

### Local Serve Happy PHP policy

Instead of querying Serve Happy, `sagnis_local_php_version_policy()` builds the response `wp_check_php_version()` expects locally from `PHP_VERSION`:

- Minimum required PHP: `$required_php_version` from `wp-includes/version.php` (`7.4` for the WP 7.2 compatibility baseline), filterable via `sagnis.minimum_php_version`.
- Recommended PHP: `8.3` (matches the recommendation in `src/readme.html`), filterable via `sagnis.recommended_php_version`.
- `is_supported` and `is_acceptable`: `PHP_VERSION >=` minimum required version.
- `is_secure`: `PHP_VERSION >= 8.3` (PHP 8.1 is EOL and PHP 8.2 security support ends Dec 2026), filterable via `sagnis.secure_php_version`.
- Core's own code in `wp_check_php_version()` still runs `wp_is_php_version_acceptable` and its local `< 8.0` check afterward (`is_lower_than_future_minimum` and forced `is_acceptable = false` below PHP 8.0). Dashboard/Site Health therefore still surface local PHP upgrade warnings on old PHP releases — with **zero network requests**. The complete array is also filterable via `sagnis.php_version_policy`.

### Site Health changes

`site_status_tests` replaces three upstream tests that assume automatic WordPress.org core updates:

- `direct.wordpress_version` → `sagnis_site_health_version_test()` (`good`, reports Sagnis and compatibility versions and verified signed core update policy; fixes core's empty-label output when `update_core->updates` is an empty array).
- `async.dotorg_communication` → `sagnis_site_health_dotorg_test()` (runs via `async_direct_test` in cron and via a Sagnis REST route `sagnis/v1/site-health/dotorg-communication` in the browser). It checks **plugin/theme connectivity only** by requesting `https://api.wordpress.org/plugins/info/1.2/?action=hot_tags` (a small, non-identifying tag list). Returns `good` on HTTP 200, `recommended` (never `critical`) on failure, and never runs `gethostbyname()`.
- `async.background_updates` → `sagnis_site_health_background_updates_test()` (`good`, explains Sagnis's verified signed core update policy and plugin/theme update support; never calls `get_core_checksums()` or `WP_Site_Health_Auto_Updates`).

A `site_status_test_result` safety filter also downgrades/rewrites non-good core outputs for `dotorg_communication` and `background_updates` (and blank-label `wordpress_version` outputs) in case code invokes core's methods directly through `WP_Site_Health::perform_test()`.

## Remaining intentional WordPress.org connections

Every HTTP request to any `*.wordpress.org` host uses the clean `Sagnis/<ver> (WordPress/<compat> compat)` User-Agent (no site URL) and never sends `wp_install` or `wp_blog` headers. At the network transport layer, connecting to WordPress.org inherently exposes the server's IP address (TCP/TLS connection data) to WordPress.org hosting, as with any HTTPS service.

| Endpoint / service | When it runs | Data sent | Why necessary |
| --- | --- | --- | --- |
| `https://api.wordpress.org/plugins/update-check/1.1/` (POST form-encoded) | `load-plugins.php`, `load-update.php`, `load-update-core.php`, `_maybe_update_plugins` on `admin_init` (12h throttle), `wp_update_plugins` twice-daily cron, and `upgrader_process_complete`. | Body contains only two non-identifying fields: `plugins` JSON `{"plugins": {"<plugin-file.php>": {"Version": "x.y"}}}` (`Version` only for plugins whose `Update URI` header is empty or points to `wordpress.org`; plugins with non-WordPress.org `Update URI` are **excluded**) and `all=true` (same response-shape flag core sends so the API includes the `no_update` key that `wp_update_plugins()` unconditionally reads). No `active` list, `locale`, `translations`, or `update_stats` fields are sent. Responses are also normalized via `http_response` to guarantee `plugins`/`no_update`/`translations` arrays. | Returns available plugin updates, `no_update` versions, and plugin translation metadata so plugin updates on Plugins and Updates screens keep working (#2). |
| `https://api.wordpress.org/themes/update-check/1.1/` (POST form-encoded) | `load-themes.php`, `load-update.php`, `load-update-core.php`, `_maybe_update_themes` on `admin_init` (12h throttle), `wp_update_themes` twice-daily cron, and `upgrader_process_complete`. | Body contains **only one form field**: `themes` JSON `{"themes": {"<stylesheet>": {"Version": "x.y"}}}` — `Version` only for themes whose `Update URI` header is empty or points to `wordpress.org`. Themes with a non-WordPress.org `Update URI` are **excluded**. No `active` stylesheet, `locale`, `translations`, or `update_stats` fields are sent. | Returns available theme updates (`response`, `no_update`) for active and installed themes (#2). |
| `https://api.wordpress.org/plugins/info/1.2/` (GET) | Plugin Install screen (`plugin-install.php`), plugin search/browse, plugin info modals, plugin details during updates, Site Health plugin connectivity probe (`action=hot_tags`). | Query: `action` (`plugin_information`, `query_plugins`, `hot_tags`, `hot_categories`), `request` fields required by the action (`slug`, `search`, `page`, `per_page`, `browse`, `fields`, etc.), `locale` (core default `get_user_locale()`), `wp_version=7.2` compatibility (`x.y`, not Sagnis version). Sanitized User-Agent. | Required to browse, search, inspect, and install plugins from WordPress.org (#2). |
| `https://api.wordpress.org/themes/info/1.2/` (GET) | Theme Install / Add Themes screens, theme search, theme details, feature filter lists. | Query: `action` (`theme_information`, `query_themes`, `feature_list`), `request` fields (`slug`, `search`, `page`, `per_page`, `features`, `fields`, etc.), `locale` (core default `get_user_locale()`), `wp_version=7.2` compatibility. Sanitized User-Agent. | Required to browse, search, inspect, and install themes from WordPress.org (#2). |
| `https://downloads.wordpress.org/plugin/…` and `…/theme/…` (ZIP downloads), and `…/translation/plugin/…` / `…/translation/theme/…` | Installing or updating a plugin/theme (or opted-in plugin/theme auto-update), or downloading a plugin/theme language pack. | HTTPS GET for the package path only; sanitized Sagnis User-Agent (and whatever headers `download_url()` sends — no `home_url` User-Agent, no `wp_install`/`wp_blog`). | Actual plugin/theme installation and update packages (#2). Upstream **core** archives (`/release/…`) remain blocked by `core-updates.php`. |
| `https://api.wordpress.org/core/importers/1.1/` (GET) | **Only** when a logged-in administrator with the `import` capability visits Tools → Import (`import.php`) with a cold site transient cache. Never on cron, AJAX, or other admin screens. | Query: `locale=en_US` (user locale on Import screen; `en_US` on new Sagnis installs by default), `version=7.2` compatibility version. Sanitized User-Agent. | Lists popular importer plugins on the Import screen and links them to plugin installation. |
| `https://api.wordpress.org/secret-key/1.1/salt/` (GET) | Installer configuration generation (`setup-config.php`) and network secret salt generation (`wp-admin/includes/network.php`) when creating new authentication salts. | No request body, no query parameters, sanitized User-Agent. Response is random cryptographic salt strings. | Generates cryptographically strong authentication keys/salts for new installations or networks without storing hard-coded secrets. |
| `https://api.wordpress.org/core/credits/1.1/` (GET) | Admin About / Credits screens (`about.php` / credits listing) when the `wordpress_credits_<locale>` site transient is expired or version-mismatched. | Query: `version` (WordPress compatibility version) and `locale` (admin user's locale, `en_US` on new Sagnis installs by default). Sanitized User-Agent. | Displays the upstream open-source contributor credits list on the admin About screen. |
| `ps.w.org` / `s.w.org` images (browser-loaded, not server cron calls) | Admin browsers loading plugin icons/banners in the Plugin Directory screens or update rows, or About page artwork. | Browser image GETs from admin browsers to WordPress.org CDN hosts (referrer policy applies as in browser). | Displays plugin directory icons/banners and bundled artwork; plugin/theme update responses include icon/banner URLs hosted on `ps.w.org`. |
| Client-side link navigation (`https://api.wordpress.org/core/handbook/1.0/?function=…&locale=…&version=…&redirect=true`) | Only if an administrator explicitly clicks **Look Up** next to the Docs lookup field in the Plugin or Theme file editor. Opens a new browser tab (`window.open`); the server makes no HTTP request. | Browser navigation with function name, user locale, and version (`get_bloginfo('version')` compatibility version). | User-initiated documentation lookup in code editors; never triggered automatically. |

### Live API verification of minimal update-check payloads and exclusion rules

Minimal JSON POST payloads were tested against the live `https://api.wordpress.org/plugins/update-check/1.1/` and `https://api.wordpress.org/themes/update-check/1.1/` endpoints:

- **`plugins` map plus `all=true`** (no `locale`, `translations`, `active`, or `update_stats` fields) returns complete update info (`new_version`, `package` ZIP URL, etc.) for outdated versions — including inactive plugins. **Important:** without `all=true`, the live plugins update-check API omits `no_update` from the JSON body, which causes an `array_walk(null)` fatal in core `wp_update_plugins()` (`update.php:505,607`) — so Sagnis retains `all=true` (response-shape flag only, no environment/site data) and also normalizes the response via `http_response`.
- **Only the `themes` form field** (`{"themes": {"twentytwentythree": {"Version": "1.0"}}}`) likewise returned complete theme update info (`new_version`, `package`).
- Per the initial privacy requirement, plugins and themes declaring a non-WordPress.org `Update URI` are **never sent** to `api.wordpress.org`. Their core local custom-update filters (`update_plugins_{$hostname}` / `update_theme_updates_from_...` reading core's unmodified local plugin/theme arrays) continue to run locally because Sagnis only alters the HTTP request body.
- Site owners or custom update integrations can also exclude additional items via `sagnis.plugin_updates_from_wporg` / `sagnis.theme_updates_from_wporg` filters.

### Developer filters added by `calls-home.php`

| Filter | Purpose |
| --- | --- |
| `sagnis.calls_home_user_agent` | Customize the WordPress.org User-Agent string (URLs/`://` are rejected and fall back to the default non-URL string). |
| `sagnis.plugin_updates_from_wporg` (`$include`, `$plugin_file`, `$data`) | Whether a specific plugin is reported to WordPress.org in update checks (default excludes non-WordPress.org `Update URI`). |
| `sagnis.theme_updates_from_wporg` (`$include`, `$stylesheet`, `$data`) | Whether a specific theme is reported to WordPress.org in update checks (default excludes non-WordPress.org `Update URI`). |
| `sagnis.minimum_php_version` | Override minimum required PHP version used in the local Serve Happy policy. |
| `sagnis.recommended_php_version` | Override recommended PHP version in the local Serve Happy policy. |
| `sagnis.secure_php_version` | Override the minimum PHP version considered secure in the local Serve Happy policy (default `8.3`). |
| `sagnis.php_version_policy` | Filter the complete local Serve Happy response array. |

## Third-party pings and non-WordPress.org connections (note on `ping_sites`)

WordPress.org is not the only external destination inherited from upstream WordPress. These remain upstream default behavior and are **documented** (not silently changed) by #11:

- **Update/ping services (`ping_sites`)**: the default `ping_sites` option (`src/wp-admin/includes/schema.php`) is `https://rpc.pingomatic.com/`. On post publishing/updating (`generic_ping` in `src/wp-includes/comment.php`), WordPress sends an XML-RPC `weblogUpdates.ping` request to each listed service (by default **Ping-O-Matic**, which in turn redistributes update notifications to other blog/update services). Those requests include the site's public URL/RSS URL and the server IP. Mitigations inherited from core:
  - `privacy_ping_filter` (`option_ping_sites`) returns an empty service list when search engine visibility is disabled (`blog_public === '0'`), and core skips pings on non-production environments (`wp_should_disable_pings_for_environment()`, filterable via `wp_should_disable_pings_for_environment`).
  - Administrators can clear or replace **Settings → Writing → Update Services** (`ping_sites` textarea) to disable or redirect pings.
- **Pingbacks and trackbacks**: if enabled in **Settings → Discussion**, comments may send outbound XML-RPC pingbacks/trackbacks to linked third-party sites. Site owners can disable pingbacks/trackbacks in Discussion settings.
- **Avatars**: Sagnis uses a local, neutral Mystery Person asset by default, so the default avatar path does not send visitor/commenter email hashes to Gravatar. Defining `SAGNIS_ENABLE_GRAVATAR` enables the upstream Gravatar behavior; when enabled, visitor/commenter email hashes and IP/HTTP connection data may go to Gravatar (`gravatar.com` / `secure.gravatar.com`) from visitors' browsers (and `wp-includes` helpers may fetch Gravatar URLs).
- **Embedded external content / oEmbed**: embedded third-party media or oEmbed lookups connect to the external provider being embedded or queried.
- **GitHub Releases (signed core updates and manual ZIPs)**: native verified updates, opted-in automatic updates, and manual verified ZIP downloads connect the server (or the administrator's browser for manual downloads) to GitHub and its CDN. See the complete telemetry/privacy table in [`docs/core-updates.md`](core-updates.md).

`src/wp-admin/sagnis/privacy.php` registers a Sagnis section in the Suggested Privacy Policy Content alongside core's section summarizing core-update, plugin/theme-update, GitHub download, and third-party privacy implications.

## Sagnis signed core update discovery (sagnis.org + GitHub mirror; never WordPress.org core)

Implemented in `src/wp-includes/sagnis/update-manifest-client.php` and `src/wp-includes/sagnis/release-check.php` (#94), with native apply in `core-upgrader.php` (#95):

- Sagnis never queries `api.wordpress.org/core/version-check` (blocked in `core-updates.php`) and never populates WordPress core `update_core` offers, so upstream WordPress cannot be offered or auto-installed.
- Signed discovery reads `GET https://sagnis.org/updates/channels/<pointer-key>.json` and then `pointer.manifest_url` (`https://sagnis.org/updates/builds/<artifact_version>.json`), with fallback to `https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/<pointer-key>-latest.json` and `<artifact_version>.json`. Unsigned `/updates/manual/` feeds and unsigned GitHub API responses are **never** used for update offers.
- **Data sent:** `Accept: application/json`, `User-Agent: SagnisUpdateCheck/<base_version>`, and optional `If-None-Match` for a cached ETag of that exact URL. No cookies, no body, no site URL. Timeout default 8 seconds bounded 2–15 (`sagnis.update_http_timeout`).
- **Caching:** positive results cached 1800s (30 minutes), negative/unavailable cached 1200s (20 minutes) (`sagnis.update_cache_ttl` bounded 60–86400); signatures, expiry, exact IDs, and sequence are re-verified on every cache read. `update-core.php?force-check=1` with `update_core` capability and valid `sagnis-force-check` nonce clears the transient only (never bypasses signature, sequence, or yank checks).
- **Rollback selector:** rendering the Updates page rollback dropdown lists non-draft tag names via `GET https://api.github.com/repos/sagnis/sagnis-dev/releases?per_page=20` (`Accept: application/vnd.github+json`, `User-Agent: SagnisUpdateCheck/<base_version>`). Only validated artifact strings are kept; the selected rollback build's manifest and package URL are always fetched and verified from signed manifests.
- **Opt-out:** `add_filter( 'sagnis.disable_release_check', '__return_true' );` makes `sagnis_get_release_status()` return a `disabled` unavailable result with zero discovery HTTP (native forward updates also refuse because fresh signed status is unavailable).
- **Package downloads:** only when applying an update/rollback or opted-in auto-update does the server download `manifest.package_url` (`User-Agent: SagnisCoreUpgrade/<version>`, timeout 120s, streamed to a private 0700 directory, `0600` ZIP). Size and SHA-256 are verified before unpack. See `docs/core-updates.md`.
