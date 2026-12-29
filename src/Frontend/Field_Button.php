<?php
/**
 * AI field button renderer.
 *
 * @package PressWOW\AI\Frontend
 */

declare( strict_types=1 );

namespace PressWOW\AI\Frontend;

use PressWOW\AI\Plugin;
use PressWOW\AI\Services\Core_AI_Service;

/**
 * Renders admin AI field buttons and enqueues their assets once per request.
 */
class Field_Button {

	private static bool $assets_enqueued = false;

	/**
	 * @param array{post_id?: int|string, prompt?: string, template?: string, template_path?: string, target?: string, image?: int|string} $args Button arguments.
	 */
	public static function render( array $args ): void {
		$post_id       = is_numeric( $args['post_id'] ?? null ) ? absint( $args['post_id'] ) : 0;
		$prompt        = is_string( $args['prompt'] ?? null ) ? $args['prompt'] : '';
		$template      = is_string( $args['template'] ?? null ) ? $args['template'] : '';
		$template_path = is_string( $args['template_path'] ?? null ) ? $args['template_path'] : '';
		$target        = is_string( $args['target'] ?? null ) ? $args['target'] : '';
		$image         = is_numeric( $args['image'] ?? null ) ? absint( $args['image'] ) : 0;

		if ( '' === $target || ( '' === $template_path && '' === $prompt && '' === $template ) ) {
			return;
		}

		$core_ai = Plugin::instance()->get_service( 'core_ai' );
		if ( ! $core_ai instanceof Core_AI_Service || ! $core_ai->is_text_generation_available() ) {
			return;
		}

		self::enqueue_assets();

		$label = __( 'Generate with AI', 'presswow-ai' );
		printf(
			'<button type="button" class="button button-secondary pwai-field-btn" data-pwai-post-id="%d" data-pwai-prompt="%s" data-pwai-template="%s" data-pwai-template-path="%s" data-pwai-target="%s" data-pwai-image="%d" title="%s" aria-label="%s"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span></button>',
			absint( $post_id ),
			esc_attr( $prompt ),
			esc_attr( $template ),
			esc_attr( $template_path ),
			esc_attr( $target ),
			absint( $image ),
			esc_attr( $label ),
			esc_attr( $label )
		);
	}

	private static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) {
			return;
		}

		self::$assets_enqueued = true;

		wp_enqueue_style( 'pwai-field-button', PWAI_URL . 'assets/css/pwai-field-button.css', array( 'dashicons', 'wp-theme' ), PWAI_VERSION );
		wp_enqueue_script(
			'pwai-field-button',
			PWAI_URL . 'assets/js/pwai-field-button.js',
			array(),
			PWAI_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'pwai-field-button',
			'pwaiFieldButton',
			array(
				'restUrl' => rest_url( 'pwai/v1/' ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'error' => __( 'AI generation failed: ', 'presswow-ai' ),
				),
			)
		);
	}
}
