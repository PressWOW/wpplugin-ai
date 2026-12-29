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

	public function __construct(
		private readonly AI_Pipeline $pipeline,
		private readonly Core_AI_Service $core_ai,
		private readonly Settings_Repository $settings,
	) {}

	public function register_categories(): void {
		wp_register_ability_category(
			'presswow-ai',
			array(
				'label'       => __( 'PressWOW AI', 'presswow-ai' ),
				'description' => __( 'AI field generation and Core AI provider status.', 'presswow-ai' ),
			)
		);
	}

	public function register_abilities(): void {
		$this->register(
			'presswow-ai/get-provider-status',
			__( 'Get AI Provider Status', 'presswow-ai' ),
			__( 'Returns Core AI availability, selected provider/model, and local connector status.', 'presswow-ai' ),
			self::object_schema( array(), array( 'default' => array() ) ),
			self::object_schema(
				array(
					'ai_available'      => array( 'type' => 'boolean' ),
					'selected_provider' => array( 'type' => 'string' ),
					'selected_model'    => array( 'type' => 'string' ),
					'providers'         => array(
						'type'  => 'array',
						'items' => self::object_schema(
							array(
								'id'                  => array( 'type' => 'string' ),
								'name'                => array( 'type' => 'string' ),
								'key_source'          => array( 'type' => 'string' ),
								'provider_registered' => array( 'type' => 'boolean' ),
								'provider_configured' => array( 'type' => 'boolean' ),
							)
						),
					),
				)
			),
			array( $this, 'execute_get_provider_status' ),
			array( 'manage_options' ),
			true
		);

		$this->register(
			'presswow-ai/generate-field',
			__( 'Generate AI Field Content', 'presswow-ai' ),
			__( 'Generates text for a post field using PressWOW AI context and prompt templates.', 'presswow-ai' ),
			self::object_schema(
				array(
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
				array( 'required' => array( 'post_id' ) )
			),
			self::object_schema(
				array(
					'post_id' => array( 'type' => 'integer' ),
					'value'   => array( 'type' => 'string' ),
				)
			),
			array( $this, 'execute_generate_field' ),
			array( 'edit_posts' ),
			false,
			array( $this, 'check_generate_field_permission' )
		);
	}

	/**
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
			unset( $status['setting_name'] );
			$providers[] = $status;
		}

		return array(
			'ai_available'      => $this->core_ai->is_text_generation_available(),
			'selected_provider' => $this->settings->string( 'ai_provider' ),
			'selected_model'    => $this->settings->string( 'ai_model' ),
			'providers'         => $providers,
		);
	}

	public function check_generate_field_permission( mixed $input = null ): bool {
		if ( ! is_array( $input ) ) {
			return current_user_can( 'edit_posts' );
		}

		$has_post = isset( $input['post_id'] );
		$post_id  = $has_post && is_numeric( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$image    = isset( $input['image'] ) && is_numeric( $input['image'] ) ? absint( $input['image'] ) : 0;

		return AI_Pipeline::can_generate_field( $post_id, $image, $has_post );
	}

	/** @return array{post_id: int, value: string}|WP_Error */
	public function execute_generate_field( mixed $input = null ): array|WP_Error {
		$input   = is_array( $input ) ? $input : array();
		$post_id = is_numeric( $input['post_id'] ?? null ) ? absint( $input['post_id'] ) : 0;
		$result  = $this->pipeline->generate_field(
			$post_id,
			is_string( $input['prompt'] ?? null ) ? $input['prompt'] : '',
			is_string( $input['template'] ?? null ) ? $input['template'] : '',
			is_string( $input['template_path'] ?? null ) ? $input['template_path'] : '',
			is_numeric( $input['image'] ?? null ) ? absint( $input['image'] ) : 0
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'post_id' => $post_id,
			'value'   => $result,
		);
	}

	/**
	 * @param array<string, mixed> $input_schema  Input JSON schema.
	 * @param array<string, mixed> $output_schema Output JSON schema.
	 * @param array<int, string>   $capabilities  Required capabilities.
	 */
	private function register(
		string $name,
		string $label,
		string $description,
		array $input_schema,
		array $output_schema,
		callable $execute_callback,
		array $capabilities,
		bool $idempotent,
		?callable $permission_callback = null,
	): void {
		$args = array(
			'label'                 => $label,
			'description'           => $description,
			'category'              => 'presswow-ai',
			'input_schema'          => $input_schema,
			'output_schema'         => $output_schema,
			'execute_callback'      => $execute_callback,
			'required_capabilities' => $capabilities,
			'meta'                  => array(
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => $idempotent,
				),
				'public'       => true,
				'show_in_rest' => true,
			),
		);
		if ( null !== $permission_callback ) {
			$args['permission_callback'] = $permission_callback;
		}

		wp_register_ability( $name, $args );
	}

	/**
	 * @param array<string, mixed> $properties Object properties.
	 * @param array<string, mixed> $extra      Additional schema keys.
	 * @return array<string, mixed>
	 */
	private static function object_schema( array $properties, array $extra = array() ): array {
		return array_merge(
			array(
				'type'                 => 'object',
				'properties'           => $properties,
				'additionalProperties' => false,
			),
			$extra
		);
	}
}
