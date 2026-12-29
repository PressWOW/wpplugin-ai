<?php
/**
 * Template resolver for prompt templates.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Walks the parent chain, splits system/user segments before substitution, and replaces placeholders.
 */
final class Template_Resolver {

	private const SYSTEM_OPEN  = '<system>';
	private const SYSTEM_CLOSE = '</system>';
	private const MAX_DEPTH    = 10;

	/**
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
			return new WP_Error( 'pwai_template_not_found', sprintf( 'Prompt template "%s" not found.', $template_name ) );
		}

		return $this->resolve_from_template( $registry, $template, $prompt, $context_builder );
	}

	/**
	 * @return array{system: string, user: string, max_tokens: int, temperature: float}|WP_Error
	 */
	public function resolve_from_template(
		Template_Registry $registry,
		Prompt_Template $leaf,
		string $prompt,
		callable $context_builder,
	): array|WP_Error {
		$chain = $this->walk_chain( $registry, $leaf );
		if ( is_wp_error( $chain ) ) {
			return $chain;
		}

		$segments = $this->split_system_user( $chain['text'] );
		preg_match_all( '/%([a-z][a-z0-9_]*)%/', $segments['system'] . "\n" . $segments['user'], $matches );
		$placeholders = array_values( array_diff( array_unique( $matches[1] ), array( 'prompt' ) ) );

		$raw_context = ( $context_builder )( $placeholders );
		if ( is_wp_error( $raw_context ) ) {
			return $raw_context;
		}
		if ( ! is_array( $raw_context ) ) {
			return new WP_Error( 'pwai_invalid_context', 'Context builder must return an associative array.' );
		}

		$replacements = array( '%prompt%' => $prompt );
		foreach ( $placeholders as $key ) {
			$value = array_key_exists( $key, $raw_context ) ? $raw_context[ $key ] : '';
			$str   = match ( true ) {
				is_string( $value )                  => $value,
				is_int( $value ) || is_float( $value ) => (string) $value,
				is_bool( $value )                    => $value ? '1' : '',
				null === $value                      => '',
				default                              => new WP_Error(
					'pwai_invalid_placeholder_value',
					sprintf( 'Placeholder "%s" resolved to an unsupported value type.', $key )
				),
			};

			if ( is_wp_error( $str ) ) {
				return $str;
			}

			$replacements[ '%' . $key . '%' ] = $str;
		}

		return array(
			'system'      => trim( strtr( $segments['system'], $replacements ) ),
			'user'        => trim( strtr( $segments['user'], $replacements ) ),
			'max_tokens'  => $chain['max_tokens'] ?? Prompt_Template::DEFAULT_MAX_TOKENS,
			'temperature' => $leaf->temperature,
		);
	}

	/** @return array{text: string, max_tokens: ?int}|WP_Error */
	private function walk_chain( Template_Registry $registry, Prompt_Template $leaf ): array|WP_Error {
		$text       = $leaf->body;
		$max_tokens = $leaf->max_tokens;
		$current    = $leaf;
		$depth      = 0;

		while ( null !== $current->parent ) {
			if ( ++$depth > self::MAX_DEPTH ) {
				return new WP_Error(
					'pwai_template_depth_exceeded',
					sprintf( 'Parent chain exceeded maximum depth of %d for template "%s".', self::MAX_DEPTH, $leaf->name )
				);
			}

			$parent = $registry->get( $current->parent );
			if ( null === $parent ) {
				return new WP_Error(
					'pwai_parent_not_found',
					sprintf( 'Parent template "%s" not found (referenced by "%s").', $current->parent, $current->name )
				);
			}

			$text       = str_replace( '%prompt%', $text, $parent->body );
			$max_tokens = $max_tokens ?? $parent->max_tokens;
			$current    = $parent;
		}

		return array(
			'text'       => $text,
			'max_tokens' => $max_tokens,
		);
	}

	/** @return array{system: string, user: string} */
	private function split_system_user( string $text ): array {
		$open  = strpos( $text, self::SYSTEM_OPEN );
		$close = strpos( $text, self::SYSTEM_CLOSE );

		if ( false === $open || false === $close || $close <= $open ) {
			return array(
				'system' => '',
				'user'   => trim( $text ),
			);
		}

		$open_len = strlen( self::SYSTEM_OPEN );

		return array(
			'system' => trim( substr( $text, $open + $open_len, $close - $open - $open_len ) ),
			'user'   => trim( substr( $text, 0, $open ) . substr( $text, $close + strlen( self::SYSTEM_CLOSE ) ) ),
		);
	}
}
