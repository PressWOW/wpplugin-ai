<?php
/**
 * REST controller for per-post AI field generation.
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
 * Exposes `POST pwai/v1/field-generate`.
 */
class Field_Generate_Controller {

	public function __construct(
		private readonly AI_Pipeline $pipeline,
	) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		$opt_str = static fn( string $cb ): array => array(
			'required'          => false,
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => $cb,
		);

		register_rest_route(
			'pwai/v1',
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
					'prompt'        => $opt_str( 'sanitize_text_field' ),
					'template'      => $opt_str( 'sanitize_key' ),
					'template_path' => $opt_str( 'sanitize_text_field' ),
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

	public function check_permission( WP_REST_Request $request ): bool {
		$raw_post = $request->get_param( 'post_id' );
		$raw_img  = $request->get_param( 'image' );

		return AI_Pipeline::can_generate_field(
			is_numeric( $raw_post ) ? absint( $raw_post ) : 0,
			is_numeric( $raw_img ) ? absint( $raw_img ) : 0
		);
	}

	public function handle_field_generate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$raw_post = $request->get_param( 'post_id' );
		$raw_img  = $request->get_param( 'image' );

		$result = $this->pipeline->generate_field(
			is_numeric( $raw_post ) ? absint( $raw_post ) : 0,
			is_string( $request->get_param( 'prompt' ) ) ? $request->get_param( 'prompt' ) : '',
			is_string( $request->get_param( 'template' ) ) ? $request->get_param( 'template' ) : '',
			is_string( $request->get_param( 'template_path' ) ) ? $request->get_param( 'template_path' ) : '',
			is_numeric( $raw_img ) ? absint( $raw_img ) : 0
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'value' => $result ) );
	}
}
