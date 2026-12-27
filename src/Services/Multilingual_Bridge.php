<?php
/**
 * Provider-neutral multilingual integration boundary.
 *
 * @package PressWOW\AI\Services
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services;

use PressWOW\AI\Options\Settings_Repository;

/**
 * Resolves multilingual context and language-specific AI settings.
 *
 * PressWOW Multi-Language has precedence over Polylang. When neither provider
 * exposes its documented public helpers, the bridge returns neutral values and
 * AI uses the existing unsuffixed settings.
 */
class Multilingual_Bridge {

	public function __construct(
		private readonly Settings_Repository $settings,
	) {}

	/** Check whether a supported multilingual provider is available. */
	public function is_active(): bool {
		return 'neutral' !== $this->get_provider();
	}

	/**
	 * Get the selected runtime provider.
	 *
	 * @return 'presswow-multilanguage'|'polylang'|'neutral'
	 */
	public function get_provider(): string {
		if ( function_exists( 'pwmlang_get_languages' )
			&& function_exists( 'pwmlang_get_current_language' )
			&& function_exists( 'pwmlang_get_default_language' )
			&& function_exists( 'pwmlang_get_post_language' )
		) {
			return 'presswow-multilanguage';
		}

		return function_exists( 'pll_languages_list' ) ? 'polylang' : 'neutral';
	}

	/** Get the current language, falling back to the provider default. */
	public function get_current_language(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language context; no state change.
		if ( isset( $_GET['pwai_lang'] ) && is_string( $_GET['pwai_lang'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language context; no state change.
			$requested = sanitize_key( wp_unslash( $_GET['pwai_lang'] ) );
			$valid     = wp_list_pluck( $this->get_languages(), 'slug' );

			if ( in_array( $requested, $valid, true ) ) {
				return $requested;
			}
		}

		$provider = $this->get_provider();
		if ( 'presswow-multilanguage' === $provider ) {
			$language = pwmlang_get_current_language();
			if ( '' !== $language ) {
				return sanitize_key( $language );
			}
		} elseif ( 'polylang' === $provider && function_exists( 'pll_current_language' ) ) {
			$language = pll_current_language( 'slug' );
			if ( is_string( $language ) && '' !== $language ) {
				return sanitize_key( $language );
			}
		}

		return $this->get_default_language();
	}

	/** Get the language assigned to a post, or an empty string when unavailable. */
	public function get_post_language( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}

		$provider = $this->get_provider();
		if ( 'presswow-multilanguage' === $provider ) {
			return sanitize_key( pwmlang_get_post_language( $post_id ) );
		}

		if ( 'polylang' !== $provider || ! function_exists( 'pll_get_post_language' ) ) {
			return '';
		}

		$language = pll_get_post_language( $post_id, 'slug' );
		if ( is_string( $language ) && '' !== $language ) {
			return sanitize_key( $language );
		}

		// Polylang does not assign a language to most attachments. Preserve the
		// existing parent-post fallback when media translation is disabled.
		if ( 'attachment' === get_post_type( $post_id ) ) {
			$parent_id = wp_get_post_parent_id( $post_id );
			if ( $parent_id > 0 ) {
				$parent_language = pll_get_post_language( $parent_id, 'slug' );

				return is_string( $parent_language ) ? sanitize_key( $parent_language ) : '';
			}
		}

		return '';
	}

	/** Get the provider's default language. */
	public function get_default_language(): string {
		$provider = $this->get_provider();
		if ( 'presswow-multilanguage' === $provider ) {
			return sanitize_key( pwmlang_get_default_language() );
		}

		if ( 'polylang' === $provider && function_exists( 'pll_default_language' ) ) {
			$language = pll_default_language( 'slug' );

			return is_string( $language ) ? sanitize_key( $language ) : '';
		}

		return '';
	}

	/**
	 * Get normalized active language records.
	 *
	 * @return array<int, array{slug: string, name: string, flag_url: string}>
	 */
	public function get_languages(): array {
		$provider = $this->get_provider();
		if ( 'presswow-multilanguage' === $provider ) {
			$records = pwmlang_get_languages( true );

			$languages = array();
			foreach ( $records as $code => $record ) {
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

		if ( 'polylang' !== $provider ) {
			return array();
		}

		$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
		$names = pll_languages_list( array( 'fields' => 'name' ) );
		$flags = pll_languages_list( array( 'fields' => 'flag_url' ) );

		$languages = array();
		foreach ( array_values( $slugs ) as $index => $slug ) {
			$slug = sanitize_key( is_scalar( $slug ) ? (string) $slug : '' );
			if ( '' === $slug ) {
				continue;
			}
			$raw_name    = $names[ $index ] ?? $slug;
			$raw_flag    = $flags[ $index ] ?? '';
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
		return $this->settings->language_values( wp_list_pluck( $this->get_languages(), 'slug' ) );
	}

	/** Check whether a language belongs to the active provider catalog. */
	public function is_registered_language( string $language ): bool {
		$language = sanitize_key( $language );

		return '' !== $language && in_array( $language, $this->get_valid_language_slugs(), true );
	}

	/** @param array<string, mixed> $data Submitted settings keyed by language. */
	public function save_all_language_values( array $data ): void {
		foreach ( $data as $language => $fields ) {
			$language = sanitize_key( (string) $language );
			if ( ! is_array( $fields ) || ! $this->is_registered_language( $language ) ) {
				continue;
			}

			foreach ( $fields as $field_name => $value ) {
				$field_name = sanitize_key( (string) $field_name );
				if ( ! in_array( $field_name, Settings_Repository::MULTILINGUAL_FIELDS, true ) ) {
					continue;
				}
				if ( 'example_urls' === $field_name ) {
					$value = array_map(
						static fn( string $url ): array => array( 'url' => $url ),
						$this->settings->extract_urls( $value )
					);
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

	/** Copy all language-specific AI values and fetched URL content. */
	public function copy_from_language( string $from_language, string $to_language ): void {
		if ( ! $this->is_registered_language( $from_language ) || ! $this->is_registered_language( $to_language ) ) {
			return;
		}

		$this->settings->prime_languages( array( $from_language ) );

		foreach ( Settings_Repository::MULTILINGUAL_FIELDS as $field_name ) {
			$source_value = $this->settings->language_value( $field_name, $from_language, null );
			if ( null !== $source_value ) {
				$this->settings->update_language_value( $field_name, $to_language, $source_value );
			}
		}

		$url_content = $this->settings->url_content( $from_language );
		$this->settings->update_url_content( $url_content, $to_language );
	}

	/** @return array<int, string> */
	private function get_valid_language_slugs(): array {
		return array_values(
			array_filter(
				array_map(
					static fn( array $language ): string => sanitize_key( $language['slug'] ),
					$this->get_languages()
				)
			)
		);
	}
}
