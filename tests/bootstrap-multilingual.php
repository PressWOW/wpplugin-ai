<?php
/**
 * Real-provider PHPUnit bootstrap for the multilingual behavior matrix.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/support/ai-client-stub.php';
require_once __DIR__ . '/support/curl-spy.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$wp_phpunit_dir = getenv( 'WP_TESTS_DIR' ) ?: getenv( 'WP_PHPUNIT_DIR' );
if ( ! $wp_phpunit_dir ) {
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}
if ( ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_env_config = $wp_phpunit_dir . '/wp-tests-config.php';
	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define( 'WP_TESTS_CONFIG_FILE_PATH', is_readable( $wp_env_config ) ? $wp_env_config : __DIR__ . '/wp-config.php' );
	}
}

require_once $wp_phpunit_dir . '/includes/functions.php';

if ( 'polylang' === getenv( 'PRESSWOW_MULTILINGUAL_PROVIDER' ) && ! defined( 'PLL_ADMIN' ) ) {
	define( 'PLL_ADMIN', true );
}

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		$provider = getenv( 'PRESSWOW_MULTILINGUAL_PROVIDER' );
		if ( 'polylang' === $provider ) {
			require WP_PLUGIN_DIR . '/polylang/polylang.php';
		} elseif ( 'presswow-multilanguage' === $provider ) {
			require WP_PLUGIN_DIR . '/presswow-multilanguage/presswow-multilanguage.php';
		} else {
			throw new RuntimeException( 'PRESSWOW_MULTILINGUAL_PROVIDER must select a real provider.' );
		}

		require dirname( __DIR__ ) . '/presswow-ai.php';
	}
);

tests_add_filter( 'init', array( Pwai_Test_AI_Prompt_Builder::class, 'register_provider' ), 1 );

require $wp_phpunit_dir . '/includes/bootstrap.php';

if ( 'presswow-multilanguage' === (string) getenv( 'PRESSWOW_MULTILINGUAL_PROVIDER' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$activation = activate_plugin( 'presswow-multilanguage/presswow-multilanguage.php' );
	if ( is_wp_error( $activation ) ) {
		throw new RuntimeException( $activation->get_error_message() );
	}
}
