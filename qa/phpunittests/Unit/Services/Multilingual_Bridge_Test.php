<?php

declare( strict_types=1 );

namespace PressWOW\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Services\Multilingual_Bridge;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class Multilingual_Bridge_Test extends TestCase {

	protected function tearDown(): void {
		if ( function_exists( 'delete_option' ) ) {
			foreach ( array( 'options_identity_en', 'options_identity_de', 'options_example_urls_en', 'options_example_urls_de', 'pwai_url_content_en', 'pwai_url_content_de' ) as $option_name ) {
				delete_option( $option_name );
			}
		}

		parent::tearDown();
	}

	public function test_presswow_multilanguage_takes_precedence_and_normalizes_language_records(): void {
		$this->load_stubs( 'precedence' );

		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		self::assertTrue( $bridge->is_active() );
		self::assertSame( 'presswow-multilanguage', $bridge->get_provider() );
		self::assertSame(
			array(
				array(
					'slug'     => 'en',
					'name'     => 'English',
					'flag_url' => 'https://example.test/en.svg',
				),
				array(
					'slug'     => 'de',
					'name'     => 'Deutsch',
					'flag_url' => 'https://example.test/de.svg',
				),
			),
			$bridge->get_languages()
		);
		self::assertSame( 'de', $bridge->get_current_language() );
		self::assertSame( 'en', $bridge->get_default_language() );
		self::assertSame( 'de', $bridge->get_post_language( 42 ) );
	}

	public function test_polylang_public_apis_remain_the_second_choice_with_attachment_parent_fallback(): void {
		$this->load_stubs( 'polylang' );
		$parent_id     = 7;
		$attachment_id = 9;

		if ( function_exists( 'wp_insert_post' ) ) {
			$parent_id     = wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'publish',
					'post_title'  => 'Parent',
				)
			);
			$attachment_id = wp_insert_post(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'post_parent' => $parent_id,
				)
			);
		}

		$GLOBALS['pwai_test_post_types'][ $attachment_id ]     = 'attachment';
		$GLOBALS['pwai_test_parents'][ $attachment_id ]        = $parent_id;
		$GLOBALS['pwai_test_polylang_languages'][ $parent_id ] = 'de';

		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		self::assertSame( 'polylang', $bridge->get_provider() );
		self::assertSame(
			array(
				array(
					'slug'     => 'en',
					'name'     => 'English',
					'flag_url' => 'https://example.test/en.png',
				),
				array(
					'slug'     => 'de',
					'name'     => 'Deutsch',
					'flag_url' => 'https://example.test/de.png',
				),
			),
			$bridge->get_languages()
		);
		self::assertSame( 'de', $bridge->get_current_language() );
		self::assertSame( 'en', $bridge->get_default_language() );
		self::assertSame( 'de', $bridge->get_post_language( $attachment_id ) );
	}

	public function test_neutral_fallback_has_no_provider_or_language_context(): void {
		$this->load_stubs( 'neutral' );

		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		self::assertFalse( $bridge->is_active() );
		self::assertSame( 'neutral', $bridge->get_provider() );
		self::assertSame( array(), $bridge->get_languages() );
		self::assertSame( '', $bridge->get_current_language() );
		self::assertSame( '', $bridge->get_default_language() );
		self::assertSame( '', $bridge->get_post_language( 42 ) );
	}

	public function test_registered_language_validation_rejects_unknown_and_empty_catalog_saves(): void {
		$this->load_stubs( 'neutral' );
		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		self::assertFalse( $bridge->is_registered_language( 'de' ) );

		$bridge->save_all_language_values(
			array(
				'de' => array( 'identity' => 'Must not be stored' ),
			)
		);

		self::assertFalse( get_option( 'options_identity_de', false ) );
	}

	public function test_language_settings_example_urls_copy_and_generated_url_content_keep_existing_suffixes(): void {
		$this->load_stubs( 'storage' );
		update_option( 'options_identity_en', 'English identity', false );
		update_option( 'options_example_urls_en', array( array( 'url' => 'https://example.test/en' ) ), false );
		update_option(
			'pwai_url_content_en',
			array(
				'https://example.test/en' => array(
					'text'       => 'English source',
					'fetched_at' => '2026-08-09T00:00:00Z',
				),
			),
			false
		);

		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		$values = $bridge->get_all_language_values();

		self::assertSame( 'en', $bridge->get_current_language() );
		self::assertSame( 'English identity', $values['en']['identity'] );
		self::assertSame( array( array( 'url' => 'https://example.test/en' ) ), $values['en']['example_urls'] );

		$bridge->save_all_language_values(
			array(
				'de' => array(
					'identity'     => 'German identity',
					'example_urls' => array( 'https://example.test/de' ),
				),
			)
		);
		self::assertSame( 'German identity', get_option( 'options_identity_de' ) );
		self::assertSame(
			array( array( 'url' => 'https://example.test/de' ) ),
			get_option( 'options_example_urls_de' )
		);

		$bridge->copy_from_language( 'en', 'de' );

		self::assertSame( 'English identity', get_option( 'options_identity_de' ) );
		self::assertSame( get_option( 'options_example_urls_en' ), get_option( 'options_example_urls_de' ) );
		self::assertSame( get_option( 'pwai_url_content_en' ), get_option( 'pwai_url_content_de' ) );
	}

	public function test_copy_clears_target_url_content_when_source_has_none(): void {
		$this->load_stubs( 'storage' );
		if ( function_exists( 'delete_option' ) ) {
			delete_option( 'pwai_url_content_en' );
		}
		update_option(
			'pwai_url_content_de',
			array(
				'https://example.test/stale' => array( 'text' => 'Stale target content' ),
			),
			false
		);

		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		self::assertTrue( $bridge->is_registered_language( 'en' ) );
		self::assertFalse( $bridge->is_registered_language( 'fr' ) );

		$bridge->copy_from_language( 'en', 'de' );

		self::assertSame( array(), get_option( 'pwai_url_content_de' ) );
	}

	public function test_non_string_pwai_lang_query_param_is_safely_ignored(): void {
		$this->load_stubs( 'polylang' );
		$_GET['pwai_lang'] = array( 'de' );

		try {
			$bridge = new Multilingual_Bridge( new Settings_Repository() );
			self::assertSame( 'de', $bridge->get_current_language() );
		} finally {
			unset( $_GET['pwai_lang'] );
		}
	}

	private function load_stubs( string $scenario ): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Isolated test-process scenario selector.
		putenv( 'PWAI_MULTILINGUAL_TEST_SCENARIO=' . $scenario );
		require dirname( __DIR__, 2 ) . '/support/multilingual-functions.php';
	}
}
