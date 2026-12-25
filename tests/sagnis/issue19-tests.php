<?php
/**
 * Standalone tests for Sagnis's privacy-preserving avatar defaults (issue #19).
 *
 * Run with: php tests/sagnis/issue19-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['tests_run'] = 0;
$enabled_mode         = in_array( '--enabled', $argv, true );

if ( $enabled_mode ) {
	define( 'SAGNIS_ENABLE_GRAVATAR', true );
}

require ABSPATH . 'wp-includes/plugin.php';

function issue19_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}

function sagnis_asset_url( $filename ) {
	return 'https://example.test/wp-includes/sagnis/assets/' . rawurlencode( basename( $filename ) );
}

require ABSPATH . 'wp-includes/sagnis/avatar.php';

if ( $enabled_mode ) {
	issue19_assert( sagnis_gravatar_enabled(), 'Gravatar is enabled when the configuration constant is true.' );
	$enabled_defaults = apply_filters(
		'avatar_defaults',
		array(
			'mystery'          => 'Mystery Person',
			'gravatar_default' => 'Gravatar Logo',
		)
	);
	issue19_assert( 2 === count( $enabled_defaults ) && isset( $enabled_defaults['gravatar_default'] ), 'Gravatar choices remain available when explicitly enabled.' );
	issue19_assert( 'robohash' === apply_filters( 'pre_option_avatar_default', 'robohash' ), 'Avatar default option is not forced when Gravatar is enabled.' );
	$enabled_avatar_args = apply_filters(
		'get_avatar_data',
		array( 'default' => 'mystery', 'url' => 'https://secure.gravatar.com/avatar/hash' ),
		'alice@example.test'
	);
	issue19_assert( 'https://secure.gravatar.com/avatar/hash' === $enabled_avatar_args['url'], 'Gravatar URL resolution remains available when explicitly enabled.' );
	echo 'Sagnis issue #19 enabled-mode avatar tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
	exit( 0 );
}

issue19_assert( ! sagnis_gravatar_enabled(), 'Gravatar is disabled when the constant is undefined.' );
issue19_assert( 'mystery' === apply_filters( 'pre_option_avatar_default', 'robohash' ), 'Default avatar option is forced to Mystery Person.' );
issue19_assert( 'mystery' === apply_filters( 'default_option_avatar_default', 'identicon' ), 'Missing default avatar option resolves to Mystery Person.' );
issue19_assert( 'mystery' === apply_filters( 'pre_update_option_avatar_default', 'robohash', 'mystery', 'avatar_default' ), 'Avatar default updates remain Mystery Person.' );

$defaults = apply_filters(
	'avatar_defaults',
	array(
		'mystery'          => 'Mystery Person',
		'gravatar_default' => 'Gravatar Logo',
		'identicon'        => 'Identicon (Generated)',
	)
);
issue19_assert( array( 'mystery' => 'Mystery Person' ) === $defaults, 'Only Mystery Person remains in the default-avatar choices.' );

$avatar_args = apply_filters(
	'get_avatar_data',
	array(
		'default' => 'mystery',
		'size'    => 48,
	),
	'alice@example.test'
);
issue19_assert( 'https://example.test/wp-includes/sagnis/assets/avatar-mystery.svg' === $avatar_args['url'], 'Default avatar resolves to the local Sagnis asset.' );
issue19_assert( false === $avatar_args['found_avatar'], 'Local default is not presented as a discovered personal avatar.' );
issue19_assert( ! str_contains( $avatar_args['url'], 'alice' ) && ! str_contains( $avatar_args['url'], '@' ), 'Avatar URL contains no email data.' );

$remote_args = apply_filters(
	'get_avatar_data',
	array(
		'default' => 'https://avatars.example.test/alice.png',
	),
	'alice@example.test'
);
issue19_assert( ! isset( $remote_args['url'] ), 'Explicit remote avatar URLs remain available to callers.' );

add_filter(
	'get_avatar_data',
	static function ( $args ) {
		$args['url']          = 'https://plugin.example.test/avatar.png';
		$args['found_avatar'] = true;
		return $args;
	},
	20,
	1
);
$plugin_args = apply_filters(
	'get_avatar_data',
	array(
		'default' => 'mystery',
		'url'     => 'https://example.test/wp-includes/sagnis/assets/avatar-mystery.svg',
	),
	'alice@example.test'
);
issue19_assert( 'https://plugin.example.test/avatar.png' === $plugin_args['url'], 'Later plugin avatar overrides remain functional.' );

exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --enabled', $child_output, $child_status );
issue19_assert( 0 === $child_status && str_contains( implode( "\n", $child_output ), 'enabled-mode avatar tests passed' ), 'Gravatar opt-in child process passes its regression checks.' );

echo 'Sagnis issue #19 avatar tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
