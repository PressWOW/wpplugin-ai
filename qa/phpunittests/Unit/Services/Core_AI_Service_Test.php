<?php
/**
 * Unit tests for the Core AI Client adapter request contract.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use PressWOW\AI\Services\Core_AI_Service;
use Pwai_Unit_AI_Prompt_Builder;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;

final class Core_AI_Service_Test extends TestCase {
	protected function setUp(): void {
		Pwai_Unit_AI_Prompt_Builder::reset();
	}

	protected function tearDown(): void {
		Pwai_Unit_AI_Prompt_Builder::reset();
	}

	public function test_generate_text_applies_max_tokens_and_never_forwards_sampling_parameters(): void {
		$result = ( new Core_AI_Service() )->generate_text(
			'System instruction',
			'User content',
			array(
				'maxOutputTokens' => 321,
				'temperature'     => 0.9,
				'provider'        => 'anthropic',
				'model'           => 'claude-opus-4-8',
			)
		);

		self::assertSame( '{"value":"unit"}', $result );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		self::assertNotNull( $builder );
		self::assertSame( 321, $builder->max_tokens );
		self::assertSame( 'System instruction', $builder->system );
		self::assertFalse( $builder->temperature_called );
		self::assertNull( $builder->temperature );
		self::assertFalse( $builder->top_p_called );
		self::assertFalse( $builder->top_k_called );
	}

	public function test_generate_text_applies_default_and_filtered_request_timeout(): void {
		$service = new Core_AI_Service();
		$service->generate_text( 'System', 'User', array() );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		self::assertNotNull( $builder );
		self::assertTrue( $builder->request_options_called );
		self::assertInstanceOf( RequestOptions::class, $builder->request_options );
		self::assertSame( 120.0, $builder->request_options->getTimeout() );

		$GLOBALS['pwai_unit_filters']['pwai_request_timeout'][] = static fn(): float => 45.5;
		$service->generate_text( 'System', 'User', array( 'timeout' => 30 ) );

		$builder = Pwai_Unit_AI_Prompt_Builder::$last;
		self::assertNotNull( $builder );
		self::assertInstanceOf( RequestOptions::class, $builder->request_options );
		self::assertSame( 45.5, $builder->request_options->getTimeout() );
	}

	public function test_get_provider_statuses_guards_unregistered_connectors_and_avoids_remote_probes(): void {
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
				'authentication' => array( 'method' => 'none' ),
			),
		);
		$GLOBALS['pwai_test_options']['connectors_ai_google_api_key'] = 'secret-key';
		$GLOBALS['pwai_unit_registered_providers']                     = array( 'google', 'local' );

		$statuses = ( new Core_AI_Service() )->get_provider_statuses();

		self::assertSame( array(), $GLOBALS['pwai_unit_unregistered_connector_lookups'] );
		self::assertSame( array(), $GLOBALS['pwai_unit_is_provider_configured_calls'] );
		self::assertTrue( $statuses['google']['provider_registered'] );
		self::assertTrue( $statuses['google']['provider_configured'] );
		self::assertSame( 'database', $statuses['google']['key_source'] );
		self::assertTrue( $statuses['local']['provider_configured'] );
		self::assertArrayNotHasKey( 'anthropic', $statuses );
		self::assertFalse( $statuses['openai']['provider_registered'] );
		self::assertFalse( $statuses['openai']['provider_configured'] );
	}

	public function test_is_text_generation_available_uses_local_connector_status_and_memoizes(): void {
		$unconfigured = new Core_AI_Service();
		self::assertFalse( $unconfigured->is_text_generation_available() );
		self::assertNull( Pwai_Unit_AI_Prompt_Builder::$last );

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

		$configured = new Core_AI_Service();
		self::assertTrue( $configured->is_text_generation_available() );
		$calls_after_first = count( $GLOBALS['pwai_unit_get_connector_calls'] );
		self::assertGreaterThan( 0, $calls_after_first );

		self::assertTrue( $configured->is_text_generation_available() );
		self::assertSame( $calls_after_first, count( $GLOBALS['pwai_unit_get_connector_calls'] ) );
		self::assertNull( Pwai_Unit_AI_Prompt_Builder::$last );
		self::assertSame( array(), $GLOBALS['pwai_unit_is_provider_configured_calls'] );
	}
}
