<?php
/**
 * Quick Edit integration.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

use PressWOW\AI\Frontend\Field_Button;

/**
 * Adds an AI generate button next to the post title in WordPress Quick Edit.
 */
class Quick_Edit implements Integration_Interface {

	private const BUTTON_ARGS = array(
		'post_id'  => 0,
		'template' => 'field-post-title',
		'target'   => 'input[name="post_title"]',
	);

	public function is_active(): bool {
		return is_admin();
	}

	public function register_hooks(): void {
		add_action( 'quick_edit_custom_box', array( $this, 'render_button' ), 10, 2 );
		add_action( 'admin_footer', array( $this, 'render_button_template' ) );
	}

	public function render_button( mixed $column_name, mixed $post_type = '' ): void {
		unset( $post_type );
		if ( 'title' !== $column_name ) {
			return;
		}

		echo '<div class="pwai-quick-edit-btn-wrap">';
		Field_Button::render( self::BUTTON_ARGS );
		echo '</div>';
	}

	public function render_button_template(): void {
		$screen = get_current_screen();
		if ( null === $screen || 'edit' !== $screen->base ) {
			return;
		}

		echo '<div id="pwai-quick-edit-button-template" class="pwai-quick-edit-template"><span class="pwai-quick-edit-btn-wrap">';
		Field_Button::render( self::BUTTON_ARGS );
		echo '</span></div>';
	}
}
