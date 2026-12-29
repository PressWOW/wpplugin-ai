<?php
/**
 * Block Editor integration.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

/**
 * Enqueues the Gutenberg AI field button component (`window.pwai.FieldButton`).
 */
class Block_Editor implements Integration_Interface {

	public function is_active(): bool {
		return is_admin();
	}

	public function register_hooks(): void {
		// Priority 5 ensures the script is enqueued before consumers check wp_script_is() at priority 10.
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_assets' ), 5 );
	}

	public function enqueue_assets(): void {
		$asset_file = PWAI_PATH . 'build/pwai-gutenberg/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		if ( ! is_array( $asset ) ) {
			return;
		}

		$dependencies = is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array();
		$version      = is_string( $asset['version'] ?? null ) ? $asset['version'] : PWAI_VERSION;

		wp_enqueue_script(
			'pwai-gutenberg',
			PWAI_URL . 'build/pwai-gutenberg/index.js',
			$dependencies,
			$version,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'pwai-gutenberg', 'presswow-ai' );

		if ( file_exists( PWAI_PATH . 'build/pwai-gutenberg/style-index.css' ) ) {
			wp_enqueue_style( 'pwai-gutenberg', PWAI_URL . 'build/pwai-gutenberg/style-index.css', array( 'wp-theme' ), $version );
		}
	}
}
