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

/**
 * Check plugin requirements.
 *
 * @return bool
 */
function pwai_check_requirements(): bool {
	return \PressWOW\AI\Generated\Plugin_Kernel::check_requirements();
}

/**
 * Load Composer autoloader if available.
 *
 * @return bool
 */
function pwai_load_autoloader(): bool {
	return \PressWOW\AI\Generated\Plugin_Kernel::load_autoloader();
}

/**
 * Initialize plugin.
 *
 * @return void
 */
function pwai_init(): void {
	\PressWOW\AI\Generated\Plugin_Kernel::boot();
}
add_action( 'plugins_loaded', 'pwai_init' );

/**
 * Initialize the generated PressWOW Console update client.
 *
 * @return void
 */
function pwai_init_update_checker(): void {
	\PressWOW\AI\Generated\Plugin_Kernel::init_update_checker();
}
add_action( 'init', 'pwai_init_update_checker' );

/**
 * Activation hook.
 *
 * @return void
 */
function pwai_activate(): void {
	delete_option( 'pwai_needs_acf_sync' );
}

/**
 * Deactivation hook.
 *
 * PressWOW AI has no scheduled events or rewrite rules to clean up.
 *
 * @return void
 */
function pwai_deactivate(): void {
}
\PressWOW\AI\Generated\Plugin_Kernel::register_lifecycle_hooks( 'pwai_activate', 'pwai_deactivate' );

/**
 * Run the AI generation pipeline.
 *
 * Unified entry point for all AI content generation. Pass a template_path,
 * template name, optional prompt text, context, and an optional target for
 * auto-storage.
 *
 * Accepted precedence for specifying the prompt source:
 *  1. `template_path` — slash-prefixed path relative to WP_CONTENT_DIR (without .md).
 *  2. `template`      — named template registered in the Template_Registry.
 *  3. `prompt`        — bare instruction text (used alongside a named template).
 *
 * Usage:
 *   $result = pwai_generate( array(
 *       'template' => 'post-context',
 *       'prompt'   => 'Write a meta description for this post.',
 *       'context'  => array( 'post_id' => $post->ID ),
 *   ) );
 *
 *   // Or using a cross-plugin template path:
 *   $result = pwai_generate( array(
 *       'template_path' => '/plugins/presswow-seo/prompt-templates/field-seo-title',
 *       'context'       => array( 'post_id' => $post->ID ),
 *   ) );
 *
 * @param array{
 *     template_path?: string,
 *     template?:      string,
 *     prompt?:        string,
 *     context?:       array<string, mixed>,
 *     target?:        array{type: string, key?: string, post_id?: int, user_id?: int},
 *     image?:         int,
 * } $args Pipeline arguments. 'image' is an optional WordPress attachment ID;
 *         when provided, the pipeline reads the medium-size image from disk,
 *         base64-encodes it, and sends it to the AI provider as multimodal input.
 * @return string|\WP_Error Generated text or WP_Error on failure.
 */
function pwai_generate( array $args ): string|\WP_Error {
	$pipeline = \PressWOW\AI\Plugin::instance()->get_service( 'ai_pipeline' );

	if ( ! $pipeline instanceof \PressWOW\AI\Prompts\AI_Pipeline ) {
		return new \WP_Error(
			'pwai_not_initialized',
			__( 'PressWOW AI pipeline is not initialized.', 'presswow-ai' )
		);
	}

	return $pipeline->run( $args );
}

/**
 * Load a prompt template from an external template_path.
 *
 * Resolves and parses a Markdown template file located under wp-content/plugins
 * or wp-content/themes without registering it in the built-in template registry.
 * Useful for other presswow- plugins that ship their own prompt templates.
 *
 * The path must:
 *  - start with a leading slash, relative to wp-content/
 *  - NOT include the .md extension
 *  - resolve to a file inside wp-content/plugins or wp-content/themes
 *
 * Example:
 *   $tpl = pwai_get_template_from_path(
 *       '/plugins/presswow-seo/prompt-templates/field-seo-title'
 *   );
 *
 * @param string $template_path Slash-prefixed path relative to WP_CONTENT_DIR,
 *                              without the .md extension.
 * @return \PressWOW\AI\Prompts\Prompt_Template|\WP_Error Parsed template or WP_Error.
 */
function pwai_get_template_from_path( string $template_path ): \PressWOW\AI\Prompts\Prompt_Template|\WP_Error {
	$registry = \PressWOW\AI\Plugin::instance()->get_service( 'template_registry' );

	if ( ! $registry instanceof \PressWOW\AI\Prompts\Template_Registry ) {
		return new \WP_Error(
			'pwai_not_initialized',
			__( 'PressWOW AI template registry is not initialized.', 'presswow-ai' )
		);
	}

	return $registry->get_from_path( $template_path );
}

/**
 * Render an AI generate button next to a field.
 *
 * Call this function anywhere in the admin to place an AI button that
 * generates content for a specific post field. The button sends the
 * post context + your prompt to the AI API and fills the target
 * input with the result.
 *
 * Accepted precedence for specifying the prompt source:
 *  1. `template_path` — slash-prefixed path relative to WP_CONTENT_DIR (without .md).
 *  2. `template`      — named template registered in the Template_Registry.
 *  3. `prompt`        — bare instruction text.
 *
 * Usage:
 *   pwai_render_field_button( array(
 *       'post_id'       => $post->ID,
 *       'template_path' => '/plugins/presswow-seo/prompt-templates/field-seo-title',
 *       'target'        => '[data-post-id="42"][data-field-key="post_title"]',
 *   ) );
 *
 *   // Or using a named template:
 *   pwai_render_field_button( array(
 *       'post_id'  => $post->ID,
 *       'template' => 'field-seo-title',
 *       'target'   => '[data-post-id="42"][data-field-key="post_title"]',
 *   ) );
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
function pwai_render_field_button( array $args ): void {
	if ( ! class_exists( '\PressWOW\AI\Frontend\Field_Button' ) ) {
		return;
	}

	\PressWOW\AI\Frontend\Field_Button::render( $args );
}
