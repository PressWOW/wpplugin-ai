<?php
/**
 * Content fetcher integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Prompts\Placeholder_Registry;
use PressWOW\AI\Prompts\Template_Path_Resolver;
use PressWOW\AI\Prompts\Template_Registry;
use PressWOW\AI\Prompts\Template_Resolver;
use PressWOW\AI\REST\Generate_Controller;
use PressWOW\AI\Services\Content_Fetcher;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;

final class ContentFetcherIntegrationTest extends WP_UnitTestCase {

	/** @var array<int, array{url: string, args: array<string, mixed>}> */
	private array $requests = array();

	public function set_up(): void {
		parent::set_up();
		$this->requests = array();
		Pwai_Test_Curl_Spy::reset();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_option( 'pwai_url_content' );
		Pwai_Test_Curl_Spy::reset();

		parent::tear_down();
	}

	/**
	 * @dataProvider dns_pinning_urls
	 */
	public function test_fetch_text_pins_dns_to_requested_url_port( string $url, string $expected_resolve_entry ): void {
		Pwai_Test_Curl_Spy::$dns_ipv4['example.org'] = '8.8.8.8';

		add_filter(
			'pre_http_request',
			function (): array {
				global $wp_filter;

				$registrations = array_values( $wp_filter['http_api_curl']->callbacks[10] ?? array() );
				$registration  = end( $registrations );
				$callback      = is_array( $registration ) ? ( $registration['function'] ?? null ) : null;

				$this->assertInstanceOf( Closure::class, $callback );
				$callback( new stdClass() );

				return $this->ok_response( '<p>Content</p>' );
			},
			10,
			3
		);

		( new Content_Fetcher() )->fetch_text( $url );

		$this->assertSame( array( $expected_resolve_entry ), Pwai_Test_Curl_Spy::$options[ CURLOPT_RESOLVE ] ?? null );
	}

	/** @return array<string, array{string, string}> */
	public static function dns_pinning_urls(): array {
		return array(
			'explicit port' => array( 'https://example.org:8443/article', 'example.org:8443:8.8.8.8' ),
			'https default' => array( 'https://example.org/article', 'example.org:443:8.8.8.8' ),
			'http default'  => array( 'http://example.org/article', 'example.org:80:8.8.8.8' ),
		);
	}

	/**
	 * @dataProvider unsafe_urls
	 */
	public function test_fetch_text_rejects_unsafe_urls_before_http_request( string $unsafe_url ): void {
		$this->record_http_requests();

		$fetcher = new Content_Fetcher();
		$this->assertFalse( $fetcher->is_safe_url( $unsafe_url ) );

		$result = $fetcher->fetch_text_result( $unsafe_url );
		$this->assertWPError( $result );
		$this->assertSame( 'pwai_unsafe_url', $result->get_error_code() );
		$this->assertSame( array(), $this->requests );
	}

	/** @return array<string, array{string}> */
	public static function unsafe_urls(): array {
		return array(
			'ipv4 loopback'      => array( 'http://127.0.0.1/private' ),
			'rfc1918 10/8'       => array( 'http://10.0.0.1/internal' ),
			'rfc1918 192.168/16' => array( 'https://192.168.1.1/admin' ),
			'ipv6 loopback'      => array( 'http://[::1]/secret' ),
			'ipv6 link-local'    => array( 'https://[fe80::1]/' ),
			'ipv4-mapped loop'   => array( 'http://[::ffff:127.0.0.1]/' ),
			'ipv4-mapped meta'   => array( 'http://[::ffff:169.254.169.254]/' ),
			'malformed brackets' => array( 'http://[invalid]/' ),
			'non-http scheme'    => array( 'ftp://8.8.8.8/file' ),
		);
	}

	public function test_is_safe_url_allows_public_ipv6_and_rejects_private_dns_records(): void {
		$fetcher = new Content_Fetcher();
		$this->assertTrue( $fetcher->is_safe_url( 'https://[2606:4700:4700::1111]/' ) );

		Pwai_Test_Curl_Spy::$dns_ipv4['rebind.example'] = '127.0.0.1';
		$this->assertFalse( $fetcher->is_safe_url( 'https://rebind.example/' ) );

		Pwai_Test_Curl_Spy::$dns_ipv4['dual-stack.example'] = '8.8.8.8';
		Pwai_Test_Curl_Spy::$dns_aaaa['dual-stack.example'] = array( array( 'ipv6' => '::1' ) );
		$this->assertFalse( $fetcher->is_safe_url( 'https://dual-stack.example/' ) );
	}

	public function test_fetch_text_extracts_readable_content_and_uses_expected_http_options(): void {
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ): array {
				$this->requests[] = array( 'url' => $url, 'args' => $args );

				return $this->ok_response(
					"<html><head><title>Hidden</title></head><body><nav>Menu</nav>\n<h1>Article</h1>\n<script>bad()</script>\n<p>Useful copy</p><!-- ignored --></body></html>"
				);
			},
			10,
			3
		);

		$text = ( new Content_Fetcher() )->fetch_text( 'https://8.8.8.8/article', 7 );

		$this->assertSame( "Menu\nArticle\n\nUseful copy", $text );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://8.8.8.8/article', $this->requests[0]['url'] );
		$this->assertSame( 7, $this->requests[0]['args']['timeout'] );
		$this->assertSame( 0, $this->requests[0]['args']['redirection'] );
		$this->assertTrue( $this->requests[0]['args']['reject_unsafe_urls'] );
		$this->assertSame( 'PressWOW-AI/1.0 (Content Analysis)', $this->requests[0]['args']['user-agent'] );
		$this->assertTrue( $this->requests[0]['args']['sslverify'] );

		remove_all_filters( 'pre_http_request' );
		add_filter(
			'pre_http_request',
			fn( mixed $preempt, array $args, string $url ): array => str_contains( $url, 'long' )
				? $this->ok_response( '<p>' . str_repeat( 'x', 15200 ) . '</p>' )
				: array( 'headers' => array(), 'body' => 'Error', 'response' => array( 'code' => 500, 'message' => 'Err' ), 'cookies' => array(), 'filename' => null ),
			10,
			3
		);

		$this->assertSame( '', ( new Content_Fetcher() )->fetch_text( 'https://8.8.8.8/error' ) );
		$truncated = ( new Content_Fetcher() )->fetch_text( 'https://8.8.8.8/long' );
		$this->assertStringEndsWith( "\n[Content truncated]", $truncated );
		$this->assertLessThanOrEqual( 15025, strlen( $truncated ) );
	}

	public function test_fetch_text_removes_http_api_curl_hook_when_http_request_throws(): void {
		Pwai_Test_Curl_Spy::$dns_ipv4['example.org'] = '8.8.8.8';
		$before_hooks                                = $GLOBALS['wp_filter']['http_api_curl']->callbacks[10] ?? array();

		add_filter(
			'pre_http_request',
			static function (): never {
				throw new RuntimeException( 'Simulated transport exception' );
			}
		);

		try {
			( new Content_Fetcher() )->fetch_text( 'https://example.org/throws' );
			$this->fail( 'Expected RuntimeException was not thrown.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Simulated transport exception', $exception->getMessage() );
		}

		$after_hooks = $GLOBALS['wp_filter']['http_api_curl']->callbacks[10] ?? array();
		$this->assertSame( array_keys( $before_hooks ), array_keys( $after_hooks ) );
	}

	public function test_generate_controller_validates_dns_once_per_url(): void {
		Pwai_Test_Curl_Spy::$dns_ipv4['example.org'] = '8.8.8.8';

		add_filter(
			'pre_http_request',
			fn( mixed $preempt, array $args, string $url ): mixed => 'https://example.org/safe-once' === $url
				? $this->ok_response( '<main>Safe fetched body</main>' )
				: $preempt,
			10,
			3
		);

		$settings   = new Settings_Repository();
		$bridge     = new Multilingual_Bridge( $settings );
		$controller = new Generate_Controller(
			new Content_Fetcher(),
			$bridge,
			new AI_Pipeline(
				new Template_Registry( PWAI_PATH . 'prompt-templates', new Template_Path_Resolver() ),
				new Template_Resolver(),
				new Placeholder_Registry(),
				$settings,
				$bridge,
				new Core_AI_Service()
			),
			$settings
		);

		$request = new WP_REST_Request( 'POST', '/pwai/v1/fetch-urls' );
		$request->set_param( 'urls', array( 'https://example.org/safe-once', 'http://[::1]/blocked' ) );
		$request->set_param( 'language', '' );

		$response = $controller->handle_fetch_urls( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );

		$data = $response->get_data();
		$this->assertSame( 1, Pwai_Test_Curl_Spy::$dns_lookups['example.org'] ?? 0 );
		$this->assertSame( 'Safe fetched body', $data['results']['https://example.org/safe-once']['text'] );
		$this->assertNotSame( '', $data['results']['http://[::1]/blocked']['error'] );
	}

	private function record_http_requests(): void {
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ): mixed {
				$this->requests[] = array( 'url' => $url, 'args' => $args );

				return $preempt;
			},
			10,
			3
		);
	}

	/** @return array<string, mixed> */
	private function ok_response( string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
