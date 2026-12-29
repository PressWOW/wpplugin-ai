<?php
/**
 * Scenario-specific WordPress and PressWOW Multi-Language stubs for pure unit tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( array $input_list, string $field ): array {
		return array_values( array_map( static fn( array $item ): mixed => $item[ $field ] ?? null, $input_list ) );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default_value = false ): mixed {
		return array_key_exists( $name, $GLOBALS['pwai_test_options'] ?? array() ) ? $GLOBALS['pwai_test_options'][ $name ] : $default_value;
	}
}

if ( ! function_exists( 'wp_prime_option_caches' ) ) {
	function wp_prime_option_caches( array $options ): void {
		unset( $options );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		unset( $autoload );
		$GLOBALS['pwai_test_options'][ $name ] = $value;

		return true;
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( mixed $value ): string {
		return trim( (string) $value );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $value ): string {
		return filter_var( $value, FILTER_VALIDATE_URL ) ? $value : '';
	}
}

$pwai_test_scenario = getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' );

if ( in_array( $pwai_test_scenario, array( 'active', 'storage' ), true ) ) {
	function pwmlang_get_languages( bool $active_only = true ): array {
		unset( $active_only );

		return array(
			'en' => array(
				'code'     => 'en',
				'name'     => 'English',
				'flag_url' => 'https://example.test/en.svg',
				'active'   => true,
			),
			'de' => array(
				'code'        => 'de',
				'native_name' => 'Deutsch',
				'flag_url'    => 'https://example.test/de.svg',
				'active'      => true,
			),
		);
	}

	function pwmlang_get_current_language(): string {
		return 'storage' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ? '' : 'de';
	}

	function pwmlang_get_default_language(): string {
		return 'en';
	}

	function pwmlang_get_post_language( int $post_id ): string {
		return 'active' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) && 42 === $post_id ? 'de' : '';
	}
}
