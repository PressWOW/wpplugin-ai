<?php
/**
 * Scenario-specific WordPress and multilingual function stubs.
 */

declare( strict_types=1 );

if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( array $input_list, string $field ): array {
		return array_values( array_map( static fn( array $item ): mixed => $item[ $field ] ?? null, $input_list ) );
	}
}

if ( ! function_exists( 'get_post_type' ) ) {
	function get_post_type( int $post_id ): string {
		return $GLOBALS['pwai_test_post_types'][ $post_id ] ?? '';
	}
}

if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
	function wp_get_post_parent_id( int $post_id ): int {
		return $GLOBALS['pwai_test_parents'][ $post_id ] ?? 0;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default_value = false ): mixed {
		return array_key_exists( $name, $GLOBALS['pwai_test_options'] ?? array() ) ? $GLOBALS['pwai_test_options'][ $name ] : $default_value;
	}
}

if ( ! function_exists( 'get_options' ) ) {
	function get_options( array $names ): array {
		return array_intersect_key( $GLOBALS['pwai_test_options'] ?? array(), array_flip( $names ) );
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

if ( in_array( $pwai_test_scenario, array( 'precedence', 'storage' ), true ) ) {
	function pwmlang_get_languages( bool $active_only = true ): array {
		unset( $active_only );
		if ( 'storage' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ) {
			return array(
				'en' => array(
					'code'   => 'en',
					'name'   => 'English',
					'active' => true,
				),
				'de' => array(
					'code'   => 'de',
					'name'   => 'Deutsch',
					'active' => true,
				),
			);
		}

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
		return 'precedence' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) && 42 === $post_id ? 'de' : '';
	}
}

if ( in_array( $pwai_test_scenario, array( 'precedence', 'polylang' ), true ) ) {
	function pll_languages_list( array $args = array() ): array {
		if ( 'precedence' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ) {
			return array( 'fr' );
		}

		$values = array(
			'slug'     => array( 'en', 'de' ),
			'name'     => array( 'English', 'Deutsch' ),
			'flag_url' => array( 'https://example.test/en.png', 'https://example.test/de.png' ),
		);

		return $values[ $args['fields'] ?? 'slug' ] ?? array();
	}

	function pll_current_language( string $field = 'slug' ): string {
		unset( $field );

		return 'precedence' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ? 'fr' : 'de';
	}

	function pll_default_language( string $field = 'slug' ): string {
		unset( $field );

		return 'precedence' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ? 'fr' : 'en';
	}

	function pll_get_post_language( int $post_id, string $field = 'slug' ): string {
		unset( $field );
		if ( 'precedence' === getenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO' ) ) {
			return 'fr';
		}

		return $GLOBALS['pwai_test_polylang_languages'][ $post_id ] ?? '';
	}
}
