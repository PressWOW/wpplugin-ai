<?php
/**
 * Bulk Edit integration.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

/**
 * Adds AI generate buttons to PressWOW Bulk Edit table cells.
 */
class Bulk_Edit implements Integration_Interface {

	/** @var array<string, string> */
	private const CORE_FIELD_TEMPLATES = array(
		'post_title'   => 'field-post-title',
		'post_excerpt' => 'field-excerpt',
		'post_name'    => 'field-slug',
	);

	public function is_active(): bool {
		return defined( 'PWBULK_VERSION' );
	}

	public function register_hooks(): void {
		add_action( 'pwbulk_after_field_input', array( $this, 'maybe_render_button' ), 10, 2 );
	}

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

		if ( ! empty( $field['ai'] ) && ! empty( $field['ai_template_path'] ) && is_scalar( $field['ai_template_path'] ) ) {
			$template_path = (string) $field['ai_template_path'];
		} elseif ( ! empty( $field['ai'] ) && ! empty( $field['ai_prompt'] ) && is_scalar( $field['ai_prompt'] ) ) {
			$prompt = (string) $field['ai_prompt'];
		} elseif ( 'post_field' === $raw_type && is_string( $raw_key ) ) {
			$template = self::CORE_FIELD_TEMPLATES[ $raw_key ] ?? '';
		} elseif ( 'attachment' === $post->post_type && '_wp_attachment_image_alt' === $raw_key ) {
			$template = 'field-alt-text';
			$image    = $post->ID;
		}

		if ( '' === $prompt && '' === $template && '' === $template_path ) {
			return;
		}

		pwai_render_field_button(
			array(
				'post_id'       => $post->ID,
				'prompt'        => $prompt,
				'template'      => $template,
				'template_path' => $template_path,
				'target'        => sprintf(
					'[data-post-id="%d"][data-field-key="%s"][data-field-type="%s"]',
					$post->ID,
					sanitize_key( is_string( $raw_key ) ? $raw_key : '' ),
					sanitize_key( is_string( $raw_type ) ? $raw_type : 'post_field' )
				),
				'image'         => $image,
			)
		);
	}
}
