<?php
/**
 * PHPUnit bootstrap with the real PressWOW Multi-Language plugin loaded.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once __DIR__ . '/support/ai-client-stub.php';
require_once __DIR__ . '/support/curl-spy.php';

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

$wp_phpunit_dir = getenv( 'WP_TESTS_DIR' ) ?: getenv( 'WP_PHPUNIT_DIR' ) ?: '';

if ( '' === $wp_phpunit_dir || ! is_readable( $wp_phpunit_dir . '/includes/functions.php' ) ) {
	$wp_env_config = '' !== $wp_phpunit_dir ? $wp_phpunit_dir . '/wp-tests-config.php' : '';
	if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
		define(
			'WP_TESTS_CONFIG_FILE_PATH',
			'' !== $wp_env_config && is_readable( $wp_env_config ) ? $wp_env_config : __DIR__ . '/wp-config.php'
		);
	}

	if ( ! getenv( 'WP_CORE_DIR' ) ) {
		putenv( 'WP_CORE_DIR=' . dirname( __DIR__, 4 ) );
	}

	if ( ! getenv( 'WP_TESTS_DB_HOST' ) ) {
		putenv( 'WP_TESTS_DB_HOST=mysql' );
	}

	$wp_phpunit_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';
}

require_once $wp_phpunit_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require WP_PLUGIN_DIR . '/presswow-multilanguage/presswow-multilanguage.php';
		require dirname( __DIR__ ) . '/presswow-ai.php';
	}
);

tests_add_filter( 'init', array( Pwai_Test_AI_Prompt_Builder::class, 'register_provider' ), 1 );

tests_add_filter(
	'wp_loaded',
	static function (): void {
		static $activated = false;
		if ( $activated ) {
			return;
		}
		$activated = true;

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$activation = activate_plugin( 'presswow-multilanguage/presswow-multilanguage.php' );
		if ( is_wp_error( $activation ) ) {
			throw new RuntimeException( $activation->get_error_message() );
		}
	}
);

require $wp_phpunit_dir . '/includes/bootstrap.php';
