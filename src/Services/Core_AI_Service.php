<?php
/**
 * WordPress Core AI Client service.
 *
 * @package PressWOW\AI\Services
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services;

use Throwable;
use WP_Error;

/**
 * Thin adapter around the WordPress 7.2 AI Client and Connectors APIs.
 */
final class Core_AI_Service {

	/**
	 * Default HTTP request timeout in seconds for Core AI generation calls.
	 */
	private const DEFAULT_REQUEST_TIMEOUT = 120.0;

	/**
	 * Core AI provider connector IDs that PressWOW previously configured directly.
	 *
	 * @var array<string, string>
	 */
	private const LEGACY_PROVIDER_IDS = array(
		'google' => 'google',
		'openai' => 'openai',
	);

	/**
	 * Memoized result of local text-generation availability for the current request.
	 *
	 * @var bool|null
	 */
	private ?bool $text_generation_available = null;

	/**
	 * Generate text through the WordPress Core AI Client.
	 *
	 * @param string              $system_prompt    System instruction.
	 * @param string              $user_content     User prompt.
	 * @param array<string,mixed> $config_overrides Prompt config.
	 * @param array<int, array{mime_type: string, data: string}> $images Optional inline images.
	 * @return string|WP_Error Generated text or error.
	 */
	public function generate_text( string $system_prompt, string $user_content, array $config_overrides = array(), array $images = array() ): string|WP_Error {
		if ( ! $this->is_ai_client_available() ) {
			return new WP_Error(
				'pwai_ai_unavailable',
				__( 'WordPress AI features are not available. Configure an AI provider in Settings > Connectors.', 'presswow-ai' ),
				array( 'status' => 503 )
			);
		}

		$builder = wp_ai_client_prompt( $user_content )
			->using_system_instruction( $system_prompt )
			->using_max_tokens( max( 1, (int) ( $config_overrides['maxOutputTokens'] ?? 4096 ) ) )
			->as_json_response();

		$timeout = is_numeric( $config_overrides['timeout'] ?? null ) && (float) $config_overrides['timeout'] >= 0.0
		? (float) $config_overrides['timeout']
		: self::DEFAULT_REQUEST_TIMEOUT;

		if ( function_exists( 'apply_filters' ) ) {
			$filtered_timeout = apply_filters( 'pwai_request_timeout', $timeout, $config_overrides );

			if ( is_numeric( $filtered_timeout ) && (float) $filtered_timeout >= 0.0 ) {
				$timeout = (float) $filtered_timeout;
			}
		}

		if ( class_exists( '\WordPress\AiClient\Providers\Http\DTO\RequestOptions' ) ) {
			$builder = $builder->using_request_options(
				\WordPress\AiClient\Providers\Http\DTO\RequestOptions::fromArray(
					array(
						\WordPress\AiClient\Providers\Http\DTO\RequestOptions::KEY_TIMEOUT => $timeout,
					)
				)
			);
		}

		$builder = $this->apply_model_selection(
			$builder,
			sanitize_key( (string) ( $config_overrides['provider'] ?? '' ) ),
			sanitize_text_field( (string) ( $config_overrides['model'] ?? '' ) )
		);

		foreach ( $images as $image ) {
			$builder = $builder->with_file( $image['data'], $image['mime_type'] );
		}

		$result = $builder->generate_text();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' === trim( $result ) ) {
			return new WP_Error(
				'pwai_empty_ai_response',
				__( 'The WordPress AI Client did not return generated text.', 'presswow-ai' ),
				array( 'status' => 502 )
			);
		}

		return $result;
	}

	/**
	 * Check whether Core AI text generation is currently available.
	 *
	 * Uses local connector configuration rather than probing remote ListModels endpoints.
	 *
	 * @return bool True when at least one configured provider can generate text.
	 */
	public function is_text_generation_available(): bool {
		if ( null !== $this->text_generation_available ) {
			return $this->text_generation_available;
		}

		$available = $this->has_configured_provider();

		if ( ! function_exists( 'did_action' ) || did_action( 'wp_connectors_init' ) > 0 ) {
			$this->text_generation_available = $available;
		}

		return $available;
	}

	/**
	 * Check whether at least one registered AI provider is locally configured.
	 *
	 * @return bool True when Core AI is supported and at least one provider has local credentials.
	 */
	public function has_configured_provider(): bool {
		if ( ! $this->is_ai_client_available() ) {
			return false;
		}

		foreach ( $this->get_provider_statuses() as $status ) {
			if ( $status['provider_configured'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return configured providers and text-generation models exposed by Core.
	 *
	 * @return array{providers: array<int, array{id: string, name: string, models: array<int, array{id: string, name: string}>}>, models: array<int, array{id: string, name: string, provider: string, provider_name: string, model: string}>, warnings: array<int, string>}|WP_Error
	 */
	public function get_available_text_models(): array|WP_Error {
		if ( ! $this->is_ai_client_available() || ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return new WP_Error(
				'pwai_ai_unavailable',
				__( 'WordPress AI features are not available. Configure an AI provider in Settings > Connectors.', 'presswow-ai' ),
				array( 'status' => 503 )
			);
		}

		if ( ! class_exists( '\WordPress\AiClient\Providers\Models\DTO\ModelRequirements' ) || ! class_exists( '\WordPress\AiClient\Providers\Models\Enums\CapabilityEnum' ) ) {
			return new WP_Error(
				'pwai_model_discovery_unavailable',
				__( 'WordPress AI model discovery is not available.', 'presswow-ai' ),
				array( 'status' => 503 )
			);
		}

		$providers = array();
		$models    = array();
		$warnings  = array();

		try {
			$registry     = \WordPress\AiClient\AiClient::defaultRegistry();
			$requirements = new \WordPress\AiClient\Providers\Models\DTO\ModelRequirements(
				array( \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration() ),
				array()
			);
		} catch ( Throwable $exception ) {
			return new WP_Error(
				'pwai_model_discovery_failed',
				$exception->getMessage(),
				array( 'status' => 500 )
			);
		}

		foreach ( $this->get_ai_connectors() as $provider_id => $connector ) {
			if ( ! $this->is_provider_configured( $provider_id, $connector ) ) {
				continue;
			}

			try {
				$provider_models = $registry->findProviderModelsMetadataForSupport( $provider_id, $requirements );

				if ( empty( $provider_models ) ) {
					continue;
				}

				$provider_name = $this->get_provider_display_name( $provider_id, $connector );
				$model_items   = array();

				foreach ( $provider_models as $model ) {
					$model_id   = $model->getId();
					$model_name = $model->getName();

					$model_items[] = array(
						'id'   => $model_id,
						'name' => $model_name,
					);

					$models[] = array(
						'id'            => $provider_id . ':' . $model_id,
						'name'          => sprintf(
							/* translators: 1: provider name, 2: model name. */
							__( '%1$s - %2$s', 'presswow-ai' ),
							$provider_name,
							$model_name
						),
						'provider'      => $provider_id,
						'provider_name' => $provider_name,
						'model'         => $model_id,
					);
				}

				usort(
					$model_items,
					static fn( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] )
				);

				$providers[] = array(
					'id'     => $provider_id,
					'name'   => $provider_name,
					'models' => $model_items,
				);
			} catch ( Throwable $exception ) {
				$warnings[] = sprintf(
					/* translators: 1: provider name, 2: error message. */
					__( '%1$s: %2$s', 'presswow-ai' ),
					$this->get_provider_display_name( $provider_id, $connector ),
					$exception->getMessage()
				);
			}
		}

		usort(
			$providers,
			static fn( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] )
		);

		usort(
			$models,
			static fn( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] )
		);

		return array(
			'providers' => $providers,
			'models'    => $models,
			'warnings'  => $warnings,
		);
	}

	/**
	 * Return status information for the settings page.
	 *
	 * @return array<string, array{id: string, name: string, setting_name: string, key_source: string, provider_registered: bool, provider_configured: bool}>
	 */
	public function get_provider_statuses(): array {
		$statuses     = array();
		$provider_ids = array_values( self::LEGACY_PROVIDER_IDS );
		$provider_ids = array_merge( $provider_ids, array_keys( $this->get_ai_connectors() ) );
		$provider_ids = array_values( array_unique( $provider_ids ) );

		foreach ( $provider_ids as $provider_id ) {
			$connector    = $this->get_registered_connector( $provider_id );
			$setting_name = $this->get_connector_setting_name( $provider_id, $connector );

			$statuses[ $provider_id ] = array(
				'id'                  => $provider_id,
				'name'                => is_array( $connector ) ? (string) ( $connector['name'] ?? ucfirst( $provider_id ) ) : ucfirst( $provider_id ),
				'setting_name'        => $setting_name,
				'key_source'          => $this->get_connector_key_source( $connector, $setting_name ),
				'provider_registered' => $this->is_provider_registered( $provider_id ),
				'provider_configured' => $this->is_provider_configured( $provider_id, $connector ),
			);
		}

		return $statuses;
	}

	/**
	 * Get debug metadata for local error responses.
	 *
	 * @return array<string, scalar>
	 */
	public function get_debug_meta(): array {
		$statuses             = $this->get_provider_statuses();
		$registered_providers = array();
		$configured_providers = array();

		foreach ( $statuses as $status ) {
			if ( $status['provider_registered'] ) {
				$registered_providers[] = $status['id'];
			}

			if ( $status['provider_configured'] ) {
				$configured_providers[] = $status['id'];
			}
		}

		return array(
			'provider'             => 'wordpress-core-ai-client',
			'registered_providers' => implode( ',', $registered_providers ),
			'configured_providers' => implode( ',', $configured_providers ),
		);
	}

	/**
	 * Check the base Core AI feature flag and entry point.
	 *
	 * @return bool True when Core AI Client can be called.
	 */
	private function is_ai_client_available(): bool {
		return function_exists( 'wp_supports_ai' )
		&& wp_supports_ai()
		&& function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Apply the saved PressWOW model selection to a Core prompt builder.
	 *
	 * If Core can no longer resolve the saved provider/model, the unchanged
	 * builder is returned so Core can fall back to its default selection.
	 *
	 * @param mixed  $builder  Core prompt builder.
	 * @param string $provider Provider ID.
	 * @param string $model    Model ID.
	 * @return mixed Prompt builder.
	 */
	private function apply_model_selection( mixed $builder, string $provider, string $model ): mixed {
		if ( '' === $provider || ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return $builder;
		}

		try {
			if ( '' !== $model ) {
				return $builder->using_model(
					\WordPress\AiClient\AiClient::defaultRegistry()->getProviderModel( $provider, $model )
				);
			}

			return $builder->using_provider( $provider );
		} catch ( Throwable ) {
			return $builder;
		}
	}

	/**
	 * Return active AI connectors from Core.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_ai_connectors(): array {
		$connectors = array();

		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return $connectors;
		}

		foreach ( wp_get_connectors() as $connector_id => $data ) {
			if ( ! is_array( $data ) || 'ai_provider' !== ( $data['type'] ?? '' ) ) {
				continue;
			}

			if ( ! $this->is_connector_active( $data ) ) {
				continue;
			}

			$connectors[ $connector_id ] = $data;
		}

		return $connectors;
	}

	/**
	 * Check whether a Core connector's backing plugin is active.
	 *
	 * @param array<string, mixed> $connector Connector metadata.
	 * @return bool True when active or unknown.
	 */
	private function is_connector_active( array $connector ): bool {
		$plugin = $connector['plugin'] ?? array();

		if ( ! is_array( $plugin ) ) {
			return true;
		}

		if ( isset( $plugin['is_active'] ) && is_callable( $plugin['is_active'] ) ) {
			return (bool) call_user_func( $plugin['is_active'] );
		}

		$plugin_file = '';
		foreach ( array( 'file', 'plugin_file', 'pluginFile' ) as $key ) {
			if ( ! empty( $plugin[ $key ] ) && is_string( $plugin[ $key ] ) ) {
				$plugin_file = $plugin[ $key ];
				break;
			}
		}

		if ( '' === $plugin_file ) {
			return true;
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( $plugin_file )
		|| ( is_multisite() && function_exists( 'is_plugin_active_for_network' ) && is_plugin_active_for_network( $plugin_file ) );
	}

	/**
	 * Get a human-readable provider name.
	 *
	 * @param string              $provider_id Provider ID.
	 * @param array<string,mixed> $connector   Connector metadata.
	 * @return string Provider name.
	 */
	private function get_provider_display_name( string $provider_id, array $connector ): string {
		if ( ! empty( $connector['name'] ) && is_string( $connector['name'] ) ) {
			return $connector['name'];
		}

		if ( class_exists( '\WordPress\AiClient\AiClient' ) ) {
			try {
				$provider_class = \WordPress\AiClient\AiClient::defaultRegistry()->getProviderClassName( $provider_id );
				$provider_name  = $provider_class::metadata()->getName();

				if ( '' !== $provider_name ) {
					return $provider_name;
				}
			} catch ( Throwable $exception ) {
				unset( $exception );
				// Fall through to ID-based label.
			}
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $provider_id ) );
	}

	/**
	 * Safely retrieve a registered connector without triggering _doing_it_wrong().
	 *
	 * @param string $provider_id Connector / provider ID.
	 * @return array<string, mixed>|null Connector metadata or null when unregistered.
	 */
	private function get_registered_connector( string $provider_id ): ?array {
		if ( ! function_exists( 'wp_is_connector_registered' ) || ! function_exists( 'wp_get_connector' ) ) {
			return null;
		}

		if ( ! wp_is_connector_registered( $provider_id ) ) {
			return null;
		}

		return wp_get_connector( $provider_id );
	}

	/**
	 * Resolve the Core connector option name for a provider.
	 *
	 * @param string                    $provider_id Provider ID.
	 * @param array<string, mixed>|null $connector   Optional pre-fetched connector metadata.
	 * @return string Connector option name.
	 */
	private function get_connector_setting_name( string $provider_id, ?array $connector = null ): string {
		$connector ??= $this->get_registered_connector( $provider_id );

		if ( is_array( $connector ) && is_array( $connector['authentication'] ?? null ) && is_string( $connector['authentication']['setting_name'] ?? null ) ) {
			return $connector['authentication']['setting_name'];
		}

		return 'connectors_ai_' . str_replace( '-', '_', $provider_id ) . '_api_key';
	}

	/**
	 * Determine whether a connector has a configured key.
	 *
	 * @param array<string,mixed>|null $connector Connector data.
	 * @param string                   $setting_name Connector option name.
	 * @return string One of env, constant, database, none.
	 */
	private function get_connector_key_source( ?array $connector, string $setting_name ): string {
		$auth          = is_array( $connector ) && is_array( $connector['authentication'] ?? null ) ? $connector['authentication'] : array();
		$env_var_name  = is_string( $auth['env_var_name'] ?? null ) ? $auth['env_var_name'] : '';
		$constant_name = is_string( $auth['constant_name'] ?? null ) ? $auth['constant_name'] : '';

		if ( '' !== $env_var_name ) {
			$env_value = getenv( $env_var_name );

			if ( false !== $env_value && '' !== $env_value ) {
				return 'env';
			}
		}

		if ( '' !== $constant_name && defined( $constant_name ) ) {
			$constant_value = constant( $constant_name );

			if ( is_string( $constant_value ) && '' !== $constant_value ) {
				return 'constant';
			}
		}

		$option_value = '' !== $setting_name ? get_option( $setting_name, '' ) : '';

		return is_string( $option_value ) && '' !== $option_value ? 'database' : 'none';
	}

	/**
	 * Check whether a provider is registered with the Core AI Client.
	 *
	 * @param string $provider_id Provider ID.
	 * @return bool True when registered.
	 */
	private function is_provider_registered( string $provider_id ): bool {
		if ( ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return false;
		}

		try {
			return \WordPress\AiClient\AiClient::defaultRegistry()->hasProvider( $provider_id );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Check whether a provider is configured using local credentials without outbound HTTP probes.
	 *
	 * @param string                    $provider_id Provider ID.
	 * @param array<string, mixed>|null $connector   Optional pre-fetched connector metadata.
	 * @return bool True when registered and locally configured.
	 */
	private function is_provider_configured( string $provider_id, ?array $connector = null ): bool {
		if ( ! $this->is_provider_registered( $provider_id ) ) {
			return false;
		}

		$connector ??= $this->get_registered_connector( $provider_id );
		$auth_method = ( is_array( $connector ) && is_array( $connector['authentication'] ?? null ) && is_string( $connector['authentication']['method'] ?? null ) )
		? $connector['authentication']['method']
		: 'api_key';

		if ( 'none' === $auth_method ) {
			return true;
		}

		$setting_name = $this->get_connector_setting_name( $provider_id, $connector );

		return 'none' !== $this->get_connector_key_source( $connector, $setting_name );
	}
}
