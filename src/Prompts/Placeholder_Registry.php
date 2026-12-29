<?php
/**
 * Placeholder callback registry.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Registers and resolves dynamic prompt placeholders lazily.
 */
final class Placeholder_Registry {

	public const FILTER = 'pwai_register_placeholders';

	/**
	 * @param string[] $requested_placeholders Placeholder keys extracted from the composed template.
	 * @param array{
	 *     post_id: int,
	 *     language: string,
	 *     caller_context: array<string, mixed>,
	 *     resolved_context: array<string, mixed>,
	 *     requested_placeholders: string[],
	 * } $request Placeholder request context.
	 * @return array<string, mixed>|WP_Error
	 */
	public function resolve_requested( array $requested_placeholders, array $request ): array|WP_Error {
		/**
		 * Filter the dynamic placeholder callback registry.
		 *
		 * @param mixed $placeholders Registered placeholder callbacks keyed by snake_case name.
		 */
		$callbacks = apply_filters( self::FILTER, array() );
		if ( ! is_array( $callbacks ) ) {
			return new WP_Error( 'pwai_invalid_placeholder_registry', 'The placeholder registry must be an array of callbacks.' );
		}

		$validated = array();
		foreach ( $callbacks as $key => $callback ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]*$/', $key ) ) {
				return new WP_Error(
					'pwai_invalid_placeholder_key',
					sprintf( 'Placeholder key "%s" is not valid. Use snake_case names like "title_separator".', (string) $key )
				);
			}
			if ( ! is_callable( $callback ) ) {
				return new WP_Error( 'pwai_invalid_placeholder_callback', sprintf( 'Placeholder "%s" must register a callable callback.', $key ) );
			}
			$validated[ $key ] = $callback;
		}

		$resolved         = array();
		$resolved_context = $request['resolved_context'];

		foreach ( $requested_placeholders as $key ) {
			if ( array_key_exists( $key, $request['resolved_context'] ) || ! array_key_exists( $key, $validated ) ) {
				continue;
			}

			$value = $validated[ $key ](
				array(
					'key'                    => $key,
					'post_id'                => $request['post_id'],
					'language'               => $request['language'],
					'caller_context'         => $request['caller_context'],
					'resolved_context'       => $resolved_context,
					'requested_placeholders' => $request['requested_placeholders'],
				)
			);

			if ( is_wp_error( $value ) ) {
				return $value;
			}

			$resolved[ $key ]         = $value;
			$resolved_context[ $key ] = $value;
		}

		return $resolved;
	}
}
