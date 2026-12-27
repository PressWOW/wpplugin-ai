<?php
/**
 * Settings repository integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Options\Settings_Repository;

class SettingsRepositoryIntegrationTest extends WP_UnitTestCase {

	private Settings_Repository $repository;

	protected function setUp(): void {
		parent::setUp();
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
		delete_option( Settings_Repository::OPTION );
		delete_option( Settings_Repository::MIGRATION_OPTION );
	}

	protected function tearDown(): void {
		delete_option( Settings_Repository::OPTION );
		delete_option( Settings_Repository::MIGRATION_OPTION );
		delete_option( 'options_identity_fr' );
		delete_option( 'options_identity_de' );
		delete_option( 'options_audience_en' );
		delete_option( 'options_audience_de' );
		delete_option( 'pwai_url_content_en' );
		delete_option( 'pwai_url_content_de' );
		parent::tearDown();
	}

	public function test_old_data_is_typed_sanitized_and_preserves_unknown_keys(): void {
		update_option(
			Settings_Repository::OPTION,
			array(
				'ai_provider'       => 'old-provider',
				'use_seo_audiences' => '1',
				'future_key'         => array( 'keep' ),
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

	public function test_multilingual_reads_are_batched_and_writes_invalidate_memo(): void {
		update_option( 'options_audience_en', 'English', false );
		update_option( 'options_audience_de', 'Deutsch', false );
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
		$before = get_num_queries();
		$values = $this->repository->language_values( array( 'en', 'de' ) );
		$this->assertLessThanOrEqual( 1, get_num_queries() - $before );
		$this->assertSame( 'English', $values['en']['audience'] );
		$this->assertSame( 'Deutsch', $values['de']['audience'] );

		update_option( 'options_audience_en', 'Changed', false );
		$this->assertSame( 'Changed', $this->repository->language_value( 'audience', 'en' ) );
	}

	public function test_legacy_repeater_reads_use_two_batches(): void {
		update_option( 'options_audience', 'Legacy', false );
		update_option( 'options_example_urls', 2, false );
		update_option( 'options_example_urls_0_url', 'https://example.com/a', false );
		update_option( 'options_example_urls_1_url', 'https://example.com/b', false );
		wp_cache_flush();
		$before = get_num_queries();
		$legacy = $this->repository->legacy_settings();
		$this->assertLessThanOrEqual( 3, get_num_queries() - $before );
		$this->assertSame( 'Legacy', $legacy['audience'] );
		$this->assertCount( 2, $legacy['example_urls'] );
	}

	public function test_lost_migration_race_reloads_the_winning_settings(): void {
		global $wpdb;

		update_option( 'options_ai_provider', 'legacy-provider', false );
		$winning_settings = array_merge(
			Settings_Repository::DEFAULTS,
			array( 'ai_provider' => 'legacy-provider' )
		);
		$insert_result        = null;
		$post_add_hooks       = array();
		$insert_competing_row = static function ( string $option ) use ( $wpdb, $winning_settings, &$insert_result ): void {
			if ( Settings_Repository::OPTION !== $option ) {
				return;
			}

			$insert_result = $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => Settings_Repository::OPTION,
					'option_value' => maybe_serialize( $winning_settings ),
					'autoload'     => 'off',
				),
				array( '%s', '%s', '%s' )
			);
			wp_cache_delete( Settings_Repository::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		};
		$record_dynamic_hook = static function () use ( &$post_add_hooks ): void {
			$post_add_hooks[] = 'dynamic';
		};
		$record_global_hook  = static function ( string $option ) use ( &$post_add_hooks ): void {
			if ( Settings_Repository::OPTION === $option ) {
				$post_add_hooks[] = 'global';
			}
		};

		add_action( 'add_option', $insert_competing_row );
		add_action( 'add_option_' . Settings_Repository::OPTION, $record_dynamic_hook );
		add_action( 'added_option', $record_global_hook );
		try {
			$migrated = $this->repository->migrate_legacy();
		} finally {
			remove_action( 'add_option', $insert_competing_row );
			remove_action( 'add_option_' . Settings_Repository::OPTION, $record_dynamic_hook );
			remove_action( 'added_option', $record_global_hook );
		}

		$stored_value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				Settings_Repository::OPTION
			)
		);

		$this->assertSame( 1, $insert_result );
		$this->assertSame( $winning_settings, maybe_unserialize( $stored_value ) );
		$this->assertSame( 'legacy-provider', $this->repository->string( 'ai_provider' ) );
		$this->assertFalse( $migrated );
		$this->assertSame( array(), $post_add_hooks );
	}

	public function test_get_for_language_extract_urls_and_prune_url_content(): void {
		update_option(
			Settings_Repository::OPTION,
			array( 'identity' => 'Global identity' ),
			false
		);
		update_option( 'options_identity_de', '', false );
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
		$this->assertSame(
			array( 'https://example.org/one' => array( 'text' => 'One' ) ),
			$this->repository->url_content()
		);

		delete_option( 'options_identity_de' );
		delete_option( 'pwai_url_content' );
	}

	public function test_missing_language_option_falls_back_to_global_after_prime_and_language_values(): void {
		update_option(
			Settings_Repository::OPTION,
			array( 'identity' => 'Global identity' ),
			false
		);
		delete_option( 'options_identity_fr' );
		update_option( 'options_identity_de', '', false );

		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();
		$this->repository->prime( array( 'options_identity_fr', 'options_identity_de' ) );
		$values = $this->repository->language_values( array( 'fr', 'de' ) );

		$this->assertSame( '', $values['fr']['identity'] );
		$this->assertSame( '', $values['de']['identity'] );
		$this->assertSame( 'Global identity', $this->repository->get_for_language( 'identity', 'fr' ) );
		$this->assertSame( '', $this->repository->get_for_language( 'identity', 'de' ) );
	}

	public function test_legacy_settings_uses_defaults_when_legacy_options_are_absent(): void {
		foreach ( array_keys( Settings_Repository::DEFAULTS ) as $key ) {
			delete_option( "options_{$key}" );
		}
		wp_cache_flush();

		$legacy = $this->repository->legacy_settings();

		$this->assertSame( Settings_Repository::DEFAULTS, $legacy );
	}

	public function test_migrate_legacy_sets_autoloaded_flag_and_subsequent_calls_execute_zero_queries(): void {
		global $wpdb;

		update_option( 'options_identity', 'Legacy identity', false );
		$this->assertTrue( $this->repository->migrate_legacy() );
		$this->assertSame( Settings_Repository::MIGRATION_VERSION, get_option( Settings_Repository::MIGRATION_OPTION ) );

		$autoload = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
				Settings_Repository::MIGRATION_OPTION
			)
		);
		$this->assertContains( $autoload, array( 'on', 'yes' ) );

		wp_load_alloptions();
		$before = get_num_queries();
		$this->assertFalse( $this->repository->migrate_legacy() );
		$this->assertSame( 0, get_num_queries() - $before );

		delete_option( 'options_identity' );
	}

	public function test_language_values_primes_url_content_in_same_batch(): void {
		update_option( 'options_audience_en', 'English', false );
		update_option( 'pwai_url_content_en', array( 'https://example.org/en' => array( 'text' => 'EN text' ) ), false );
		update_option( 'pwai_url_content_de', array( 'https://example.org/de' => array( 'text' => 'DE text' ) ), false );

		wp_cache_flush();
		wp_load_alloptions();
		$this->repository = new Settings_Repository();
		$this->repository->register_hooks();

		$before = get_num_queries();
		$this->repository->language_values( array( 'en', 'de' ) );
		$after_batch = get_num_queries();
		$en_content  = $this->repository->url_content( 'en' );
		$de_content  = $this->repository->url_content( 'de' );

		$this->assertLessThanOrEqual( 1, $after_batch - $before );
		$this->assertSame( 0, get_num_queries() - $after_batch );
		$this->assertSame( 'EN text', $en_content['https://example.org/en']['text'] );
		$this->assertSame( 'DE text', $de_content['https://example.org/de']['text'] );
	}
}
