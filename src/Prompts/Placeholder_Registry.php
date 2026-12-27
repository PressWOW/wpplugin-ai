<?php
/**
 * Placeholder callback registry.
 *
 * Collects third-party placeholder callbacks through a WordPress filter
 * and resolves only the placeholders requested by the active prompt.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Registers and resolves dynamic prompt placeholders.
 */
final class Placeholder_Registry {

	/**
	 * Filter used to collect placeholder callbacks.
	 *
	 * @var string
	 */
	public const FILTER = 'pwai_register_placeholders';

	/**
	 * Resolve registered placeholders that are present in the current prompt.
	 *
	 * @param string[] $requested_placeholders Placeholder keys extracted from the composed template.
	 * @param array{
	 *     post_id: int,
	 *     language: string,
	 *     caller_context: array<string, mixed>,
	 *     resolved_context: array<string, mixed>,
	 *     requested_placeholders: string[],
	 * } $request Placeholder request context.
	 *
	 * @return array<string, mixed>|WP_Error Resolved placeholder values or WP_Error.
	 */
	public function resolve_requested( array $requested_placeholders, array $request ): array|WP_Error {
		$callbacks = $this->get_registered_callbacks();

		if ( is_wp_error( $callbacks ) ) {
			return $callbacks;
		}

		$resolved         = array();
		$resolved_context = $request['resolved_context'];

		foreach ( $requested_placeholders as $key ) {
			if ( array_key_exists( $key, $request['resolved_context'] ) ) {
				continue;
			}

			if ( ! array_key_exists( $key, $callbacks ) ) {
				continue;
			}

			$value = $callbacks[ $key ](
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

	/**
	 * Get the registered placeholder callbacks.
	 *
	 * @return array<string, callable>|WP_Error Registered callbacks or WP_Error.
	 */
	private function get_registered_callbacks(): array|WP_Error {
		/**
		 * Filter the dynamic placeholder callback registry.
		 *
		 * Plugins should return an array keyed by placeholder name, where each value
		 * is a callable that accepts one request array argument and returns a scalar,
		 * null, or WP_Error.
		 *
		 * @param mixed $placeholders Registered placeholder callbacks.
		 */
		$callbacks = apply_filters( self::FILTER, array() );

		if ( ! is_array( $callbacks ) ) {
			return new WP_Error(
				'pwai_invalid_placeholder_registry',
				'The placeholder registry must be an array of callbacks.'
			);
		}

		$validated = array();

		foreach ( $callbacks as $key => $callback ) {
			if ( ! is_string( $key ) || ! $this->is_valid_placeholder_key( $key ) ) {
				return new WP_Error(
					'pwai_invalid_placeholder_key',
					sprintf( 'Placeholder key "%s" is not valid. Use snake_case names like "title_separator".', (string) $key )
				);
			}

			if ( ! is_callable( $callback ) ) {
				return new WP_Error(
					'pwai_invalid_placeholder_callback',
					sprintf( 'Placeholder "%s" must register a callable callback.', $key )
				);
			}

			$validated[ $key ] = $callback;
		}

		return $validated;
	}

	/**
	 * Check whether a placeholder key matches the template parser contract.
	 *
	 * @param string $key Placeholder key without `%` delimiters.
	 * @return bool
	 */
	private function is_valid_placeholder_key( string $key ): bool {
		return 1 === preg_match( '/^[a-z][a-z0-9_]*$/', $key );
	}
}
