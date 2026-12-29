<?php
/**
 * Provider-agnostic multilingual integration facade.
 *
 * @package PressWOW\AI\Services
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services;

use PressWOW\AI\Options\Settings_Repository;

/**
 * Resolves multilingual context and language-specific AI settings.
 */
class Multilingual_Bridge {

	public function __construct(
		private readonly Settings_Repository $settings,
	) {}

	public function is_active(): bool {
		return 'neutral' !== $this->get_provider();
	}

	/** @return 'presswow-multilanguage'|'neutral' */
	public function get_provider(): string {
		$has_pwml = function_exists( 'pwmlang_get_languages' )
		&& function_exists( 'pwmlang_get_current_language' )
		&& function_exists( 'pwmlang_get_default_language' )
		&& function_exists( 'pwmlang_get_post_language' );

		return $has_pwml ? 'presswow-multilanguage' : 'neutral';
	}

	public function get_current_language(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language context; no state change.
		if ( isset( $_GET['pwai_lang'] ) && is_string( $_GET['pwai_lang'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language context; no state change.
			$requested = sanitize_key( wp_unslash( $_GET['pwai_lang'] ) );
			if ( '' !== $requested && $this->is_registered_language( $requested ) ) {
				return $requested;
			}
		}

		if ( $this->is_active() ) {
			$language = sanitize_key( pwmlang_get_current_language() );
			if ( '' !== $language ) {
				return $language;
			}
		}

		return $this->get_default_language();
	}

	public function get_post_language( int $post_id ): string {
		return $post_id > 0 && $this->is_active() ? sanitize_key( pwmlang_get_post_language( $post_id ) ) : '';
	}

	public function get_default_language(): string {
		return $this->is_active() ? sanitize_key( pwmlang_get_default_language() ) : '';
	}

	/** @return array<int, array{slug: string, name: string, flag_url: string}> */
	public function get_languages(): array {
		if ( ! $this->is_active() ) {
			return array();
		}

		$languages = array();
		foreach ( pwmlang_get_languages( true ) as $code => $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}
			$raw_slug = $record['code'] ?? $code;
			$slug     = sanitize_key( is_scalar( $raw_slug ) ? (string) $raw_slug : '' );
			if ( '' === $slug ) {
				continue;
			}
			$raw_name    = $record['name'] ?? $record['native_name'] ?? $slug;
			$raw_flag    = $record['flag_url'] ?? '';
			$languages[] = array(
				'slug'     => $slug,
				'name'     => sanitize_text_field( is_scalar( $raw_name ) ? (string) $raw_name : $slug ),
				'flag_url' => esc_url_raw( is_string( $raw_flag ) ? $raw_flag : '' ),
			);
		}

		return $languages;
	}

	/** @return array<string, array<string, mixed>> */
	public function get_all_language_values(): array {
		return $this->settings->language_values( array_column( $this->get_languages(), 'slug' ) );
	}

	public function is_registered_language( string $language ): bool {
		$language = sanitize_key( $language );

		return '' !== $language && in_array( $language, array_column( $this->get_languages(), 'slug' ), true );
	}

	/** @param array<string, mixed> $data Submitted settings keyed by language. */
	public function save_all_language_values( array $data ): void {
		$valid_slugs = array_flip( array_column( $this->get_languages(), 'slug' ) );

		foreach ( $data as $language => $fields ) {
			$language = sanitize_key( (string) $language );
			if ( ! is_array( $fields ) || ! isset( $valid_slugs[ $language ] ) ) {
				continue;
			}

			foreach ( $fields as $field_name => $value ) {
				$field_name = sanitize_key( (string) $field_name );
				if ( ! in_array( $field_name, Settings_Repository::MULTILINGUAL_FIELDS, true ) ) {
					continue;
				}
				if ( 'example_urls' === $field_name ) {
					$value = $this->settings->sanitize_url_rows( $value );
				} elseif ( is_string( $value ) ) {
					$value = sanitize_textarea_field( $value );
				} else {
					continue;
				}
				$this->settings->update_language_value( $field_name, $language, $value );
			}

			if ( isset( $fields['example_urls'] ) ) {
				$this->settings->prune_url_content( $fields['example_urls'], $language );
			}
		}
	}

	public function copy_from_language( string $from_language, string $to_language ): void {
		$valid_slugs = array_flip( array_column( $this->get_languages(), 'slug' ) );
		if ( ! isset( $valid_slugs[ sanitize_key( $from_language ) ], $valid_slugs[ sanitize_key( $to_language ) ] ) ) {
			return;
		}

		$this->settings->prime_languages( array( $from_language ) );

		foreach ( Settings_Repository::MULTILINGUAL_FIELDS as $field_name ) {
			$source_value = $this->settings->language_value( $field_name, $from_language, null );
			if ( null !== $source_value ) {
				$this->settings->update_language_value( $field_name, $to_language, $source_value );
			}
		}

		$this->settings->update_url_content( $this->settings->url_content( $from_language ), $to_language );
	}
}
