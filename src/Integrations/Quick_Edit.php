<?php
/**
 * Quick Edit integration.
 *
 * Adds an AI generate button next to the post title field in
 * WordPress Quick Edit on the post list table.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

use PressWOW\AI\Frontend\Field_Button;

/**
 * WordPress Quick Edit AI button integration.
 */
class Quick_Edit implements Integration_Interface {

	/**
	 * Whether this integration is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return is_admin();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'quick_edit_custom_box', array( $this, 'render_button' ), 10, 2 );
		add_action( 'admin_footer', array( $this, 'render_button_template' ) );
	}

	/**
	 * Render the AI button in the Quick Edit form.
	 *
	 * Uses post_id 0 as a placeholder; the enqueued field-button script
	 * overwrites data-pwai-post-id with the real ID when Quick Edit opens.
	 *
	 * @param mixed $column_name The column being rendered.
	 * @param mixed $post_type   The post type.
	 * @return void
	 */
	public function render_button( mixed $column_name, mixed $post_type = '' ): void {
		unset( $post_type );

		if ( 'title' !== $column_name ) {
			return;
		}

		echo '<div class="pwai-quick-edit-btn-wrap">';
		Field_Button::render(
			array(
				'post_id'  => 0,
				'template' => 'field-post-title',
				'target'   => 'input[name="post_title"]',
			)
		);
		echo '</div>';
	}

	/**
	 * Render the hidden Quick Edit button template cloned by pwai-field-button.js.
	 *
	 * @return void
	 */
	public function render_button_template(): void {
		$screen = get_current_screen();

		if ( null === $screen || 'edit' !== $screen->base ) {
			return;
		}

		ob_start();
		echo '<span class="pwai-quick-edit-btn-wrap">';
		Field_Button::render(
			array(
				'post_id'  => 0,
				'template' => 'field-post-title',
				'target'   => 'input[name="post_title"]',
			)
		);
		echo '</span>';
		$template = (string) ob_get_clean();
		?>
		<div id="pwai-quick-edit-button-template" class="pwai-quick-edit-template"><?php echo $template; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Field_Button::render escapes its attributes and markup. ?></div>
		<?php
	}
}
