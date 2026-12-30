<?php
/**
 * Pre-release validation and post-release finalization for channel changelogs.
 *
 * Usage:
 *   php tools/release/finalize-changelog.php --check-prep --file=docs/changelogs/alpha.md
 *   php tools/release/finalize-changelog.php --file=docs/changelogs/alpha.md \
 *       --artifact-version=1.0.0-build.20261230104441 --date=2026-12-30
 *
 * Pure markdown helpers are loaded by tests via SAGNIS_CHANGELOG_LIB_ONLY.
 */

/**
 * Split a changelog into preamble and level-2 sections.
 *
 * @param string $markdown Raw markdown.
 * @return array{preamble:string,sections:array<int,array{heading:string,body:string}>}
 */
function sagnis_changelog_split( string $markdown ) {
	$normalized = str_replace( array( "\r\n", "\r" ), "\n", $markdown );
	$lines      = explode( "\n", $normalized );
	$preamble   = array();
	$sections   = array();
	$current    = null;

	foreach ( $lines as $line ) {
		if ( 0 === strpos( $line, '## ' ) ) {
			if ( null !== $current ) {
				$sections[] = $current;
			}
			$current = array( 'heading' => rtrim( $line ), 'lines' => array() );
		} elseif ( null === $current ) {
			$preamble[] = $line;
		} else {
			$current['lines'][] = $line;
		}
	}
	if ( null !== $current ) {
		$sections[] = $current;
	}

	foreach ( $sections as &$sec ) {
		$sec['body'] = implode( "\n", $sec['lines'] );
		unset( $sec['lines'] );
	}
	unset( $sec );

	return array(
		'preamble' => implode( "\n", $preamble ),
		'sections' => $sections,
	);
}

/**
 * Render sections back into a single markdown string.
 */
function sagnis_changelog_join( string $preamble, array $sections ) {
	$chunks = array();
	if ( '' !== $preamble ) {
		$chunks[] = $preamble;
	}
	foreach ( $sections as $sec ) {
		$chunks[] = $sec['heading'] . "\n" . $sec['body'];
	}
	return implode( "\n", $chunks );
}

/**
 * Whether a level-2 heading is the Unreleased node (case-insensitive).
 */
function sagnis_changelog_is_unreleased( string $heading ) {
	return 0 === strcasecmp( trim( substr( trim( $heading ), 3 ) ), 'unreleased' );
}

/**
 * Whether a heading is already in exact published format:
 * `## X.Y.Z — YYYY-MM-DD` or `## X.Y.Z-build.<14-digit UTC> — YYYY-MM-DD`.
 */
function sagnis_changelog_is_published_heading( string $heading ) {
	return 1 === preg_match(
		'/^## \d+\.\d+\.\d+(?:-build\.\d{14})? — \d{4}-\d{2}-\d{2}$/',
		trim( $heading )
	);
}

/**
 * Find unfinalized (non-Unreleased, non-exact-published) section indices.
 *
 * @return int[] Section indices.
 */
function sagnis_changelog_candidate_indices( array $sections ) {
	$indices = array();
	foreach ( $sections as $idx => $sec ) {
		if ( sagnis_changelog_is_unreleased( $sec['heading'] ) ) {
			continue;
		}
		if ( sagnis_changelog_is_published_heading( $sec['heading'] ) ) {
			continue;
		}
		$indices[] = $idx;
	}
	return $indices;
}

/**
 * Choose the single section index to finalize, preferring explicit placeholders.
 *
 * @throws RuntimeException When no candidate or ambiguous candidates exist.
 */
function sagnis_changelog_select_target( array $sections, $artifact_version ) {
	$candidates = sagnis_changelog_candidate_indices( $sections );
	if ( 0 === count( $candidates ) ) {
		throw new RuntimeException(
			"No unfinalized changelog section found to record {$artifact_version}. Add a build section (or move Unreleased entries into one) in the release-prep PR."
		);
	}
	if ( 1 === count( $candidates ) ) {
		return $candidates[0];
	}

	$placeholder_candidates = array();
	foreach ( $candidates as $idx ) {
		if ( preg_match( '/assigned at release time|build id (?:tbd|pending)|<UTC>/i', $sections[ $idx ]['heading'] ) ) {
			$placeholder_candidates[] = $idx;
		}
	}
	if ( 1 === count( $placeholder_candidates ) ) {
		return $placeholder_candidates[0];
	}

	$headings = array();
	foreach ( $candidates as $idx ) {
		$headings[] = $sections[ $idx ]['heading'];
	}
	throw new RuntimeException(
		"Ambiguous unfinalized changelog sections (expected exactly one):\n- " . implode( "\n- ", $headings )
	);
}

/**
 * Validate release-prep readiness of a channel changelog.
 *
 * @throws RuntimeException On validation failure.
 */
function sagnis_changelog_check_prep( string $markdown, $artifact_label = 'the next build' ) {
	$parts    = sagnis_changelog_split( $markdown );
	$sections = $parts['sections'];
	if ( 0 === count( $sections ) ) {
		throw new RuntimeException( 'Channel changelog has no level-2 (##) sections.' );
	}

	foreach ( $sections as $sec ) {
		if ( sagnis_changelog_is_unreleased( $sec['heading'] ) ) {
			if ( preg_match( '/^[ \t]*-[ \t]+\S/m', $sec['body'] ) ) {
				throw new RuntimeException(
					'Channel changelog Unreleased section still has bullet entries. Move them into a build section in the release-prep PR before releasing.'
				);
			}
		}
	}

	sagnis_changelog_select_target( $sections, $artifact_label );
}

/**
 * Finalize the target section heading to the exact published build heading.
 *
 * @return array{changed:bool,markdown:string,heading:string}
 * @throws RuntimeException When target selection fails or inputs are invalid.
 */
function sagnis_changelog_finalize( string $markdown, $artifact_version, $date ) {
	if ( ! is_string( $artifact_version ) || ! preg_match( '/^\d+\.\d+\.\d+(?:-build\.\d{14})?$/', $artifact_version ) ) {
		throw new RuntimeException( "Invalid artifact version '{$artifact_version}'." );
	}
	if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
		throw new RuntimeException( "Invalid release date '{$date}' (expected YYYY-MM-DD)." );
	}
	$dt = DateTime::createFromFormat( 'Y-m-d', $date );
	if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date ) {
		throw new RuntimeException( "Invalid calendar release date '{$date}'." );
	}

	$parts           = sagnis_changelog_split( $markdown );
	$sections        = $parts['sections'];
	$target_heading  = "## {$artifact_version} — {$date}";
	$artifact_prefix = "## {$artifact_version} — ";

	foreach ( $sections as $sec ) {
		if ( 0 === strpos( $sec['heading'], $artifact_prefix ) ) {
			return array(
				'changed'  => false,
				'markdown' => $markdown,
				'heading'  => $sec['heading'],
			);
		}
	}

	$target_idx = sagnis_changelog_select_target( $sections, $artifact_version );
	$sections[ $target_idx ]['heading'] = $target_heading;

	return array(
		'changed'  => true,
		'markdown' => sagnis_changelog_join( $parts['preamble'], $sections ),
		'heading'  => $target_heading,
	);
}

if ( ! defined( 'SAGNIS_CHANGELOG_LIB_ONLY' ) ) {
	$opts = array();
	foreach ( array_slice( $argv, 1 ) as $arg ) {
		if ( '--check-prep' === $arg ) {
			$opts['check-prep'] = true;
			continue;
		}
		if ( 0 === strpos( $arg, '--' ) && false !== strpos( $arg, '=' ) ) {
			list( $k, $v ) = explode( '=', substr( $arg, 2 ), 2 );
			$opts[ $k ]     = $v;
		}
	}

	$file = $opts['file'] ?? '';
	if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
		fwrite( STDERR, "FAIL: --file must point to a readable changelog file (got '{$file}').\n" );
		exit( 1 );
	}
	$contents = file_get_contents( $file );
	if ( false === $contents || '' === trim( $contents ) ) {
		fwrite( STDERR, "FAIL: changelog file {$file} is empty.\n" );
		exit( 1 );
	}

	try {
		if ( ! empty( $opts['check-prep'] ) ) {
			sagnis_changelog_check_prep( $contents );
			fwrite( STDOUT, "Channel changelog pre-release checks passed: {$file}\n" );
			exit( 0 );
		}

		$artifact_version = $opts['artifact-version'] ?? '';
		$date             = $opts['date'] ?? '';
		$result           = sagnis_changelog_finalize( $contents, $artifact_version, $date );
		if ( $result['changed'] ) {
			if ( false === file_put_contents( $file, $result['markdown'], LOCK_EX ) ) {
				throw new RuntimeException( "Failed to write {$file}." );
			}
			fwrite( STDOUT, "Finalized changelog heading: {$result['heading']}\n" );
		} else {
			fwrite( STDOUT, "Changelog already finalized for {$artifact_version} ({$result['heading']}); no change.\n" );
		}
		exit( 0 );
	} catch ( RuntimeException $e ) {
		fwrite( STDERR, 'FAIL: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
