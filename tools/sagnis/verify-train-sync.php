<?php
/**
 * Verify that a checkout contains a published Stable tag before opening a new
 * version train.
 *
 * Usage:
 *   php tools/sagnis/verify-train-sync.php --tag=v1.0.0
 *   php tools/sagnis/verify-train-sync.php --tag=v1.0.0 --notes=docs/releases/1.0.1.md
 */

declare( strict_types=1 );

/**
 * Run a git command and return trimmed stdout, or null on failure.
 *
 * @param array<int, string> $args Arguments after `git`.
 */
function sagnis_train_sync_git( array $args ): ?string {
	$command = 'git';
	foreach ( $args as $arg ) {
		$command .= ' ' . escapeshellarg( $arg );
	}
	$output = array();
	$status = 0;
	exec( $command . ' 2>/dev/null', $output, $status );
	return 0 === $status ? trim( implode( "\n", $output ) ) : null;
}

/**
 * Resolve a tag to its peeled commit SHA.
 */
function sagnis_train_sync_resolve_tag( string $tag ): ?string {
	if ( ! preg_match( '/^v(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)$/', $tag ) ) {
		return null;
	}
	$sha = sagnis_train_sync_git( array( 'rev-parse', '--verify', $tag . '^{commit}' ) );
	return $sha && preg_match( '/^[0-9a-f]{40}$/i', $sha ) ? strtolower( $sha ) : null;
}

/**
 * Return whether a commit is an ancestor of another commit.
 */
function sagnis_train_sync_is_ancestor( string $ancestor, string $descendant = 'HEAD' ): bool {
	$resolved = sagnis_train_sync_git( array( 'merge-base', '--is-ancestor', $ancestor, $descendant ) );
	return null !== $resolved;
}

/**
 * Return the number of commits on a remote ref that are not in HEAD.
 */
function sagnis_train_sync_unmerged_count( string $ref ): int {
	$count = sagnis_train_sync_git( array( 'rev-list', '--count', 'HEAD..' . $ref ) );
	return $count && ctype_digit( $count ) ? (int) $count : 0;
}

/**
 * Validate a new train notes path against the Stable tag's historical notes.
 */
function sagnis_train_sync_validate_notes( string $path, string $tag ): bool {
	if ( ! is_file( $path ) || 0 === filesize( $path ) ) {
		return false;
	}
	$base = substr( $tag, 1 );
	return $path !== 'docs/releases/' . $base . '.md';
}

if ( PHP_SAPI === 'cli' && realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	$options = getopt( '', array( 'tag:', 'notes:' ) );
	$tag     = is_string( $options['tag'] ?? null ) ? $options['tag'] : '';
	$notes   = is_string( $options['notes'] ?? null ) ? $options['notes'] : '';

	if ( '' === $tag ) {
		fwrite( STDERR, "Usage: php tools/sagnis/verify-train-sync.php --tag=vX.Y.Z [--notes=docs/releases/X.Y.Z.md]\n" );
		exit( 2 );
	}

	$sha = sagnis_train_sync_resolve_tag( $tag );
	if ( null === $sha ) {
		fwrite( STDERR, "Stable tag {$tag} could not be resolved. Run the post-release main sync workflow first.\n" );
		exit( 1 );
	}
	echo "Stable tag {$tag} resolves to {$sha}.\n";

	if ( ! sagnis_train_sync_is_ancestor( $sha ) ) {
		$alpha = sagnis_train_sync_unmerged_count( 'origin/alpha' );
		$beta  = sagnis_train_sync_unmerged_count( 'origin/beta' );
		fwrite( STDERR, "Tag {$tag} is not an ancestor of HEAD. Run post-release-main-sync.yml before allocating a new train.\n" );
		fwrite( STDERR, "Unmerged refs: alpha={$alpha}, beta={$beta}.\n" );
		exit( 1 );
	}

	echo "Tag {$tag} is already contained in HEAD.\n";
	echo 'Unmerged refs: alpha=' . sagnis_train_sync_unmerged_count( 'origin/alpha' ) . ', beta=' . sagnis_train_sync_unmerged_count( 'origin/beta' ) . ".\n";

	if ( '' !== $notes ) {
		if ( ! sagnis_train_sync_validate_notes( $notes, $tag ) ) {
			fwrite( STDERR, "New-train notes must be a non-empty path different from docs/releases/" . substr( $tag, 1 ) . ".md.\n" );
			exit( 1 );
		}
		echo "New-train notes {$notes} are present and do not overwrite {$tag} history.\n";
	}
}
