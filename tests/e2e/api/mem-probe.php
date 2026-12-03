<?php
/**
 * Diagnosis for #2897 (throwaway ci branch, never merged): print memory at each plugin load and bootstrap hook under WP-CLI.
 */
if ( ! defined( 'WP_CLI' ) ) {
	return;
}
$wcpos_probe = static function ( $label ) {
	fwrite( STDERR, sprintf( "MEMPROBE %-40s now %6.1fM peak %6.1fM\n", $label, memory_get_usage() / 1048576, memory_get_peak_usage() / 1048576 ) );
};
$wcpos_probe( 'mu-plugin start' );
add_action(
	'plugin_loaded',
	static function ( $file ) use ( $wcpos_probe ) {
		$wcpos_probe( 'loaded ' . basename( dirname( $file ) ) );
	}
);
foreach ( array( 'plugins_loaded', 'after_setup_theme', 'init', 'wp_loaded', 'rest_api_init' ) as $hook ) {
	add_action(
		$hook,
		static function () use ( $wcpos_probe, $hook ) {
			$wcpos_probe( $hook . ' (first)' );
		},
		PHP_INT_MIN
	);
	add_action(
		$hook,
		static function () use ( $wcpos_probe, $hook ) {
			$wcpos_probe( $hook . ' (last)' );
		},
		PHP_INT_MAX
	);
}
