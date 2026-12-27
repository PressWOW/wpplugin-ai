<?php
/**
 * Shared real-provider multilingual behavior contract.
 *
 * The same class runs unchanged in provider-exclusive Polylang and PressWOW
 * Multi-Language WordPress processes.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Admin\Settings_Page;
use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Services\Multilingual_Bridge;

final class MultilingualProviderBehaviorTest extends WP_UnitTestCase {

	private string $provider;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		$languages = array(
			array( 'code' => 'en', 'locale' => 'en_US', 'name' => 'English', 'native_name' => 'English', 'direction' => 'ltr', 'flag' => 'en', 'active' => true, 'position' => 0 ),
			array( 'code' => 'de', 'locale' => 'de_DE', 'name' => 'German', 'native_name' => 'Deutsch', 'direction' => 'ltr', 'flag' => 'de', 'active' => true, 'position' => 1 ),
		);
		$provider  = (string) getenv( 'PRESSWOW_MULTILINGUAL_PROVIDER' );

		if ( 'polylang' === $provider ) {
			PLL()->model->clean_languages_cache();
			foreach ( $languages as $language ) {
				$result = PLL()->model->add_language(
					array(
						'locale'         => $language['locale'],
						'name'           => $language['name'],
						'slug'           => $language['code'],
						'flag_code'      => 'en' === $language['code'] ? 'us' : $language['flag'],
						'no_default_cat' => true,
					)
				);
				if ( is_wp_error( $result ) ) {
					throw new RuntimeException( $result->get_error_message() );
				}
			}
			PLL()->model->update_default_lang( 'en' );
			if ( null === PLL()->posts ) {
				PLL()->init();
			}
			return;
		}

		$admin_id = $factory->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		try {
			$settings_request = static function ( array $data ): void {
				$request = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
				$request->set_body_params( $data );
				$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
				$response = rest_do_request( $request );
				if ( 200 !== $response->get_status() ) {
					throw new RuntimeException( (string) wp_json_encode( $response->get_data() ) );
				}
			};
			foreach ( $languages as $language ) {
				$settings_request( array( 'action' => 'add_language', 'language' => $language ) );
			}
			$settings_request( array( 'action' => 'set_default', 'code' => 'en' ) );
			$settings_request( array( 'action' => 'set_post_type_mode', 'object_type' => 'post', 'mode' => 'linked' ) );
		} finally {
			wp_set_current_user( 0 );
		}
	}

	public function set_up(): void {
		parent::set_up();
		$this->provider = (string) getenv( 'PRESSWOW_MULTILINGUAL_PROVIDER' );
		Pwai_Test_AI_Prompt_Builder::reset();
		$this->delete_ai_options();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $_GET['pwai_lang'] );
		Pwai_Test_AI_Prompt_Builder::reset();
		remove_all_filters( 'pre_http_request' );
		$this->delete_ai_options();
		wp_set_current_user( 0 );
		parent::tear_down();
		if ( 'polylang' === $this->provider ) {
			PLL()->model->clean_languages_cache();
			wp_cache_flush();
		}
	}

	public function test_provider_is_exclusive_and_normalizes_languages_flags_current_and_default(): void {
		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		$this->assertSame( $this->provider, $bridge->get_provider() );
		$this->assertSame( 'polylang' === $this->provider, function_exists( 'pll_languages_list' ) );
		$this->assertSame( 'presswow-multilanguage' === $this->provider, function_exists( 'pwmlang_get_languages' ) );
		$this->assertSame( 'en', $bridge->get_default_language() );
		$this->assertSame( 'en', $bridge->get_current_language() );

		$languages = $bridge->get_languages();
		$this->assertSame( array( 'en', 'de' ), wp_list_pluck( $languages, 'slug' ) );
		foreach ( $languages as $language ) {
			$this->assertNotSame( '', $language['name'] );
			$this->assertNotSame( '', $language['flag_url'] );
		}
	}

	public function test_language_settings_urls_fetch_copy_and_empty_values_keep_per_language_storage(): void {
		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		$bridge->save_all_language_values(
			array(
				'en' => $this->language_fields( 'English' ),
				'de' => $this->language_fields( 'German' ),
			)
		);

		$this->assertSame( 'English identity', get_option( 'options_identity_en' ) );
		$this->assertSame( 'German brand voice', get_option( 'options_brand_voice_de' ) );
		$this->assertSame( array( array( 'url' => 'https://example.org/german' ) ), get_option( 'options_example_urls_de' ) );

		add_filter(
			'pre_http_request',
			static fn( mixed $preempt, array $args, string $url ): mixed => 'https://example.org/german' === $url
				? array(
					'headers'  => array(),
					'body'     => '<main>German provider matrix URL content</main>',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
					'filename' => null,
				)
				: $preempt,
			10,
			3
		);
		$fetch = $this->rest_request(
			'POST',
			'/pwai/v1/fetch-urls',
			array( 'urls' => array( 'https://example.org/german' ), 'language' => 'de' )
		);
		$this->assertSame( 200, $fetch->get_status() );
		$this->assertStringContainsString( 'German provider matrix URL content', get_option( 'pwai_url_content_de' )['https://example.org/german']['text'] );

		$copy = $this->rest_request( 'POST', '/pwai/v1/copy-language', array( 'from_lang' => 'de', 'to_lang' => 'en' ) );
		$this->assertSame( 200, $copy->get_status() );
		$this->assertSame( 'German identity', get_option( 'options_identity_en' ) );
		$this->assertSame( get_option( 'pwai_url_content_de' ), get_option( 'pwai_url_content_en' ) );

		update_option( 'options_identity_de', '', false );
		update_option( 'options_identity_en', 'Populated target identity', false );
		update_option( 'options_identity', 'Global fallback must not leak', false );
		$this->assertSame( '', ( new Settings_Repository() )->get_for_language( 'identity', 'de' ) );
		update_option( 'pwai_url_content_de', array(), false );
		$copy = $this->rest_request( 'POST', '/pwai/v1/copy-language', array( 'from_lang' => 'de', 'to_lang' => 'en' ) );
		$this->assertSame( 200, $copy->get_status() );
		$this->assertSame( '', get_option( 'options_identity_en' ) );
		$this->assertSame( array(), get_option( 'pwai_url_content_en' ) );
	}

	public function test_attachment_language_selects_matching_ai_context(): void {
		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		$bridge->save_all_language_values(
			array(
				'en' => $this->language_fields( 'English' ),
				'de' => $this->language_fields( 'German' ),
			)
		);

		$parent_id = self::factory()->post->create();
		$this->assign_post_language( $parent_id, 'de' );
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Provider matrix attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $parent_id,
			)
		);
		$this->assertIsInt( $attachment_id );

		if ( 'presswow-multilanguage' === $this->provider ) {
			$this->pwml_settings( array( 'action' => 'set_post_type_mode', 'object_type' => 'attachment', 'mode' => 'linked' ) );
			$result = pwmlang_set_post_language( $attachment_id, 'de' );
			$this->assertNotWPError( $result );
		} else {
			$this->assertFalse( pll_get_post_language( $attachment_id, 'slug' ) );
		}

		try {
			$this->assertSame( 'de', $bridge->get_post_language( $attachment_id ) );
			Pwai_Test_AI_Prompt_Builder::$responses[] = '{"value":"Generated attachment result"}';
			$response = $this->rest_request(
				'POST',
				'/pwai/v1/field-generate',
				array(
					'post_id'       => $attachment_id,
					'template_path' => '/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
					'prompt'        => 'Generate for the attachment.',
				)
			);
			$this->assertSame( 200, $response->get_status() );
			$this->assertStringContainsString( 'German identity', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
			$this->assertStringContainsString( 'Language: de', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
		} finally {
			if ( 'presswow-multilanguage' === $this->provider ) {
				$this->pwml_settings( array( 'action' => 'set_post_type_mode', 'object_type' => 'attachment', 'mode' => 'off' ) );
			}
		}
	}

	public function test_assigned_post_language_selects_matching_ai_context_and_generated_url_content(): void {
		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		$bridge->save_all_language_values(
			array(
				'en' => $this->language_fields( 'English' ),
				'de' => $this->language_fields( 'German' ),
			)
		);
		update_option(
			'pwai_url_content_de',
			array( 'https://example.test/de' => array( 'text' => 'German generated URL content', 'fetched_at' => '2026-08-09T00:00:00Z' ) ),
			false
		);

		$post_id = self::factory()->post->create();
		$this->assign_post_language( $post_id, 'de' );
		$this->assertSame( 'de', $bridge->get_post_language( $post_id ) );

		Pwai_Test_AI_Prompt_Builder::$responses[] = '{"value":"Generated German result"}';
		$response = $this->rest_request(
			'POST',
			'/pwai/v1/field-generate',
			array(
				'post_id'       => $post_id,
				'template_path' => '/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
				'prompt'        => 'Generate.',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'German identity', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
		$this->assertStringContainsString( 'Language: de', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
		$this->assertStringContainsString( 'German generated URL content', Pwai_Test_AI_Prompt_Builder::$calls[0]['user'] );
	}

	public function test_default_post_language_selects_default_ai_context(): void {
		( new Multilingual_Bridge( new Settings_Repository() ) )->save_all_language_values(
			array(
				'en' => $this->language_fields( 'English' ),
				'de' => $this->language_fields( 'German' ),
			)
		);
		$post_id = self::factory()->post->create();
		$bridge  = new Multilingual_Bridge( new Settings_Repository() );
		$this->assertSame( 'en', $bridge->get_post_language( $post_id ) ?: $bridge->get_default_language() );

		Pwai_Test_AI_Prompt_Builder::$responses[] = '{"value":"Generated English result"}';
		$response = $this->rest_request(
			'POST',
			'/pwai/v1/field-generate',
			array(
				'post_id'       => $post_id,
				'template_path' => '/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
				'prompt'        => 'Generate.',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'English identity', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
		$this->assertStringContainsString( 'Language: en', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
	}

	public function test_integrated_mode_uses_language_settings_without_translation_siblings(): void {
		if ( 'presswow-multilanguage' !== $this->provider ) {
			$this->markTestSkipped( 'Not applicable: Polylang has no integrated content mode.' );
		}

		$this->pwml_settings( array( 'action' => 'set_post_type_mode', 'object_type' => 'post', 'mode' => 'integrated' ) );
		try {
			( new Multilingual_Bridge( new Settings_Repository() ) )->save_all_language_values(
				array(
					'en' => $this->language_fields( 'English' ),
					'de' => $this->language_fields( 'German' ),
				)
			);
			$post_id = self::factory()->post->create();
			$this->assertSame( '', pwmlang_get_post_language( $post_id ) );
			$this->assertSame( array(), pwmlang_get_post_translations( $post_id ) );

			Pwai_Test_AI_Prompt_Builder::$responses[] = '{"value":"Integrated German result"}';
			$_GET['pwai_lang'] = 'de';
			$response = $this->rest_request(
				'POST',
				'/pwai/v1/field-generate',
				array(
					'post_id'       => $post_id,
					'template_path' => '/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
					'prompt'        => 'Generate in integrated mode.',
				)
			);
			$this->assertSame( 200, $response->get_status() );
			$this->assertStringContainsString( 'German identity', Pwai_Test_AI_Prompt_Builder::$calls[0]['system'] );
			$this->assertSame( 1, wp_count_posts( 'post' )->publish + wp_count_posts( 'post' )->draft );
		} finally {
			unset( $_GET['pwai_lang'] );
			$this->pwml_settings( array( 'action' => 'set_post_type_mode', 'object_type' => 'post', 'mode' => 'linked' ) );
		}
	}

	public function test_unknown_language_is_rejected_before_generation_fetch_or_storage(): void {
		update_option( 'options_identity_de', 'Target must remain unchanged', false );
		$generate = $this->rest_request( 'POST', '/pwai/v1/generate', array( 'field' => 'identity', 'language' => 'xx' ) );
		$fetch    = $this->rest_request( 'POST', '/pwai/v1/fetch-urls', array( 'urls' => array( 'https://example.test/unknown' ), 'language' => 'xx' ) );
		$copy     = $this->rest_request( 'POST', '/pwai/v1/copy-language', array( 'from_lang' => 'xx', 'to_lang' => 'de' ) );

		$this->assertSame( 400, $generate->get_status() );
		$this->assertSame( 'pwai_invalid_language', $generate->get_data()['code'] );
		$this->assertSame( 400, $fetch->get_status() );
		$this->assertSame( 'pwai_invalid_language', $fetch->get_data()['code'] );
		$this->assertSame( 400, $copy->get_status() );
		$this->assertSame( 'pwai_invalid_language', $copy->get_data()['code'] );
		$this->assertSame( array(), Pwai_Test_AI_Prompt_Builder::$calls );
		$this->assertFalse( get_option( 'pwai_url_content_xx', false ) );
		$this->assertFalse( get_option( 'options_identity_xx', false ) );
		$this->assertSame( 'Target must remain unchanged', get_option( 'options_identity_de' ) );
	}

	/** @return array<string, mixed> */
	private function language_fields( string $prefix ): array {
		return array(
			'audience'     => $prefix . ' audience',
			'identity'     => $prefix . ' identity',
			'brand_voice'  => $prefix . ' brand voice',
			'key_terms'    => $prefix . ' terms',
			'offerings'    => $prefix . ' offerings',
			'anti_voice'   => $prefix . ' anti voice',
			'example_urls' => array( 'https://example.org/' . strtolower( $prefix ) ),
		);
	}

	/** @param array<string, mixed> $data */
	private function pwml_settings( array $data ): void {
		$response = $this->rest_request( 'POST', '/pwmlang/v1/settings', $data );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	private function assign_post_language( int $post_id, string $language ): void {
		if ( 'presswow-multilanguage' === $this->provider ) {
			$this->assertNotWPError( pwmlang_set_post_language( $post_id, $language ) );
			return;
		}

		$this->assertTrue( pll_set_post_language( $post_id, $language ) );
	}

	/** @param array<string, mixed> $params */
	private function rest_request( string $method, string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $params );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

		return rest_do_request( $request );
	}

	private function delete_ai_options(): void {
		foreach ( array( 'en', 'de', 'xx' ) as $language ) {
			foreach ( array( 'audience', 'identity', 'brand_voice', 'key_terms', 'offerings', 'anti_voice', 'example_urls' ) as $field ) {
				delete_option( "options_{$field}_{$language}" );
			}
			delete_option( "pwai_url_content_{$language}" );
		}
		delete_option( Settings_Page::OPTION_NAME );
		delete_option( 'options_identity' );
	}
}
