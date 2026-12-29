<?php
/**
 * REST controller for AI content generation, URL fetching, and language copying.
 *
 * @package PressWOW\AI\REST
 */

declare( strict_types=1 );

namespace PressWOW\AI\REST;

use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Services\Content_Fetcher;
use PressWOW\AI\Services\Multilingual_Bridge;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST endpoints under `pwai/v1`: `/generate`, `/copy-language`, `/fetch-urls`.
 */
class Generate_Controller {

	private const REST_NAMESPACE = 'pwai/v1';

	public function __construct(
		private readonly Content_Fetcher $content_fetcher,
		private readonly Multilingual_Bridge $multilingual,
		private readonly AI_Pipeline $pipeline,
		private readonly Settings_Repository $settings,
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$admin_only = static fn(): bool => current_user_can( 'manage_options' );
		$lang_arg   = array(
			'required'          => false,
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => 'sanitize_key',
		);
		$req_key    = array(
			'required'          => true,
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_key',
		);

		$routes = array(
			'/generate'      => array(
				'callback' => array( $this, 'handle_generate' ),
				'args'     => array(
					'field'    => $req_key,
					'language' => $lang_arg,
				),
			),
			'/copy-language' => array(
				'callback' => array( $this, 'handle_copy_language' ),
				'args'     => array(
					'from_lang' => $req_key,
					'to_lang'   => $req_key,
				),
			),
			'/fetch-urls'    => array(
				'callback' => array( $this, 'handle_fetch_urls' ),
				'args'     => array(
					'urls'     => array(
						'required'          => true,
						'type'              => 'array',
						'items'             => array( 'type' => 'string' ),
						'sanitize_callback' => fn( mixed $urls ): array => $this->settings->extract_urls( $urls ),
					),
					'language' => $lang_arg,
				),
			),
		);

		foreach ( $routes as $route => $config ) {
			register_rest_route(
				self::REST_NAMESPACE,
				$route,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => $config['callback'],
					'permission_callback' => $admin_only,
					'args'                => $config['args'],
				)
			);
		}
	}

	public function handle_generate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$field    = is_string( $request->get_param( 'field' ) ) ? $request->get_param( 'field' ) : '';
		$language = is_string( $request->get_param( 'language' ) ) ? $request->get_param( 'language' ) : '';

		if ( 'all' !== $field && ! in_array( $field, Settings_Repository::CONTEXT_TEXT_FIELDS, true ) ) {
			return new WP_Error( 'pwai_invalid_field', __( 'Invalid field name.', 'presswow-ai' ), array( 'status' => 400 ) );
		}

		if ( '' !== $language && ! $this->multilingual->is_registered_language( $language ) ) {
			return $this->invalid_language_error();
		}

		$context = '' !== $language ? array( 'language' => $language ) : array();
		$fields  = 'all' === $field ? Settings_Repository::CONTEXT_TEXT_FIELDS : array( $field );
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

		return new WP_REST_Response( 'all' === $field ? array( 'fields' => $results ) : array( 'value' => $results[ $field ] ) );
	}

	public function handle_copy_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->multilingual->is_active() ) {
			return new WP_Error( 'pwai_multilingual_inactive', __( 'No supported multilingual provider is active.', 'presswow-ai' ), array( 'status' => 400 ) );
		}

		$from_lang = is_string( $request->get_param( 'from_lang' ) ) ? $request->get_param( 'from_lang' ) : '';
		$to_lang   = is_string( $request->get_param( 'to_lang' ) ) ? $request->get_param( 'to_lang' ) : '';

		if ( ! $this->multilingual->is_registered_language( $from_lang ) || ! $this->multilingual->is_registered_language( $to_lang ) ) {
			return $this->invalid_language_error();
		}

		$this->multilingual->copy_from_language( $from_lang, $to_lang );

		return new WP_REST_Response( array( 'success' => true ) );
	}

	public function handle_fetch_urls( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$urls     = is_array( $request->get_param( 'urls' ) ) ? $request->get_param( 'urls' ) : array();
		$language = is_string( $request->get_param( 'language' ) ) ? $request->get_param( 'language' ) : '';

		if ( '' !== $language && ! $this->multilingual->is_registered_language( $language ) ) {
			return $this->invalid_language_error();
		}

		$results          = array();
		$content_language = '' !== $language && $this->multilingual->is_active() ? $language : '';
		$stored           = $this->settings->url_content( $content_language );

		foreach ( $urls as $url ) {
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}

			$fetched = $this->content_fetcher->fetch_text_result( $url );
			if ( is_wp_error( $fetched ) || '' === $fetched ) {
				$results[ $url ] = array(
					'text'       => '',
					'fetched_at' => '',
					'error'      => is_wp_error( $fetched ) ? $fetched->get_error_message() : __( 'Could not fetch content from this URL.', 'presswow-ai' ),
				);
				continue;
			}

			$fetched_at      = gmdate( 'c' );
			$results[ $url ] = array(
				'text'       => $fetched,
				'fetched_at' => $fetched_at,
				'error'      => '',
			);
			$stored[ $url ]  = array(
				'text'       => $fetched,
				'fetched_at' => $fetched_at,
			);
		}

		$this->settings->update_url_content( $stored, $content_language );

		return new WP_REST_Response( array( 'results' => $results ) );
	}

	private function invalid_language_error(): WP_Error {
		return new WP_Error( 'pwai_invalid_language', __( 'Invalid language slug.', 'presswow-ai' ), array( 'status' => 400 ) );
	}
}
