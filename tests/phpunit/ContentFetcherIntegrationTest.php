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

	/**
	 * @var array<int, array{url: string, args: array<string, mixed>}>
	 */
	private array $requests = array();

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		Pwai_Test_Curl_Spy::reset();

		parent::tear_down();
	}

	/**
	 * @dataProvider dns_pinning_urls
	 */
	public function test_fetch_text_pins_dns_to_requested_url_port( string $url, string $expected_resolve_entry ): void {
		$fetcher = new class() extends Content_Fetcher {
			public function is_safe_url( string $url ): bool {
				unset( $url );

				$property = new ReflectionProperty( Content_Fetcher::class, 'resolved_ip' );
				$property->setValue( $this, '8.8.8.8' );

				return true;
			}
		};

		add_filter(
			'pre_http_request',
			function (): array {
				global $wp_filter;

				$registrations = array_values( $wp_filter['http_api_curl']->callbacks[10] ?? array() );
				$registration  = end( $registrations );
				$callback      = is_array( $registration ) ? ( $registration['function'] ?? null ) : null;

				$this->assertInstanceOf( Closure::class, $callback );
				$callback( new stdClass() );

				return array(
					'headers'  => array(),
					'body'     => '<p>Content</p>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		$fetcher->fetch_text( $url );

		$this->assertSame(
			array( $expected_resolve_entry ),
			Pwai_Test_Curl_Spy::$options[ CURLOPT_RESOLVE ] ?? null
		);
	}

	/** @return array<string, array{string, string}> */
	public static function dns_pinning_urls(): array {
		return array(
			'explicit port' => array( 'https://example.org:8443/article', 'example.org:8443:8.8.8.8' ),
			'https default' => array( 'https://example.org/article', 'example.org:443:8.8.8.8' ),
			'http default'  => array( 'http://example.org/article', 'example.org:80:8.8.8.8' ),
		);
	}

	public function test_fetch_text_rejects_private_urls_before_http_request(): void {
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ): mixed {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);

				return $preempt;
			},
			10,
			3
		);

		$this->assertSame( '', ( new Content_Fetcher() )->fetch_text( 'http://127.0.0.1/private' ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_fetch_text_extracts_readable_content_and_uses_expected_http_options(): void {
		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ): array {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);

				return array(
					'headers'  => array(),
					'body'     => "<html><head><title>Hidden</title></head><body><nav>Menu</nav>\n<h1>Article</h1>\n<script>bad()</script>\n<p>Useful copy</p><!-- ignored --></body></html>",
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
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
	}

	public function test_fetch_text_removes_http_api_curl_hook_when_http_request_throws(): void {
		$fetcher = new class() extends Content_Fetcher {
			public function is_safe_url( string $url ): bool {
				unset( $url );

				$property = new ReflectionProperty( Content_Fetcher::class, 'resolved_ip' );
				$property->setValue( $this, '8.8.8.8' );

				return true;
			}
		};

		$before_hooks = $GLOBALS['wp_filter']['http_api_curl']->callbacks[10] ?? array();

		add_filter(
			'pre_http_request',
			static function (): never {
				throw new RuntimeException( 'Simulated transport exception' );
			}
		);

		try {
			$fetcher->fetch_text( 'https://example.org/throws' );
			$this->fail( 'Expected RuntimeException was not thrown.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Simulated transport exception', $exception->getMessage() );
		}

		$after_hooks = $GLOBALS['wp_filter']['http_api_curl']->callbacks[10] ?? array();
		$this->assertSame( array_keys( $before_hooks ), array_keys( $after_hooks ) );
	}

	public function test_is_safe_url_handles_bracketed_ipv6_addresses(): void {
		$fetcher = new Content_Fetcher();

		add_filter(
			'pre_http_request',
			function ( mixed $preempt, array $args, string $url ): mixed {
				$this->requests[] = array(
					'url'  => $url,
					'args' => $args,
				);

				return $preempt;
			},
			10,
			3
		);

		foreach ( array( 'http://[::1]/secret', 'https://[fe80::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[::ffff:169.254.169.254]/', 'http://[invalid]/' ) as $unsafe_url ) {
			$this->assertFalse( $fetcher->is_safe_url( $unsafe_url ), "Expected unsafe IPv6 URL to be rejected: {$unsafe_url}" );
			$result = $fetcher->fetch_text_result( $unsafe_url );
			$this->assertWPError( $result );
			$this->assertSame( 'pwai_unsafe_url', $result->get_error_code() );
		}

		$this->assertSame( array(), $this->requests );
		$this->assertTrue( $fetcher->is_safe_url( 'https://[2606:4700:4700::1111]/' ) );
	}

	public function test_generate_controller_validates_dns_once_per_url(): void {
		$settings = new Settings_Repository();
		$fetcher  = new class() extends Content_Fetcher {
			/** @var array<string, int> */
			public array $validation_counts = array();

			public function is_safe_url( string $url ): bool {
				$this->validation_counts[ $url ] = ( $this->validation_counts[ $url ] ?? 0 ) + 1;

				if ( 'https://example.org/safe-once' === $url ) {
					$property = new ReflectionProperty( Content_Fetcher::class, 'resolved_ip' );
					$property->setValue( $this, '8.8.8.8' );

					return true;
				}

				return parent::is_safe_url( $url );
			}
		};

		add_filter(
			'pre_http_request',
			static fn( mixed $preempt, array $args, string $url ): mixed => 'https://example.org/safe-once' === $url
				? array(
					'headers'  => array(),
					'body'     => '<main>Safe fetched body</main>',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				)
				: $preempt,
			10,
			3
		);

		$controller = new Generate_Controller(
			$fetcher,
			new Multilingual_Bridge( $settings ),
			new AI_Pipeline(
				new Template_Registry( PWAI_PATH . 'prompt-templates', new Template_Path_Resolver() ),
				new Template_Resolver(),
				new Placeholder_Registry(),
				$settings,
				new Multilingual_Bridge( $settings ),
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
		$this->assertSame(
			array(
				'https://example.org/safe-once' => 1,
				'http://[::1]/blocked'          => 1,
			),
			$fetcher->validation_counts
		);
		$this->assertSame( 'Safe fetched body', $data['results']['https://example.org/safe-once']['text'] );
		$this->assertSame( 'URL is not allowed.', $data['results']['http://[::1]/blocked']['error'] );

		delete_option( 'pwai_url_content' );
	}
}
