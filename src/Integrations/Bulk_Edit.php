<?php
/**
 * Bulk Edit integration.
 *
 * Adds AI generate buttons to the PressWOW Bulk Edit table cells
 * for fields that have AI generation enabled.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

/**
 * PressWOW Bulk Edit AI button integration.
 */
class Bulk_Edit implements Integration_Interface {

	/**
	 * Template names for core post fields.
	 *
	 * @var array<string, string>
	 */
	private const CORE_FIELD_TEMPLATES = array(
		'post_title'   => 'field-post-title',
		'post_excerpt' => 'field-excerpt',
		'post_name'    => 'field-slug',
	);

	/**
	 * Whether this integration is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return defined( 'PWBULK_VERSION' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'pwbulk_after_field_input', array( $this, 'maybe_render_button' ), 10, 2 );
	}

	/**
	 * Render an AI button if the field supports it.
	 *
	 * @param mixed $post  The post object.
	 * @param mixed $field The field definition.
	 * @return void
	 */
	public function maybe_render_button( mixed $post, mixed $field ): void {
		if ( ! $post instanceof \WP_Post || ! is_array( $field ) ) {
			return;
		}

		$prompt        = '';
		$template      = '';
		$template_path = '';
		$image         = 0;
		$raw_key       = $field['key'] ?? '';
		$raw_type      = $field['field_type'] ?? 'post_field';

		// Custom field with explicit AI settings (template_path takes precedence over prompt).
		if ( ! empty( $field['ai'] ) && ! empty( $field['ai_template_path'] ) && is_scalar( $field['ai_template_path'] ) ) {
			$template_path = (string) $field['ai_template_path'];
		} elseif ( ! empty( $field['ai'] ) && ! empty( $field['ai_prompt'] ) && is_scalar( $field['ai_prompt'] ) ) {
			$prompt = (string) $field['ai_prompt'];
		} elseif ( 'post_field' === $raw_type && is_string( $raw_key ) ) {
			// Core post fields use named templates.
			$template = self::CORE_FIELD_TEMPLATES[ $raw_key ] ?? '';
		} elseif ( 'attachment' === $post->post_type && '_wp_attachment_image_alt' === $raw_key ) {
			// Attachment alt text: use the image-aware alt text template.
			$template = 'field-alt-text';
			$image    = $post->ID;
		}

		if ( '' === $prompt && '' === $template && '' === $template_path ) {
			return;
		}

		$field_type = sanitize_key( is_string( $raw_type ) ? $raw_type : 'post_field' );
		$field_key  = sanitize_key( is_string( $raw_key ) ? $raw_key : '' );
		$target     = sprintf(
			'[data-post-id="%d"][data-field-key="%s"][data-field-type="%s"]',
			$post->ID,
			$field_key,
			$field_type
		);

		pwai_render_field_button(
			array(
				'post_id'       => $post->ID,
				'prompt'        => $prompt,
				'template'      => $template,
				'template_path' => $template_path,
				'target'        => $target,
				'image'         => $image,
			)
		);
	}
}
