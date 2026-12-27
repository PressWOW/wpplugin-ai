<?php
/**
 * AI generation pipeline orchestrator.
 *
 * Unifies template resolution, context assembly, AI provider API calls,
 * JSON parsing, and optional result storage into a single run() method.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;
use WP_Error;
use WP_Post;

/**
 * Orchestrates the full AI generation pipeline.
 *
 * Steps: validate → build context → resolve template → call provider →
 * parse JSON → handle target storage.
 */
final class AI_Pipeline {

	/**
	 * Maximum provider attempts for retryable upstream failures.
	 *
	 * @var int
	 */
	private const MAX_PROVIDER_ATTEMPTS = 2;

	/**
	 * Maximum number of characters to include from post content.
	 *
	 * @var int
	 */
	public const MAX_POST_CONTENT_LENGTH = 10000;

	/**
	 * Audience context resolver.
	 *
	 * @var Audience_Context_Resolver
	 */
	private readonly Audience_Context_Resolver $audience_resolver;

	/**
	 * Constructor.
	 *
	 * @param Template_Registry         $registry             Template registry instance.
	 * @param Template_Resolver         $resolver             Template resolver instance.
	 * @param Placeholder_Registry      $placeholder_registry Placeholder registry instance.
	 * @param Settings_Repository       $settings             Settings repository.
	 * @param Multilingual_Bridge       $multilingual         Multilingual bridge service.
	 * @param Core_AI_Service           $core_ai              WordPress Core AI Client adapter.
	 * @param Audience_Context_Resolver|null $audience_resolver Optional audience context resolver.
	 */
	public function __construct(
		private readonly Template_Registry $registry,
		private readonly Template_Resolver $resolver,
		private readonly Placeholder_Registry $placeholder_registry,
		private readonly Settings_Repository $settings,
		private readonly Multilingual_Bridge $multilingual,
		private readonly Core_AI_Service $core_ai,
		?Audience_Context_Resolver $audience_resolver = null,
	) {
		$this->audience_resolver = $audience_resolver ?? new Audience_Context_Resolver( $this->settings );
	}

	/**
	 * Validate a field generation request and execute the pipeline for a post.
	 *
	 * Precedence: template_path > template > default 'post-context'.
	 *
	 * @param int    $post_id       Target post ID.
	 * @param string $prompt        Optional prompt instruction.
	 * @param string $template      Optional named template slug.
	 * @param string $template_path Optional external template path.
	 * @param int    $image         Optional image attachment ID.
	 * @return string|WP_Error Generated text or WP_Error.
	 */
	public function generate_field(
		int $post_id,
		string $prompt = '',
		string $template = '',
		string $template_path = '',
		int $image = 0
	): string|WP_Error {
		$prompt        = sanitize_text_field( $prompt );
		$template      = sanitize_key( $template );
		$template_path = sanitize_text_field( $template_path );
		$image         = absint( $image );

		if ( '' === $template_path && '' === $template && '' === $prompt ) {
			return new WP_Error(
				'pwai_missing_prompt',
				__( 'A template, template_path, or prompt is required.', 'presswow-ai' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return new WP_Error(
				'pwai_post_not_found',
				__( 'Post not found.', 'presswow-ai' ),
				array( 'status' => 404 )
			);
		}

		$pipeline_args = array(
			'prompt'  => $prompt,
			'context' => array( 'post_id' => $post_id ),
		);

		if ( '' !== $template_path ) {
			$pipeline_args['template_path'] = $template_path;
		} else {
			$pipeline_args['template'] = '' !== $template ? $template : 'post-context';
		}

		if ( $image > 0 ) {
			$pipeline_args['image'] = $image;
		}

		return $this->run( $pipeline_args );
	}

	/**
	 * Run the AI generation pipeline.
	 *
	 * Accepted precedence for specifying the prompt source:
	 *  1. `template_path` — slash-prefixed path relative to WP_CONTENT_DIR (without .md),
	 *                        resolved via Template_Path_Resolver for cross-plugin templates.
	 *  2. `template`      — named template registered in the Template_Registry.
	 *  3. `prompt`        — bare instruction text (used alongside a named template).
	 *
	 * @param array{
	 *     template_path?: string,
	 *     template?:      string,
	 *     prompt?:        string,
	 *     context?:       array<string, mixed>,
	 *     target?:        array{type: string, key?: string, post_id?: int, user_id?: int},
	 *     image?:         int,
	 * } $args Pipeline arguments. 'image' is an optional attachment ID for multimodal requests.
	 *
	 * @return string|WP_Error Generated value or error.
	 */
	public function run( array $args ): string|WP_Error {
		$template_path = is_string( $args['template_path'] ?? null ) ? $args['template_path'] : '';
		$template_name = is_string( $args['template'] ?? null ) ? $args['template'] : '';
		$prompt        = is_string( $args['prompt'] ?? null ) ? $args['prompt'] : '';
		$caller_ctx    = is_array( $args['context'] ?? null ) ? $args['context'] : array();
		$target        = is_array( $args['target'] ?? null ) ? $args['target'] : array( 'type' => 'return' );
		$image_id      = is_numeric( $args['image'] ?? null ) ? absint( $args['image'] ) : 0;
		$images        = array();

		if ( $image_id > 0 ) {
			$resolved_image = $this->resolve_attachment_image( $image_id );

			if ( is_wp_error( $resolved_image ) ) {
				return $resolved_image;
			}

			$images[] = $resolved_image;
		}

		// Step 1: Resolve the template into system/user prompts.
		if ( '' !== $template_path ) {
			// Path-based: load template from an external plugin/theme directory.
			$leaf = $this->registry->get_from_path( $template_path );

			if ( is_wp_error( $leaf ) ) {
				return $leaf;
			}

			$resolved = $this->resolver->resolve_from_template(
				$this->registry,
				$leaf,
				$prompt,
				fn( array $placeholders ): array|WP_Error => $this->build_requested_context( $placeholders, $caller_ctx )
			);
		} else {
			if ( '' === $template_name ) {
				return new WP_Error(
					'pwai_missing_template',
					'The "template" argument is required.'
				);
			}

			$resolved = $this->resolver->resolve(
				$this->registry,
				$template_name,
				$prompt,
				fn( array $placeholders ): array|WP_Error => $this->build_requested_context( $placeholders, $caller_ctx )
			);
		}

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		// Step 2: Call WordPress Core AI Client (retry retryable upstream failures only).
		$attempt = 0;

		while ( true ) {
			++$attempt;
			$attempt_started_at = microtime( true );
			$result             = $this->core_ai->generate_text(
				$resolved['system'],
				$resolved['user'],
				array(
					'maxOutputTokens' => $resolved['max_tokens'],
					'temperature'     => $resolved['temperature'],
					'provider'        => $this->settings->string( 'ai_provider' ),
					'model'           => $this->settings->string( 'ai_model' ),
				),
				$images
			);
			$elapsed_ms         = (int) round( ( microtime( true ) - $attempt_started_at ) * 1000 );

			if ( is_wp_error( $result ) ) {
				if ( $this->should_retry_provider_error( $result, $attempt ) ) {
					continue;
				}

				return $this->with_debug_data(
					$result,
					array(
						'stage'      => 'provider_request',
						'attempt'    => $attempt,
						'elapsed_ms' => $elapsed_ms,
					)
				);
			}

			// Step 3: Extract the generated value from the provider response.
			$value = $this->parse_json_value( $result );

			if ( is_wp_error( $value ) ) {
				return $this->with_debug_data(
					$value,
					array(
						'stage'           => 'parse_response',
						'attempt'         => $attempt,
						'elapsed_ms'      => $elapsed_ms,
						'response_length' => strlen( $result ),
					)
				);
			}

			// Step 4: Handle target (store and/or return).
			return $this->handle_target( $value, $target );
		}
	}

	/**
	 * Build the placeholder context array for only the placeholders requested by the template.
	 *
	 * Computes site-level settings, language context, optional post data, and
	 * caller-supplied overrides — but only for keys that actually appear in the
	 * resolved template text. Expensive lookups (e.g. `url_content`) are therefore
	 * skipped when the template does not reference them.
	 *
	 * Built-in values are returned as strings. Caller overrides and dynamic placeholder
	 * callbacks may also return ints, floats, bools, or null; Template_Resolver
	 * normalizes these scalar values before replacement.
	 *
	 * @param string[]             $placeholders Placeholder keys present in the template text.
	 * @param array<string, mixed> $caller_ctx   Caller-supplied context entries.
	 *
	 * @return array<string, mixed>|WP_Error Context values keyed by placeholder or WP_Error.
	 */
	private function build_requested_context( array $placeholders, array $caller_ctx ): array|WP_Error {
		$language = is_scalar( $caller_ctx['language'] ?? null ) ? (string) $caller_ctx['language'] : '';
		$post_id  = is_numeric( $caller_ctx['post_id'] ?? null ) ? absint( $caller_ctx['post_id'] ) : 0;

		if ( '' === $language && $this->multilingual->is_active() ) {
			if ( $post_id > 0 ) {
				$language = $this->multilingual->get_post_language( $post_id );
			}

			if ( '' === $language ) {
				$language = $this->multilingual->get_current_language();
			}
		}

		$language_fields = array( 'audience', 'identity', 'brand_voice', 'key_terms', 'offerings', 'anti_voice', 'url_content' );
		if ( '' !== $language && array() !== array_intersect( $language_fields, $placeholders ) ) {
			$this->settings->prime_languages( array( $language ) );
		}

		$in = static fn( string $key ): bool => in_array( $key, $placeholders, true );

		$context = array();

		// Compute base site values only when requested.
		if ( $in( 'site_title' ) ) {
			$context['site_title'] = get_bloginfo( 'name' );
		}

		if ( $in( 'site_tagline' ) ) {
			$context['site_tagline'] = get_bloginfo( 'description' );
		}

		if ( $in( 'language' ) ) {
			$context['language'] = $language;
		}

		if ( $in( 'audience' ) ) {
			$context['audience'] = $this->audience_resolver->resolve( $language, $post_id );
		}

		foreach ( array( 'identity', 'brand_voice', 'key_terms', 'offerings', 'anti_voice' ) as $key ) {
			if ( $in( $key ) ) {
				$context[ $key ] = $this->settings->get_for_language( $key, $language );
			}
		}

		// Compute url_content only when requested — avoids a database read otherwise.
		if ( $in( 'url_content' ) ) {
			$context['url_content'] = $this->get_stored_url_content( $language );
		}

		// Add post data when a valid post_id is provided.
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );

			if ( $post instanceof WP_Post ) {
				if ( $in( 'post_title' ) ) {
					$context['post_title'] = wp_strip_all_tags( $post->post_title );
				}

				if ( $in( 'post_content' ) ) {
					$context['post_content'] = mb_substr(
						wp_strip_all_tags( $post->post_content ),
						0,
						self::MAX_POST_CONTENT_LENGTH
					);
				}

				if ( $in( 'post_excerpt' ) ) {
					$context['post_excerpt'] = wp_strip_all_tags( $post->post_excerpt );
				}

				if ( $in( 'post_keywords' ) ) {
					$context['post_keywords'] = (string) get_post_meta( $post_id, '_pwseo_keywords', true );
				}
			}
		}

		$dynamic_context = $this->placeholder_registry->resolve_requested(
			$placeholders,
			array(
				'post_id'                => $post_id,
				'language'               => $language,
				'caller_context'         => $caller_ctx,
				'resolved_context'       => $context,
				'requested_placeholders' => $placeholders,
			)
		);

		if ( is_wp_error( $dynamic_context ) ) {
			return $dynamic_context;
		}

		foreach ( $dynamic_context as $key => $value ) {
			if ( array_key_exists( $key, $context ) ) {
				continue;
			}

			$context[ $key ] = $value;
		}

		// Merge caller overrides for requested placeholders only (except reserved keys).
		foreach ( $caller_ctx as $key => $value ) {
			if ( 'post_id' === $key || 'language' === $key ) {
				continue;
			}

			if ( ! $in( $key ) ) {
				continue;
			}

			if ( 'audience' === $key && '' === ( is_scalar( $value ) ? (string) $value : '' ) && isset( $context['audience'] ) ) {
				continue;
			}

			$context[ $key ] = $value;
		}

		return $context;
	}

	/**
	 * Get stored URL content for the given language.
	 *
	 * Reads fetched URL content from wp_options and combines all entries
	 * into a single string, separated by URL headers.
	 *
	 * @param string $language Language slug (empty for single-language sites).
	 *
	 * @return string Combined URL content or empty string.
	 */
	private function get_stored_url_content( string $language ): string {
		$stored = $this->settings->url_content( $language );

		if ( empty( $stored ) ) {
			return '';
		}

		$parts = array();

		foreach ( $stored as $url => $data ) {
			$text = is_array( $data ) && is_string( $data['text'] ?? null ) ? $data['text'] : '';

			if ( '' === $text ) {
				continue;
			}

			$parts[] = "--- Content from {$url} ---\n{$text}";
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * Resolve a WordPress attachment to base64-encoded image data.
	 *
	 * Uses the 'medium' image size to minimize payload. Falls back to the
	 * full-size file when no intermediate size exists.
	 *
	 * @param int $attachment_id WordPress attachment post ID.
	 *
	 * @return array{mime_type: string, data: string}|WP_Error Image data or error.
	 */
	private function resolve_attachment_image( int $attachment_id ): array|WP_Error {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error(
				'pwai_image_not_found',
				__( 'Attachment file not found on disk.', 'presswow-ai' ),
				array( 'status' => 400 )
			);
		}

		$file = get_attached_file( $attachment_id );

		if ( false === $file || ! is_file( $file ) ) {
			return new WP_Error(
				'pwai_image_not_found',
				__( 'Attachment file not found on disk.', 'presswow-ai' )
			);
		}

		// Prefer the medium size for smaller payload.
		$metadata = wp_get_attachment_metadata( $attachment_id );

		if ( is_array( $metadata ) && is_array( $metadata['sizes'] ?? null ) && is_array( $metadata['sizes']['medium'] ?? null ) && is_string( $metadata['sizes']['medium']['file'] ?? null ) ) {
			$medium_file = dirname( $file ) . '/' . $metadata['sizes']['medium']['file'];

			if ( is_file( $medium_file ) ) {
				$file = $medium_file;
			}
		}

		$mime_check = wp_check_filetype( $file );
		$mime_type  = isset( $mime_check['type'] ) && is_string( $mime_check['type'] ) ? $mime_check['type'] : '';

		if ( '' === $mime_type || ! str_starts_with( $mime_type, 'image/' ) ) {
			return new WP_Error(
				'pwai_invalid_image_type',
				__( 'Attachment is not a supported image type.', 'presswow-ai' )
			);
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local filesystem.

		if ( false === $contents ) {
			return new WP_Error(
				'pwai_image_read_failed',
				__( 'Failed to read attachment image file.', 'presswow-ai' )
			);
		}

		return array(
			'mime_type' => $mime_type,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding image bytes for Core AI file payload.
			'data'      => base64_encode( $contents ),
		);
	}

	/**
	 * Get provider/model debug metadata for the current selection.
	 *
	 * @return array<string, scalar>
	 */
	private function get_provider_debug_meta(): array {
		return array_merge(
			$this->core_ai->get_debug_meta(),
			array(
				'selected_provider' => $this->settings->string( 'ai_provider' ),
				'selected_model'    => $this->settings->string( 'ai_model' ),
			)
		);
	}

	/**
	 * Determine whether a provider error should be retried.
	 *
	 * Immediate retries are only worthwhile for rate limits and server-side
	 * upstream failures. Validation errors and timeouts should fail fast.
	 *
	 * @param WP_Error $error   Provider error.
	 * @param int      $attempt Current attempt number.
	 *
	 * @return bool
	 */
	private function should_retry_provider_error( WP_Error $error, int $attempt ): bool {
		if ( $attempt >= self::MAX_PROVIDER_ATTEMPTS ) {
			return false;
		}

		$data   = $error->get_error_data();
		$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;

		return 429 === $status || $status >= 500;
	}

	/**
	 * Add local-only debug metadata to an error response.
	 *
	 * @param WP_Error             $error Original error.
	 * @param array<string, scalar> $debug Debug context.
	 *
	 * @return WP_Error
	 */
	private function with_debug_data( WP_Error $error, array $debug ): WP_Error {
		if ( 'local' !== wp_get_environment_type() ) {
			return $error;
		}

		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array();

		$merged_debug = array_merge( $this->get_provider_debug_meta(), $debug );
		if ( isset( $data['status'] ) && is_scalar( $data['status'] ) ) {
			$merged_debug['status'] = $data['status'];
		}

		$data['debug']         = $merged_debug;
		$data['debug_summary'] = $this->format_debug_summary( $merged_debug );

		return new WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			$data
		);
	}

	/**
	 * Convert debug metadata into a compact human-readable summary.
	 *
	 * @param array<string, scalar> $debug Debug context.
	 *
	 * @return string
	 */
	private function format_debug_summary( array $debug ): string {
		$labels = array(
			'stage'             => 'stage',
			'provider'          => 'provider',
			'selected_provider' => 'selected_provider',
			'selected_model'    => 'model',
			'attempt'           => 'attempt',
			'elapsed_ms'        => 'elapsed',
			'status'            => 'status',
			'response_length'   => 'response_length',
		);
		$parts  = array();

		foreach ( $labels as $key => $label ) {
			if ( ! array_key_exists( $key, $debug ) ) {
				continue;
			}

			$value = (string) $debug[ $key ];

			if ( '' === $value ) {
				continue;
			}

			if ( 'elapsed_ms' === $key ) {
				$value .= 'ms';
			}

			$parts[] = "{$label}: {$value}";
		}

		return implode( ', ', $parts );
	}

	/**
	 * Extract the generated value from a provider response string.
	 *
	 * Strips optional markdown code fences before decoding. Supports the
	 * preferred JSON object format with a "value" key, but also accepts a
	 * plain-text response because many field and context templates explicitly
	 * ask for raw text output.
	 *
	 * @param string $result Raw AI provider response text.
	 *
	 * @return string|WP_Error Extracted value or error on empty/invalid output.
	 */
	private function parse_json_value( string $result ): string|WP_Error {
		$result = trim( $result );
		$result = preg_replace( '/^```(?:json)?\s*\n?/', '', $result ) ?? $result;
		$result = preg_replace( '/\n?```\s*$/', '', $result ) ?? $result;

		$data = json_decode( $result, true );

		if ( is_array( $data ) && array_key_exists( 'value', $data ) && ( is_scalar( $data['value'] ) || null === $data['value'] ) ) {
			return trim( (string) $data['value'] );
		}

		if ( JSON_ERROR_NONE === json_last_error() && ( is_scalar( $data ) || null === $data ) ) {
			return trim( (string) $data );
		}

		if ( '' !== $result ) {
			return $result;
		}

		return new WP_Error(
			'pwai_json_parse_error',
			'Failed to extract generated text from the AI response.',
			array( 'status' => 502 )
		);
	}

	/**
	 * Handle the target storage and return the generated value.
	 *
	 * Supports returning directly, saving to an option, post meta,
	 * or user meta, and always returns the value on success.
	 *
	 * @param string                                                          $value  The generated text.
	 * @param array{type: string, key?: string, post_id?: int, user_id?: int} $target Target configuration.
	 *
	 * @return string|WP_Error The value on success, or error when required params are missing.
	 */
	private function handle_target( string $value, array $target ): string|WP_Error {
		$type = is_string( $target['type'] ?? null ) ? $target['type'] : 'return';

		if ( 'return' === $type ) {
			return $value;
		}

		$key = is_string( $target['key'] ?? null ) ? $target['key'] : '';

		if ( '' === $key ) {
			return new WP_Error(
				'pwai_missing_target_key',
				'The "key" parameter is required for storage targets.'
			);
		}

		switch ( $type ) {
			case 'option':
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error(
						'pwai_insufficient_permissions',
						'You do not have permission to write to options.'
					);
				}

				$option_key = sanitize_key( $key );

				if ( '' === $option_key ) {
					return new WP_Error(
						'pwai_missing_target_key',
						'The "key" parameter is required for storage targets.'
					);
				}

				// Implements the public pwai_generate() ACF options-page target contract (autoload disabled), separate from Settings_Repository.
				update_option( "options_{$option_key}", $value, false );
				return $value;

			case 'post_meta':
				$post_id = is_numeric( $target['post_id'] ?? null ) ? absint( $target['post_id'] ) : 0;

				if ( 0 === $post_id ) {
					return new WP_Error(
						'pwai_missing_target_post_id',
						'The "post_id" parameter is required for post_meta targets.'
					);
				}

				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					return new WP_Error(
						'pwai_insufficient_permissions',
						'You do not have permission to edit this post.'
					);
				}

				update_post_meta( $post_id, $key, wp_slash( $value ) );
				return $value;

			case 'user_meta':
				$user_id = is_numeric( $target['user_id'] ?? null ) ? absint( $target['user_id'] ) : 0;

				if ( 0 === $user_id ) {
					return new WP_Error(
						'pwai_missing_target_user_id',
						'The "user_id" parameter is required for user_meta targets.'
					);
				}

				if ( ! current_user_can( 'edit_user', $user_id ) ) {
					return new WP_Error(
						'pwai_insufficient_permissions',
						'You do not have permission to edit this user.'
					);
				}

				update_user_meta( $user_id, $key, wp_slash( $value ) );
				return $value;

			default:
				return new WP_Error(
					'pwai_invalid_target_type',
					sprintf( 'Unknown target type: "%s".', $type )
				);
		}
	}
}
