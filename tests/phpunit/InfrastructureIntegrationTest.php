<?php
/**
 * Infrastructure integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Admin\Settings_Page;
use PressWOW\AI\Integrations\Quick_Edit;
use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Plugin;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Prompts\Template_Registry;
use PressWOW\AI\REST\Field_Generate_Controller;
use PressWOW\AI\REST\Generate_Controller;
use PressWOW\AI\Services\Core_AI_Service;

final class InfrastructureIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'pwai-admin' );
		wp_deregister_script( 'pwai-admin' );
		wp_dequeue_style( 'pwai-admin' );
		wp_deregister_style( 'pwai-admin' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_plugin_init_is_idempotent_and_exposes_core_services(): void {
		$plugin = Plugin::instance();
		$plugin->init();
		$repo = $plugin->get_service( 'settings_repository' );

		$plugin->init();

		$this->assertInstanceOf( Settings_Repository::class, $repo );
		$this->assertSame( $repo, $plugin->get_service( 'settings_repository' ) );
		$this->assertInstanceOf( Settings_Page::class, $plugin->get_service( 'settings_page' ) );
		$this->assertInstanceOf( Template_Registry::class, $plugin->get_service( 'template_registry' ) );
		$this->assertInstanceOf( AI_Pipeline::class, $plugin->get_service( 'ai_pipeline' ) );
		$this->assertInstanceOf( Generate_Controller::class, $plugin->get_service( 'generate' ) );
		$this->assertInstanceOf( Field_Generate_Controller::class, $plugin->get_service( 'field_generate' ) );
		$this->assertNull( $plugin->get_service( 'missing' ) );
	}

	public function test_uninstall_removes_plugin_options_while_preserving_unrelated_options(): void {
		update_option( 'pwai_settings', array( 'identity' => 'To delete' ), false );
		update_option( 'pwai_url_content', array( 'https://example.org' => array( 'text' => 'cached' ) ), false );
		update_option( 'pwai_url_content_de', array( 'https://example.org/de' => array( 'text' => 'de' ) ), false );
		update_option( 'options_identity_de', 'German', false );
		update_option( 'options_example_urls_de', array( array( 'url' => 'https://example.org/de' ) ), false );
		update_option( '_transient_pwai_probe', 'value', false );
		update_option( 'pwai_test_unrelated_option', 'keep-me', false );

		try {
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', PWAI_BASENAME );
			}

			require PWAI_PATH . 'uninstall.php';

			$this->assertFalse( get_option( 'pwai_settings', false ) );
			$this->assertFalse( get_option( 'pwai_url_content', false ) );
			$this->assertFalse( get_option( 'pwai_url_content_de', false ) );
			$this->assertFalse( get_option( 'options_identity_de', false ) );
			$this->assertFalse( get_option( 'options_example_urls_de', false ) );
			$this->assertFalse( get_option( '_transient_pwai_probe', false ) );
			$this->assertSame( 'keep-me', get_option( 'pwai_test_unrelated_option' ) );
		} finally {
			delete_option( 'pwai_test_unrelated_option' );
		}
	}

	public function test_settings_page_assets_are_scoped_to_plugin_page_and_require_no_jquery(): void {
		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );

		$page->maybe_render_admin_ui( 'dashboard_page_other' );
		$this->assertFalse( wp_script_is( 'pwai-admin', 'enqueued' ) );

		$page->maybe_render_admin_ui( 'settings_page_pwai-settings' );

		$this->assertTrue( wp_script_is( 'pwai-admin', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwai-admin', 'enqueued' ) );
		$this->assertNotContains( 'jquery', wp_scripts()->registered['pwai-admin']->deps );
		$this->assertContains( 'wp-theme', wp_styles()->registered['pwai-admin']->deps );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwai-admin', 'strategy' ) );

		$localized = wp_scripts()->get_data( 'pwai-admin', 'data' );
		$this->assertIsString( $localized );
		$this->assertStringContainsString( 'pwaiAdmin', $localized );
		$this->assertStringContainsString( 'restUrl', $localized );
		$this->assertStringContainsString( 'fields', $localized );
	}

	public function test_admin_submenu_registers_under_settings(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		global $submenu;
		$previous_submenu = $submenu;
		$submenu          = array();

		try {
			( new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() ) )->register_options_page();

			$items = $submenu['options-general.php'] ?? array();
			$this->assertContains( Settings_Page::MENU_SLUG, array_column( $items, 2 ) );
		} finally {
			$submenu = $previous_submenu;
		}
	}

	public function test_quick_edit_template_renders_without_inline_script_or_style(): void {
		set_current_screen( 'edit-post' );

		ob_start();
		( new Quick_Edit() )->render_button_template();
		$markup = (string) ob_get_clean();

		set_current_screen( 'front' );

		$this->assertStringContainsString( 'class="pwai-quick-edit-template"', $markup );
		$this->assertStringContainsString( 'pwai-quick-edit-btn-wrap', $markup );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringNotContainsString( ' style=', $markup );
	}
}
