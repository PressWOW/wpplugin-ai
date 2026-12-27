<?php
/**
 * AI field button renderer.
 *
 * Provides a reusable PHP function to render an AI generate button
 * next to any text input or textarea in WordPress admin.
 *
 * @package PressWOW\AI\Frontend
 */

declare( strict_types=1 );

namespace PressWOW\AI\Frontend;

/**
 * Renders AI field buttons and manages their asset enqueuing.
 */
class Field_Button {

	/**
	 * Whether the assets have been enqueued in this request.
	 *
	 * @var bool
	 */
	private static bool $assets_enqueued = false;

	/**
	 * Render an AI generate button.
	 *
	 * @param array{post_id?: int|string, prompt?: string, template?: string, template_path?: string, target?: string, image?: int|string} $args {
	 *     @type int    $post_id       Required. The post ID for context.
	 *     @type string $prompt        Task instruction for the AI (optional if template or template_path set).
	 *     @type string $template      Named prompt template (optional if prompt or template_path set).
	 *     @type string $template_path Slash-prefixed path relative to WP_CONTENT_DIR without .md extension.
	 *     @type string $target        Required. CSS selector of the input/textarea to fill.
	 * }
	 * @return void
	 */
	public static function render( array $args ): void {
		$post_id       = is_numeric( $args['post_id'] ?? null ) ? absint( $args['post_id'] ) : 0;
		$prompt        = is_string( $args['prompt'] ?? null ) ? $args['prompt'] : '';
		$template      = is_string( $args['template'] ?? null ) ? $args['template'] : '';
		$template_path = is_string( $args['template_path'] ?? null ) ? $args['template_path'] : '';
		$target        = is_string( $args['target'] ?? null ) ? $args['target'] : '';
		$image         = is_numeric( $args['image'] ?? null ) ? absint( $args['image'] ) : 0;

		if ( '' === $target ) {
			return;
		}

		// Require at least one of: template_path, template, or prompt.
		if ( '' === $template_path && '' === $prompt && '' === $template ) {
			return;
		}

		$core_ai = \PressWOW\AI\Plugin::instance()->get_service( 'core_ai' );

		if ( ! $core_ai instanceof \PressWOW\AI\Services\Core_AI_Service || ! $core_ai->is_text_generation_available() ) {
			return;
		}

		self::enqueue_assets();

		printf(
			'<button type="button" class="button button-secondary pwai-field-btn" data-pwai-post-id="%d" data-pwai-prompt="%s" data-pwai-template="%s" data-pwai-template-path="%s" data-pwai-target="%s" data-pwai-image="%d" title="%s" aria-label="%s"><span class="dashicons dashicons-star-filled" aria-hidden="true"></span></button>',
			absint( $post_id ),
			esc_attr( $prompt ),
			esc_attr( $template ),
			esc_attr( $template_path ),
			esc_attr( $target ),
			absint( $image ),
			esc_attr__( 'Generate with AI', 'presswow-ai' ),
			esc_attr__( 'Generate with AI', 'presswow-ai' )
		);
	}

	/**
	 * Enqueue the JS click handler and CSS on first call.
	 *
	 * @return void
	 */
	private static function enqueue_assets(): void {
		if ( self::$assets_enqueued ) {
			return;
		}

		self::$assets_enqueued = true;

		wp_enqueue_style(
			'pwai-field-button',
			PWAI_URL . 'assets/css/pwai-field-button.css',
			array( 'dashicons', 'wp-theme' ),
			PWAI_VERSION
		);

		wp_enqueue_script(
			'pwai-field-button',
			PWAI_URL . 'assets/js/pwai-field-button.js',
			array( 'jquery' ),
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
					'generating' => __( 'Generating...', 'presswow-ai' ),
					'error'      => __( 'AI generation failed: ', 'presswow-ai' ),
				),
			)
		);
	}
}
