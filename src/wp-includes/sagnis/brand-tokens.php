<?php
/**
 * Scoped brand-name and URL token replacement for core strings (#79).
 *
 * Instead of overriding full English sentences via gettext maps for strings where
 * Sagnis only swaps the brand name or a project URL, allowlisted upstream msgids
 * pass the already-localized $translation through deterministic token/URL rules.
 * That reuses official WordPress language-pack translations while keeping Sagnis
 * branding intact. Pure helper functions only (no side effects on require).
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces verified brand-name tokens inside a localized string with the target brand.
 *
 * Replaces Latin "WordPress" and the Arabic transliteration forms observed in the
 * official WordPress ar 7.2 language pack (ووردبريس / وردبريس, replaced longest-first
 * so conjunction/preposition/tatweel prefixes never leave stray brand fragments).
 *
 * @param string $text      Input string (usually localized $translation).
 * @param string $brand_name Replacement brand name.
 * @return string
 */
function sagnis_brand_tokens_replace_brand( $text, $brand_name = 'Sagnis' ) {
	if ( ! is_string( $text ) || '' === $text ) {
		return $text;
	}

	$brand_name = (string) $brand_name;
	$out = str_replace( 'WordPress', $brand_name, $text );

	// Arabic transliterations from official ar 7.2 pack: replace longest form first
	// so standalone وردبريس cannot leave a leading و waw fragment behind, and handle
	// attached preposition/tatweel prefixes (e.g. لـووردبريس) without boundary blind spots.
	$out = str_replace( "\xD9\x88\xD9\x88\xD8\xB1\xD8\xAF\xD8\xA8\xD8\xB1\xD9\x8A\xD8\xB3", $brand_name, $out );
	$out = str_replace( "\xD9\x88\xD8\xB1\xD8\xAF\xD8\xA8\xD8\xB1\xD9\x8A\xD8\xB3", $brand_name, $out );
	return $out;
}

/**
 * Replaces the first href attribute value in an HTML link string while preserving link text.
 *
 * Keeps localized anchor labels from language packs intact and only redirects the
 * destination URL on allowlisted link-only msgids.
 *
 * @param string $html String containing an <a href="..."> element.
 * @param string $url  Target URL.
 * @return string
 */
function sagnis_brand_tokens_replace_href( $html, $url ) {
	if ( ! is_string( $html ) ) {
		return $html;
	}

	$esc_url = function_exists( 'esc_url' ) ? esc_url( (string) $url ) : (string) $url;
	$replaced = preg_replace( '/href=("[^"]*"|\'[^\']*\')/', 'href="' . str_replace( '$', '\\$', $esc_url ) . '"', $html, 1 );
	return is_string( $replaced ) ? $replaced : $html;
}

/**
 * Applies a module's scoped token rules map for a given upstream msgid.
 *
 * Returns null when $text is not present in $rules so the caller can continue to
 * its full-sentence map or original $translation. Never calls translation functions
 * (safe to call directly inside gettext filter callbacks).
 *
 * Rule values in $rules:
 * - 'brand'                  Replace brand tokens with active brand name.
 * - array( 'url' => $url )  Bare URL msgid returns $url; <a> link msgid replaces href only.
 *
 * Branding modes (#53): stock mode passes input through untouched; custom themes
 * substitute their own brand_name and link_url (falling back to site home_url) so
 * custom themes never leak Sagnis names or Sagnis GitHub URLs on token-swapped rules.
 *
 * @param string $translation Translated string passed to gettext filter.
 * @param string $text        Original English msgid passed to gettext filter.
 * @param array  $rules       Map of upstream msgid => rule specification.
 * @return string|null Result string when rule applied, or null when no rule matched.
 */
function sagnis_apply_brand_token_rules( $translation, $text, $rules ) {
	if ( ! is_string( $text ) || ! is_array( $rules ) || ! isset( $rules[ $text ] ) ) {
		return null;
	}

	/**
	 * Filters the scoped brand/URL token rules before applying them.
	 *
	 * Allows integrations or branding themes to adjust token-level rules without
	 * full-sentence overrides. Do not call __() or esc_html__() in this filter.
	 *
	 * @param array  $rules The rule specification for $text (scalar or array).
	 * @param string $text  Original upstream msgid.
	 */
	$rule = apply_filters( 'sagnis.brand_token_rule', $rules[ $text ], $text );

	$is_sagnis_mode = ! function_exists( 'sagnis_branding_is_sagnis' ) || sagnis_branding_is_sagnis();
	$base           = ( is_string( $translation ) && '' !== $translation ) ? $translation : $text;

	if ( 'brand' === $rule ) {
		$brand_name = 'Sagnis';
		if ( function_exists( 'sagnis_branding_is_sagnis' ) && ! $is_sagnis_mode ) {
			if ( function_exists( 'sagnis_branding_is_stock' ) && sagnis_branding_is_stock() ) {
				return $base;
			}
			if ( function_exists( 'sagnis_branding_theme' ) ) {
				$theme      = sagnis_branding_theme();
				$brand_name = isset( $theme['brand_name'] ) && '' !== (string) $theme['brand_name'] ? (string) $theme['brand_name'] : $brand_name;
			}
		}
		return sagnis_brand_tokens_replace_brand( $base, $brand_name );
	}

	if ( is_array( $rule ) && isset( $rule['url'] ) && is_string( $rule['url'] ) ) {
		$target_url = $rule['url'];
		if ( function_exists( 'sagnis_branding_is_sagnis' ) && ! $is_sagnis_mode ) {
			if ( function_exists( 'sagnis_branding_is_stock' ) && sagnis_branding_is_stock() ) {
				return $base;
			}
			// Custom branding theme: use custom link_url or local site home URL, never Sagnis URLs.
			$custom_link = '';
			if ( function_exists( 'sagnis_branding_theme' ) ) {
				$theme       = sagnis_branding_theme();
				$custom_link = isset( $theme['link_url'] ) ? trim( (string) $theme['link_url'] ) : '';
			}
			if ( '' === $custom_link && function_exists( 'home_url' ) ) {
				$custom_link = (string) home_url( '/' );
			}
			if ( '' !== $custom_link ) {
				$target_url = $custom_link;
			}
		}

		$trim = trim( $base );
		if ( str_starts_with( $trim, 'http://' ) || str_starts_with( $trim, 'https://' ) ) {
			// Bare URL string rule (allow trailing period outside URL if original had it).
			return $target_url . ( str_ends_with( $trim, '.' ) ? '.' : '' );
		}
		return sagnis_brand_tokens_replace_href( $base, $target_url );
	}

	return null;
}

/**
 * Apply brand/URL token rules first, then fall back to a translated map lookup.
 *
 * Shared tail for screen-gated Sagnis gettext callbacks. Token rule results are
 * returned directly (brand tokens already applied to $translation); map entries
 * are resolved non-recursively via sagnis_i18n_t() in $domain.
 *
 * @param string $translation Current translation.
 * @param string $text        Original msgid.
 * @param array  $token_rules Brand/URL token rules map.
 * @param array  $map         Override msgid map (checked only when token rules miss).
 * @param string $domain      Sagnis catalog domain for map lookups.
 * @return string
 */
function sagnis_apply_token_rules_or_map( $translation, $text, array $token_rules, array $map = array(), $domain = 'sagnis-admin' ) {
	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}
	if ( ! function_exists( 'sagnis_i18n_translate_map' ) ) {
		require_once __DIR__ . '/i18n.php';
	}
	return sagnis_i18n_translate_map( $translation, $text, $map, $domain );
}

