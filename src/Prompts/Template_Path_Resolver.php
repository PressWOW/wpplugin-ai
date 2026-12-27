<?php
/**
 * Safe resolver for caller-supplied template_path values.
 *
 * Validates that a path:
 *  - starts with a leading slash (relative to wp-content/)
 *  - has no .md suffix (callers omit the extension)
 *  - after prepending WP_CONTENT_DIR + ".md" and canonicalising with
 *    realpath(), lands inside wp-content/plugins or wp-content/themes
 *
 * Returns the absolute .md path on success, WP_Error on any violation.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Resolves and validates a caller-supplied template_path to an absolute file path.
 */
final class Template_Path_Resolver {

	/**
	 * Validate and resolve a template_path to an absolute .md file path.
	 *
	 * The caller provides the path **without** the .md extension, rooted
	 * inside wp-content/ (e.g. "/plugins/presswow-seo/prompt-templates/field-seo-title").
	 *
	 * @param string $template_path Slash-prefixed path relative to WP_CONTENT_DIR,
	 *                              without the .md extension.
	 *
	 * @return string|WP_Error Absolute .md path on success, WP_Error on failure.
	 */
	public function resolve( string $template_path ): string|WP_Error {
		if ( '' === $template_path || '/' !== $template_path[0] ) {
			return new WP_Error(
				'pwai_invalid_template_path',
				__( 'Template path must start with a leading slash.', 'presswow-ai' )
			);
		}

		if ( str_ends_with( $template_path, '.md' ) ) {
			return new WP_Error(
				'pwai_invalid_template_path',
				__( 'Template path must be provided without the .md extension.', 'presswow-ai' )
			);
		}

		$absolute = WP_CONTENT_DIR . $template_path . '.md';

		// realpath() resolves symlinks and "/../" traversal; returns false when the
		// file does not exist, which is the primary traversal guard.
		$real = realpath( $absolute );

		if ( false === $real ) {
			return new WP_Error(
				'pwai_template_not_found',
				sprintf(
					/* translators: %s: caller-supplied template path */
					__( 'Template file not found for path: %s', 'presswow-ai' ),
					$template_path
				)
			);
		}

		$plugins_root = realpath( WP_CONTENT_DIR . '/plugins' );
		$themes_root  = realpath( WP_CONTENT_DIR . '/themes' );

		$sep        = DIRECTORY_SEPARATOR;
		$in_plugins = false !== $plugins_root && str_starts_with( $real, $plugins_root . $sep );
		$in_themes  = false !== $themes_root && str_starts_with( $real, $themes_root . $sep );

		if ( ! $in_plugins && ! $in_themes ) {
			return new WP_Error(
				'pwai_template_path_not_allowed',
				__( 'Template path must be located under wp-content/plugins or wp-content/themes.', 'presswow-ai' )
			);
		}

		return $real;
	}
}
