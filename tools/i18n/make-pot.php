<?php
/**
 * Deterministic .pot catalog generator for Sagnis text domains (#75).
 *
 * Generates two domain-specific templates from Sagnis source files:
 * - languages/sagnis.pot       — 'sagnis' domain (outside / visitor-facing strings)
 * - languages/sagnis-admin.pot — 'sagnis-admin' domain (admin panel / installer strings)
 *
 * Sources per domain:
 *  1. Literal i18n calls with that text domain in Sagnis PHP modules (token_get_all).
 *  2. Canonical Sagnis gettext override strings from sagnis_catalog_override_strings($domain).
 *
 * Usage:
 *   php tools/i18n/make-pot.php              Write .pot files into languages/
 *   php tools/i18n/make-pot.php --check      Verify committed .pot files are up to date (exit 1 if stale)
 *   php tools/i18n/make-pot.php --dir=/tmp/x Write .pot files into custom directory
 *
 * No network calls, no npm dependencies, deterministic output (fixed POT-Creation-Date).
 */

$root = dirname( __DIR__, 2 );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/src/' );
}
require_once ABSPATH . 'wp-includes/sagnis/i18n.php';

$opts       = getopt( '', array( 'check', 'dir::' ) );
$check_mode = isset( $opts['check'] );
$out_dir    = isset( $opts['dir'] ) && is_string( $opts['dir'] ) && '' !== $opts['dir'] ? rtrim( $opts['dir'], '/\\' ) : $root . '/languages';

/**
 * Decodes a single-quoted PHP literal token text without eval.
 *
 * @param string $lit Token text including quotes.
 * @return string
 */
function sagnis_pot_decode_literal( $lit ) {
	$q = $lit[0];
	$inner = substr( $lit, 1, -1 );
	if ( "'" === $q ) {
		return str_replace( array( '\\\\', "\\'" ), array( "\\", "'" ), $inner );
	}
	// Double-quoted literal without interpolation (callers verify tokens first).
	return stripcslashes( $inner );
}

/**
 * Escapes a string for a double-quoted .pot entry line.
 *
 * @param string $s String value.
 * @return string
 */
function sagnis_pot_escape( $s ) {
	$s = str_replace( array( '\\', '"', "\n", "\t" ), array( '\\\\', '\\"', '\\n', '\\t' ), $s );
	return '"' . $s . '"';
}

/**
 * Scans PHP source for literal i18n calls with 'sagnis' or 'sagnis-admin' domain.
 *
 * Supported functions: __, esc_html__, esc_attr__, _e, esc_html_e, esc_attr_e (domain arg 2),
 * and _x, esc_html_x, esc_attr_x (context arg 2, domain arg 3).
 *
 * @param string $file PHP file path.
 * @return array Map of domain => array of array{msgid:string,context:string,ref:string,comment:string}.
 */
function sagnis_pot_scan_file( $file ) {
	$func_two  = array( '__', 'esc_html__', 'esc_attr__', '_e', 'esc_html_e', 'esc_attr_e' );
	$func_ctx  = array( '_x', 'esc_html_x', 'esc_attr_x' );
	$raw_tokens = token_get_all( file_get_contents( $file ) );

	// Filter to significant tokens plus comments kept separately for translator comments.
	$tokens = array();
	foreach ( $raw_tokens as $t ) {
		if ( is_array( $t ) && in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$tokens[] = $t;
	}

	$core_domains = array_keys( sagnis_i18n_core_registry() );
	$out   = array_fill_keys( $core_domains, array() );
	$n     = count( $tokens );
	$rel   = $file;
	$repoRoot = dirname( __DIR__, 2 );
	if ( 0 === strpos( $rel, $repoRoot . '/' ) ) {
		$rel = substr( $rel, strlen( $repoRoot ) + 1 );
	}

	for ( $i = 0; $i < $n; $i++ ) {
		$t = $tokens[ $i ];
		if ( ! is_array( $t ) || T_STRING !== $t[0] ) {
			continue;
		}
		$name = strtolower( $t[1] );
		if ( ! in_array( $name, array_merge( $func_two, $func_ctx ), true ) ) {
			continue;
		}
		// Must be plain function call (not method ->__ or static ::__ or function declaration).
		if ( $i > 0 ) {
			$prev = $tokens[ $i - 1 ];
			if ( ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NAMESPACE, T_CONST ), true ) ) || ( ! is_array( $prev ) && '\\' === $prev ) ) {
				continue;
			}
		}
		if ( $i + 1 >= $n || $tokens[ $i + 1 ] !== '(' ) {
			continue;
		}

		// Extract top-level arguments.
		$args = array();
		$depth = 0;
		$cur = array();
		for ( $j = $i + 2; $j < $n; $j++ ) {
			$tk = $tokens[ $j ];
			if ( $tk === '(' || $tk === '[' ) {
				$depth++;
			} elseif ( $tk === ')' ) {
				if ( $depth === 0 ) {
					if ( ! empty( $cur ) ) {
						$args[] = $cur;
					}
					break;
				}
				$depth--;
			} elseif ( $tk === ']' ) {
				$depth--;
			}
			if ( $tk === ',' && $depth === 0 ) {
				$args[] = $cur;
				$cur = array();
			} else {
				$cur[] = $tk;
			}
		}

		$msgid_idx  = 0;
		$dom_idx    = 1;
		$ctx_idx    = null;
		if ( in_array( $name, $func_ctx, true ) ) {
			$ctx_idx = 1;
			$dom_idx = 2;
		}
		if ( count( $args ) <= $dom_idx ) {
			continue;
		}

		$decode_str = static function ( $arg_tokens ) {
			$code = '';
			foreach ( $arg_tokens as $tk ) {
				if ( is_array( $tk ) && T_CONSTANT_ENCAPSED_STRING === $tk[0] ) {
					$code .= $tk[1];
				} elseif ( ! is_array( $tk ) && '.' === $tk ) {
					$code .= '.';
				} else {
					return null; // Non-literal (variable/function/constant) — skip literal extractor.
				}
			}
			// Pure concatenated string literals only; evaluate safely via PHP literal syntax.
			$val = eval( 'return ' . $code . ';' );
			return is_string( $val ) ? $val : null;
		};

		$msgid = $decode_str( $args[ $msgid_idx ] );
		$dom   = $decode_str( $args[ $dom_idx ] );
		$ctx   = null !== $ctx_idx ? $decode_str( $args[ $ctx_idx ] ) : '';
		if ( ! is_string( $msgid ) || '' === $msgid || ! is_string( $dom ) || ! in_array( $dom, $core_domains, true ) || null === $ctx ) {
			continue;
		}

		// Look back up to 4 raw tokens before function for /* translators: ... */ comment (from raw_tokens scan).
		// Simpler: search raw file lines above token line number.
		$line = is_array( $t ) ? $t[2] : 0;
		$file_lines = explode( "\n", file_get_contents( $file ) );
		$comment = '';
		for ( $li = max( 0, $line - 4 ); $li < $line - 1; $li++ ) {
			if ( isset( $file_lines[ $li ] ) && preg_match( '/translators:\s*(.+?)\s*\*\//s', $file_lines[ $li ], $cm ) ) {
				$comment = trim( $cm[1] );
			}
		}

		$key = (string) $ctx . "\4" . $msgid;
		if ( ! isset( $out[ $dom ][ $key ] ) ) {
			$out[ $dom ][ $key ] = array( 'msgid' => $msgid, 'context' => (string) $ctx, 'refs' => array(), 'comment' => $comment );
		}
		$ref = $rel . ':' . $line;
		if ( ! in_array( $ref, $out[ $dom ][ $key ]['refs'], true ) ) {
			$out[ $dom ][ $key ]['refs'][] = $ref;
		}
	}

	return $out;
}

/**
 * Renders a single .pot file content deterministically for one domain.
 *
 * @param string $domain Text domain.
 * @param array  $entries Merged entries map.
 * @return string
 */
function sagnis_pot_render( $domain, $entries ) {
	ksort( $entries, SORT_STRING );

	$header_lines = array(
		'Project-Id-Version: Sagnis',
		'Report-Msgid-Bugs-To: https://github.com/sagnis/sagnis-dev/issues',
		'POT-Creation-Date: 2026-01-01 00:00+0000',
		'Language-Team: Sagnis Contributors',
		'Language: en_US',
		'MIME-Version: 1.0',
		'Content-Type: text/plain; charset=UTF-8',
		'Content-Transfer-Encoding: 8bit',
		'Plural-Forms: nplurals=2; plural=(n != 1);',
		'X-Domain: ' . $domain,
		'X-License: GPL-2.0-or-later',
	);

	$header = "msgid \"\"\nmsgstr \"\"\n";
	foreach ( $header_lines as $hl ) {
		$header .= sagnis_pot_escape( $hl . "\n" ) . "\n";
	}
	$out = "# Sagnis text-domain template for '{$domain}' — GPL-2.0-or-later (see LICENSE).\n"
		. "# Copyright (C) Sagnis Contributors and WordPress contributors.\n"
		. "# Do not edit by hand; regenerate with: php tools/i18n/make-pot.php\n"
		. $header . "\n";

	foreach ( $entries as $entry ) {
		if ( '' !== $entry['comment'] ) {
			$out .= '#. translators: ' . str_replace( array( "\r", "\n" ), ' ', $entry['comment'] ) . "\n";
		}
		if ( ! empty( $entry['refs'] ) ) {
			sort( $entry['refs'], SORT_STRING );
			$out .= '#: ' . implode( ' ', $entry['refs'] ) . "\n";
		}
		if ( '' !== $entry['context'] ) {
			$out .= 'msgctxt ' . sagnis_pot_escape( $entry['context'] ) . "\n";
		}
		$out .= 'msgid ' . sagnis_pot_escape( $entry['msgid'] ) . "\n";
		$out .= "msgstr \"\"\n\n";
	}

	return rtrim( $out, "\n" ) . "\n";
}

// Always use unfiltered built-in core registry so runtime plugin/test filters never change .pot outputs.
$domains  = array_keys( sagnis_i18n_core_registry() );
$collected = array( 'sagnis' => array(), 'sagnis-admin' => array() );

$dirs = array( $root . '/src/wp-includes/sagnis', $root . '/src/wp-admin/sagnis' );
foreach ( $dirs as $dir ) {
	foreach ( glob( $dir . '/*.php' ) ?: array() as $file ) {
		$scanned = sagnis_pot_scan_file( $file );
		foreach ( $domains as $dom ) {
			foreach ( $scanned[ $dom ] as $key => $entry ) {
				if ( ! isset( $collected[ $dom ][ $key ] ) ) {
					$collected[ $dom ][ $key ] = $entry;
				} else {
					foreach ( $entry['refs'] as $r ) {
						if ( ! in_array( $r, $collected[ $dom ][ $key ]['refs'], true ) ) {
							$collected[ $dom ][ $key ]['refs'][] = $r;
						}
					}
				}
			}
		}
	}
}

// Merge canonical override strings for each domain.
foreach ( $domains as $dom ) {
	foreach ( sagnis_catalog_override_strings( $dom ) as $msgid ) {
		$key = "\4" . $msgid;
		if ( ! isset( $collected[ $dom ][ $key ] ) ) {
			$collected[ $dom ][ $key ] = array( 'msgid' => $msgid, 'context' => '', 'refs' => array( 'sagnis-catalog-override' ), 'comment' => '' );
		}
	}
}

if ( ! is_dir( $out_dir ) ) {
	mkdir( $out_dir, 0777, true );
}

$status = 0;
foreach ( $domains as $dom ) {
	$target = $out_dir . '/' . $dom . '.pot';
	$content = sagnis_pot_render( $dom, $collected[ $dom ] );
	$count = count( $collected[ $dom ] );
	if ( $check_mode ) {
		$existing = is_file( $target ) ? file_get_contents( $target ) : null;
		if ( $existing !== $content ) {
			fwrite( STDERR, "POT stale or missing: {$target} (run php tools/i18n/make-pot.php)\n" );
			$status = 1;
		} else {
			echo "{$dom}.pot fresh ({$count} strings).\n";
		}
	} else {
		file_put_contents( $target, $content );
		echo "Wrote {$target} ({$count} strings).\n";
	}
}

if ( $check_mode ) {
	// Also fail on orphaned sagnis*.pot files for domains no longer in the core registry.
	foreach ( glob( $out_dir . '/sagnis*.pot' ) ?: array() as $pot_file ) {
		$base = basename( $pot_file, '.pot' );
		if ( sagnis_i18n_is_valid_domain_slug( $base ) && ! in_array( $base, $domains, true ) ) {
			fwrite( STDERR, "Orphaned POT for unregistered domain: {$pot_file}\n" );
			$status = 1;
		}
	}
}

exit( $status );
