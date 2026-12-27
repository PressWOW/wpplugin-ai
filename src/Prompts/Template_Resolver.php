<?php
/**
 * Template resolver for prompt templates.
 *
 * Walks the parent chain, resolves lazy context placeholders, and splits
 * the final text into system/user segments for the AI request.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Resolves a named prompt template into a ready-to-send AI request array.
 */
final class Template_Resolver {

	/**
	 * Opening tag for system instruction block.
	 *
	 * @var string
	 */
	private const SYSTEM_OPEN = '<system>';

	/**
	 * Closing tag for system instruction block.
	 *
	 * @var string
	 */
	private const SYSTEM_CLOSE = '</system>';

	/**
	 * Maximum parent chain depth to prevent infinite loops.
	 *
	 * @var int
	 */
	private const MAX_DEPTH = 10;

	/**
	 * Resolve a template into a ready-to-send AI request array.
	 *
	 * The callable `$context_builder` receives the list of placeholder keys found
	 * in the composed template text and must return an associative array of
	 * string values (or a WP_Error on failure). It is invoked exactly once,
	 * after the parent chain has been walked, so expensive lookups (e.g. URL
	 * content) are only performed when the corresponding placeholder is present.
	 *
	 * @param Template_Registry $registry        Template registry instance.
	 * @param string            $template_name   Name of the leaf template.
	 * @param string            $prompt          Caller-supplied prompt text.
	 * @param callable          $context_builder Callable(string[] $placeholders): array|WP_Error.
	 *
	 * @return array{system: string, user: string, max_tokens: int, temperature: float}|WP_Error
	 */
	public function resolve(
		Template_Registry $registry,
		string $template_name,
		string $prompt,
		callable $context_builder,
	): array|WP_Error {
		$template = $registry->get( $template_name );

		if ( null === $template ) {
			return new WP_Error(
				'pwai_template_not_found',
				sprintf( 'Prompt template "%s" not found.', $template_name )
			);
		}

		return $this->resolve_from_template( $registry, $template, $prompt, $context_builder );
	}

	/**
	 * Resolve a pre-loaded template object into a ready-to-send AI request array.
	 *
	 * Identical to `resolve()` but accepts an already-instantiated Prompt_Template
	 * (e.g. one loaded via Template_Registry::get_from_path()) instead of a name.
	 * Parent lookups still use the registry.
	 *
	 * @param Template_Registry $registry        Template registry instance.
	 * @param Prompt_Template   $leaf            Pre-loaded leaf template.
	 * @param string            $prompt          Caller-supplied prompt text.
	 * @param callable          $context_builder Callable(string[] $placeholders): array|WP_Error.
	 *
	 * @return array{system: string, user: string, max_tokens: int, temperature: float}|WP_Error
	 */
	public function resolve_from_template(
		Template_Registry $registry,
		Prompt_Template $leaf,
		string $prompt,
		callable $context_builder,
	): array|WP_Error {
		$temperature = $leaf->temperature;

		$chain = $this->walk_chain( $registry, $leaf );

		if ( is_wp_error( $chain ) ) {
			return $chain;
		}

		$max_tokens   = $chain['max_tokens'] ?? Prompt_Template::DEFAULT_MAX_TOKENS;
		$segments     = $this->split_system_user( $chain['text'] );
		$placeholders = array_values(
			array_diff(
				$this->extract_placeholders( $segments['system'] . "\n" . $segments['user'] ),
				array( 'prompt' )
			)
		);
		$raw_context  = ( $context_builder )( $placeholders );

		if ( is_wp_error( $raw_context ) ) {
			return $raw_context;
		}

		if ( ! is_array( $raw_context ) ) {
			return new WP_Error(
				'pwai_invalid_context',
				'Context builder must return an associative array.'
			);
		}

		$context = $this->validate_context_values( $placeholders, $raw_context );

		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$replaced = $this->replace_segments( $segments, $placeholders, $context, $prompt );

		return array_merge(
			$replaced,
			array(
				'max_tokens'  => $max_tokens,
				'temperature' => $temperature,
			)
		);
	}

	/**
	 * Walk the parent chain, nesting each child body into its parent.
	 *
	 * Starts with the leaf template and replaces %prompt% in each ancestor
	 * until the root is reached, inheriting max_tokens from the nearest
	 * ancestor when unset.
	 *
	 * @param Template_Registry $registry Template registry instance.
	 * @param Prompt_Template   $leaf     Starting (leaf) template.
	 *
	 * @return array{text: string, max_tokens: ?int}|WP_Error Composed template text and effective max_tokens or error.
	 */
	private function walk_chain(
		Template_Registry $registry,
		Prompt_Template $leaf,
	): array|WP_Error {
		$text       = $leaf->body;
		$max_tokens = $leaf->max_tokens;
		$current    = $leaf;
		$depth      = 0;

		while ( null !== $current->parent ) {
			++$depth;

			if ( $depth > self::MAX_DEPTH ) {
				return new WP_Error(
					'pwai_template_depth_exceeded',
					sprintf(
						'Parent chain exceeded maximum depth of %d for template "%s".',
						self::MAX_DEPTH,
						$leaf->name
					)
				);
			}

			$parent = $registry->get( $current->parent );

			if ( null === $parent ) {
				return new WP_Error(
					'pwai_parent_not_found',
					sprintf(
						'Parent template "%s" not found (referenced by "%s").',
						$current->parent,
						$current->name
					)
				);
			}

			$text = str_replace( '%prompt%', $text, $parent->body );
			if ( null === $max_tokens && null !== $parent->max_tokens ) {
				$max_tokens = $parent->max_tokens;
			}
			$current = $parent;
		}

		return array(
			'text'       => $text,
			'max_tokens' => $max_tokens,
		);
	}

	/**
	 * Extract all placeholder keys present in the given text.
	 *
	 * Scans for tokens in the form `%key%` and returns the unique list of keys found.
	 * Keys must start with a lowercase letter and may contain lowercase letters, digits,
	 * and underscores (e.g. `%context1%`, `%h1_heading%`).
	 *
	 * @param string $text Composed template text.
	 *
	 * @return string[] Ordered unique placeholder keys (without `%` delimiters).
	 */
	private function extract_placeholders( string $text ): array {
		preg_match_all( '/%([a-z][a-z0-9_]*)%/', $text, $matches );

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Validate that every requested context value is a supported scalar type.
	 *
	 * The `$context_builder` callable is responsible for returning strings. This
	 * method acts as a safety net: it normalises ints, floats, bools, and nulls
	 * to strings and returns WP_Error for any unsupported type (arrays, objects,
	 * closures) so the replacement step never receives non-string values.
	 *
	 * @param string[]             $placeholders Placeholder keys present in the text.
	 * @param array<string, mixed> $context      Placeholder values.
	 *
	 * @return array<string, string>|WP_Error Context with every requested entry normalised to a string,
	 *                                        or WP_Error when any value is an unsupported type.
	 */
	private function validate_context_values( array $placeholders, array $context ): array|WP_Error {
		$normalized_context = array();

		foreach ( $placeholders as $key ) {
			if ( ! array_key_exists( $key, $context ) ) {
				continue;
			}

			$normalized = $this->normalize_placeholder_value( $key, $context[ $key ] );

			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}

			$normalized_context[ $key ] = $normalized;
		}

		return $normalized_context;
	}

	/**
	 * Replace prompt and requested placeholders across system and user segments in one pass.
	 *
	 * Splitting `<system>...</system>` before calling strtr() prevents untrusted
	 * caller prompts or context values from injecting system tags or triggering
	 * secondary placeholder expansion.
	 *
	 * @param array{system: string, user: string} $segments     Pre-split template segments.
	 * @param string[]                            $placeholders Placeholder keys present in the template.
	 * @param array<string, string>               $context      Validated placeholder values.
	 * @param string                              $prompt       Caller-supplied prompt text.
	 *
	 * @return array{system: string, user: string} Replaced and trimmed segments.
	 */
	private function replace_segments( array $segments, array $placeholders, array $context, string $prompt ): array {
		$replacements = array(
			'%prompt%' => $prompt,
		);

		foreach ( $placeholders as $key ) {
			$replacements[ '%' . $key . '%' ] = array_key_exists( $key, $context ) ? $context[ $key ] : '';
		}

		return array(
			'system' => trim( strtr( $segments['system'], $replacements ) ),
			'user'   => trim( strtr( $segments['user'], $replacements ) ),
		);
	}

	/**
	 * Normalize a placeholder value to a string, or return WP_Error for unsupported types.
	 *
	 * Supported types: string, int, float, bool, null.
	 * Unsupported types: arrays, objects (including Closure), resources.
	 *
	 * @param string $key   Placeholder key (used in error messages).
	 * @param mixed  $value Raw placeholder value.
	 *
	 * @return string|WP_Error Normalized string or error for unsupported type.
	 */
	private function normalize_placeholder_value( string $key, mixed $value ): string|WP_Error {
		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}

		if ( null === $value ) {
			return '';
		}

		return new WP_Error(
			'pwai_invalid_placeholder_value',
			sprintf( 'Placeholder "%s" resolved to an unsupported value type.', $key )
		);
	}

	/**
	 * Extract system instructions from `<system>` tags and separate user content.
	 *
	 * Content inside `<system>...</system>` becomes the system instruction.
	 * Everything outside becomes the user message.
	 *
	 * @param string $text Fully resolved template text.
	 *
	 * @return array{system: string, user: string} Split segments.
	 */
	private function split_system_user( string $text ): array {
		$open_pos  = strpos( $text, self::SYSTEM_OPEN );
		$close_pos = strpos( $text, self::SYSTEM_CLOSE );

		if ( false === $open_pos || false === $close_pos || $close_pos <= $open_pos ) {
			return array(
				'system' => '',
				'user'   => trim( $text ),
			);
		}

		$system = substr( $text, $open_pos + strlen( self::SYSTEM_OPEN ), $close_pos - $open_pos - strlen( self::SYSTEM_OPEN ) );
		$user   = substr( $text, 0, $open_pos ) . substr( $text, $close_pos + strlen( self::SYSTEM_CLOSE ) );

		return array(
			'system' => trim( $system ),
			'user'   => trim( $user ),
		);
	}
}
