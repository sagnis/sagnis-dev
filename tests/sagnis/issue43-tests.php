<?php
/**
 * Standalone tests for issue #43: legible About navigation tab hover/active/focus colors.
 *
 * Run with: php tests/sagnis/issue43-tests.php
 */

$ROOT = dirname( __DIR__, 2 );
define( 'ABSPATH', $ROOT . '/src/' );

$GLOBALS['issue43_tests_run'] = 0;

function issue43_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['issue43_tests_run'];
}

/**
 * Parse CSS (without media-query nesting concerns for selectors used here) into rules.
 *
 * @return array<int, array{selectors: string[], declarations: array<string, string>}>
 */
function issue43_parse_css( string $css ): array {
	$css = preg_replace( '~/\*.*?\*/~s', '', $css );
	$rules = array();

	return issue43_parse_block( $css );
}

/**
 * Recursively parse a CSS declaration/rule block, flattening @media/@supports blocks.
 */
function issue43_parse_block( string $css ): array {
	$rules = array();
	$len   = strlen( $css );
	$i     = 0;
	while ( $i < $len ) {
		// Skip whitespace and stray semicolons.
		while ( $i < $len && ( ctype_space( $css[ $i ] ) || ';' === $css[ $i ] ) ) {
			$i++;
		}
		$open = strpos( $css, '{', $i );
		if ( false === $open ) {
			break;
		}
		$head  = trim( substr( $css, $i, $open - $i ) );
		$depth = 1;
		$j     = $open + 1;
		while ( $j < $len && $depth > 0 ) {
			if ( '{' === $css[ $j ] ) {
				$depth++;
			} elseif ( '}' === $css[ $j ] ) {
				$depth--;
			}
			$j++;
		}
		$body = substr( $css, $open + 1, ( $j - 1 ) - ( $open + 1 ) );
		$i    = $j;

		if ( '' === $head || '@' === $head[0] ) {
			if ( 0 === stripos( $head, '@media' ) || 0 === stripos( $head, '@supports' ) ) {
				foreach ( issue43_parse_block( $body ) as $sub ) {
					$rules[] = $sub;
				}
			}
			continue;
		}

		$selectors = array();
		foreach ( explode( ',', $head ) as $s ) {
			$s = trim( preg_replace( '/\s+/', ' ', $s ) );
			if ( '' !== $s ) {
				$selectors[] = $s;
			}
		}
		$declarations = array();
		foreach ( explode( ';', $body ) as $decl ) {
			if ( false === strpos( $decl, ':' ) ) {
				continue;
			}
			list( $prop, $val ) = explode( ':', $decl, 2 );
			$prop = strtolower( trim( $prop ) );
			$val  = trim( $val );
			if ( '' !== $prop && '' !== $val ) {
				$declarations[ $prop ] = $val;
			}
		}
		if ( $selectors && $declarations ) {
			$rules[] = array( 'selectors' => $selectors, 'declarations' => $declarations );
		}
	}
	return $rules;
}

/**
 * Compute selector specificity as [ IDs, classes+attributes+pseudo-classes, types ].
 */
function issue43_specificity( string $selector ): array {
	$selector = trim( $selector );
	// Handle :not(<inner>) recursively by extracting inner selectors.
	$not_specs = array( 0, 0, 0 );
	while ( preg_match( '/:not\(([^()]*)\)/', $selector, $m, PREG_OFFSET_CAPTURE ) ) {
		$inner = issue43_specificity( $m[1][0] );
		$not_specs[0] += $inner[0];
		$not_specs[1] += $inner[1];
		$not_specs[2] += $inner[2];
		$pos     = $m[0][1];
		$selector = substr( $selector, 0, $pos ) . substr( $selector, $pos + strlen( $m[0][0] ) );
	}
	// Pseudo-elements do not count as classes.
	$clean = preg_replace( '/::[a-zA-Z-]+(\([^)]*\))?/', '', $selector );
	$a     = preg_match_all( '/#[a-zA-Z0-9_-]+/', $clean );
	$b     = preg_match_all( '/\.[a-zA-Z0-9_-]+|\[[^\]]+\]|:[a-zA-Z-]+(\([^)]*\))?/', $clean );
	// Remove IDs, classes, attributes, pseudo-classes, and combinators to count bare type selectors.
	$types_only = preg_replace( '/#[a-zA-Z0-9_-]+|\.[a-zA-Z0-9_-]+|\[[^\]]+\]|::?[a-zA-Z-]+(\([^)]*\))?/', ' ', $clean );
	preg_match_all( '/[a-zA-Z][a-zA-Z0-9-]*|\*/', $types_only, $type_matches );
	$c = count( array_filter( $type_matches[0], static fn( $t ) => '*' !== $t ) );

	return array( $a + $not_specs[0], $b + $not_specs[1], $c + $not_specs[2] );
}

function issue43_spec_cmp( array $a, array $b ): int {
	foreach ( array( 0, 1, 2 ) as $i ) {
		if ( $a[ $i ] !== $b[ $i ] ) {
			return $a[ $i ] <=> $b[ $i ];
		}
	}
	return 0;
}

/**
 * Match a single compound selector (no combinators) against classes + pseudo states.
 */
function issue43_match_compound( string $compound, array $classes, array $states ): bool {
	// Strip pseudo-elements (none expected on nav tabs).
	$compound = preg_replace( '/::[a-zA-Z-]+/', '', $compound );
	// The nav-tab anchors carry no id attribute, so any #id compound cannot match them.
	if ( false !== strpos( $compound, '#' ) ) {
		return false;
	}
	// Handle :not(...) arguments.
	$neg_classes = array();
	$neg_states  = array();
	if ( preg_match_all( '/:not\(([^()]+)\)/', $compound, $m ) ) {
		foreach ( $m[1] as $inner ) {
			if ( ':' === $inner[0] ) {
				$neg_states[] = ltrim( $inner, ':' );
			} else {
				$neg_classes[] = ltrim( $inner, '.' );
			}
		}
		$compound = preg_replace( '/:not\([^()]+\)/', '', $compound );
	}
	preg_match_all( '/\.([a-zA-Z0-9_-]+)/', $compound, $cm );
	foreach ( $cm[1] as $cls ) {
		if ( ! in_array( $cls, $classes, true ) ) {
			return false;
		}
	}
	foreach ( $neg_classes as $cls ) {
		if ( in_array( $cls, $classes, true ) ) {
			return false;
		}
	}
	preg_match_all( '/(?<!:):([a-zA-Z-]+)/', $compound, $pm );
	foreach ( $pm[1] as $st ) {
		if ( ! in_array( $st, $states, true ) ) {
			return false;
		}
	}
	foreach ( $neg_states as $st ) {
		if ( in_array( $st, $states, true ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Match a descendant-combinator selector chain against tab classes/states and ancestor class lists.
 *
 * @param string[] $ancestors Innermost-first list of class arrays.
 */
function issue43_match_selector( string $selector, array $classes, array $states, array $ancestors ): bool {
	$parts = preg_split( '/\s+/', trim( $selector ) );
	$n     = count( $parts );
	if ( ! issue43_match_compound( $parts[ $n - 1 ], $classes, $states ) ) {
		return false;
	}
	$level = 0; // index into $ancestors
	for ( $i = $n - 2; $i >= 0; $i-- ) {
		$found = false;
		while ( $level < count( $ancestors ) ) {
			$anc_classes = is_array( $ancestors[ $level ] ) ? $ancestors[ $level ] : preg_split( '/\s+/', trim( $ancestors[ $level ] ) );
			if ( issue43_match_compound( $parts[ $i ], $anc_classes, array() ) ) {
				$level++;
				$found = true;
				break;
			}
			$level++;
		}
		if ( ! $found ) {
			return false;
		}
	}
	return true;
}

/**
 * Simulate winning CSS declaration value for a property across cascaded rule lists.
 * Each list entry: ['rules' => parsed rules, 'origin_order' => int].
 */
function issue43_cascade( string $property, array $sources, array $classes, array $states, array $ancestors ): ?array {
	$best      = null;
	$best_spec = array( -1, -1, -1 );
	$best_ord  = -1;
	$ord       = 0;

	foreach ( $sources as $src ) {
		foreach ( $src['rules'] as $rule ) {
			// Handle shorthand background resetting background-color.
			$val = null;
			if ( isset( $rule['declarations'][ $property ] ) ) {
				$val = $rule['declarations'][ $property ];
			} elseif ( 'background-color' === $property && isset( $rule['declarations']['background'] ) ) {
				$val = $rule['declarations']['background'];
			}
			if ( null === $val ) {
				$ord++;
				continue;
			}
			foreach ( $rule['selectors'] as $sel ) {
				if ( issue43_match_selector( $sel, $classes, $states, $ancestors ) ) {
					$spec = issue43_specificity( $sel );
					$cmp  = issue43_spec_cmp( $spec, $best_spec );
					if ( null === $best || $cmp > 0 || ( 0 === $cmp && $ord >= $best_ord ) ) {
						$best      = array( 'value' => $val, 'selector' => $sel, 'spec' => $spec );
						$best_spec = $spec;
						$best_ord  = $ord;
					}
				}
			}
			$ord++;
		}
	}
	return $best;
}

function issue43_normalize_hex( string $color ): string {
	$color = strtoupper( ltrim( trim( $color ), '#' ) );
	if ( 3 === strlen( $color ) ) {
		$color = $color[0] . $color[0] . $color[1] . $color[1] . $color[2] . $color[2];
	}
	return '#' . $color;
}

function issue43_luminance( string $hex ): float {
	$hex = substr( issue43_normalize_hex( $hex ), 1 );
	$rgb = array_map( static fn( $h ) => hexdec( $h ) / 255, array( substr( $hex, 0, 2 ), substr( $hex, 2, 2 ), substr( $hex, 4, 2 ) ) );
	$lin = array_map( static fn( $c ) => $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ), $rgb );
	return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
}

function issue43_contrast( string $fg, string $bg ): float {
	$l1 = issue43_luminance( $fg );
	$l2 = issue43_luminance( $bg );
	return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
}

$admin_css_path = ABSPATH . 'wp-admin/sagnis/assets/admin.css';
$about_css_path = ABSPATH . 'wp-admin/css/about.css';
$admin_css     = file_get_contents( $admin_css_path );
$about_css     = file_get_contents( $about_css_path );

issue43_assert( false !== strpos( $admin_css, '.sagnis-about .nav-tab-active' ), 'admin.css retains explicit .sagnis-about .nav-tab-active rule.' );

// 1. Negative check: no .sagnis-about hover/active selector sets green text #2F5D3A (or var(--nav-current)).
$admin_rules = issue43_parse_css( $admin_css );
$about_rules = issue43_parse_css( $about_css );
foreach ( $admin_rules as $rule ) {
	foreach ( $rule['selectors'] as $sel ) {
		$is_tab_interactive = false !== strpos( $sel, 'nav-tab' ) &&
			( false !== strpos( $sel, ':hover' ) || false !== strpos( $sel, ':active' ) ) &&
			false !== strpos( $sel, 'sagnis-about' );
		if ( $is_tab_interactive && isset( $rule['declarations']['color'] ) ) {
			$col = strtoupper( trim( $rule['declarations']['color'] ) );
			issue43_assert( '#2F5D3A' !== $col && '#2F5D3A' !== strtoupper( issue43_normalize_hex( $col ) ) && false === stripos( $rule['declarations']['color'], 'nav-current' ), "Hover/active tab rule '{$sel}' must not declare green text color ({$col})." );
		}
	}
}
issue43_assert( true, 'Verified no Sagnis hover/active tab rule declares forest-green text.' );

// Raw selector regression check for the exact buggy selector pair from issue #43.
issue43_assert(
	false === strpos( $admin_css, '.sagnis-about .nav-tab:hover' ),
	'admin.css no longer contains bare .sagnis-about .nav-tab:hover selector that tied core specificity.'
);

// 2. Custom property values on .sagnis-about.about__container.
$nav_current    = '#2F5D3A';
$nav_background = '#F5F1E8';
$text_light     = '#FFFFFF';
foreach ( $admin_rules as $rule ) {
	if ( in_array( '.sagnis-about.about__container', $rule['selectors'], true ) ) {
		$nav_current    = issue43_normalize_hex( $rule['declarations']['--nav-current'] );
		$nav_background = issue43_normalize_hex( $rule['declarations']['--nav-background'] );
	}
}
foreach ( $about_rules as $rule ) {
	if ( in_array( '.about__container', $rule['selectors'], true ) && isset( $rule['declarations']['--text-light'] ) ) {
		$text_light = issue43_normalize_hex( $rule['declarations']['--text-light'] );
	}
}
issue43_assert( '#2F5D3A' === $nav_current && '#F5F1E8' === $nav_background, 'Custom property palette resolved (--nav-current #2F5D3A, --nav-background #F5F1E8).' );

function issue43_resolve_vars( string $val, string $nav_current, string $nav_background, string $text_light ): string {
	$val = str_replace( 'var(--nav-current)', $nav_current, $val );
	$val = str_replace( 'var(--nav-background)', $nav_background, $val );
	$val = str_replace( 'var(--text-light)', $text_light, $val );
	return trim( $val );
}

// 3. Specificity comparison: Sagnis rules for interactive states must be >= core's nav-tab rules.
$core_interactive_specs = array();
foreach ( $about_rules as $rule ) {
	foreach ( $rule['selectors'] as $sel ) {
		if ( false !== strpos( $sel, 'nav-tab' ) &&
			( false !== strpos( $sel, ':hover' ) || false !== strpos( $sel, ':active' ) || false !== strpos( $sel, ':focus' ) ) ) {
			$core_interactive_specs[ $sel ] = issue43_specificity( $sel );
		}
	}
}
issue43_assert( count( $core_interactive_specs ) >= 2, 'Found core non-active and active hover/active selectors in about.css.' );

$sagnis_hover_specs = array();
$sagnis_focus_specs = array();
foreach ( $admin_rules as $rule ) {
	if ( ! isset( $rule['declarations']['color'] ) ) {
		continue;
	}
	foreach ( $rule['selectors'] as $sel ) {
		if ( false === strpos( $sel, 'nav-tab' ) || false === strpos( $sel, 'sagnis-about' ) ) {
			continue;
		}
		if ( false !== strpos( $sel, ':hover' ) || false !== strpos( $sel, ':active' ) ) {
			$sagnis_hover_specs[ $sel ] = issue43_specificity( $sel );
		}
		if ( false !== strpos( $sel, ':focus' ) ) {
			$sagnis_focus_specs[ $sel ] = issue43_specificity( $sel );
		}
	}
}
issue43_assert( ! empty( $sagnis_hover_specs ) && ! empty( $sagnis_focus_specs ), 'Sagnis admin.css defines explicit hover/active and focus color rules.' );

foreach ( $sagnis_hover_specs as $sel => $spec ) {
	foreach ( $core_interactive_specs as $core_sel => $core_spec ) {
		if ( false === strpos( $core_sel, ':hover' ) && false === strpos( $core_sel, ':active' ) ) {
			continue;
		}
		issue43_assert(
			issue43_spec_cmp( $spec, $core_spec ) >= 0,
			"Specificity of Sagnis hover/active selector '{$sel}' (" . implode( ',', $spec ) . ") >= core '{$core_sel}' (" . implode( ',', $core_spec ) . ').'
		);
	}
}

// For every :focus state core's non-hover .nav-tab rule is (0,2,0); Sagnis focus rules must beat that too.
foreach ( $sagnis_focus_specs as $sel => $spec ) {
	issue43_assert(
		issue43_spec_cmp( $spec, array( 0, 3, 0 ) ) >= 0,
		"Specificity of Sagnis focus selector '{$sel}' (" . implode( ',', $spec ) . ') >= (0,3,0).'
	);
}

// 4. Full cascade simulation across about.css (loads first) then admin.css (loads later).
$sources = array(
	array( 'rules' => $about_rules ),
	array( 'rules' => $admin_rules ),
);

$state_matrix = array(
	'default'                => array( 'is_active' => false, 'states' => array() ),
	'hover'                  => array( 'is_active' => false, 'states' => array( 'hover' ) ),
	'active(mouse-down)'     => array( 'is_active' => false, 'states' => array( 'active' ) ),
	'focus'                  => array( 'is_active' => false, 'states' => array( 'focus' ) ),
	'focus-visible'          => array( 'is_active' => false, 'states' => array( 'focus-visible' ) ),
	'focus+hover'            => array( 'is_active' => false, 'states' => array( 'focus', 'hover' ) ),
	'focus+active'           => array( 'is_active' => false, 'states' => array( 'focus', 'active' ) ),
	'active-tab default'     => array( 'is_active' => true, 'states' => array() ),
	'active-tab hover'       => array( 'is_active' => true, 'states' => array( 'hover' ) ),
	'active-tab active'      => array( 'is_active' => true, 'states' => array( 'active' ) ),
	'active-tab focus'       => array( 'is_active' => true, 'states' => array( 'focus' ) ),
	'active-tab focus-visible' => array( 'is_active' => true, 'states' => array( 'focus-visible' ) ),
);

$ancestors_sagnis = array(
	array( 'about__header-navigation', 'nav-tab-wrapper', 'wp-clearfix' ),
	array( 'wrap', 'about__container', 'sagnis-about' ),
);

$printable = array();
foreach ( $state_matrix as $label => $case ) {
	$classes = array( 'nav-tab' );
	if ( $case['is_active'] ) {
		$classes[] = 'nav-tab-active';
	}
	$color_res = issue43_cascade( 'color', $sources, $classes, $case['states'], $ancestors_sagnis );
	$bg_res    = issue43_cascade( 'background-color', $sources, $classes, $case['states'], $ancestors_sagnis );
	issue43_assert( null !== $color_res && null !== $bg_res, "Resolved color and background for {$label}." );

	$fg = issue43_resolve_vars( $color_res['value'], $nav_current, $nav_background, $text_light );
	$bg = issue43_resolve_vars( $bg_res['value'], $nav_current, $nav_background, $text_light );
	if ( 'transparent' === $bg ) {
		$bg = $nav_background; // Parent .about__header-navigation has background: var(--nav-background).
	}
	$ratio = issue43_contrast( $fg, $bg );
	issue43_assert( $ratio >= 4.5, "WCAG AA >= 4.5:1 for Sagnis {$label}: {$fg} on {$bg} (got " . round( $ratio, 2 ) . ').' );
	issue43_assert( ! ( '#2F5D3A' === strtoupper( $fg ) && '#2F5D3A' === strtoupper( $bg ) ), "No green-on-green for {$label}." );

	$printable[] = sprintf( '%-22s fg=%s bg=%s ratio=%.2f:1 colorSel=%s', $label, $fg, $bg, $ratio, $color_res['selector'] );
}

foreach ( $printable as $line ) {
	fwrite( STDOUT, "  {$line}\n" );
}

// 5. Core (non-.sagnis-about) pages like credits.php / freedoms.php: hover uses #3858e9 accent with white text.
$core_ancestors = array(
	array( 'about__header-navigation', 'nav-tab-wrapper', 'wp-clearfix' ),
	array( 'wrap', 'about__container' ),
);
$core_sources   = array( array( 'rules' => $about_rules ) );
foreach ( array( array( false, array( 'hover' ) ), array( false, array( 'active' ) ), array( true, array( 'hover' ) ) ) as $pair ) {
	list( $is_act, $st ) = $pair;
	$classes = $is_act ? array( 'nav-tab', 'nav-tab-active' ) : array( 'nav-tab' );
	$fg_r = issue43_cascade( 'color', $core_sources, $classes, $st, $core_ancestors );
	$bg_r = issue43_cascade( 'background-color', $core_sources, $classes, $st, $core_ancestors );
	$fg   = issue43_resolve_vars( $fg_r['value'], '#3858e9', '#FFFFFF', $text_light );
	$bg   = issue43_resolve_vars( $bg_r['value'], '#3858e9', '#FFFFFF', $text_light );
	issue43_assert( issue43_contrast( $fg, $bg ) >= 4.5, 'Core non-.sagnis-about tab hover/active contrast passes AA: ' . round( issue43_contrast( $fg, $bg ), 2 ) );
}

// 6. Enqueue check: bootstrap enqueues admin.css directly (no admin.min.css committed or referenced).
$bootstrap = file_get_contents( ABSPATH . 'wp-admin/sagnis/admin-bootstrap.php' );
issue43_assert( false !== strpos( $bootstrap, "sagnis_admin_asset_url( 'admin.css' )" ), 'Sagnis admin stylesheet enqueued via sagnis/assets/admin.css.' );
issue43_assert( ! file_exists( ABSPATH . 'wp-admin/sagnis/assets/admin.min.css' ), 'No stale committed admin.min.css shadowing the fix.' );

echo 'Sagnis issue #43 About tab hover/focus tests passed (' . $GLOBALS['issue43_tests_run'] . " assertions).\n";
