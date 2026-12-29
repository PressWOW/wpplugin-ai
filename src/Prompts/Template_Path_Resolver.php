<?php
/**
 * Safe resolver for caller-supplied template_path values.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Resolves a slash-prefixed template_path to a canonical .md path inside plugins or themes.
 */
final class Template_Path_Resolver {

	public function resolve( string $template_path ): string|WP_Error {
		if ( '' === $template_path || '/' !== $template_path[0] ) {
			return new WP_Error( 'pwai_invalid_template_path', __( 'Template path must start with a leading slash.', 'presswow-ai' ) );
		}

		if ( str_ends_with( $template_path, '.md' ) ) {
			return new WP_Error( 'pwai_invalid_template_path', __( 'Template path must be provided without the .md extension.', 'presswow-ai' ) );
		}

		$real = realpath( WP_CONTENT_DIR . $template_path . '.md' );

		if ( false === $real ) {
			return new WP_Error(
				'pwai_template_not_found',
				/* translators: %s: caller-supplied template path */
				sprintf( __( 'Template file not found for path: %s', 'presswow-ai' ), $template_path )
			);
		}

		foreach ( array( '/plugins', '/themes' ) as $dir ) {
			$root = realpath( WP_CONTENT_DIR . $dir );
			if ( false !== $root && str_starts_with( $real, $root . DIRECTORY_SEPARATOR ) ) {
				return $real;
			}
		}

		return new WP_Error( 'pwai_template_path_not_allowed', __( 'Template path must be located under wp-content/plugins or wp-content/themes.', 'presswow-ai' ) );
	}
}
