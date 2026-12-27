<?php
/**
 * Test doubles for pure-unit coverage of Core AI Client calls.
 *
 * Mirrors the namespaced override strategy used by the integration suite's
 * `tests/support/ai-client-stub.php`, but without any WordPress test harness:
 * it stubs the handful of WordPress functions `Core_AI_Service` touches on the
 * success path and records every parameter applied to the prompt builder so
 * unit tests can assert which parameters were (and were not) sent to providers.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace {
	// Defined in the global namespace so both `function_exists( 'wp_supports_ai' )`
	// (which only inspects the global table) and the unqualified calls inside
	// PressWOW\AI\Services resolve to these doubles.
	if ( ! function_exists( 'wp_supports_ai' ) ) {
		function wp_supports_ai(): bool {
			return true;
		}
	}

	if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
		function wp_ai_client_prompt( string $user_content ): \Pwai_Unit_AI_Prompt_Builder {
			return \Pwai_Unit_AI_Prompt_Builder::create( $user_content );
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( mixed $key ): string {
			return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( mixed $str ): string {
			return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', (string) $str ) );
		}
	}

	if ( ! function_exists( '__' ) ) {
		function __( string $text, string $domain = 'default' ): string {
			unset( $domain );

			return $text;
		}
	}

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $name, mixed $default_value = false ): mixed {
			return array_key_exists( $name, $GLOBALS['pwai_test_options'] ?? array() ) ? $GLOBALS['pwai_test_options'][ $name ] : $default_value;
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
			foreach ( $GLOBALS['pwai_unit_filters'][ $hook_name ] ?? array() as $callback ) {
				$value = $callback( $value, ...$args );
			}

			return $value;
		}
	}

	if ( ! function_exists( 'wp_is_connector_registered' ) ) {
		function wp_is_connector_registered( string $id ): bool {
			return isset( $GLOBALS['pwai_unit_connectors'][ $id ] );
		}
	}

	if ( ! function_exists( 'wp_get_connector' ) ) {
		function wp_get_connector( string $id ): ?array {
			$GLOBALS['pwai_unit_get_connector_calls'][] = $id;

			if ( ! isset( $GLOBALS['pwai_unit_connectors'][ $id ] ) ) {
				$GLOBALS['pwai_unit_unregistered_connector_lookups'][] = $id;

				return null;
			}

			return $GLOBALS['pwai_unit_connectors'][ $id ];
		}
	}

	if ( ! function_exists( 'wp_get_connectors' ) ) {
		function wp_get_connectors(): array {
			return $GLOBALS['pwai_unit_connectors'] ?? array();
		}
	}

	/**
	 * Recording test double for the Core AI Client prompt builder.
	 */
	final class Pwai_Unit_AI_Prompt_Builder {

		/**
		 * Last builder instance created, for inspection after a call.
		 */
		public static ?self $last = null;

		/**
		 * Queued provider responses.
		 *
		 * @var array<int, string>
		 */
		public static array $responses = array();

		public int $max_tokens          = 0;
		public ?float $temperature      = null;
		public ?float $top_p            = null;
		public ?int $top_k              = null;
		public bool $temperature_called = false;
		public bool $top_p_called       = false;
		public bool $top_k_called       = false;
		public string $system               = '';
		public mixed $request_options       = null;
		public bool $request_options_called = false;
		public string $provider             = '';
		public mixed $model                 = null;

		/**
		 * @var array<int, array{data: string, mime_type: string}>
		 */
		public array $files = array();

		private function __construct(
			public readonly string $user_content,
		) {}

		public static function create( string $user_content ): self {
			self::$last = new self( $user_content );

			return self::$last;
		}

		public static function reset(): void {
			self::$last                                      = null;
			self::$responses                                 = array();
			$GLOBALS['pwai_test_options']                    = array();
			$GLOBALS['pwai_unit_connectors']                 = array();
			$GLOBALS['pwai_unit_registered_providers']       = array();
			$GLOBALS['pwai_unit_get_connector_calls']        = array();
			$GLOBALS['pwai_unit_unregistered_connector_lookups'] = array();
			$GLOBALS['pwai_unit_is_provider_configured_calls'] = array();
			$GLOBALS['pwai_unit_filters']                    = array();
		}

		public function using_system_instruction( string $system_prompt ): self {
			$this->system = $system_prompt;

			return $this;
		}

		public function using_max_tokens( int $max_tokens ): self {
			$this->max_tokens = $max_tokens;

			return $this;
		}

		public function using_temperature( float $temperature ): self {
			$this->temperature        = $temperature;
			$this->temperature_called = true;

			return $this;
		}

		public function using_top_p( float $top_p ): self {
			$this->top_p        = $top_p;
			$this->top_p_called = true;

			return $this;
		}

		public function using_top_k( int $top_k ): self {
			$this->top_k        = $top_k;
			$this->top_k_called = true;

			return $this;
		}

		public function as_json_response(): self {
			return $this;
		}

		public function using_request_options( mixed $options ): self {
			$this->request_options        = $options;
			$this->request_options_called = true;

			return $this;
		}

		public function using_provider( string $provider ): self {
			$this->provider = $provider;

			return $this;
		}

		public function using_model( mixed $model ): self {
			$this->model = $model;

			return $this;
		}

		public function with_file( string $data, string $mime_type ): self {
			$this->files[] = array(
				'data'      => $data,
				'mime_type' => $mime_type,
			);

			return $this;
		}

		public function is_supported_for_text_generation(): bool {
			return true;
		}

		public function generate_text(): string {
			if ( array() !== self::$responses ) {
				return (string) array_shift( self::$responses );
			}

			return '{"value":"unit"}';
		}
	}
}

namespace WordPress\AiClient\Providers\Http\DTO {
	if ( ! class_exists( RequestOptions::class ) ) {
		final class RequestOptions {
			public const KEY_TIMEOUT = 'timeout';

			private ?float $timeout = null;

			/**
			 * @param array<string, mixed> $options Request option values.
			 */
			public static function fromArray( array $options ): self {
				$instance = new self();

				if ( isset( $options[ self::KEY_TIMEOUT ] ) && is_numeric( $options[ self::KEY_TIMEOUT ] ) ) {
					$instance->timeout = (float) $options[ self::KEY_TIMEOUT ];
				}

				return $instance;
			}

			public function getTimeout(): ?float {
				return $this->timeout;
			}
		}
	}
}

namespace WordPress\AiClient {
	if ( ! class_exists( AiClient::class ) ) {
		final class AiClient {
			private static ?object $registry = null;

			public static function defaultRegistry(): object {
				return self::$registry ??= new class() {
					public function hasProvider( string $provider_id ): bool {
						return in_array( $provider_id, $GLOBALS['pwai_unit_registered_providers'] ?? array(), true );
					}

					public function isProviderConfigured( string $provider_id ): bool {
						$GLOBALS['pwai_unit_is_provider_configured_calls'][] = $provider_id;

						throw new \RuntimeException( 'isProviderConfigured() must not be called because it triggers outbound ListModels HTTP requests.' );
					}

					public function getProviderModel( string $provider_id, string $model_id ): object {
						return (object) array(
							'provider' => $provider_id,
							'model'    => $model_id,
						);
					}
				};
			}
		}
	}
}
