<?php
/**
 * Minimal WordPress Core AI provider double for PHPUnit integration tests.
 *
 * Loaded on `init` priority 1 after WordPress loads `WordPress\AiClient`.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\AI\Tests\Support;

use WordPress\AiClient\Common\Exception\InvalidArgumentException;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;

final class Test_AI_Provider implements ProviderInterface {
	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata(
			'pwai-test',
			'PressWOW Test Provider',
			ProviderTypeEnum::server(),
			null,
			null,
			'Deterministic provider for PressWOW AI PHPUnit integration tests.'
		);
	}

	public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
		return new Test_AI_Model( self::modelMetadataDirectory()->getModelMetadata( $modelId ), self::metadata(), $modelConfig );
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new Test_AI_Availability();
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new Test_AI_Model_Directory();
	}
}

final class Test_AI_Availability implements ProviderAvailabilityInterface {
	public function isConfigured(): bool {
		return true;
	}
}

final class Test_AI_Model_Directory implements ModelMetadataDirectoryInterface {
	/**
	 * @return list<ModelMetadata>
	 */
	public function listModelMetadata(): array {
		return array(
			new ModelMetadata(
				'test-model',
				'Test Text Model',
				array( CapabilityEnum::textGeneration() ),
				array(
					new SupportedOption( OptionEnum::systemInstruction() ),
					new SupportedOption( OptionEnum::maxTokens() ),
					new SupportedOption( OptionEnum::outputMimeType() ),
				)
			),
		);
	}

	public function hasModelMetadata( string $modelId ): bool {
		return 'test-model' === $modelId;
	}

	public function getModelMetadata( string $modelId ): ModelMetadata {
		if ( 'test-model' === $modelId ) {
			return $this->listModelMetadata()[0];
		}

		throw new InvalidArgumentException( 'Unknown test model: ' . $modelId );
	}
}

final class Test_AI_Model implements ModelInterface {
	private ModelConfig $config;

	public function __construct(
		private readonly ModelMetadata $metadata,
		private readonly ProviderMetadata $provider_metadata,
		?ModelConfig $config = null,
	) {
		$this->config = $config ?? new ModelConfig();
	}

	public function metadata(): ModelMetadata {
		return $this->metadata;
	}

	public function providerMetadata(): ProviderMetadata {
		return $this->provider_metadata;
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}
}
