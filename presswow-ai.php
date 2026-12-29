<?php
/**
 * Plugin Name: PressWOW AI
 * Plugin URI: https://presswow.com/ai
 * Description: Integrates WordPress Core AI with site context, multilingual prompt templates, and editor field generation.
 * Version: 5.2.0
 * Update URI: https://console.presswow.com/plugins/presswow-ai
 * Requires at least: 7.2
 * Requires PHP: 8.5
 * Author: PressWOW
 * Author URI: https://presswow.com
 * License: MIT
 * Copyright: Copyright (c) 2026 Stefanie Hetjens
 * Text Domain: presswow-ai
 * Domain Path: /languages
 *
 * @package PressWOW\AI
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PWAI_VERSION', '5.2.0' );
define( 'PWAI_FILE', __FILE__ );
define( 'PWAI_PATH', plugin_dir_path( __FILE__ ) );
define( 'PWAI_URL', plugin_dir_url( __FILE__ ) );
define( 'PWAI_BASENAME', plugin_basename( __FILE__ ) );

require_once PWAI_PATH . 'src/Generated/Plugin_Kernel.php';

\PressWOW\AI\Generated\Plugin_Kernel::register_hooks();
\PressWOW\AI\Generated\Plugin_Kernel::register_lifecycle_hooks( null, null );

/**
 * Run the AI generation pipeline (`template_path` > `template` > `prompt`).
 *
 * @param array{
 *     template_path?: string,
 *     template?:      string,
 *     prompt?:        string,
 *     context?:       array<string, mixed>,
 *     target?:        array{type: string, key?: string, post_id?: int, user_id?: int},
 *     image?:         int,
 * } $args Pipeline arguments.
 * @return string|\WP_Error
 */
function pwai_generate( array $args ): string|\WP_Error {
	$pipeline = \PressWOW\AI\Plugin::instance()->get_service( 'ai_pipeline' );
	if ( ! $pipeline instanceof \PressWOW\AI\Prompts\AI_Pipeline ) {
		return new \WP_Error( 'pwai_not_initialized', __( 'PressWOW AI pipeline is not initialized.', 'presswow-ai' ) );
	}

	return $pipeline->run( $args );
}

/**
 * Load a prompt template from an external template_path under wp-content/plugins or wp-content/themes.
 *
 * @param string $template_path Slash-prefixed path relative to WP_CONTENT_DIR, without `.md`.
 * @return \PressWOW\AI\Prompts\Prompt_Template|\WP_Error
 */
function pwai_get_template_from_path( string $template_path ): \PressWOW\AI\Prompts\Prompt_Template|\WP_Error {
	$registry = \PressWOW\AI\Plugin::instance()->get_service( 'template_registry' );
	if ( ! $registry instanceof \PressWOW\AI\Prompts\Template_Registry ) {
		return new \WP_Error( 'pwai_not_initialized', __( 'PressWOW AI template registry is not initialized.', 'presswow-ai' ) );
	}

	return $registry->get_from_path( $template_path );
}

/**
 * Render an AI generate button next to an admin field.
 *
 * @param array{post_id?: int|string, prompt?: string, template?: string, template_path?: string, target?: string, image?: int|string} $args Button arguments.
 * @return void
 */
function pwai_render_field_button( array $args ): void {
	if ( class_exists( '\PressWOW\AI\Frontend\Field_Button' ) ) {
		\PressWOW\AI\Frontend\Field_Button::render( $args );
	}
}
