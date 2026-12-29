<?php
/**
 * AI generation pipeline orchestrator.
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
 * Orchestrates template resolution, lazy context assembly, Core AI calls, parsing, and target storage.
 */
final class AI_Pipeline {

	private const MAX_PROVIDER_ATTEMPTS  = 2;
	public const MAX_POST_CONTENT_LENGTH = 10000;

	private readonly Audience_Context_Resolver $audience_resolver;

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

	/** Shared capability check for post-field generation (REST + Abilities). */
	public static function can_generate_field( int $post_id, int $image = 0, bool $require_post = true ): bool {
		if ( $require_post ) {
			if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
				return false;
			}
		} elseif ( ! current_user_can( 'edit_posts' ) ) {
			return false;
		}

		if ( $image > 0 ) {
			return 'attachment' === get_post_type( $image )
			&& ( current_user_can( 'read_post', $image ) || current_user_can( 'edit_post', $image ) );
		}

		return true;
	}

	/** Validate a field generation request and run the pipeline (`template_path` > `template` > `post-context`). */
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
			return new WP_Error( 'pwai_missing_prompt', __( 'A template, template_path, or prompt is required.', 'presswow-ai' ), array( 'status' => 400 ) );
		}
		if ( ! get_post( $post_id ) instanceof WP_Post ) {
			return new WP_Error( 'pwai_post_not_found', __( 'Post not found.', 'presswow-ai' ), array( 'status' => 404 ) );
		}

		$args = array(
			'prompt'  => $prompt,
			'context' => array( 'post_id' => $post_id ),
		);
		if ( '' !== $template_path ) {
			$args['template_path'] = $template_path;
		} else {
			$args['template'] = '' !== $template ? $template : 'post-context';
		}
		if ( $image > 0 ) {
			$args['image'] = $image;
		}

		return $this->run( $args );
	}

	/**
	 * Run the AI generation pipeline (`template_path` > `template` > `prompt`).
	 *
	 * @param array{
	 *     template_path?: string,
	 *     template?:      string,
	 *     prompt?:        string,
	 *     context?:       array<string, mixed>,
	 *     target?:        array{type: string, key?: string, post_id?: int, user_id?: int},
	 *     image?:         int,
	 * } $args Pipeline arguments.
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

		$context_builder = fn( array $placeholders ): array|WP_Error => $this->build_requested_context( $placeholders, $caller_ctx );

		if ( '' !== $template_path ) {
			$leaf = $this->registry->get_from_path( $template_path );
			if ( is_wp_error( $leaf ) ) {
				return $leaf;
			}
			$resolved = $this->resolver->resolve_from_template( $this->registry, $leaf, $prompt, $context_builder );
		} elseif ( '' === $template_name ) {
			return new WP_Error( 'pwai_missing_template', 'The "template" argument is required.' );
		} else {
			$resolved = $this->resolver->resolve( $this->registry, $template_name, $prompt, $context_builder );
		}

		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$request_config = array(
			'maxOutputTokens' => $resolved['max_tokens'],
			'temperature'     => $resolved['temperature'],
			'provider'        => $this->settings->string( 'ai_provider' ),
			'model'           => $this->settings->string( 'ai_model' ),
		);

		for ( $attempt = 1; ; ++$attempt ) {
			$started_at = microtime( true );
			$result     = $this->core_ai->generate_text( $resolved['system'], $resolved['user'], $request_config, $images );
			$elapsed_ms = (int) round( ( microtime( true ) - $started_at ) * 1000 );

			if ( is_wp_error( $result ) ) {
				$data   = $result->get_error_data();
				$status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
				if ( $attempt < self::MAX_PROVIDER_ATTEMPTS && ( 429 === $status || $status >= 500 ) ) {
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

			return $this->handle_target( $value, $target );
		}
	}

	/**
	 * @param string[]             $placeholders Requested placeholder keys.
	 * @param array<string, mixed> $caller_ctx   Caller-supplied context entries.
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_requested_context( array $placeholders, array $caller_ctx ): array|WP_Error {
		$language = is_scalar( $caller_ctx['language'] ?? null ) ? (string) $caller_ctx['language'] : '';
		$post_id  = is_numeric( $caller_ctx['post_id'] ?? null ) ? absint( $caller_ctx['post_id'] ) : 0;

		if ( '' === $language && $this->multilingual->is_active() ) {
			$language = ( $post_id > 0 ? $this->multilingual->get_post_language( $post_id ) : '' );
			if ( '' === $language ) {
				$language = $this->multilingual->get_current_language();
			}
		}

		$wanted = array_flip( $placeholders );
		if ( '' !== $language && array() !== array_intersect_key( $wanted, array_flip( array( ...Settings_Repository::CONTEXT_TEXT_FIELDS, 'url_content' ) ) ) ) {
			$this->settings->prime_languages( array( $language ) );
		}

		$context = array();
		if ( isset( $wanted['site_title'] ) ) {
			$context['site_title'] = get_bloginfo( 'name' );
		}
		if ( isset( $wanted['site_tagline'] ) ) {
			$context['site_tagline'] = get_bloginfo( 'description' );
		}
		if ( isset( $wanted['language'] ) ) {
			$context['language'] = $language;
		}
		if ( isset( $wanted['audience'] ) ) {
			$context['audience'] = $this->audience_resolver->resolve( $language, $post_id );
		}

		foreach ( Settings_Repository::CONTEXT_TEXT_FIELDS as $key ) {
			if ( 'audience' !== $key && isset( $wanted[ $key ] ) ) {
				$context[ $key ] = $this->settings->get_for_language( $key, $language );
			}
		}

		if ( isset( $wanted['url_content'] ) ) {
			$parts = array();
			foreach ( $this->settings->url_content( $language ) as $url => $data ) {
				$text = is_array( $data ) && is_string( $data['text'] ?? null ) ? $data['text'] : '';
				if ( '' !== $text ) {
					$parts[] = "--- Content from {$url} ---\n{$text}";
				}
			}
			$context['url_content'] = implode( "\n\n", $parts );
		}

		if ( $post_id > 0 && array() !== array_intersect_key( $wanted, array_flip( array( 'post_title', 'post_content', 'post_excerpt', 'post_keywords' ) ) ) ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				if ( isset( $wanted['post_title'] ) ) {
					$context['post_title'] = wp_strip_all_tags( $post->post_title );
				}
				if ( isset( $wanted['post_content'] ) ) {
					$context['post_content'] = mb_substr( wp_strip_all_tags( $post->post_content ), 0, self::MAX_POST_CONTENT_LENGTH );
				}
				if ( isset( $wanted['post_excerpt'] ) ) {
					$context['post_excerpt'] = wp_strip_all_tags( $post->post_excerpt );
				}
				if ( isset( $wanted['post_keywords'] ) ) {
					$context['post_keywords'] = (string) get_post_meta( $post_id, '_pwseo_keywords', true );
				}
			}
		}

		$dynamic = $this->placeholder_registry->resolve_requested(
			$placeholders,
			array(
				'post_id'                => $post_id,
				'language'               => $language,
				'caller_context'         => $caller_ctx,
				'resolved_context'       => $context,
				'requested_placeholders' => $placeholders,
			)
		);
		if ( is_wp_error( $dynamic ) ) {
			return $dynamic;
		}

		$context += $dynamic;

		foreach ( $caller_ctx as $key => $value ) {
			if ( 'post_id' === $key || 'language' === $key || ! isset( $wanted[ $key ] ) ) {
				continue;
			}
			if ( 'audience' === $key && '' === ( is_scalar( $value ) ? (string) $value : '' ) && isset( $context['audience'] ) ) {
				continue;
			}
			$context[ $key ] = $value;
		}

		return $context;
	}

	/** @return array{mime_type: string, data: string}|WP_Error */
	private function resolve_attachment_image( int $attachment_id ): array|WP_Error {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'pwai_image_not_found', __( 'Attachment file not found on disk.', 'presswow-ai' ), array( 'status' => 400 ) );
		}

		$file = get_attached_file( $attachment_id );
		if ( false === $file || ! is_file( $file ) ) {
			return new WP_Error( 'pwai_image_not_found', __( 'Attachment file not found on disk.', 'presswow-ai' ) );
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $metadata ) && is_array( $metadata['sizes'] ?? null ) && is_array( $metadata['sizes']['medium'] ?? null ) && is_string( $metadata['sizes']['medium']['file'] ?? null ) ) {
			$medium = dirname( $file ) . '/' . $metadata['sizes']['medium']['file'];
			if ( is_file( $medium ) ) {
				$file = $medium;
			}
		}

		$mime_type = is_string( wp_check_filetype( $file )['type'] ?? null ) ? wp_check_filetype( $file )['type'] : '';
		if ( ! str_starts_with( $mime_type, 'image/' ) ) {
			return new WP_Error( 'pwai_invalid_image_type', __( 'Attachment is not a supported image type.', 'presswow-ai' ) );
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local filesystem.
		if ( false === $contents ) {
			return new WP_Error( 'pwai_image_read_failed', __( 'Failed to read attachment image file.', 'presswow-ai' ) );
		}

		return array(
			'mime_type' => $mime_type,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding image bytes for Core AI file payload.
			'data'      => base64_encode( $contents ),
		);
	}

	/** @param array<string, scalar> $debug Debug context. */
	private function with_debug_data( WP_Error $error, array $debug ): WP_Error {
		if ( 'local' !== wp_get_environment_type() ) {
			return $error;
		}

		$raw_data = $error->get_error_data();
		$data     = is_array( $raw_data ) ? $raw_data : array();
		$merged   = array_merge(
			$this->core_ai->get_debug_meta(),
			array(
				'selected_provider' => $this->settings->string( 'ai_provider' ),
				'selected_model'    => $this->settings->string( 'ai_model' ),
			),
			$debug
		);
		if ( isset( $data['status'] ) && is_scalar( $data['status'] ) ) {
			$merged['status'] = $data['status'];
		}

		$parts = array();
		foreach ( array( 'stage', 'provider', 'selected_provider', 'selected_model', 'attempt', 'elapsed_ms', 'status', 'response_length' ) as $key ) {
			if ( ! array_key_exists( $key, $merged ) || '' === (string) $merged[ $key ] ) {
				continue;
			}
			$label = match ( $key ) {
				'selected_model' => 'model',
				'elapsed_ms'     => 'elapsed',
				default          => $key,
			};
			$parts[] = $label . ': ' . $merged[ $key ] . ( 'elapsed_ms' === $key ? 'ms' : '' );
		}

		$data['debug']         = $merged;
		$data['debug_summary'] = implode( ', ', $parts );

		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	private function parse_json_value( string $result ): string|WP_Error {
		$result = preg_replace( '/^```(?:json)?\s*\n?|\n?```\s*$/', '', trim( $result ) ) ?? trim( $result );
		$data   = json_decode( $result, true );

		if ( is_array( $data ) && array_key_exists( 'value', $data ) && ( is_scalar( $data['value'] ) || null === $data['value'] ) ) {
			return trim( (string) $data['value'] );
		}
		if ( JSON_ERROR_NONE === json_last_error() && ( is_scalar( $data ) || null === $data ) ) {
			return trim( (string) $data );
		}
		if ( '' !== $result ) {
			return $result;
		}

		return new WP_Error( 'pwai_json_parse_error', 'Failed to extract generated text from the AI response.', array( 'status' => 502 ) );
	}

	/** @param array{type: string, key?: string, post_id?: int, user_id?: int} $target Target configuration. */
	private function handle_target( string $value, array $target ): string|WP_Error {
		$type = is_string( $target['type'] ?? null ) ? $target['type'] : 'return';
		if ( 'return' === $type ) {
			return $value;
		}

		$key = is_string( $target['key'] ?? null ) ? $target['key'] : '';
		if ( '' === $key ) {
			return new WP_Error( 'pwai_missing_target_key', 'The "key" parameter is required for storage targets.' );
		}

		if ( 'option' === $type ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'pwai_insufficient_permissions', 'You do not have permission to write to options.' );
			}
			$option_key = sanitize_key( $key );
			if ( '' === $option_key ) {
				return new WP_Error( 'pwai_missing_target_key', 'The "key" parameter is required for storage targets.' );
			}
			update_option( $option_key, $value, false );

			return $value;
		}

		if ( 'post_meta' === $type || 'user_meta' === $type ) {
			$is_post = 'post_meta' === $type;
			$id_key  = $is_post ? 'post_id' : 'user_id';
			$id      = is_numeric( $target[ $id_key ] ?? null ) ? absint( $target[ $id_key ] ) : 0;

			if ( 0 === $id ) {
				return new WP_Error( 'pwai_missing_target_' . $id_key, sprintf( 'The "%s" parameter is required for %s targets.', $id_key, $type ) );
			}
			if ( ! current_user_can( $is_post ? 'edit_post' : 'edit_user', $id ) ) {
				return new WP_Error( 'pwai_insufficient_permissions', $is_post ? 'You do not have permission to edit this post.' : 'You do not have permission to edit this user.' );
			}

			if ( $is_post ) {
				update_post_meta( $id, $key, wp_slash( $value ) );
			} else {
				update_user_meta( $id, $key, wp_slash( $value ) );
			}

			return $value;
		}

		return new WP_Error( 'pwai_invalid_target_type', sprintf( 'Unknown target type: "%s".', $type ) );
	}
}
