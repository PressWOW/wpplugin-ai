<?php
/**
 * Settings integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Admin\Settings_Page;
use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Prompts\Audience_Context_Resolver;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;

final class SettingsIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( Settings_Page::OPTION_NAME );
		delete_option( Settings_Repository::MIGRATION_OPTION );
		delete_option( 'pwai_url_content' );
		delete_option( 'pwseo_audiences' );
		delete_option( 'options_audience' );
		delete_option( 'options_identity' );
		delete_option( 'options_brand_voice' );
		delete_option( 'options_key_terms' );
		delete_option( 'options_offerings' );
		delete_option( 'options_anti_voice' );
		delete_option( 'options_example_urls' );
		delete_option( 'options_example_urls_0_url' );
		delete_option( 'options_identity_de' );
		unset( $_GET['tab'], $_POST['option_page'], $_POST['pwai_lang'], $_POST['_pwai_lang_nonce'] );
		remove_all_filters( 'wp_doing_ajax' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_sanitize_normalizes_settings_and_url_rows(): void {
		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );

		$settings = $page->sanitize(
			array(
				'ai_provider'       => 'OpenAI Provider!',
				'ai_model'          => '<b>gpt</b>',
				'use_seo_audiences' => '1',
				'audience'          => "<script>alert(1)</script>Editors\nWriters",
				'identity'          => '<b>PressWOW</b>',
				'brand_voice'       => 'Clear',
				'key_terms'         => 'AI, WordPress',
				'offerings'         => 'Plugins',
				'anti_voice'        => 'Hype',
				'example_urls'      => array(
					'https://example.org/one',
					array( 'url' => 'https://example.org/two' ),
					'https://example.org/one',
					'javascript:alert(1)',
				),
			)
		);

		$this->assertSame( 'openaiprovider', $settings['ai_provider'] );
		$this->assertSame( 'gpt', $settings['ai_model'] );
		$this->assertTrue( $settings['use_seo_audiences'] );
		$this->assertStringNotContainsString( '<script>', $settings['audience'] );
		$this->assertSame(
			array(
				array( 'url' => 'https://example.org/one' ),
				array( 'url' => 'https://example.org/two' ),
			),
			$settings['example_urls']
		);
	}

	public function test_stale_url_content_is_removed_when_settings_change(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'example_urls' => array(
					array( 'url' => 'https://example.org/keep' ),
				),
			),
			false
		);
		update_option(
			'pwai_url_content',
			array(
				'https://example.org/keep' => array( 'text' => 'kept' ),
				'https://example.org/drop' => array( 'text' => 'dropped' ),
			),
			false
		);

		$settings_repo = new Settings_Repository();
		( new Settings_Page( null, new Core_AI_Service(), $settings_repo ) )->clean_stale_url_content();

		$this->assertSame(
			array(
				'https://example.org/keep' => array( 'text' => 'kept' ),
			),
			get_option( 'pwai_url_content' )
		);
	}

	public function test_explicit_empty_language_setting_does_not_fall_back_to_global_value(): void {
		update_option(
			Settings_Page::OPTION_NAME,
			array( 'identity' => 'Global identity' ),
			false
		);
		update_option( 'options_identity_de', '', false );

		$this->assertSame( '', ( new Settings_Repository() )->get_for_language( 'identity', 'de' ) );

		delete_option( 'options_identity_de' );
	}

	public function test_settings_page_renders_tabs_context_fields_url_rows_and_ai_controls(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'urls';

		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'audience'          => 'Editors',
				'identity'          => 'PressWOW',
				'brand_voice'       => 'Practical',
				'key_terms'         => 'AI',
				'offerings'         => 'Plugins',
				'anti_voice'        => 'Hype',
				'use_seo_audiences' => false,
				'example_urls'      => array(
					array( 'url' => 'https://example.org/context' ),
				),
			),
			false
		);
		update_option(
			'pwai_url_content',
			array(
				'https://example.org/context' => array(
					'text'       => 'Fetched context',
					'fetched_at' => '2026-06-07 20:00:00',
				),
			),
			false
		);

		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );
		$page->register_settings();

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();

		unset( $_GET['tab'] );

		$this->assertStringContainsString( 'AI Settings', $html );
		$this->assertStringContainsString( 'nav-tab nav-tab-active', $html );
		$this->assertStringContainsString( 'id="pwai-tab-urls"', $html );
		$this->assertStringContainsString( 'name="pwai_settings[audience]"', $html );
		$this->assertStringContainsString( 'data-field="brand_voice"', $html );
		$this->assertStringContainsString( 'class="button pwai-generate-btn"', $html );
		$this->assertStringContainsString( 'https://example.org/context', $html );
		$this->assertStringContainsString( 'Fetched context', $html );
		$this->assertStringContainsString( 'pwai-fetch-all-btn', $html );
	}

	public function test_resolved_audience_uses_selected_presswow_seo_audience_xml_when_enabled(): void {
		$post_id = self::factory()->post->create();
		update_option(
			Settings_Page::OPTION_NAME,
			array(
				'use_seo_audiences' => true,
				'audience'          => 'Fallback audience',
			),
			false
		);
		update_option(
			'pwseo_audiences',
			array(
				'buyers'   => array(
					'name'     => 'Buyers & Choosers',
					'problems' => array( 'Too many tools', 'No clear owner' ),
					'goals'    => 'Ship faster',
				),
				'ignored'  => array(
					'name'  => 'Ignored',
					'goals' => 'Should not appear',
				),
				'invalid'  => array(
					'name' => '',
				),
				'nonsense' => 'not an audience',
			),
			false
		);
		update_post_meta( $post_id, '_pwseo_audiences', array( 'buyers', 'buyers', 'missing' ) );

		$audience = ( new Audience_Context_Resolver( new Settings_Repository() ) )->resolve( '', $post_id );

		$this->assertStringContainsString( '<Audiences>', $audience );
		$this->assertStringContainsString( '<Audience id="buyers">', $audience );
		$this->assertStringContainsString( '<Name>Buyers &amp; Choosers</Name>', $audience );
		$this->assertStringContainsString( "Too many tools\nNo clear owner", $audience );
		$this->assertStringNotContainsString( 'Ignored', $audience );
	}

	public function test_legacy_acf_options_are_migrated_once_to_native_settings(): void {
		global $wpdb;
		update_option( 'options_audience', 'Legacy audience', false );
		update_option( 'options_identity', 'Legacy identity', false );
		update_option( 'options_brand_voice', 'Legacy voice', false );
		update_option( 'options_example_urls', 1, false );
		update_option( 'options_example_urls_0_url', 'https://example.org/legacy', false );

		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );
		$page->maybe_migrate_from_acf();

		$settings = get_option( Settings_Page::OPTION_NAME );

		$this->assertSame( 'Legacy audience', $settings['audience'] );
		$this->assertSame( 'Legacy identity', $settings['identity'] );
		$this->assertSame( 'Legacy voice', $settings['brand_voice'] );
		$this->assertSame(
			array(
				array( 'url' => 'https://example.org/legacy' ),
			),
			$settings['example_urls']
		);
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Settings_Page::OPTION_NAME ) );
		$this->assertSame( 'off', $autoload );

		update_option(
			Settings_Page::OPTION_NAME,
			array_merge(
				$settings,
				array(
					'audience' => 'Already native',
				)
			),
			false
		);

		$page->maybe_migrate_from_acf();

		$this->assertSame( 'Already native', get_option( Settings_Page::OPTION_NAME )['audience'] );
	}

	public function test_save_multilang_fields_is_not_hooked_to_admin_init_and_saves_once_on_initial_option_insert(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		delete_option( Settings_Page::OPTION_NAME );

		$settings_repo = new Settings_Repository();
		$bridge        = new class( $settings_repo ) extends Multilingual_Bridge {
			public int $save_calls = 0;

			public function is_active(): bool {
				return true;
			}

			public function get_languages(): array {
				return array(
					array(
						'slug'     => 'en',
						'name'     => 'English',
						'flag_url' => '',
					),
					array(
						'slug'     => 'de',
						'name'     => 'Deutsch',
						'flag_url' => '',
					),
				);
			}

			public function save_all_language_values( array $data ): void {
				++$this->save_calls;
				parent::save_all_language_values( $data );
			}
		};

		$page = new Settings_Page( $bridge, new Core_AI_Service(), $settings_repo );
		$page->register_hooks();
		$page->register_settings();

		$this->assertFalse( has_action( 'admin_init', array( $page, 'save_multilang_fields' ) ) );

		$_POST['option_page']      = Settings_Page::OPTION_GROUP;
		$_POST['pwai_lang']        = array( 'de' => array( 'identity' => 'Saved once' ) );
		$_POST['_pwai_lang_nonce'] = wp_create_nonce( 'pwai_save_multilang' );

		update_option( Settings_Page::OPTION_NAME, array( 'identity' => 'Global' ), false );

		$this->assertSame( 1, $bridge->save_calls );
		$this->assertSame( 'Saved once', get_option( 'options_identity_de' ) );
	}

	public function test_maybe_migrate_from_acf_skips_ajax_and_uses_zero_queries_after_flag(): void {
		update_option( 'options_identity', 'Legacy AJAX identity', false );
		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$page->maybe_migrate_from_acf();
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertFalse( get_option( Settings_Page::OPTION_NAME, false ) );

		$page->maybe_migrate_from_acf();
		$this->assertSame( 'Legacy AJAX identity', get_option( Settings_Page::OPTION_NAME )['identity'] );

		wp_load_alloptions();
		$before = get_num_queries();
		$page->maybe_migrate_from_acf();
		$this->assertSame( 0, get_num_queries() - $before );
	}

	public function test_non_string_superglobals_do_not_trigger_type_errors_on_settings_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$_GET['tab']               = array( 'context' );
		$_POST['option_page']      = array( Settings_Page::OPTION_GROUP );
		$_POST['pwai_lang']        = array( 'de' => array( 'identity' => 'Ignored' ) );
		$_POST['_pwai_lang_nonce'] = array( 'not-a-string' );

		$page = new Settings_Page( null, new Core_AI_Service(), new Settings_Repository() );
		$page->register_settings();

		ob_start();
		$page->render_page();
		$html = (string) ob_get_clean();
		$page->save_multilang_fields();

		$this->assertStringContainsString( 'AI Providers', $html );
		$this->assertFalse( get_option( 'options_identity_de', false ) );
	}
}
