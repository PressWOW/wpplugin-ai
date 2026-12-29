<?php
/**
 * Plugin uninstall cleanup across single-site and Multisite installations.
 *
 * @package PressWOW\AI
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$pwai_cleanup_site = static function (): void {
	global $wpdb;

	delete_option( 'pwai_settings' );
	delete_option( 'pwai_url_content' );

	$prefixes = array(
		'pwai_url_content_',
		'options_audience_',
		'options_identity_',
		'options_brand_voice_',
		'options_key_terms_',
		'options_offerings_',
		'options_anti_voice_',
		'options_example_urls_',
		'_transient_pwai_',
		'_transient_timeout_pwai_',
	);
	$likes    = array_map( static fn( string $prefix ): string => $wpdb->esc_like( $prefix ) . '%', $prefixes );
	$where    = implode( ' OR ', array_fill( 0, count( $likes ), 'option_name LIKE %s' ) );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One-time uninstall cleanup; $where contains only static `option_name LIKE %s` clauses matching $likes.
	$option_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE {$where}", ...$likes ) );

	foreach ( is_array( $option_names ) ? $option_names : array() as $option_name ) {
		if ( is_string( $option_name ) && '' !== $option_name ) {
			delete_option( $option_name );
		}
	}
};

if ( is_multisite() ) {
	$pwai_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( is_array( $pwai_site_ids ) ? $pwai_site_ids : array() as $pwai_site_id ) {
		if ( is_numeric( $pwai_site_id ) ) {
			switch_to_blog( (int) $pwai_site_id );
			try {
				$pwai_cleanup_site();
			} finally {
				restore_current_blog();
			}
		}
	}
} else {
	$pwai_cleanup_site();
}
