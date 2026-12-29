<?php
/**
 * Content fetcher service with SSRF protection and DNS pinning.
 *
 * @package PressWOW\AI\Services
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services;

use WP_Error;

/**
 * Fetches public HTTP(S) URLs and extracts readable plain text for AI context.
 */
class Content_Fetcher {

	private const PUBLIC_IP_FLAGS = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

	private string $resolved_ip = '';

	/** Validate URL safety (HTTP(S) only, non-private/reserved IPv4 & IPv6) and record IP for DNS pinning. */
	public function is_safe_url( string $url ): bool {
		$this->resolved_ip = '';
		$parsed            = wp_parse_url( $url );
		if ( ! is_array( $parsed ) ) {
			return false;
		}

		$scheme = is_string( $parsed['scheme'] ?? null ) ? strtolower( $parsed['scheme'] ) : '';
		$host   = is_string( $parsed['host'] ?? null ) ? $parsed['host'] : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return false;
		}

		if ( str_starts_with( $host, '[' ) || str_ends_with( $host, ']' ) ) {
			$ip = str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ? substr( $host, 1, -1 ) : '';
			if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | self::PUBLIC_IP_FLAGS ) ) {
				return false;
			}
			$this->resolved_ip = $ip;

			return true;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, self::PUBLIC_IP_FLAGS ) ) {
				return false;
			}
			$this->resolved_ip = $host;

			return true;
		}

		$ipv4 = gethostbyname( $host );
		if ( $ipv4 === $host || ! filter_var( $ipv4, FILTER_VALIDATE_IP, self::PUBLIC_IP_FLAGS ) ) {
			return false;
		}

		$ipv6_records = dns_get_record( $host, DNS_AAAA );
		if ( is_array( $ipv6_records ) ) {
			foreach ( $ipv6_records as $record ) {
				$ipv6 = is_string( $record['ipv6'] ?? null ) ? $record['ipv6'] : '';
				if ( '' !== $ipv6 && ! filter_var( $ipv6, FILTER_VALIDATE_IP, self::PUBLIC_IP_FLAGS ) ) {
					return false;
				}
			}
		}

		$this->resolved_ip = $ipv4;

		return true;
	}

	public function fetch_text( string $url, int $timeout = 10 ): string {
		$result = $this->fetch_text_result( $url, $timeout );

		return is_wp_error( $result ) ? '' : $result;
	}

	/** Validate DNS once, pin resolved IP via CURLOPT_RESOLVE, disable redirects, and extract plain text. */
	public function fetch_text_result( string $url, int $timeout = 10 ): string|WP_Error {
		if ( ! $this->is_safe_url( $url ) ) {
			return new WP_Error( 'pwai_unsafe_url', __( 'URL is not allowed.', 'presswow-ai' ) );
		}

		$pinned_ip         = $this->resolved_ip;
		$this->resolved_ip = '';
		$resolve_callback  = null;

		if ( '' !== $pinned_ip ) {
			$parsed = wp_parse_url( $url );
			$host   = is_array( $parsed ) && is_string( $parsed['host'] ?? null ) ? trim( $parsed['host'], '[]' ) : '';

			if ( '' !== $host && ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
				$scheme = is_array( $parsed ) && is_string( $parsed['scheme'] ?? null ) ? strtolower( $parsed['scheme'] ) : 'https';
				$port   = is_array( $parsed ) && isset( $parsed['port'] ) && is_numeric( $parsed['port'] ) ? (int) $parsed['port'] : ( 'https' === $scheme ? 443 : 80 );

				$resolve_callback = static function ( $handle ) use ( $host, $pinned_ip, $port ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pins DNS resolution for the WordPress HTTP request to prevent SSRF host swapping.
					curl_setopt( $handle, CURLOPT_RESOLVE, array( "{$host}:{$port}:{$pinned_ip}" ) );
				};
				add_action( 'http_api_curl', $resolve_callback );
			}
		}

		try {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'            => $timeout,
					'redirection'        => 0,
					'reject_unsafe_urls' => true,
					'user-agent'         => 'PressWOW-AI/1.0 (Content Analysis)',
					'sslverify'          => true,
				)
			);
		} finally {
			if ( null !== $resolve_callback ) {
				remove_action( 'http_api_curl', $resolve_callback );
			}
		}

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		return $this->extract_text( wp_remote_retrieve_body( $response ) );
	}

	private function extract_text( string $html ): string {
		$html = preg_replace( '/<(head|script|style|noscript|iframe|svg)\b[^>]*>.*?<\/\1>|<!--.*?-->/is', '', $html ) ?? $html;
		$text = wp_strip_all_tags( $html );
		$text = trim( preg_replace( array( '/[ \t]+/', '/\n{3,}/' ), array( ' ', "\n\n" ), $text ) ?? $text );

		if ( strlen( $text ) > 15000 && mb_strlen( $text ) > 15000 ) {
			return mb_substr( $text, 0, 15000 ) . "\n[Content truncated]";
		}

		return $text;
	}
}
