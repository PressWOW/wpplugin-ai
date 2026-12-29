<?php
/**
 * Settings repository integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Options\Settings_Repository;

final class SettingsRepositoryIntegrationTest extends WP_UnitTestCase {

	private Settings_Repository $repository;

	public function set_up(): void {
		parent::set_up();
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
		delete_option( Settings_Repository::OPTION );
	}

	public function tear_down(): void {
		foreach ( array(
			Settings_Repository::OPTION,
			'options_identity_fr',
			'options_identity_de',
			'options_audience_en',
			'options_audience_de',
			'pwai_url_content',
			'pwai_url_content_en',
			'pwai_url_content_de',
		) as $option ) {
			delete_option( $option );
		}

		parent::tear_down();
	}

	public function test_stored_data_is_typed_sanitized_and_preserves_unknown_keys(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'ai_provider'       => 'old-provider',
				'use_seo_audiences' => '1',
				'future_key'        => array( 'keep' ),
			),
			false
		);

		$this->assertSame( 'old-provider', $this->repository->string( 'ai_provider' ) );
		$this->assertTrue( $this->repository->bool( 'use_seo_audiences' ) );

		$sanitized = $this->repository->sanitize(
			array(
				'ai_provider'  => 'Open AI<script>',
				'example_urls' => array( 'https://example.com/a', array( 'url' => 'javascript:alert(1)' ) ),
			)
		);

		$this->assertSame( array( 'keep' ), $sanitized['future_key'] );
		$this->assertSame( 'openaiscript', $sanitized['ai_provider'] );
		$this->assertSame( array( array( 'url' => 'https://example.com/a' ) ), $sanitized['example_urls'] );
	}

	public function test_multilingual_reads_and_url_content_are_batched_and_writes_invalidate_memo(): void {
		update_option( 'options_audience_en', 'English', false );
		update_option( 'options_audience_de', 'Deutsch', false );
		update_option( 'pwai_url_content_en', array( 'https://example.org/en' => array( 'text' => 'EN text' ) ), false );
		update_option( 'pwai_url_content_de', array( 'https://example.org/de' => array( 'text' => 'DE text' ) ), false );

		wp_cache_flush();
		wp_load_alloptions();
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();

		$before      = get_num_queries();
		$values      = $this->repository->language_values( array( 'en', 'de' ) );
		$after_batch = get_num_queries();
		$en_content  = $this->repository->url_content( 'en' );
		$de_content  = $this->repository->url_content( 'de' );

		$this->assertLessThanOrEqual( 1, $after_batch - $before );
		$this->assertSame( 0, get_num_queries() - $after_batch );
		$this->assertSame( 'English', $values['en']['audience'] );
		$this->assertSame( 'Deutsch', $values['de']['audience'] );
		$this->assertSame( 'EN text', $en_content['https://example.org/en']['text'] );
		$this->assertSame( 'DE text', $de_content['https://example.org/de']['text'] );

		update_option( 'options_audience_en', 'Changed', false );
		$this->assertSame( 'Changed', $this->repository->language_value( 'audience', 'en' ) );
	}

	public function test_get_for_language_respects_explicit_empty_values_and_url_helpers_prune_stale_entries(): void {
		update_option( Settings_Repository::OPTION, array( 'identity' => 'Global identity' ), false );
		delete_option( 'options_identity_fr' );
		update_option( 'options_identity_de', '', false );

		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
		$this->repository->prime( array( 'options_identity_fr', 'options_identity_de' ) );
		$values = $this->repository->language_values( array( 'fr', 'de' ) );

		$this->assertSame( '', $values['fr']['identity'] );
		$this->assertSame( '', $values['de']['identity'] );
		$this->assertSame( 'Global identity', $this->repository->get_for_language( 'identity', '' ) );
		$this->assertSame( 'Global identity', $this->repository->get_for_language( 'identity', 'fr' ) );
		$this->assertSame( '', $this->repository->get_for_language( 'identity', 'de' ) );

		$urls = $this->repository->extract_urls(
			array(
				' https://example.org/one ',
				array( 'url' => 'https://example.org/two' ),
				'https://example.org/one',
				'javascript:alert(1)',
				array( 'url' => array( 'not-scalar' ) ),
			)
		);
		$this->assertSame( array( 'https://example.org/one', 'https://example.org/two' ), $urls );

		$this->repository->update_url_content(
			array(
				'https://example.org/one' => array( 'text' => 'One' ),
				'https://example.org/old' => array( 'text' => 'Old' ),
			)
		);
		$this->repository->prune_url_content( array( array( 'url' => 'https://example.org/one' ) ) );
		$this->assertSame( array( 'https://example.org/one' => array( 'text' => 'One' ) ), $this->repository->url_content() );
	}

	public function test_switch_blog_clears_settings_and_option_memoization(): void {
		update_option( Settings_Repository::OPTION, array( 'identity' => 'Site A' ), false );
		update_option( 'options_identity_de', 'DE Site A', false );
		delete_option( 'options_identity_fr' );

		$this->assertSame( 'Site A', $this->repository->string( 'identity' ) );
		$this->assertSame( 'DE Site A', $this->repository->language_value( 'identity', 'de' ) );
		$this->assertNull( $this->repository->language_value( 'identity', 'fr', null ) );

		$site_b_settings = static fn(): array => array( 'identity' => 'Site B' );
		$site_b_de       = static fn(): string => 'DE Site B';
		$site_b_fr       = static fn(): string => 'FR Site B';

		add_filter( 'pre_option_' . Settings_Repository::OPTION, $site_b_settings );
		add_filter( 'pre_option_options_identity_de', $site_b_de );
		add_filter( 'pre_option_options_identity_fr', $site_b_fr );

		try {
			// Memoized values stay cached until switch_blog fires.
			$this->assertSame( 'Site A', $this->repository->string( 'identity' ) );
			$this->assertSame( 'DE Site A', $this->repository->language_value( 'identity', 'de' ) );
			$this->assertNull( $this->repository->language_value( 'identity', 'fr', null ) );

			do_action( 'switch_blog', 2, 1, 'switch' );

			$this->assertSame( 'Site B', $this->repository->string( 'identity' ) );
			$this->assertSame( 'DE Site B', $this->repository->language_value( 'identity', 'de' ) );
			$this->assertSame( 'FR Site B', $this->repository->language_value( 'identity', 'fr', null ) );
		} finally {
			remove_filter( 'pre_option_' . Settings_Repository::OPTION, $site_b_settings );
			remove_filter( 'pre_option_options_identity_de', $site_b_de );
			remove_filter( 'pre_option_options_identity_fr', $site_b_fr );
		}
	}
}
