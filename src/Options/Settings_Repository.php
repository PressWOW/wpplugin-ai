<?php
/**
 * AI settings persistence.
 *
 * @package PressWOW\AI
 */

declare( strict_types=1 );

namespace PressWOW\AI\Options;

/**
 * Owns global, multilingual, and fetched-content AI options.
 */
final class Settings_Repository {

	public const OPTION            = 'pwai_settings';
	public const MIGRATION_OPTION  = 'pwai_legacy_migrated';
	public const MIGRATION_VERSION = '1';

	/** @var array<string, mixed> */
	public const DEFAULTS = array(
		'ai_provider'       => '',
		'ai_model'          => '',
		'use_seo_audiences' => false,
		'audience'          => '',
		'identity'          => '',
		'brand_voice'       => '',
		'key_terms'         => '',
		'offerings'         => '',
		'anti_voice'        => '',
		'example_urls'      => array(),
	);

	/** @var array<int, string> */
	public const MULTILINGUAL_FIELDS = array(
		'audience',
		'identity',
		'brand_voice',
		'key_terms',
		'offerings',
		'anti_voice',
		'example_urls',
	);

	/** @var array<string, mixed>|null */
	private ?array $settings_memo = null;

	/** @var array<string, mixed> */
	private array $option_memo = array();

	/** @var array<string, true> */
	private array $missing = array();

	public function register_hooks(): void {
		add_action( 'added_option', array( $this, 'handle_change' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'handle_update' ), 10, 3 );
		add_action( 'deleted_option', array( $this, 'handle_delete' ) );
	}

	public function has_stored_settings(): bool {
		return null !== get_option( self::OPTION, null );
	}

	public function is_legacy_migrated(): bool {
		$flag = get_option( self::MIGRATION_OPTION, '' );

		return self::MIGRATION_VERSION === ( is_scalar( $flag ) ? (string) $flag : '' );
	}

	public function migrate_legacy(): bool {
		global $wpdb;

		if ( $this->is_legacy_migrated() ) {
			return false;
		}

		if ( $this->has_stored_settings() ) {
			update_option( self::MIGRATION_OPTION, self::MIGRATION_VERSION, true );

			return false;
		}

		$settings = $this->sanitize( $this->legacy_settings() );
		do_action( 'add_option', self::OPTION, $settings );
		$insert_result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_name = VALUES(option_name)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core options table name.
				self::OPTION,
				maybe_serialize( $settings ),
				'off'
			)
		);

		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$stored              = get_option( self::OPTION, null );
		$this->settings_memo = array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
		$added               = 1 === $insert_result;

		if ( $added ) {
			do_action( 'add_option_' . self::OPTION, self::OPTION, $settings );
			do_action( 'added_option', self::OPTION, $settings );
		}

		update_option( self::MIGRATION_OPTION, self::MIGRATION_VERSION, true );

		return $added;
	}

	/** @return array<string, mixed> */
	public function all(): array {
		if ( null === $this->settings_memo ) {
			$stored              = get_option( self::OPTION, array() );
			$this->settings_memo = array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
		}

		return $this->settings_memo;
	}

	public function get( string $key, mixed $default_value = null ): mixed {
		$settings      = $this->all();
		$default_value = $default_value ?? ( self::DEFAULTS[ $key ] ?? null );

		return $settings[ $key ] ?? $default_value;
	}

	public function string( string $key, string $default_value = '' ): string {
		$value = $this->get( $key, $default_value );

		return is_scalar( $value ) ? (string) $value : $default_value;
	}

	public function bool( string $key, bool $default_value = false ): bool {
		$value = $this->get( $key, $default_value );

		return is_bool( $value ) ? $value : ( ( is_int( $value ) || is_string( $value ) ) ? rest_sanitize_boolean( $value ) : $default_value );
	}

	/**
	 * @param array<mixed> $default_value Default value.
	 * @return array<mixed>
	 */
	public function array( string $key, array $default_value = array() ): array {
		$value = $this->get( $key, $default_value );

		return is_array( $value ) ? $value : $default_value;
	}

	/** @return array<string, mixed> */
	public function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$known = array(
			'ai_provider'       => sanitize_key( is_scalar( $input['ai_provider'] ?? null ) ? (string) $input['ai_provider'] : '' ),
			'ai_model'          => sanitize_text_field( is_scalar( $input['ai_model'] ?? null ) ? (string) $input['ai_model'] : '' ),
			'use_seo_audiences' => $this->sanitize_bool( $input['use_seo_audiences'] ?? false ),
			'audience'          => sanitize_textarea_field( is_scalar( $input['audience'] ?? null ) ? (string) $input['audience'] : '' ),
			'identity'          => sanitize_textarea_field( is_scalar( $input['identity'] ?? null ) ? (string) $input['identity'] : '' ),
			'brand_voice'       => sanitize_textarea_field( is_scalar( $input['brand_voice'] ?? null ) ? (string) $input['brand_voice'] : '' ),
			'key_terms'         => sanitize_textarea_field( is_scalar( $input['key_terms'] ?? null ) ? (string) $input['key_terms'] : '' ),
			'offerings'         => sanitize_textarea_field( is_scalar( $input['offerings'] ?? null ) ? (string) $input['offerings'] : '' ),
			'anti_voice'        => sanitize_textarea_field( is_scalar( $input['anti_voice'] ?? null ) ? (string) $input['anti_voice'] : '' ),
			'example_urls'      => $this->sanitize_url_rows( $input['example_urls'] ?? array() ),
		);

		return array_merge( $this->stored_settings(), $known );
	}

	/**
	 * Prime all multilingual field and fetched-URL-content options for a set of languages.
	 *
	 * @param array<int, string> $languages Language slugs.
	 * @return void
	 */
	public function prime_languages( array $languages ): void {
		$names = array();
		foreach ( $languages as $language ) {
			$language = sanitize_key( $language );
			if ( '' === $language ) {
				continue;
			}
			foreach ( self::MULTILINGUAL_FIELDS as $field ) {
				$names[] = $this->language_option_name( $field, $language );
			}
			$names[] = $this->content_option_name( $language );
		}
		$this->prime( $names );
	}

	/**
	 * Prime and return all language values with one database query at most.
	 *
	 * @param array<int, string> $languages Language slugs.
	 * @return array<string, array<string, mixed>>
	 */
	public function language_values( array $languages ): array {
		$this->prime_languages( $languages );

		$result = array();
		foreach ( $languages as $language ) {
			$language = sanitize_key( $language );
			if ( '' === $language ) {
				continue;
			}
			foreach ( self::MULTILINGUAL_FIELDS as $field ) {
				$result[ $language ][ $field ] = $this->owned_option( $this->language_option_name( $field, $language ), '' );
			}
		}

		return $result;
	}

	public function language_value( string $field, string $language, mixed $default_value = '' ): mixed {
		return $this->owned_option( $this->language_option_name( $field, $language ), $default_value );
	}

	/**
	 * Read a setting for a specific language, falling back to the global setting.
	 *
	 * @param string $key      Setting key.
	 * @param string $language Language slug (empty for global default).
	 * @return string
	 */
	public function get_for_language( string $key, string $language ): string {
		if ( '' !== $language ) {
			$stored = $this->language_value( $key, $language, null );

			if ( null !== $stored ) {
				return is_scalar( $stored ) ? (string) $stored : '';
			}
		}

		return $this->string( $key );
	}

	public function update_language_value( string $field, string $language, mixed $value ): bool {
		$name = $this->language_option_name( $field, $language );

		return update_option( $name, $value, false );
	}

	/** @return array<string, mixed> */
	public function url_content( string $language = '' ): array {
		$value = $this->owned_option( $this->content_option_name( $language ), array() );

		return is_array( $value ) ? $value : array();
	}

	/** @param array<string, mixed> $content URL-indexed fetched content. */
	public function update_url_content( array $content, string $language = '' ): bool {
		return update_option( $this->content_option_name( $language ), $content, false );
	}

	/**
	 * Normalize raw URL rows or strings into unique sanitized URL strings.
	 *
	 * @param mixed $raw Raw URL rows or strings.
	 * @return array<int, string>
	 */
	public function extract_urls( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$urls = array();
		foreach ( $raw as $row ) {
			$value = is_array( $row ) ? ( $row['url'] ?? '' ) : $row;
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$url = esc_url_raw( trim( (string) $value ) );
			if ( '' !== $url ) {
				$urls[ $url ] = $url;
			}
		}

		return array_values( $urls );
	}

	/**
	 * Remove stored URL content entries no longer present in the submitted URL list.
	 *
	 * @param mixed  $raw_urls Submitted or stored URL rows.
	 * @param string $language Language slug (empty for neutral storage).
	 * @return void
	 */
	public function prune_url_content( mixed $raw_urls, string $language = '' ): void {
		$stored = $this->url_content( $language );
		if ( array() === $stored ) {
			return;
		}

		$cleaned = array_intersect_key( $stored, array_flip( $this->extract_urls( $raw_urls ) ) );
		if ( count( $cleaned ) !== count( $stored ) ) {
			$this->update_url_content( $cleaned, $language );
		}
	}

	/**
	 * Read the old ACF option family in two bounded batches.
	 *
	 * @return array<string, mixed>
	 */
	public function legacy_settings(): array {
		$names = array_map( static fn( string $key ): string => "options_{$key}", array_keys( self::DEFAULTS ) );
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( $names );
		}

		$head = array();
		foreach ( $names as $name ) {
			$value = get_option( $name, null );
			if ( null !== $value ) {
				$head[ $name ] = $value;
			}
		}

		$raw_count = $head['options_example_urls'] ?? 0;
		$count     = is_numeric( $raw_count ) ? absint( $raw_count ) : 0;
		$rows      = array();
		if ( $count > 0 ) {
			$row_names = array();
			for ( $index = 0; $index < $count; ++$index ) {
				$row_names[] = "options_example_urls_{$index}_url";
			}
			if ( function_exists( 'wp_prime_option_caches' ) ) {
				wp_prime_option_caches( $row_names );
			}
			foreach ( $row_names as $row_name ) {
				$row_value = get_option( $row_name, null );
				if ( null !== $row_value ) {
					$rows[ $row_name ] = $row_value;
				}
			}
		}

		$legacy = array();
		foreach ( self::DEFAULTS as $key => $default_value ) {
			$legacy[ $key ] = 'example_urls' === $key ? $this->legacy_url_rows( $rows, $count ) : ( $head[ "options_{$key}" ] ?? $default_value );
		}

		return $legacy;
	}

	/** @param array<int, string> $names Option names. */
	public function prime( array $names ): void {
		$names = array_values( array_unique( array_filter( $names, array( $this, 'is_owned_option' ) ) ) );
		if ( array() === $names ) {
			return;
		}
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( $names );
		}
		foreach ( $names as $name ) {
			$value = get_option( $name, null );
			if ( null === $value ) {
				$this->missing[ $name ] = true;
				unset( $this->option_memo[ $name ] );
			} else {
				$this->option_memo[ $name ] = $value;
				unset( $this->missing[ $name ] );
			}
		}
	}

	public function handle_change( mixed $option, mixed $value ): void {
		if ( ! is_string( $option ) ) {
			return;
		}
		if ( self::OPTION === $option ) {
			$this->settings_memo = array_merge( self::DEFAULTS, is_array( $value ) ? $value : array() );
		}
		if ( $this->is_owned_option( $option ) ) {
			$this->option_memo[ $option ] = $value;
			unset( $this->missing[ $option ] );
		}
	}

	public function handle_update( mixed $option, mixed $old_value, mixed $value ): void {
		unset( $old_value );
		$this->handle_change( $option, $value );
	}

	public function handle_delete( mixed $option ): void {
		if ( ! is_string( $option ) ) {
			return;
		}
		if ( self::OPTION === $option ) {
			$this->settings_memo = null;
		}
		if ( $this->is_owned_option( $option ) ) {
			unset( $this->option_memo[ $option ] );
			$this->missing[ $option ] = true;
		}
	}

	private function owned_option( string $name, mixed $default_value ): mixed {
		if ( array_key_exists( $name, $this->option_memo ) ) {
			return $this->option_memo[ $name ];
		}
		if ( isset( $this->missing[ $name ] ) ) {
			return $default_value;
		}
		$value = get_option( $name, null );
		if ( null === $value ) {
			$this->missing[ $name ] = true;

			return $default_value;
		}
		$this->option_memo[ $name ] = $value;

		return $value;
	}

	private function language_option_name( string $field, string $language ): string {
		if ( ! in_array( $field, self::MULTILINGUAL_FIELDS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown AI multilingual setting.' );
		}

		return 'options_' . $field . '_' . sanitize_key( $language );
	}

	private function content_option_name( string $language ): string {
		$language = sanitize_key( $language );

		return '' === $language ? 'pwai_url_content' : "pwai_url_content_{$language}";
	}

	private function is_owned_option( string $name ): bool {
		return self::OPTION === $name || 'pwai_url_content' === $name || 1 === preg_match( '/^pwai_url_content_[a-z0-9_-]+$/D', $name ) || 1 === preg_match( '/^options_(audience|identity|brand_voice|key_terms|offerings|anti_voice|example_urls)_[a-z0-9_-]+$/D', $name );
	}

	/** @return array<string, mixed> */
	private function stored_settings(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	private function sanitize_bool( mixed $value ): bool {
		return is_bool( $value ) ? $value : ( ( is_int( $value ) || is_string( $value ) ) ? rest_sanitize_boolean( $value ) : false );
	}

	/** @return array<int, array{url: string}> */
	private function sanitize_url_rows( mixed $raw ): array {
		return array_map(
			static fn( string $url ): array => array( 'url' => $url ),
			$this->extract_urls( $raw )
		);
	}

	/**
	 * @param array<string, mixed> $rows Legacy row values.
	 * @return array<int, array{url: string}>
	 */
	private function legacy_url_rows( array $rows, int $count ): array {
		$urls = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$raw = $rows[ "options_example_urls_{$index}_url" ] ?? '';
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$url = esc_url_raw( (string) $raw );
			if ( '' !== $url ) {
				$urls[] = array( 'url' => $url );
			}
		}

		return $urls;
	}
}
