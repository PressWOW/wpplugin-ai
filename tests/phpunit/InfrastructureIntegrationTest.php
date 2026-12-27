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
		wp_dequeue_script( 'pwai-gutenberg' );
		wp_deregister_script( 'pwai-gutenberg' );
		wp_dequeue_style( 'pwai-gutenberg' );
		wp_deregister_style( 'pwai-gutenberg' );

		parent::tear_down();
	}

	public function test_plugin_container_exposes_core_services_after_init(): void {
		$plugin = Plugin::instance();
		$plugin->init();

		$this->assertInstanceOf( Settings_Page::class, $plugin->get_service( 'settings_page' ) );
		$this->assertInstanceOf( Template_Registry::class, $plugin->get_service( 'template_registry' ) );
		$this->assertInstanceOf( AI_Pipeline::class, $plugin->get_service( 'ai_pipeline' ) );
		$this->assertInstanceOf( Generate_Controller::class, $plugin->get_service( 'generate' ) );
		$this->assertInstanceOf( Field_Generate_Controller::class, $plugin->get_service( 'field_generate' ) );
		$this->assertNull( $plugin->get_service( 'missing' ) );
	}

	public function test_hook_registration_attaches_rest_and_admin_callbacks(): void {
		$plugin = Plugin::instance();
		$plugin->init();
		$plugin->register_rest_hooks();

		$generate       = $plugin->get_service( 'generate' );
		$field_generate = $plugin->get_service( 'field_generate' );

		$this->assertNotFalse( has_action( 'rest_api_init', array( $generate, 'register_routes' ) ) );
		$this->assertNotFalse( has_action( 'rest_api_init', array( $field_generate, 'register_routes' ) ) );

		if ( is_admin() ) {
			$settings = $plugin->get_service( 'settings_page' );
			$this->assertNotFalse( has_action( 'admin_init', array( $settings, 'register_settings' ) ) );
			$this->assertNotFalse( has_action( 'admin_menu', array( $settings, 'register_options_page' ) ) );
		}
	}

	public function test_non_admin_init_defers_admin_and_rest_graphs_until_their_audiences_run(): void {
		$instance_prop     = new ReflectionProperty( Plugin::class, 'instance' );
		$original_instance = $instance_prop->getValue();
		$services_prop     = new ReflectionProperty( Plugin::class, 'services' );

		set_current_screen( 'front' );
		$instance_prop->setValue( null, null );
		$fresh = Plugin::instance();

		try {
			$fresh->init();

			$this->assertFalse( is_admin() );
			$this->assertSame( 5, has_action( 'rest_api_init', array( $fresh, 'register_rest_hooks' ) ) );
			$this->assertNotFalse( has_action( 'wp_abilities_api_categories_init', array( $fresh, 'register_ability_categories' ) ) );
			$this->assertNotFalse( has_action( 'wp_abilities_api_init', array( $fresh, 'register_abilities' ) ) );

			$services = $services_prop->getValue( $fresh );
			$this->assertIsArray( $services );
			foreach ( array( 'settings_page', 'integration_loader', 'content_fetcher', 'generate', 'field_generate', 'abilities' ) as $deferred_service ) {
				$this->assertArrayNotHasKey( $deferred_service, $services );
			}

			$fresh->register_rest_hooks();

			$services = $services_prop->getValue( $fresh );
			$this->assertArrayHasKey( 'content_fetcher', $services );
			$this->assertArrayHasKey( 'generate', $services );
			$this->assertArrayHasKey( 'field_generate', $services );
			$this->assertArrayNotHasKey( 'settings_page', $services );
			$this->assertNotFalse( has_action( 'rest_api_init', array( $services['generate'], 'register_routes' ) ) );
			$this->assertNotFalse( has_action( 'rest_api_init', array( $services['field_generate'], 'register_routes' ) ) );

			set_current_screen( 'dashboard' );
			$instance_prop->setValue( null, null );
			$admin_instance = Plugin::instance();
			$admin_instance->init();

			$services = $services_prop->getValue( $admin_instance );
			$this->assertArrayHasKey( 'settings_page', $services );
			$this->assertArrayHasKey( 'integration_loader', $services );
			$this->assertNotFalse( has_action( 'admin_init', array( $services['settings_page'], 'register_settings' ) ) );
			$this->assertNotFalse( has_action( 'admin_menu', array( $services['settings_page'], 'register_options_page' ) ) );
			$this->assertNotFalse( has_action( 'admin_init', array( $services['integration_loader'], 'load_integrations' ) ) );
		} finally {
			set_current_screen( 'front' );
			$instance_prop->setValue( null, $original_instance );
		}
	}

	public function test_plugin_init_is_idempotent_and_get_service_never_registers_hooks(): void {
		$instance_prop     = new ReflectionProperty( Plugin::class, 'instance' );
		$original_instance = $instance_prop->getValue();

		set_current_screen( 'front' );
		$instance_prop->setValue( null, null );
		$fresh = Plugin::instance();

		try {
			$this->assertNull( $fresh->get_service( 'settings_repository' ) );

			$fresh->init();
			$settings_repo = $fresh->get_service( 'settings_repository' );
			$this->assertInstanceOf( Settings_Repository::class, $settings_repo );

			$fresh->init();
			$this->assertSame( $settings_repo, $fresh->get_service( 'settings_repository' ) );

			$generate = $fresh->get_service( 'generate' );
			$this->assertInstanceOf( Generate_Controller::class, $generate );
			$this->assertFalse( has_action( 'rest_api_init', array( $generate, 'register_routes' ) ) );
		} finally {
			set_current_screen( 'front' );
			$instance_prop->setValue( null, $original_instance );
		}
	}

	public function test_uninstall_removes_plugin_options_while_preserving_unrelated_options(): void {
		update_option( 'pwai_settings', array( 'identity' => 'To delete' ), false );
		update_option( Settings_Repository::MIGRATION_OPTION, '1', true );
		update_option( 'pwai_needs_acf_sync', '1', false );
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
			$this->assertFalse( get_option( Settings_Repository::MIGRATION_OPTION, false ) );
			$this->assertFalse( get_option( 'pwai_needs_acf_sync', false ) );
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

	public function test_settings_page_asset_data_is_enqueued_only_for_plugin_page(): void {
		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );

		$page->maybe_render_admin_ui( 'dashboard_page_other' );
		$this->assertFalse( wp_script_is( 'pwai-admin', 'enqueued' ) );

		$page->maybe_render_admin_ui( 'settings_page_pwai-settings' );

		$this->assertTrue( wp_script_is( 'pwai-admin', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'pwai-admin', 'enqueued' ) );
		$this->assertContains( 'wp-theme', wp_styles()->registered['pwai-admin']->deps );
		$this->assertSame( 'defer', wp_scripts()->get_data( 'pwai-admin', 'strategy' ) );

		$localized = wp_scripts()->get_data( 'pwai-admin', 'data' );
		$this->assertIsString( $localized );
		$this->assertStringContainsString( 'pwaiAdmin', $localized );
		$this->assertStringContainsString( 'restUrl', $localized );
		$this->assertStringContainsString( 'fields', $localized );
	}

	public function test_admin_submenu_label_is_presswow_ai(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		global $submenu;
		$previous_submenu = $submenu;
		$submenu          = array();

		try {
			$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );
			$page->register_options_page();

			$items  = $submenu['options-general.php'] ?? array();
			$labels = array_column( $items, 0 );

			$this->assertContains( 'PressWOW AI', $labels );
			$this->assertNotContains( 'AI', $labels );
		} finally {
			$submenu = $previous_submenu;
			wp_set_current_user( 0 );
		}
	}

	public function test_quick_edit_template_renders_without_inline_script_or_style(): void {
		set_current_screen( 'edit-post' );

		$quick_edit = new Quick_Edit();
		ob_start();
		$quick_edit->render_button_template();
		$markup = (string) ob_get_clean();

		set_current_screen( 'front' );

		$this->assertStringContainsString( 'class="pwai-quick-edit-template"', $markup );
		$this->assertStringContainsString( 'pwai-quick-edit-btn-wrap', $markup );
		$this->assertStringNotContainsString( '<script', $markup );
		$this->assertStringNotContainsString( ' style=', $markup );
	}
}
