<?php
/**
 * Pure unit tests for the Multilingual_Bridge service.
 *
 * @package PressWOW\AI\Tests
 */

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
	public function test_presswow_multilanguage_normalizes_language_records(): void {
		$this->load_stubs( 'active' );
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

	public function test_neutral_fallback_has_no_provider_and_rejects_unregistered_saves(): void {
		$this->load_stubs( 'neutral' );
		$bridge = new Multilingual_Bridge( new Settings_Repository() );

		self::assertFalse( $bridge->is_active() );
		self::assertSame( 'neutral', $bridge->get_provider() );
		self::assertSame( array(), $bridge->get_languages() );
		self::assertSame( '', $bridge->get_current_language() );
		self::assertSame( '', $bridge->get_default_language() );
		self::assertSame( '', $bridge->get_post_language( 42 ) );
		self::assertFalse( $bridge->is_registered_language( 'de' ) );

		$bridge->save_all_language_values( array( 'de' => array( 'identity' => 'Must not be stored' ) ) );
		self::assertFalse( get_option( 'options_identity_de', false ) );
	}

	public function test_language_storage_copy_and_empty_source_clearing_preserve_suffixes(): void {
		$this->load_stubs( 'storage' );
		update_option( 'options_identity_en', 'English identity', false );
		update_option( 'options_example_urls_en', array( array( 'url' => 'https://example.test/en' ) ), false );
		update_option(
			'pwai_url_content_en',
			array( 'https://example.test/en' => array( 'text' => 'English source', 'fetched_at' => '2026-08-09T00:00:00Z' ) ),
			false
		);

		$bridge = new Multilingual_Bridge( new Settings_Repository() );
		$values = $bridge->get_all_language_values();

		self::assertSame( 'en', $bridge->get_current_language() );
		self::assertTrue( $bridge->is_registered_language( 'en' ) );
		self::assertFalse( $bridge->is_registered_language( 'fr' ) );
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
		self::assertSame( array( array( 'url' => 'https://example.test/de' ) ), get_option( 'options_example_urls_de' ) );

		$bridge->copy_from_language( 'en', 'de' );
		self::assertSame( 'English identity', get_option( 'options_identity_de' ) );
		self::assertSame( get_option( 'options_example_urls_en' ), get_option( 'options_example_urls_de' ) );
		self::assertSame( get_option( 'pwai_url_content_en' ), get_option( 'pwai_url_content_de' ) );

		unset( $GLOBALS['pwai_test_options']['pwai_url_content_en'] );
		$bridge->copy_from_language( 'en', 'de' );
		self::assertSame( array(), get_option( 'pwai_url_content_de' ) );
	}

	public function test_non_string_pwai_lang_query_param_is_safely_ignored(): void {
		$this->load_stubs( 'active' );
		$_GET['pwai_lang'] = array( 'en' );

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
