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

	/**
	 * Constructor.
	 *
	 * @param Settings_Repository $settings Settings repository.
	 */
	public function __construct(
		private readonly Settings_Repository $settings,
	) {}

	/**
	 * Resolve the audience context string for prompt placeholders.
	 *
	 * @param string $language Language slug.
	 * @param int    $post_id  Optional post ID for post-specific audience selection.
	 * @return string
	 */
	public function resolve( string $language = '', int $post_id = 0 ): string {
		if ( ! $this->settings->bool( 'use_seo_audiences' ) ) {
			return $this->settings->get_for_language( 'audience', $language );
		}

		return $this->get_seo_audiences_xml( $post_id );
	}

	/**
	 * Build an XML representation of the applicable PressWOW SEO audiences.
	 *
	 * @param int $post_id Optional post ID for post-specific audience selection.
	 * @return string
	 */
	private function get_seo_audiences_xml( int $post_id = 0 ): string {
		$audiences = $this->get_applicable_seo_audiences( $post_id );

		if ( array() === $audiences ) {
			return '';
		}

		$lines   = array( '<Audiences>' );
		$tag_map = array(
			'name'            => 'Name',
			'problems'        => 'Problems',
			'goals'           => 'Goals',
			'fears'           => 'Fears',
			'dreams'          => 'Dreams',
			'social_pressure' => 'SocialPressure',
			'demographics'    => 'Demographics',
		);

		foreach ( $audiences as $audience_id => $audience ) {
			$lines[] = sprintf(
				"\t<Audience id=\"%s\">",
				$this->escape_xml( $audience_id )
			);

			foreach ( $tag_map as $key => $tag ) {
				$value = $audience[ $key ] ?? '';

				if ( '' === $value ) {
					continue;
				}

				$lines[] = sprintf(
					"\t\t<%1\$s>%2\$s</%1\$s>",
					$tag,
					$this->escape_xml( $value )
				);
			}

			$lines[] = "\t</Audience>";
		}

		$lines[] = '</Audiences>';

		return implode( "\n", $lines );
	}

	/**
	 * Get the applicable PressWOW SEO audiences for the current context.
	 *
	 * @param int $post_id Optional post ID for post-specific audience selection.
	 * @return array<string, array<string, string>>
	 */
	private function get_applicable_seo_audiences( int $post_id = 0 ): array {
		$audiences = $this->get_all_seo_audiences();

		if ( array() === $audiences ) {
			return array();
		}

		$selected_ids = $this->get_selected_seo_audience_ids( $post_id, $audiences );

		if ( array() === $selected_ids ) {
			return $audiences;
		}

		$selected_audiences = array();

		foreach ( $selected_ids as $audience_id ) {
			if ( isset( $audiences[ $audience_id ] ) ) {
				$selected_audiences[ $audience_id ] = $audiences[ $audience_id ];
			}
		}

		return array() !== $selected_audiences ? $selected_audiences : $audiences;
	}

	/**
	 * Get all defined PressWOW SEO audiences.
	 *
	 * Reads PressWOW SEO's `pwseo_audiences` catalog option only when
	 * `use_seo_audiences` is enabled, as PressWOW SEO does not currently expose
	 * a public PHP getter or filter for its audience catalog.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function get_all_seo_audiences(): array {
		$stored = get_option( 'pwseo_audiences', array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$audiences = array();

		foreach ( $stored as $audience_id => $audience ) {
			if ( ! is_array( $audience ) ) {
				continue;
			}

			$normalized_id       = sanitize_text_field( (string) $audience_id );
			$normalized_audience = $this->normalize_seo_audience( $audience );

			if ( '' === $normalized_id || '' === $normalized_audience['name'] ) {
				continue;
			}

			$audiences[ $normalized_id ] = $normalized_audience;
		}

		return $audiences;
	}

	/**
	 * Get selected PressWOW SEO audience IDs for a post.
	 *
	 * @param int                                  $post_id   Post ID.
	 * @param array<string, array<string, string>> $audiences Available audience map.
	 * @return array<int, string>
	 */
	private function get_selected_seo_audience_ids( int $post_id, array $audiences ): array {
		if ( $post_id <= 0 ) {
			return array();
		}

		$stored = get_post_meta( $post_id, '_pwseo_audiences', true );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		$selected_ids = array();

		foreach ( $stored as $audience_id ) {
			if ( ! is_scalar( $audience_id ) ) {
				continue;
			}

			$normalized_id = sanitize_text_field( (string) $audience_id );

			if ( isset( $audiences[ $normalized_id ] ) && ! in_array( $normalized_id, $selected_ids, true ) ) {
				$selected_ids[] = $normalized_id;
			}
		}

		return $selected_ids;
	}

	/**
	 * Normalize a PressWOW SEO audience structure.
	 *
	 * @param array<string, mixed> $audience Raw audience data.
	 * @return array<string, string>
	 */
	private function normalize_seo_audience( array $audience ): array {
		return array(
			'name'            => is_scalar( $audience['name'] ?? null ) ? sanitize_text_field( (string) $audience['name'] ) : '',
			'problems'        => $this->normalize_seo_audience_text( $audience['problems'] ?? '' ),
			'goals'           => $this->normalize_seo_audience_text( $audience['goals'] ?? '' ),
			'fears'           => $this->normalize_seo_audience_text( $audience['fears'] ?? '' ),
			'dreams'          => $this->normalize_seo_audience_text( $audience['dreams'] ?? '' ),
			'social_pressure' => $this->normalize_seo_audience_text( $audience['social_pressure'] ?? '' ),
			'demographics'    => $this->normalize_seo_audience_text( $audience['demographics'] ?? '' ),
		);
	}

	/**
	 * Normalize an SEO audience textarea-capable value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function normalize_seo_audience_text( mixed $value ): string {
		if ( is_array( $value ) ) {
			$lines = array_filter(
				array_map(
					static fn( mixed $line ): string => is_scalar( $line ) ? (string) $line : '',
					$value
				),
				static fn( string $line ): bool => '' !== trim( $line )
			);

			$value = implode( "\n", $lines );
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return sanitize_textarea_field( (string) $value );
	}

	/**
	 * Escape a string for XML prompt output.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private function escape_xml( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_COMPAT, 'UTF-8' );
	}
}
