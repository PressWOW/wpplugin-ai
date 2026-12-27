<?php
/**
 * Test double for cURL options set by the content fetcher.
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
}

namespace {
	final class Pwai_Test_Curl_Spy {

		/** @var array<int, mixed> */
		public static array $options = array();

		public static function reset(): void {
			self::$options = array();
		}
	}
}
