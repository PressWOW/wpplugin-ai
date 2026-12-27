<?php
/**
 * Content fetcher service.
 *
 * Fetches web page content and extracts readable text for AI context.
 *
 * @package PressWOW\AI\Services
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services;

/**
 * Fetches URLs and extracts plain text from HTML pages.
 */
class Content_Fetcher {

	/**
	 * Resolved IP address from the last is_safe_url() check.
	 *
	 * Used to pin the DNS resolution for the subsequent wp_remote_get()
	 * call, preventing DNS rebinding (TOCTOU) attacks.
	 *
	 * @var string
	 */
	private string $resolved_ip = '';

	/**
	 * Validate that a URL is safe to fetch (no SSRF).
	 *
	 * Rejects non-HTTP(S) schemes and URLs that resolve to private,
	 * reserved, or loopback IP addresses (e.g. 127.0.0.1, 169.254.169.254,
	 * internal network hosts).
	 *
	 * On success, stores the resolved IP so fetch_text() can pin it
	 * to the actual HTTP request, preventing DNS rebinding.
	 *
	 * @param string $url The URL to validate.
	 * @return bool True when the URL is safe to fetch.
	 */
	public function is_safe_url( string $url ): bool {
		$this->resolved_ip = '';

		$parsed = wp_parse_url( $url );

		if ( ! is_array( $parsed ) ) {
			return false;
		}

		$scheme = is_string( $parsed['scheme'] ?? null ) ? strtolower( $parsed['scheme'] ) : '';

		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$host = is_string( $parsed['host'] ?? null ) ? $parsed['host'] : '';

		if ( '' === $host ) {
			return false;
		}

		// Strip IPv6 brackets before validating literal IP hosts.
		if ( str_starts_with( $host, '[' ) || str_ends_with( $host, ']' ) ) {
			$unbracketed = ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) )
			? substr( $host, 1, -1 )
			: '';

			if ( '' === $unbracketed || ! filter_var( $unbracketed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return false;
			}

			if ( ! filter_var( $unbracketed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}

			$this->resolved_ip = $unbracketed;
			return true;
		}

		// Reject bare IPv4 hosts that are private or reserved.
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}

			$this->resolved_ip = $host;
			return true;
		}

		// Resolve IPv4 via gethostbyname().
		$ipv4 = gethostbyname( $host );

		// gethostbyname() returns the hostname unchanged on failure.
		if ( $ipv4 === $host ) {
			return false;
		}

		if ( ! filter_var( $ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		// Also check IPv6 records (gethostbyname only resolves A records).
		$ipv6_records = dns_get_record( $host, DNS_AAAA );

		if ( is_array( $ipv6_records ) ) {
			foreach ( $ipv6_records as $record ) {
				$ipv6 = is_string( $record['ipv6'] ?? null ) ? $record['ipv6'] : '';

				if ( '' !== $ipv6 && ! filter_var( $ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return false;
				}
			}
		}

		$this->resolved_ip = $ipv4;
		return true;
	}

	/**
	 * Fetch a single URL and return its text content.
	 *
	 * Uses wp_remote_get() with a custom user-agent string. Returns an
	 * empty string on failure. Pins the resolved IP from is_safe_url()
	 * to prevent DNS rebinding attacks.
	 *
	 * @param string $url     The URL to fetch.
	 * @param int    $timeout Request timeout in seconds.
	 * @return string Extracted plain text or empty string on failure.
	 */
	public function fetch_text( string $url, int $timeout = 10 ): string {
		$result = $this->fetch_text_result( $url, $timeout );

		return is_wp_error( $result ) ? '' : $result;
	}

	/**
	 * Fetch a single URL and return extracted text or a WP_Error when blocked by SSRF validation.
	 *
	 * Validates DNS once, pins the resolved IP on the cURL handle, disables HTTP
	 * redirects, and enforces WordPress's unsafe-URL rejection check.
	 *
	 * @param string $url     The URL to fetch.
	 * @param int    $timeout Request timeout in seconds.
	 * @return string|\WP_Error Extracted plain text (empty string on transport/HTTP error) or WP_Error when blocked.
	 */
	public function fetch_text_result( string $url, int $timeout = 10 ): string|\WP_Error {
		if ( ! $this->is_safe_url( $url ) ) {
			return new \WP_Error(
				'pwai_unsafe_url',
				__( 'URL is not allowed.', 'presswow-ai' )
			);
		}

		$pinned_ip         = $this->resolved_ip;
		$this->resolved_ip = '';
		$resolve_callback  = null;

		// Pin DNS at the cURL level: use CURLOPT_RESOLVE to force the
		// hostname to resolve to the IP we validated in is_safe_url().
		// This closes the TOCTOU window while preserving correct TLS
		// certificate validation (unlike URL rewriting which breaks HTTPS).
		if ( '' !== $pinned_ip ) {
			$parsed = wp_parse_url( $url );
			$host   = is_array( $parsed ) && is_string( $parsed['host'] ?? null ) ? $parsed['host'] : '';
			$host   = ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) )
			? substr( $host, 1, -1 )
			: $host;

			if ( '' !== $host && ! filter_var( $host, FILTER_VALIDATE_IP ) ) {
				$scheme = is_array( $parsed ) && is_string( $parsed['scheme'] ?? null ) ? strtolower( $parsed['scheme'] ) : 'https';
				$port   = is_array( $parsed ) && isset( $parsed['port'] ) && is_numeric( $parsed['port'] )
				? (int) $parsed['port']
				: ( 'https' === $scheme ? 443 : 80 );

				$resolve_callback = static function ( $handle ) use ( $host, $pinned_ip, $port ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pins DNS resolution for the WordPress HTTP request to prevent SSRF host swapping.
					curl_setopt(
						$handle,
						CURLOPT_RESOLVE,
						array(
							"{$host}:{$port}:{$pinned_ip}",
						)
					);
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

		if ( is_wp_error( $response ) ) {
			return '';
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status ) {
			return '';
		}

		$html = wp_remote_retrieve_body( $response );

		return $this->extract_text( $html );
	}

	/**
	 * Extract readable text from an HTML string.
	 *
	 * Strips script, style, and nav elements, removes HTML comments,
	 * strips remaining tags, and normalizes whitespace.
	 *
	 * @param string $html Raw HTML content.
	 * @return string Plain text with normalized whitespace.
	 */
	private function extract_text( string $html ): string {
		// Remove <head> (meta tags, link elements — not visible content).
		$html = preg_replace( '/<head\b[^>]*>.*?<\/head>/is', '', $html ) ?? $html;

		// Remove code-only elements that never contain readable text.
		$html = preg_replace( '/<(script|style|noscript|iframe|svg)\b[^>]*>.*?<\/\1>/is', '', $html ) ?? $html;

		// Remove HTML comments.
		$html = preg_replace( '/<!--.*?-->/s', '', $html ) ?? $html;

		// Strip remaining HTML tags.
		$text = wp_strip_all_tags( $html );

		// Collapse spaces and tabs to a single space.
		$text = preg_replace( '/[ \t]+/', ' ', $text ) ?? $text;

		// Collapse 3+ consecutive newlines to 2.
		$text = preg_replace( '/\n{3,}/', "\n\n", $text ) ?? $text;

		$text = trim( $text );

		// Truncate to ~15 000 characters per page to keep API payload reasonable.
		if ( mb_strlen( $text ) > 15000 ) {
			$text = mb_substr( $text, 0, 15000 ) . "\n[Content truncated]";
		}

		return $text;
	}
}
