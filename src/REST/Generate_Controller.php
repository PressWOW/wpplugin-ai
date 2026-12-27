<?php
/**
 * REST controller for AI content generation.
 *
 * Handles generate requests from the admin JavaScript.
 *
 * @package PressWOW\AI\REST
 */

declare( strict_types=1 );

namespace PressWOW\AI\REST;

use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Services\Content_Fetcher;
use PressWOW\AI\Services\Multilingual_Bridge;
use PressWOW\AI\Options\Settings_Repository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for AI generation endpoints.
 *
 * Provides endpoints:
 * - `pwai/v1/generate`       — generate content for one or all fields.
 * - `pwai/v1/fetch-urls`     — fetch and store content from example URLs.
 * - `pwai/v1/copy-language`  — copy all multilingual field values between languages.
 */
class Generate_Controller {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	private const REST_NAMESPACE = 'pwai/v1';

	/**
	 * Constructor.
	 *
	 * @param Content_Fetcher     $content_fetcher Content fetcher service.
	 * @param Multilingual_Bridge $multilingual    Multilingual bridge service.
	 * @param AI_Pipeline         $pipeline        AI generation pipeline.
	 * @param Settings_Repository $settings        Settings repository.
	 */
	public function __construct(
		private readonly Content_Fetcher $content_fetcher,
		private readonly Multilingual_Bridge $multilingual,
		private readonly AI_Pipeline $pipeline,
		private readonly Settings_Repository $settings,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/generate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_generate' ),
				'permission_callback' => fn(): bool => current_user_can( 'manage_options' ),
				'args'                => array(
					'field'    => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'language' => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/copy-language',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_copy_language' ),
				'permission_callback' => fn(): bool => current_user_can( 'manage_options' ),
				'args'                => array(
					'from_lang' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'to_lang'   => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/fetch-urls',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_fetch_urls' ),
				'permission_callback' => fn(): bool => current_user_can( 'manage_options' ),
				'args'                => array(
					'urls'     => array(
						'required'          => true,
						'type'              => 'array',
						'items'             => array( 'type' => 'string' ),
						'sanitize_callback' => static function ( mixed $urls ): array {
							if ( ! is_array( $urls ) ) {
								return array();
							}

							$sanitized = array();
							foreach ( $urls as $url ) {
								if ( is_string( $url ) ) {
									$sanitized[] = esc_url_raw( $url );
								}
							}

							return $sanitized;
						},
					),
					'language' => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);
	}

	/**
	 * Allowed field names for AI content generation.
	 *
	 * @var array<int, string>
	 */
	private const ALLOWED_FIELDS = array(
		'audience',
		'identity',
		'brand_voice',
		'key_terms',
		'offerings',
		'anti_voice',
	);

	/**
	 * Handle an AI content generation request.
	 *
	 * Delegates to the AI pipeline which resolves prompt templates,
	 * assembles context, and calls the WordPress Core AI Client.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Generated content or error.
	 */
	public function handle_generate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw_field    = $request->get_param( 'field' );
		$raw_language = $request->get_param( 'language' );
		$field        = is_string( $raw_field ) ? $raw_field : '';
		$language     = is_string( $raw_language ) ? $raw_language : '';

		if ( 'all' !== $field && ! in_array( $field, self::ALLOWED_FIELDS, true ) ) {
			return new WP_Error(
				'pwai_invalid_field',
				__( 'Invalid field name.', 'presswow-ai' ),
				array( 'status' => 400 )
			);
		}

		if ( '' !== $language && ! $this->multilingual->is_registered_language( $language ) ) {
			return $this->invalid_language_error();
		}

		$context = '' !== $language ? array( 'language' => $language ) : array();

		$fields = 'all' === $field ? self::ALLOWED_FIELDS : array( $field );

		$results = array();

		foreach ( $fields as $field_name ) {
			$result = $this->pipeline->run(
				array(
					'template' => 'generate-' . str_replace( '_', '-', $field_name ),
					'context'  => $context,
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$results[ $field_name ] = $result;
		}

		if ( 'all' === $field ) {
			return new WP_REST_Response( array( 'fields' => $results ) );
		}

		return new WP_REST_Response( array( 'value' => $results[ $field ] ) );
	}

	/**
	 * Handle a copy-language request.
	 *
	 * Copies all multilingual field values from one language to another
	 * using the active multilingual provider.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Success response or error.
	 */
	public function handle_copy_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->multilingual->is_active() ) {
			return new WP_Error(
				'pwai_polylang_inactive',
				__( 'No supported multilingual provider is active.', 'presswow-ai' ),
				array( 'status' => 400 )
			);
		}

		$raw_from  = $request->get_param( 'from_lang' );
		$raw_to    = $request->get_param( 'to_lang' );
		$from_lang = is_string( $raw_from ) ? $raw_from : '';
		$to_lang   = is_string( $raw_to ) ? $raw_to : '';

		if ( ! $this->multilingual->is_registered_language( $from_lang ) || ! $this->multilingual->is_registered_language( $to_lang ) ) {
			return $this->invalid_language_error();
		}

		$this->multilingual->copy_from_language( $from_lang, $to_lang );

		return new WP_REST_Response( array( 'success' => true ) );
	}

	/**
	 * Handle a fetch-urls request.
	 *
	 * Fetches content from the supplied URLs, stores the results in an option
	 * (keyed by language when a supported multilingual provider is active), and
	 * returns per-URL results.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Per-URL fetch results or validation error.
	 */
	public function handle_fetch_urls( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw_urls     = $request->get_param( 'urls' );
		$raw_language = $request->get_param( 'language' );
		$urls         = is_array( $raw_urls ) ? $raw_urls : array();
		$language     = is_string( $raw_language ) ? $raw_language : '';
		$results      = array();

		if ( '' !== $language && ! $this->multilingual->is_registered_language( $language ) ) {
			return $this->invalid_language_error();
		}

		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}

			$fetch_result = $this->content_fetcher->fetch_text_result( $url );

			if ( is_wp_error( $fetch_result ) ) {
				$results[ $url ] = array(
					'text'       => '',
					'fetched_at' => '',
					'error'      => $fetch_result->get_error_message(),
				);
				continue;
			}

			if ( '' === $fetch_result ) {
				$results[ $url ] = array(
					'text'       => '',
					'fetched_at' => '',
					'error'      => __( 'Could not fetch content from this URL.', 'presswow-ai' ),
				);
				continue;
			}

			$results[ $url ] = array(
				'text'       => $fetch_result,
				'fetched_at' => gmdate( 'c' ),
				'error'      => '',
			);
		}

		// Merge successful fetches into stored content.
		$content_language = '' !== $language && $this->multilingual->is_active() ? $language : '';
		$stored           = $this->settings->url_content( $content_language );

		foreach ( $results as $url => $data ) {
			if ( '' !== $data['text'] ) {
				$stored[ $url ] = array(
					'text'       => $data['text'],
					'fetched_at' => $data['fetched_at'],
				);
			}
		}

		$this->settings->update_url_content( $stored, $content_language );

		return new WP_REST_Response( array( 'results' => $results ) );
	}

	/** Create the shared invalid-language response. */
	private function invalid_language_error(): WP_Error {
		return new WP_Error(
			'pwai_invalid_language',
			__( 'Invalid language slug.', 'presswow-ai' ),
			array( 'status' => 400 )
		);
	}
}
