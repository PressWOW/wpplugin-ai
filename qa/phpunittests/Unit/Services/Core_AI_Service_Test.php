<?php
/**
 * Unit tests for the Core AI Client adapter request contract.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit\Services;

use PressWOW\AI\Services\Core_AI_Service;
use PHPUnit\Framework\TestCase;
use Pwai_Unit_AI_Prompt_Builder;

final class Core_AI_Service_Test extends TestCase {
	private bool $using_integration_stub = false;

	protected function setUp(): void {
		$this->using_integration_stub = class_exists( 'Pwai_Test_AI_Prompt_Builder' );

		if ( $this->using_integration_stub ) {
			\Pwai_Test_AI_Prompt_Builder::reset();

			return;
		}

		if ( ! class_exists( 'Pwai_Unit_AI_Prompt_Builder' ) ) {
			require_once dirname( __DIR__, 2 ) . '/support/core-ai-stub.php';
		}

		Pwai_Unit_AI_Prompt_Builder::reset();
	}

	protected function tearDown(): void {
		if ( $this->using_integration_stub ) {
			\Pwai_Test_AI_Prompt_Builder::reset();

			return;
		}

		Pwai_Unit_AI_Prompt_Builder::reset();
	}

	/**
	 * Guards the Opus 4.7/4.8 + Fable 5 regression: sampling parameters must
	 * never be forwarded to providers, even when present in the request config.
	 *
	 * Newer Anthropic models reject `temperature` with HTTP 400
	 * ("`temperature` is deprecated for this model"); forwarding it broke the
	 * Gutenberg field button.
	 */
	public function test_generate_text_never_forwards_sampling_parameters(): void {
		$service = new Core_AI_Service();

		$result = $service->generate_text(
			'System instruction',
			'User content',
			array(
				'maxOutputTokens' => 321,
				// Present in the resolved config, but must NOT reach the provider.
				'temperature'     => 0.9,
				'provider'        => 'anthropic',
				'model'           => 'claude-opus-4-8',
			)
		);

		if ( $this->using_integration_stub ) {
			$this->assertSame( '{"value":"Generated fallback"}', $result );
			$this->assertCount( 1, \Pwai_Test_AI_Prompt_Builder::$calls );

			$call = \Pwai_Test_AI_Prompt_Builder::$calls[0];
			$this->assertSame( 321, $call['max_tokens'], 'max_tokens must still be applied.' );
			$this->assertSame( 'System instruction', $call['system'] );
			$this->assertFalse(
				$call['temperature_called'],
				'temperature must not be sent: Claude Opus 4.7/4.8 and Fable 5 reject it with HTTP 400.'
			);
			$this->assertNull( $call['temperature'] );
			$this->assertFalse( $call['top_p_called'], 'top_p must not be sent.' );
			$this->assertFalse( $call['top_k_called'], 'top_k must not be sent.' );

			return;
		}

		$this->assertSame( '{"value":"unit"}', $result );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		$this->assertNotNull( $builder, 'A prompt builder should have been created.' );

		$this->assertSame( 321, $builder->max_tokens, 'max_tokens must still be applied.' );
		$this->assertSame( 'System instruction', $builder->system );

		$this->assertFalse(
			$builder->temperature_called,
			'temperature must not be sent: Claude Opus 4.7/4.8 and Fable 5 reject it with HTTP 400.'
		);
		$this->assertNull( $builder->temperature );
		$this->assertFalse( $builder->top_p_called, 'top_p must not be sent.' );
		$this->assertFalse( $builder->top_k_called, 'top_k must not be sent.' );
	}

	public function test_generate_text_applies_default_and_filtered_request_timeout(): void {
		$service = new Core_AI_Service();

		if ( $this->using_integration_stub ) {
			$service->generate_text( 'System', 'User', array() );
			$this->assertCount( 1, \Pwai_Test_AI_Prompt_Builder::$calls );

			$default_options = \Pwai_Test_AI_Prompt_Builder::$calls[0]['request_options'] ?? null;
			$this->assertInstanceOf( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::class, $default_options );
			$this->assertSame( 120.0, $default_options->getTimeout() );

			$filter = static fn (): float => 45.5;
			add_filter( 'pwai_request_timeout', $filter );
			try {
				$service->generate_text( 'System', 'User', array( 'timeout' => 30 ) );
			} finally {
				remove_filter( 'pwai_request_timeout', $filter );
			}

			$filtered_options = \Pwai_Test_AI_Prompt_Builder::$calls[1]['request_options'] ?? null;
			$this->assertInstanceOf( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::class, $filtered_options );
			$this->assertSame( 45.5, $filtered_options->getTimeout() );

			return;
		}

		$service->generate_text( 'System', 'User', array() );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		$this->assertNotNull( $builder );
		$this->assertTrue( $builder->request_options_called );
		$this->assertInstanceOf( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::class, $builder->request_options );
		$this->assertSame( 120.0, $builder->request_options->getTimeout() );

		$GLOBALS['pwai_unit_filters']['pwai_request_timeout'][] = static fn (): float => 45.5;
		$service->generate_text( 'System', 'User', array( 'timeout' => 30 ) );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		$this->assertNotNull( $builder );
		$this->assertInstanceOf( \WordPress\AiClient\Providers\Http\DTO\RequestOptions::class, $builder->request_options );
		$this->assertSame( 45.5, $builder->request_options->getTimeout() );
	}

	public function test_get_provider_statuses_guards_unregistered_connectors_and_avoids_remote_probes(): void {
		$service = new Core_AI_Service();

		if ( $this->using_integration_stub ) {
			$statuses = $service->get_provider_statuses();

			$this->assertIsArray( $statuses );
			$this->assertArrayHasKey( 'google', $statuses );
			$this->assertArrayHasKey( 'openai', $statuses );

			return;
		}

		$GLOBALS['pwai_unit_connectors'] = array(
			'google' => array(
				'type'           => 'ai_provider',
				'name'           => 'Google Gemini',
				'authentication' => array(
					'method'       => 'api_key',
					'setting_name' => 'connectors_ai_google_api_key',
				),
			),
			'local'  => array(
				'type'           => 'ai_provider',
				'name'           => 'Local Ollama',
				'authentication' => array(
					'method' => 'none',
				),
			),
		);

		$GLOBALS['pwai_test_options']['connectors_ai_google_api_key'] = 'secret-key';
		$GLOBALS['pwai_unit_registered_providers']                     = array( 'google', 'local' );

		$statuses = $service->get_provider_statuses();

		$this->assertSame( array(), $GLOBALS['pwai_unit_unregistered_connector_lookups'] );
		$this->assertSame( array(), $GLOBALS['pwai_unit_is_provider_configured_calls'] );
		$this->assertTrue( $statuses['google']['provider_registered'] );
		$this->assertTrue( $statuses['google']['provider_configured'] );
		$this->assertSame( 'database', $statuses['google']['key_source'] );
		$this->assertTrue( $statuses['local']['provider_configured'] );
		$this->assertArrayNotHasKey( 'anthropic', $statuses );
		$this->assertFalse( $statuses['openai']['provider_registered'] );
		$this->assertFalse( $statuses['openai']['provider_configured'] );
	}

	public function test_is_text_generation_available_uses_local_connector_status_and_memoizes(): void {
		if ( $this->using_integration_stub ) {
			$service = new Core_AI_Service();
			$this->assertTrue( $service->is_text_generation_available() );
			$this->assertTrue( $service->has_configured_provider() );

			return;
		}

		$service = new Core_AI_Service();
		$this->assertFalse( $service->is_text_generation_available() );
		$this->assertNull( Pwai_Unit_AI_Prompt_Builder::$last, 'Must not instantiate a prompt builder for availability checks.' );

		$GLOBALS['pwai_unit_connectors'] = array(
			'google' => array(
				'type'           => 'ai_provider',
				'name'           => 'Google Gemini',
				'authentication' => array(
					'method'       => 'api_key',
					'setting_name' => 'connectors_ai_google_api_key',
				),
			),
		);
		$GLOBALS['pwai_test_options']['connectors_ai_google_api_key'] = 'secret-key';
		$GLOBALS['pwai_unit_registered_providers']                     = array( 'google' );

		$memoized_service = new Core_AI_Service();
		$this->assertTrue( $memoized_service->is_text_generation_available() );
		$calls_after_first = count( $GLOBALS['pwai_unit_get_connector_calls'] );
		$this->assertGreaterThan( 0, $calls_after_first );

		$this->assertTrue( $memoized_service->is_text_generation_available() );
		$this->assertSame( $calls_after_first, count( $GLOBALS['pwai_unit_get_connector_calls'] ), 'Second availability check must reuse memoized result.' );
		$this->assertNull( Pwai_Unit_AI_Prompt_Builder::$last );
		$this->assertSame( array(), $GLOBALS['pwai_unit_is_provider_configured_calls'] );
	}
}
