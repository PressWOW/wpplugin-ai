<?php
/**
 * Audience context resolver for prompt placeholders.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use PressWOW\AI\Options\Settings_Repository;

/**
 * Resolves the `%audience%` prompt placeholder from AI settings or PressWOW SEO audiences.
 */
final class Audience_Context_Resolver {

	/** @var array<string, string> */
	private const TAG_MAP = array(
		'name'            => 'Name',
		'problems'        => 'Problems',
		'goals'           => 'Goals',
		'fears'           => 'Fears',
		'dreams'          => 'Dreams',
		'social_pressure' => 'SocialPressure',
		'demographics'    => 'Demographics',
	);

	public function __construct(
		private readonly Settings_Repository $settings,
	) {}

	public function resolve( string $language = '', int $post_id = 0 ): string {
		if ( ! $this->settings->bool( 'use_seo_audiences' ) ) {
			return $this->settings->get_for_language( 'audience', $language );
		}

		$audiences = $this->get_applicable_seo_audiences( $post_id );
		if ( array() === $audiences ) {
			return '';
		}

		$lines = array( '<Audiences>' );
		foreach ( $audiences as $audience_id => $audience ) {
			$lines[] = sprintf( "\t<Audience id=\"%s\">", htmlspecialchars( $audience_id, ENT_XML1 | ENT_COMPAT, 'UTF-8' ) );
			foreach ( self::TAG_MAP as $key => $tag ) {
				$value = $audience[ $key ] ?? '';
				if ( '' !== $value ) {
					$lines[] = sprintf( "\t\t<%1\$s>%2\$s</%1\$s>", $tag, htmlspecialchars( $value, ENT_XML1 | ENT_COMPAT, 'UTF-8' ) );
				}
			}
			$lines[] = "\t</Audience>";
		}
		$lines[] = '</Audiences>';

		return implode( "\n", $lines );
	}

	/** @return array<string, array<string, string>> */
	private function get_applicable_seo_audiences( int $post_id ): array {
		$stored = get_option( 'pwseo_audiences', array() );
		if ( ! is_array( $stored ) || array() === $stored ) {
			return array();
		}

		$audiences = array();
		foreach ( $stored as $raw_id => $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$id   = sanitize_text_field( (string) $raw_id );
			$name = is_scalar( $raw['name'] ?? null ) ? sanitize_text_field( (string) $raw['name'] ) : '';
			if ( '' === $id || '' === $name ) {
				continue;
			}
			$normalized = array( 'name' => $name );
			foreach ( self::TAG_MAP as $key => $tag ) {
				if ( 'name' !== $key ) {
					$normalized[ $key ] = $this->normalize_text( $raw[ $key ] ?? '' );
				}
			}
			$audiences[ $id ] = $normalized;
		}

		if ( array() === $audiences || $post_id <= 0 ) {
			return $audiences;
		}

		$selected_raw = get_post_meta( $post_id, '_pwseo_audiences', true );
		if ( ! is_array( $selected_raw ) ) {
			return $audiences;
		}

		$selected = array();
		foreach ( $selected_raw as $raw_id ) {
			if ( ! is_scalar( $raw_id ) ) {
				continue;
			}
			$id = sanitize_text_field( (string) $raw_id );
			if ( isset( $audiences[ $id ] ) ) {
				$selected[ $id ] = $audiences[ $id ];
			}
		}

		return array() !== $selected ? $selected : $audiences;
	}

	private function normalize_text( mixed $value ): string {
		if ( is_array( $value ) ) {
			$lines = array();
			foreach ( $value as $line ) {
				if ( is_scalar( $line ) && '' !== trim( (string) $line ) ) {
					$lines[] = (string) $line;
				}
			}
			$value = implode( "\n", $lines );
		}

		return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
	}
}
