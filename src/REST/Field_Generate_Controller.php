<?php
/**
 * REST controller for AI field generation on posts.
 *
 * Handles per-field AI generation requests triggered by field-level
 * "Generate" buttons in the post editor.
 *
 * @package PressWOW\AI\REST
 */

declare( strict_types=1 );

namespace PressWOW\AI\REST;

use PressWOW\AI\Prompts\AI_Pipeline;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * REST controller for AI field generation on individual posts.
 *
 * Provides a single POST route:
 * - `pwai/v1/field-generate` — generate a value for an editor field using
 *   post context (title, content, excerpt) combined with global AI context.
 *
 * Unlike Generate_Controller (which requires `manage_options` and works
 * with example URLs), this controller checks `edit_post` on the specific
 * post and builds its prompt from the post's own content.
 */
class Field_Generate_Controller {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	private const REST_NAMESPACE = 'pwai/v1';

	/**
	 * Constructor.
	 *
	 * @param AI_Pipeline $pipeline AI pipeline service.
	 */
	public function __construct(
		private readonly AI_Pipeline $pipeline,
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
			'/field-generate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_field_generate' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'post_id'       => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'prompt'        => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'template'      => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
					'template_path' => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'image'         => array(
						'required'          => false,
						'type'              => 'integer',
						'minimum'           => 0,
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for the field-generate route.
	 *
	 * Checks that the current user can edit the specific post referenced
	 * in the request.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return bool True if the user can edit the post, false otherwise.
	 */
	public function check_permission( WP_REST_Request $request ): bool {
		$raw_post_id = $request->get_param( 'post_id' );
		$post_id     = is_numeric( $raw_post_id ) ? absint( $raw_post_id ) : 0;

		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		$raw_image = $request->get_param( 'image' );
		$image     = is_numeric( $raw_image ) ? absint( $raw_image ) : 0;

		if ( $image > 0 ) {
			if ( 'attachment' !== get_post_type( $image ) ) {
				return false;
			}

			if ( ! current_user_can( 'read_post', $image ) && ! current_user_can( 'edit_post', $image ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Handle an AI field generation request.
	 *
	 * Delegates to the AI pipeline using either a path-based template,
	 * a named template, or a bare prompt (in that order of precedence).
	 * Returns the generated value.
	 *
	 * @param WP_REST_Request $request REST request object.
	 * @return WP_REST_Response|WP_Error Generated value or error.
	 */
	public function handle_field_generate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw_post_id       = $request->get_param( 'post_id' );
		$raw_prompt        = $request->get_param( 'prompt' );
		$raw_template      = $request->get_param( 'template' );
		$raw_template_path = $request->get_param( 'template_path' );
		$raw_image         = $request->get_param( 'image' );

		$result = $this->pipeline->generate_field(
			is_numeric( $raw_post_id ) ? absint( $raw_post_id ) : 0,
			is_string( $raw_prompt ) ? $raw_prompt : '',
			is_string( $raw_template ) ? $raw_template : '',
			is_string( $raw_template_path ) ? $raw_template_path : '',
			is_numeric( $raw_image ) ? absint( $raw_image ) : 0
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'value' => $result ) );
	}
}
