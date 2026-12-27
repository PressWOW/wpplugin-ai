<?php
/**
 * WordPress Abilities API registration for PressWOW AI.
 *
 * @package PressWOW\AI\Abilities
 */

declare( strict_types=1 );

namespace PressWOW\AI\Abilities;

use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Services\Core_AI_Service;
use WP_Error;

/**
 * Registers PressWOW AI abilities using the WordPress 7.2 Abilities API.
 */
final class Abilities_Registrar {

	/**
	 * Constructor.
	 *
	 * @param AI_Pipeline         $pipeline AI generation pipeline.
	 * @param Core_AI_Service     $core_ai  Core AI service.
	 * @param Settings_Repository $settings Settings repository.
	 */
	public function __construct(
		private readonly AI_Pipeline $pipeline,
		private readonly Core_AI_Service $core_ai,
		private readonly Settings_Repository $settings,
	) {}

	/**
	 * Register the PressWOW AI ability category.
	 *
	 * @return void
	 */
	public function register_categories(): void {
		wp_register_ability_category(
			'presswow-ai',
			array(
				'label'       => __( 'PressWOW AI', 'presswow-ai' ),
				'description' => __( 'AI field generation and Core AI provider status.', 'presswow-ai' ),
			)
		);
	}

	/**
	 * Register PressWOW AI abilities.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		wp_register_ability(
			'presswow-ai/get-provider-status',
			array(
				'label'                 => __( 'Get AI Provider Status', 'presswow-ai' ),
				'description'           => __( 'Returns Core AI availability, selected provider/model, and local connector status.', 'presswow-ai' ),
				'category'              => 'presswow-ai',
				'input_schema'          => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'properties'           => array(
						'ai_available'      => array( 'type' => 'boolean' ),
						'selected_provider' => array( 'type' => 'string' ),
						'selected_model'    => array( 'type' => 'string' ),
						'providers'         => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'                  => array( 'type' => 'string' ),
									'name'                => array( 'type' => 'string' ),
									'key_source'          => array( 'type' => 'string' ),
									'provider_registered' => array( 'type' => 'boolean' ),
									'provider_configured' => array( 'type' => 'boolean' ),
								),
								'additionalProperties' => false,
							),
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'      => array( $this, 'execute_get_provider_status' ),
				'required_capabilities' => array( 'manage_options' ),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);

		wp_register_ability(
			'presswow-ai/generate-field',
			array(
				'label'                 => __( 'Generate AI Field Content', 'presswow-ai' ),
				'description'           => __( 'Generates text for a post field using PressWOW AI context and prompt templates.', 'presswow-ai' ),
				'category'              => 'presswow-ai',
				'input_schema'          => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'       => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Target post ID for context.', 'presswow-ai' ),
						),
						'prompt'        => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Instruction prompt text.', 'presswow-ai' ),
						),
						'template'      => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Registered prompt template slug.', 'presswow-ai' ),
						),
						'template_path' => array(
							'type'        => 'string',
							'default'     => '',
							'description' => __( 'Slash-prefixed template path relative to WP_CONTENT_DIR without .md.', 'presswow-ai' ),
						),
						'image'         => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
							'description' => __( 'Optional image attachment ID.', 'presswow-ai' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'         => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array( 'type' => 'integer' ),
						'value'   => array( 'type' => 'string' ),
					),
					'additionalProperties' => false,
				),
				'execute_callback'      => array( $this, 'execute_generate_field' ),
				'permission_callback'   => array( $this, 'check_generate_field_permission' ),
				'required_capabilities' => array( 'edit_posts' ),
				'meta'                  => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => false,
					),
					'public'       => true,
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Execute callback for `presswow-ai/get-provider-status`.
	 *
	 * @return array{
	 *     ai_available: bool,
	 *     selected_provider: string,
	 *     selected_model: string,
	 *     providers: list<array{id: string, name: string, key_source: string, provider_registered: bool, provider_configured: bool}>
	 * }
	 */
	public function execute_get_provider_status(): array {
		$providers = array();

		foreach ( $this->core_ai->get_provider_statuses() as $status ) {
			$providers[] = array(
				'id'                  => $status['id'],
				'name'                => $status['name'],
				'key_source'          => $status['key_source'],
				'provider_registered' => $status['provider_registered'],
				'provider_configured' => $status['provider_configured'],
			);
		}

		return array(
			'ai_available'      => $this->core_ai->is_text_generation_available(),
			'selected_provider' => $this->settings->string( 'ai_provider' ),
			'selected_model'    => $this->settings->string( 'ai_model' ),
			'providers'         => $providers,
		);
	}

	/**
	 * Check per-post editing capability for `presswow-ai/generate-field`.
	 *
	 * @param mixed $input Validated input array or null during schema listing.
	 * @return bool
	 */
	public function check_generate_field_permission( mixed $input = null ): bool {
		if ( is_array( $input ) ) {
			if ( isset( $input['post_id'] ) ) {
				$post_id = is_numeric( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
				if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
					return false;
				}
			} elseif ( ! current_user_can( 'edit_posts' ) ) {
				return false;
			}

			$image = isset( $input['image'] ) && is_numeric( $input['image'] ) ? absint( $input['image'] ) : 0;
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

		return current_user_can( 'edit_posts' );
	}

	/**
	 * Execute callback for `presswow-ai/generate-field`.
	 *
	 * @param mixed $input Validated ability input.
	 * @return array{post_id: int, value: string}|WP_Error
	 */
	public function execute_generate_field( mixed $input = null ): array|WP_Error {
		$input         = is_array( $input ) ? $input : array();
		$post_id       = is_numeric( $input['post_id'] ?? null ) ? absint( $input['post_id'] ) : 0;
		$prompt        = is_string( $input['prompt'] ?? null ) ? $input['prompt'] : '';
		$template      = is_string( $input['template'] ?? null ) ? $input['template'] : '';
		$template_path = is_string( $input['template_path'] ?? null ) ? $input['template_path'] : '';
		$image         = is_numeric( $input['image'] ?? null ) ? absint( $input['image'] ) : 0;

		$result = $this->pipeline->generate_field( $post_id, $prompt, $template, $template_path, $image );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'post_id' => $post_id,
			'value'   => $result,
		);
	}
}
