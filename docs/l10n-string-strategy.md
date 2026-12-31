# Minimizing Sagnis core string overrides — audit and scoped replacement strategy (#79)

Date: 2026-12-23. Part of the `alpha.1` localization chain (**#74 → #79 → #75**) under parent #7.

## Problem and decision

Many Sagnis `gettext` overrides changed only the brand name (`WordPress` → `Sagnis`) or project URLs (`wordpress.org` → Sagnis docs/support URLs), not the meaning of the sentence. Replacing the **entire English sentence** via hardcoded English strings discards the upstream language-pack translation of that sentence.

In WordPress `translate()`, core looks up the English msgid `$text` in the active `.mo` files first (producing `$translation` in the user's locale) and only then calls:

`apply_filters( 'gettext', $translation, $text, $domain )`

#79's strategy: **allowlist exact upstream English `$text` msgids (inside each module's existing screen-gated callback) and apply deterministic brand-token or URL replacement to `$translation`**. Upstream translations for those sentences are reused in full; only the brand token or link destination changes. Sagnis only keeps full-sentence overrides for strings whose meaning/copy genuinely differs.

## Empirical `.mo` audit on real upstream packs

Upstream packages were fetched from `https://api.wordpress.org/translations/core/1.0/?version=7.2` and parsed with core's POMO `MO` class (`src/wp-includes/pomo/mo.php`, merging `<locale>.mo` and `admin-<locale>.mo` for `default` domain, context-free msgids). Five exact `7.2` packs were analyzed:

| Locale | Pack version | Pack ZIP SHA-256 | 51 phrase A msgids found translated in `.mo` | Of translated, with literal `WordPress` in translation |
|---|---|---|---|---|
| `ar` | 7.2 | `514827d6b67f51c0e6b8ddefd38bcb9d3a94311becfe81a1beba2860b5bf0086` | 51/51 | 0/51 |
| `de_DE` | 7.2 | `4998aef5e99db80946d430bf302ddf8fe13b7bd8b28737273c419cfd50f7716d` | 50/51 | 50/50 |
| `es_ES` | 7.2 | `32abe78494ad57105bf8a4f386b7e9c4f8ae4f4099938c3934d0d935869ddf10` | 50/51 | 50/50 |
| `fr_FR` | 7.2 | `e75b26b0ba8a5cef567dd5d68ca90d7bd101b1ab8c83f05150131f9296eb55c1` | 51/51 | 51/51 |
| `it_IT` | 7.2 | `e0581124a05a0ab373b20be467a332b40e43781fab2b66ac7ee7d48b75b17778` | 51/51 | 50/51 |

Additional pack checks:
- **`ja` (`7.2`)** and **`ru_RU` (`7.2`)** also use Latin `WordPress` in localized sentences (e.g. `WordPress へようこそ…`, `Добро пожаловать в WordPress…`) — Latin token replacement works for them.
- **Arabic transliteration (critical finding):** in the official `ar` 7.2 pack, **0/51** translated A strings contain Latin `WordPress`; **42 of 51** use Arabic **`ووردبريس`** (others omit/rephrase brand name). A naive Latin-only replacement would leak `ووردبريس` on Arabic installs. Sagnis's brand-token helper therefore replaces `WordPress` **and** Arabic `ووردبريس` / `وردبريس` in two-pass longest-first order (so standalone `وردبريس` never leaves a stray `و` fragment, and tatweel/preposition-attached forms like `لـووردبريس` are handled without boundary blind spots).
- **Placeholder parity:** 0 placeholder mismatches across all 51 phrase A strings in all 5 locales after brand token swap (`WordPress` / `Sagnis` contain no `%` tokens).
- **Natural rephrasing:** 1 German A string rephrases without the brand name (`Post via email settings…`); token replacement leaves that translated sentence intact — correct localized output.
- **Localized documentation URLs differ from English URLs:** translators localize URLs to `{locale}.wordpress.org/support/article/...` and `{locale}.wordpress.org/` (e.g. `fr_FR` had 3 of 9 B URLs differ: `https://fr.wordpress.org/support/article/formatting-date-and-time/` instead of `https://wordpress.org/documentation/article/customize-date-and-time-format/`, `https://de.wordpress.org/` instead of `https://wordpress.org/`). Exact English URL string search therefore misses localized URLs. For allowlisted URL-only msgids (#79 URL rules), Sagnis replaces **bare localized URL strings** or the **`href` attribute value** of allowlisted `<a>` links — never regexing arbitrary URLs across non-allowlisted strings.

## Classification of existing `gettext` overrides

Dynamic audit ran every registered Sagnis `gettext` callback across 16 `$pagenow` values against every string literal in Sagnis modules to capture exact runtime map outputs (including concatenated URLs), finding **109 distinct active `(callback, msgid)` override rules** across 8 callbacks, plus 1 tab-nav rule `What&#8217;s New` in `about.php` on `credits.php`/`freedoms.php`:

- **Category A — brand-only substitutions (`WordPress` → `Sagnis`):** 52 rule instances converted to `'brand'` token rules (51 phrase strings + 1 installer `'WordPress'` logo token). For `en_US` the resulting strings are byte-identical to the previous full-sentence map strings.
- **Category B — URL-only rules (7 bare URLs + 2 label-preserving links) plus 23 link-only rules whose href changed and label was also renamed (`Sagnis Documentation` / `Sagnis support and issues`):** **32 link/URL rule instances** converted to URL `href`/bare-URL rules (`'url'` rules with explicit target URL). These now **keep the localized link label** (`Documentation sur la gestion des plugins`, `Support-Forums`, …) while pointing `href` to Sagnis docs or Sagnis issues (or custom theme `link_url` in custom branding mode). In `en_US` the label is the upstream English link label rather than the synthetic `Sagnis Documentation` label — intentional improvement so link text is also translatable. Updated 1 assertion in `brand-tests.php` to assert Sagnis docs URL instead of literal `Sagnis Documentation` label, and 1 in `issue74-tests.php` for token behavior.
- **Category C — combined brand+URL beyond A/B handling:** 0 additional distinct types beyond the brand and URL rule types above.
- **Category D — attribution, trademark, GPL, compatibility, plugin/theme or ecosystem strings that must NEVER be blanket-replaced:** not placed in any token rule. Examples protected by non-allowlisting: `Thank you for creating with <a href="%s">WordPress</a>.`, `Built on WordPress`, `Proudly powered by WordPress`, plugin/theme names. `'WordPress Constants'` (`Core Constants`) remains a narrowly scoped explicit map entry on help screens, not a token rule.
- **Category E — genuinely rewritten Sagnis sentences/policy/tab labels:** **24 remaining full-sentence rules** (22 remaining entries in `$map`/`$strings` + `errors.php` explicit `if` 1 + `about.php` tab label 1), plus 1 context-gated URL-default `if` rule in `sample-data.php` (a URL value that needs no text translation). Reconciliation: 84 converted token rules + 25 non-token rules = **109 distinct `(callback, msgid)` rules** (code map entries total 110 because `'Current version: %s'` has an entry in both `updates-ui` `$neutral_map` and `$map`).

**Net effect:** **84 of 109 distinct `(callback, msgid)` override rules (~77%)** no longer replace full sentences and now reuse official language-pack translations. Sagnis full-sentence override inventory needing Sagnis translation catalogs (#75) shrinks from 109+ strings to **24 genuine Sagnis copy strings**.

### Remaining Category E strings (input for #75 `sagnis` domain catalog)

- `updates-ui.php`: `You have the latest version of WordPress.`
- `updates-ui.php`: `An updated version of WordPress is available.`
- `updates-ui.php`: `This site will not receive automatic updates for new versions of WordPress.`
- `updates-ui.php`: `On this screen, you can update to the latest version of WordPress, as well as update your themes, plugins, and translations.`
- `updates-ui.php`: `<strong>WordPress</strong> &mdash; Updating your WordPress installation is a simple one-click procedure: just <strong>click on the &#8220;Update now&#8221; button</strong> when you are notified that a new version is available.`
- `updates-ui.php`: `In most cases, WordPress will automatically apply maintenance and security updates in the background for you.`
- `updates-ui.php`: `<a href="%1$s">Learn more about WordPress %2$s</a>.`
- `updates-ui.php`: `Auto-updates can be enabled or disabled for WordPress major versions and for each individual theme or plugin. Themes or plugins with auto-updates enabled will display the estimated date of the next auto-update. Auto-updates depends on the WP-Cron task scheduling system.`
- `dashboard.php`: `The Dashboard is the first place you will come to every time you log into your site. It is where you will find all your WordPress tools. If you need help, just click the &#8220;Help&#8221; tab above the screen title.`
- `dashboard.php`: `The left-hand navigation menu provides links to all of the WordPress administration screens, with submenu items displayed on hover. You can minimize this menu to a narrow icon strip by clicking on the Collapse Menu arrow at the bottom.`
- `dashboard.php`: `Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile and helpful WordPress information.`
- `dashboard.php`: `<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies which theme and version of WordPress you are using.`
- `settings.php`: `Though the terms refer to two different concepts, in practice, they can be the same address or different. For example, you can have the core WordPress installation files in the root directory (<code>https://example.com</code>), in which case the two URLs would be the same. Or the <a href="%s">WordPress files can be in a subdirectory</a> (<code>https://example.com/wordpress</code>). In that case, the WordPress URL and the site URL would be different.`
- `admin-help.php`: `Most of the time, plugins play nicely with the core of WordPress and with other plugins. Sometimes, though, a plugin&#8217;s code will get in the way of another plugin, causing compatibility issues. If your site starts doing strange things, this may be the problem. Try deactivating all your plugins and re-activating them in various combinations until you isolate which one(s) caused the issue.`
- `admin-help.php`: `Once you&#8217;ve saved the download file, you can use the Import function in another WordPress installation to import the content from this site.`
- `admin-help.php`: `In previous versions of WordPress, all importers were built-in. They have been turned into plugins since most people only use them once or infrequently.`
- `admin-help.php`: `Install %s now`
- `admin-help.php`: `WordPress Constants`
- `installer.php`: `Welcome to the famous five-minute WordPress installation process! Just fill in the information below and you&#8217;ll be on your way to using the most extendable and powerful personal publishing platform in the world.`
- `installer.php`: `Table prefix (if you want to run more than one WordPress in a single database)`
- `installer.php`: `If you want to run multiple WordPress installations in a single database, change this.`
- `identity.php`: `If this is a local website, you can <a href="%1$s">set the environment type</a> as %2$s to enable application passwords.`
- `errors.php` (explicit `if`): `Learn more about troubleshooting WordPress.`
- `about.php` (tab nav label): `What&#8217;s New`

## Implementation architecture

- **`src/wp-includes/sagnis/brand-tokens.php`** — pure helper functions (no side effects on require, never calls translation functions):
  - `sagnis_brand_tokens_replace_brand( $text, $brand_name = 'Sagnis' )` — Latin + verified Arabic two-pass brand replacement.
  - `sagnis_brand_tokens_replace_href( $html, $url )` — replaces first `href` attribute (single or double quotes) via `preg_replace` with `esc_url()`-escaped URL while preserving anchor inner text and surrounding punctuation.
  - `sagnis_apply_brand_token_rules( $translation, $text, $rules )` — returns `null` when `$text` is not in `$rules` (caller then falls back to its remaining full-sentence `$map` or `$translation`). Rule format: `'brand'` or `array( 'url' => $target_url )`.
  - Applies `'sagnis.brand_token_rule'` filter (`$rule, $text`, `sagnis.` namespace per #33) for extensibility.
- **Per-module integration:** `require_once __DIR__ . '/brand-tokens.php';` inside `src/wp-includes/sagnis/` modules (or `require_once ABSPATH . 'wp-includes/sagnis/brand-tokens.php';` inside `src/wp-admin/sagnis/` modules after #333 Wave 3) at top of each updated module (`errors`, `sample-data`, `updates-ui`, `dashboard`, `settings`, `admin-help`, `installer`, `identity`). Each callback keeps its **exact original screen (`$pagenow`/`sagnis_current_script_basename`) and neutral-mode guard** (in `dashboard.php` and `updates-ui.php` `$token_rules` lookup sits after the existing `! sagnis_branding_is_sagnis()` neutral branch so #53 neutral/stock strings are unchanged there). Keys are disjoint between `$token_rules` and remaining `$map` entries.
- **Branding mode behavior in helper (#53):**
  - `sagnis` mode: Sagnis brand token `Sagnis` and module-provided Sagnis URLs (`$docs_url`, `$support_url`, etc.).
  - `stock` mode: brand/URL rules return input string untouched (stock WP branding/links not rewritten by token rules).
  - Custom theme mode: `'brand'` rules use custom `theme.json` `brand_name`; `'url'` rules target custom `link_url` (fallback local `home_url('/')`) — never Sagnis brand names or `github.com/sagnis` links on token-swapped strings.
- **Other branding string surfaces audited (intentionally not moved in #79):**
  - `identity.php` `login_title`, `admin_title`, `admin_footer_text`, `login_headertext`, `login_headerurl`, `wp_mail_from_name` — already dedicated argument-level filters.
  - `identity.php` `sagnis_enqueue_block_editor_branding()` — JS `wp-i18n` inline script filtering block-editor welcome guide strings client-side (JS i18n surface; documented for future JS `sagnis.*` hook work, unchanged here).
  - `errors.php` `sagnis_filter_php_error_message()` — already exact `str_replace` on two known upstream URLs (`faq-troubleshooting/`, `support/forums/`) inside fatal HTML — URL-only replacement, compatible.
  - `src/readme.html` — static HTML file (not runtime `.mo` translated).

## Validation

- `tests/sagnis/issue79-tests.php` (**29 assertions**) wired into `test:sagnis`: Latin/German/French/Arabic (including tatweel-prefixed `لـووردبريس`) token swaps, single/double-quoted href replacement, localized link label preservation, non-allowlisted attribution/ecosystem strings untouched, `sagnis`/`stock`/custom branding modes, `sagnis.brand_token_rule` filter, static code check (comments stripped via `token_get_all`) that `brand-tokens.php` never calls translation functions.
- All existing PHP suites (`test:sagnis`) pass with only the 2 intentional assertion updates noted above.
- Live Playground verification on built ZIP with official `de_DE` and `ar` core language packs: German/Arabic upstream translations render on localized screens with Sagnis branding (`Sagnis`) and without `WordPress`/`ووردبريس` brand leaks on token-swapped strings.
