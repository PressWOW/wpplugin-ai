<?php
/**
 * Plugin uninstall cleanup.
 *
 * Removes plugin-owned options across single-site and Multisite installations
 * when deleted through WordPress.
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
	delete_option( 'pwai_legacy_migrated' );
	delete_option( 'pwai_needs_acf_sync' );
	delete_option( 'pwai_url_content' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time uninstall cleanup of dynamic plugin options.
	$pwai_option_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options}
			WHERE option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s
				OR option_name LIKE %s",
			$wpdb->esc_like( 'pwai_url_content_' ) . '%',
			$wpdb->esc_like( 'options_audience_' ) . '%',
			$wpdb->esc_like( 'options_identity_' ) . '%',
			$wpdb->esc_like( 'options_brand_voice_' ) . '%',
			$wpdb->esc_like( 'options_key_terms_' ) . '%',
			$wpdb->esc_like( 'options_offerings_' ) . '%',
			$wpdb->esc_like( 'options_anti_voice_' ) . '%',
			$wpdb->esc_like( 'options_example_urls_' ) . '%',
			$wpdb->esc_like( '_transient_pwai_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_pwai_' ) . '%'
		)
	);

	foreach ( is_array( $pwai_option_names ) ? $pwai_option_names : array() as $pwai_option_name ) {
		if ( is_string( $pwai_option_name ) && '' !== $pwai_option_name ) {
			delete_option( $pwai_option_name );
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
