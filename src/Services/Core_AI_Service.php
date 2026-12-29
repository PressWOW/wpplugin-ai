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
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

/**
 * Adapter around the WordPress 7.2 AI Client and Connectors APIs.
 */
final class Core_AI_Service {

	private const DEFAULT_REQUEST_TIMEOUT = 120.0;

	/** @var array<int, string> */
	private const DEFAULT_PROVIDER_IDS = array( 'google', 'openai' );

	private ?bool $text_generation_available = null;

	/**
	 * @param array<string, mixed>                             $config_overrides Prompt config.
	 * @param array<int, array{mime_type: string, data: string}> $images         Optional inline images.
	 */
	public function generate_text( string $system_prompt, string $user_content, array $config_overrides = array(), array $images = array() ): string|WP_Error {
		if ( ! wp_supports_ai() ) {
			return $this->unavailable_error();
		}

		$builder = wp_ai_client_prompt( $user_content )
			->using_system_instruction( $system_prompt )
			->using_max_tokens( max( 1, (int) ( $config_overrides['maxOutputTokens'] ?? 4096 ) ) )
			->as_json_response();

		$raw_timeout = $config_overrides['timeout'] ?? null;
		$timeout     = is_numeric( $raw_timeout ) && (float) $raw_timeout >= 0.0 ? (float) $raw_timeout : self::DEFAULT_REQUEST_TIMEOUT;

		$filtered_timeout = apply_filters( 'pwai_request_timeout', $timeout, $config_overrides );
		if ( is_numeric( $filtered_timeout ) && (float) $filtered_timeout >= 0.0 ) {
			$timeout = (float) $filtered_timeout;
		}

		if ( class_exists( RequestOptions::class ) ) {
			$builder = $builder->using_request_options( RequestOptions::fromArray( array( RequestOptions::KEY_TIMEOUT => $timeout ) ) );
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
			return new WP_Error( 'pwai_empty_ai_response', __( 'The WordPress AI Client did not return generated text.', 'presswow-ai' ), array( 'status' => 502 ) );
		}

		return $result;
	}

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

	public function has_configured_provider(): bool {
		return wp_supports_ai() && array_any( $this->get_provider_statuses(), static fn( array $status ): bool => $status['provider_configured'] );
	}

	/**
	 * @return array{providers: array<int, array{id: string, name: string, models: array<int, array{id: string, name: string}>}>, warnings: array<int, string>}|WP_Error
	 */
	public function get_available_text_models(): array|WP_Error {
		if ( ! wp_supports_ai() || ! class_exists( AiClient::class ) ) {
			return $this->unavailable_error();
		}
		if ( ! class_exists( ModelRequirements::class ) || ! class_exists( CapabilityEnum::class ) ) {
			return new WP_Error( 'pwai_model_discovery_unavailable', __( 'WordPress AI model discovery is not available.', 'presswow-ai' ), array( 'status' => 503 ) );
		}

		try {
			$registry     = AiClient::defaultRegistry();
			$requirements = new ModelRequirements( array( CapabilityEnum::textGeneration() ), array() );
		} catch ( Throwable $exception ) {
			return new WP_Error( 'pwai_model_discovery_failed', $exception->getMessage(), array( 'status' => 500 ) );
		}

		$providers = array();
		$warnings  = array();
		$by_name   = static fn( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] );

		foreach ( $this->get_ai_connectors() as $provider_id => $connector ) {
			if ( ! $this->inspect_provider( $provider_id, $connector )['provider_configured'] ) {
				continue;
			}

			$provider_name = $this->get_provider_display_name( $provider_id, $connector );

			try {
				$provider_models = $registry->findProviderModelsMetadataForSupport( $provider_id, $requirements );
				if ( array() === $provider_models ) {
					continue;
				}

				$model_items = array_map(
					static fn( object $model ): array => array(
						'id'   => $model->getId(),
						'name' => $model->getName(),
					),
					$provider_models
				);
				usort( $model_items, $by_name );
				$providers[] = array(
					'id'     => $provider_id,
					'name'   => $provider_name,
					'models' => $model_items,
				);
			} catch ( Throwable $exception ) {
				/* translators: 1: provider name, 2: error message. */
				$warnings[] = sprintf( __( '%1$s: %2$s', 'presswow-ai' ), $provider_name, $exception->getMessage() );
			}
		}

		usort( $providers, $by_name );

		return array(
			'providers' => $providers,
			'warnings'  => $warnings,
		);
	}

	/**
	 * @return array<string, array{id: string, name: string, setting_name: string, key_source: string, provider_registered: bool, provider_configured: bool}>
	 */
	public function get_provider_statuses(): array {
		$statuses     = array();
		$provider_ids = array_values( array_unique( array_merge( self::DEFAULT_PROVIDER_IDS, array_keys( $this->get_ai_connectors() ) ) ) );

		foreach ( $provider_ids as $provider_id ) {
			$connector                = wp_is_connector_registered( $provider_id ) ? wp_get_connector( $provider_id ) : null;
			$statuses[ $provider_id ] = $this->inspect_provider( $provider_id, $connector );
		}

		return $statuses;
	}

	/** @return array<string, scalar> */
	public function get_debug_meta(): array {
		$statuses = $this->get_provider_statuses();

		return array(
			'provider'             => 'wordpress-core-ai-client',
			'registered_providers' => implode( ',', array_keys( array_filter( $statuses, static fn( array $s ): bool => $s['provider_registered'] ) ) ),
			'configured_providers' => implode( ',', array_keys( array_filter( $statuses, static fn( array $s ): bool => $s['provider_configured'] ) ) ),
		);
	}

	private function unavailable_error(): WP_Error {
		return new WP_Error(
			'pwai_ai_unavailable',
			__( 'WordPress AI features are not available. Configure an AI provider in Settings > Connectors.', 'presswow-ai' ),
			array( 'status' => 503 )
		);
	}

	private function apply_model_selection( mixed $builder, string $provider, string $model ): mixed {
		if ( '' === $provider || ! class_exists( AiClient::class ) ) {
			return $builder;
		}

		try {
			if ( '' !== $model ) {
				return $builder->using_model( AiClient::defaultRegistry()->getProviderModel( $provider, $model ) );
			}

			return $builder->using_provider( $provider );
		} catch ( Throwable ) {
			return $builder;
		}
	}

	/** @return array<string, array<string, mixed>> */
	private function get_ai_connectors(): array {
		$connectors = array();
		foreach ( wp_get_connectors() as $connector_id => $data ) {
			if ( is_array( $data ) && 'ai_provider' === ( $data['type'] ?? '' ) && $this->is_connector_active( $data ) ) {
				$connectors[ $connector_id ] = $data;
			}
		}

		return $connectors;
	}

	/** @param array<string, mixed> $connector Connector metadata. */
	private function is_connector_active( array $connector ): bool {
		$plugin = $connector['plugin'] ?? null;
		if ( ! is_array( $plugin ) ) {
			return true;
		}
		if ( isset( $plugin['is_active'] ) && is_callable( $plugin['is_active'] ) ) {
			return (bool) ( $plugin['is_active'] )();
		}

		foreach ( array( 'file', 'plugin_file', 'pluginFile' ) as $key ) {
			if ( ! empty( $plugin[ $key ] ) && is_string( $plugin[ $key ] ) ) {
				if ( ! function_exists( 'is_plugin_active' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}

				return is_plugin_active( $plugin[ $key ] ) || ( is_multisite() && is_plugin_active_for_network( $plugin[ $key ] ) );
			}
		}

		return true;
	}

	/** @param array<string, mixed> $connector Connector metadata. */
	private function get_provider_display_name( string $provider_id, array $connector ): string {
		if ( ! empty( $connector['name'] ) && is_string( $connector['name'] ) ) {
			return $connector['name'];
		}

		if ( class_exists( AiClient::class ) ) {
			try {
				$name = AiClient::defaultRegistry()->getProviderClassName( $provider_id )::metadata()->getName();
				if ( '' !== $name ) {
					return $name;
				}
			} catch ( Throwable $exception ) {
				unset( $exception );
			}
		}

		return ucwords( str_replace( array( '-', '_' ), ' ', $provider_id ) );
	}

	/**
	 * @param array<string, mixed>|null $connector Connector metadata.
	 * @return array{id: string, name: string, setting_name: string, key_source: string, provider_registered: bool, provider_configured: bool}
	 */
	private function inspect_provider( string $provider_id, ?array $connector ): array {
		$auth         = is_array( $connector ) && is_array( $connector['authentication'] ?? null ) ? $connector['authentication'] : array();
		$setting_name = is_string( $auth['setting_name'] ?? null ) ? $auth['setting_name'] : 'connectors_ai_' . str_replace( '-', '_', $provider_id ) . '_api_key';
		$key_source   = $this->resolve_key_source( $auth, $setting_name );
		$registered   = false;
		if ( class_exists( AiClient::class ) ) {
			try {
				$registered = AiClient::defaultRegistry()->hasProvider( $provider_id );
			} catch ( Throwable ) {
				$registered = false;
			}
		}
		$auth_method = is_string( $auth['method'] ?? null ) ? $auth['method'] : 'api_key';

		return array(
			'id'                  => $provider_id,
			'name'                => is_array( $connector ) ? (string) ( $connector['name'] ?? ucfirst( $provider_id ) ) : ucfirst( $provider_id ),
			'setting_name'        => $setting_name,
			'key_source'          => $key_source,
			'provider_registered' => $registered,
			'provider_configured' => $registered && ( 'none' === $auth_method || 'none' !== $key_source ),
		);
	}

	/** @param array<string, mixed> $auth Connector authentication config. */
	private function resolve_key_source( array $auth, string $setting_name ): string {
		$env_name = is_string( $auth['env_var_name'] ?? null ) ? $auth['env_var_name'] : '';
		if ( '' !== $env_name && '' !== (string) getenv( $env_name ) ) {
			return 'env';
		}

		$const_name = is_string( $auth['constant_name'] ?? null ) ? $auth['constant_name'] : '';
		if ( '' !== $const_name && defined( $const_name ) && is_string( constant( $const_name ) ) && '' !== constant( $const_name ) ) {
			return 'constant';
		}

		$option = '' !== $setting_name ? get_option( $setting_name, '' ) : '';

		return is_string( $option ) && '' !== $option ? 'database' : 'none';
	}
}
