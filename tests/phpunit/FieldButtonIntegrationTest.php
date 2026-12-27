<?php
/**
 * Field button and integration rendering tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Frontend\Field_Button;
use PressWOW\AI\Integrations\Block_Editor;
use PressWOW\AI\Integrations\Bulk_Edit;
use PressWOW\AI\Integrations\Integration_Interface;
use PressWOW\AI\Integrations\Integration_Loader;
use PressWOW\AI\Integrations\Quick_Edit;
use PressWOW\AI\Admin\Settings_Page;
use PressWOW\AI\Services\Core_AI_Service;

final class Pwai_Test_Integration implements Integration_Interface {

	public static int $registrations = 0;

	public function is_active(): bool {
		return true;
	}

	public function register_hooks(): void {
		self::$registrations++;
	}
}

final class FieldButtonIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->reset_field_button_asset_guard();
	}

	public function tear_down(): void {
		remove_all_filters( 'pwai_register_integrations' );
		remove_all_filters( 'wp_doing_ajax' );
		wp_dequeue_script( 'pwai-field-button' );
		wp_deregister_script( 'pwai-field-button' );
		wp_dequeue_style( 'pwai-field-button' );
		wp_deregister_style( 'pwai-field-button' );
		wp_dequeue_script( 'pwai-gutenberg' );
		wp_deregister_script( 'pwai-gutenberg' );
		wp_dequeue_style( 'pwai-gutenberg' );
		wp_deregister_style( 'pwai-gutenberg' );
		delete_option( Settings_Page::OPTION_NAME );
		Pwai_Test_AI_Prompt_Builder::reset();
		Pwai_Test_Integration::$registrations = 0;
		$this->reset_field_button_asset_guard();

		parent::tear_down();
	}

	public function test_field_button_renders_escaped_data_attributes_and_enqueues_assets_once(): void {
		ob_start();
		Field_Button::render(
			array(
				'post_id'       => '12',
				'template_path' => '/presswow-ai/templates/custom',
				'prompt'        => 'Write <strong>copy</strong>',
				'target'        => 'textarea[name="headline"]',
				'image'         => '34',
			)
		);
		Field_Button::render(
			array(
				'post_id'  => 12,
				'template' => 'field-post-title',
				'target'   => '#title',
			)
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="button button-secondary pwai-field-btn"', $html );
		$this->assertStringContainsString( 'aria-label="Generate with AI"', $html );
		$this->assertStringContainsString( '<span class="dashicons dashicons-star-filled" aria-hidden="true"></span>', $html );
		$this->assertStringNotContainsString( 'dashicons-admin-generic', $html );
		$this->assertStringContainsString( 'data-pwai-post-id="12"', $html );
		$this->assertStringContainsString( 'data-pwai-prompt="Write &lt;strong&gt;copy&lt;/strong&gt;"', $html );
		$this->assertStringContainsString( 'data-pwai-template-path="/presswow-ai/templates/custom"', $html );
		$this->assertStringContainsString( 'data-pwai-target="textarea[name=&quot;headline&quot;]"', $html );
		$this->assertStringContainsString( 'data-pwai-image="34"', $html );
		$this->assertTrue( wp_script_is( 'pwai-field-button', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwai-field-button', 'enqueued' ) );
		$this->assertContains( 'wp-theme', wp_styles()->registered['pwai-field-button']->deps );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwai-field-button', 'strategy' ) );
	}

	public function test_field_button_does_not_render_without_target_or_prompt_source(): void {
		ob_start();
		Field_Button::render(
			array(
				'post_id' => 12,
				'prompt'  => 'Generate',
			)
		);
		Field_Button::render(
			array(
				'post_id' => 12,
				'target'  => '#title',
			)
		);

		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_bulk_edit_renders_template_path_prompt_and_image_buttons_for_supported_fields(): void {
		$post       = self::factory()->post->create_and_get();
		$attachment = self::factory()->attachment->create_and_get(
			array(
				'post_mime_type' => 'image/jpeg',
			)
		);

		ob_start();
		( new Bulk_Edit() )->maybe_render_button(
			$post,
			array(
				'ai'               => true,
				'ai_template_path' => '/presswow-other/prompt',
				'field_type'       => 'meta',
				'key'              => 'subtitle',
			)
		);
		( new Bulk_Edit() )->maybe_render_button(
			$post,
			array(
				'field_type' => 'post_field',
				'key'        => 'post_title',
			)
		);
		( new Bulk_Edit() )->maybe_render_button(
			$post,
			array(
				'field_type' => 'post_field',
				'key'        => 'post_excerpt',
			)
		);
		( new Bulk_Edit() )->maybe_render_button(
			$attachment,
			array(
				'field_type' => 'meta',
				'key'        => '_wp_attachment_image_alt',
			)
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-pwai-template-path="/presswow-other/prompt"', $html );
		$this->assertStringContainsString( 'data-pwai-template="field-post-title"', $html );
		$this->assertStringContainsString( 'data-pwai-template="field-excerpt"', $html );
		$this->assertStringContainsString( 'data-pwai-template="field-alt-text"', $html );
		$this->assertStringContainsString( 'data-pwai-image="' . $attachment->ID . '"', $html );
		$this->assertStringContainsString( 'data-field-key=&quot;subtitle&quot;', $html );
		$this->assertStringContainsString( 'dashicons-star-filled', $html );
		$this->assertStringNotContainsString( 'dashicons-admin-generic', $html );
	}

	public function test_integration_loader_registers_active_filtered_integrations_only_when_ai_is_available(): void {
		add_filter(
			'pwai_register_integrations',
			static function (): array {
				return array( new Pwai_Test_Integration() );
			}
		);

		( new Integration_Loader( new Core_AI_Service() ) )->load_integrations();

		$this->assertSame( 1, Pwai_Test_Integration::$registrations );
	}

	public function test_block_editor_enqueues_built_assets_when_manifest_exists(): void {
		$this->assertFileExists(
			PWAI_PATH . 'build/pwai-gutenberg/index.asset.php',
			'The supported integration runner must build Gutenberg assets before PHPUnit starts.'
		);

		$asset = require PWAI_PATH . 'build/pwai-gutenberg/index.asset.php';

		( new Block_Editor() )->enqueue_assets();

		$this->assertTrue( wp_script_is( 'pwai-gutenberg', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwai-gutenberg', 'enqueued' ) );
		$this->assertContains( 'wp-theme', wp_styles()->registered['pwai-gutenberg']->deps );
		$this->assertSame( $asset['version'], wp_scripts()->registered['pwai-gutenberg']->ver );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwai-gutenberg', 'strategy' ) );
	}

	public function test_integration_loader_skips_on_ajax_requests(): void {
		add_filter(
			'pwai_register_integrations',
			static function (): array {
				return array( new Pwai_Test_Integration() );
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );

		( new Integration_Loader( new Core_AI_Service() ) )->load_integrations();

		$this->assertSame( 0, Pwai_Test_Integration::$registrations );
	}

	public function test_widened_integration_hook_boundaries_ignore_invalid_arguments(): void {
		ob_start();
		( new Bulk_Edit() )->maybe_render_button( 'not-a-post', 'not-a-field' );
		( new Quick_Edit() )->render_button( array( 'title' ), 123 );
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output );
	}

	private function reset_field_button_asset_guard(): void {
		$property = new ReflectionProperty( Field_Button::class, 'assets_enqueued' );
		$property->setValue( null, false );
	}
}
