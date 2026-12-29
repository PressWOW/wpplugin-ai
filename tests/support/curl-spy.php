<?php
/**
 * Test doubles for cURL and DNS calls made by Content_Fetcher.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services {
	function curl_setopt( mixed $handle, int $option, mixed $value ): bool {
		unset( $handle );
		\Pwai_Test_Curl_Spy::$options[ $option ] = $value;

		return true;
	}

	function gethostbyname( string $hostname ): string {
		\Pwai_Test_Curl_Spy::$dns_lookups[ $hostname ] = ( \Pwai_Test_Curl_Spy::$dns_lookups[ $hostname ] ?? 0 ) + 1;

		if ( array_key_exists( $hostname, \Pwai_Test_Curl_Spy::$dns_ipv4 ) ) {
			return \Pwai_Test_Curl_Spy::$dns_ipv4[ $hostname ];
		}

		return \gethostbyname( $hostname );
	}

	/**
	 * @param int $type DNS record type bitmask.
	 * @return array<int, array<string, mixed>>|false
	 */
	function dns_get_record( string $hostname, int $type = DNS_ANY ): array|false {
		if ( array_key_exists( $hostname, \Pwai_Test_Curl_Spy::$dns_aaaa ) ) {
			return \Pwai_Test_Curl_Spy::$dns_aaaa[ $hostname ];
		}

		if ( array_key_exists( $hostname, \Pwai_Test_Curl_Spy::$dns_ipv4 ) ) {
			return array();
		}

		return \dns_get_record( $hostname, $type );
	}
}

namespace {
	final class Pwai_Test_Curl_Spy {

		/** @var array<int, mixed> */
		public static array $options = array();

		/** @var array<string, string> */
		public static array $dns_ipv4 = array();

		/** @var array<string, array<int, array<string, mixed>>> */
		public static array $dns_aaaa = array();

		/** @var array<string, int> */
		public static array $dns_lookups = array();

		public static function reset(): void {
			self::$options     = array();
			self::$dns_ipv4    = array();
			self::$dns_aaaa    = array();
			self::$dns_lookups = array();
		}
	}
}
