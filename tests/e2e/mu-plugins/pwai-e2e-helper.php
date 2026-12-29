<?php
/**
 * Test-only helpers for PressWOW AI E2E coverage.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services {
	if ( ! function_exists( __NAMESPACE__ . '\\wp_supports_ai' ) ) {
		function wp_supports_ai(): bool {
			return true;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\\wp_ai_client_prompt' ) ) {
		function wp_ai_client_prompt( string $user_content ): \Pwai_E2E_AI_Prompt_Builder {
			return new \Pwai_E2E_AI_Prompt_Builder( $user_content );
		}
	}
}

namespace PressWOW\AI\E2E {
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

	final class Provider implements ProviderInterface {
		public static function metadata(): ProviderMetadata {
			return new ProviderMetadata( 'pwai-e2e', 'PressWOW E2E Provider', ProviderTypeEnum::server(), null, null, 'Deterministic E2E provider.' );
		}

		public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
			return new Model( self::modelMetadataDirectory()->getModelMetadata( $modelId ), self::metadata(), $modelConfig );
		}

		public static function availability(): ProviderAvailabilityInterface {
			return new class() implements ProviderAvailabilityInterface {
				public function isConfigured(): bool {
					return true;
				}
			};
		}

		public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
			return new Model_Directory();
		}
	}

	final class Model_Directory implements ModelMetadataDirectoryInterface {
		/** @return list<ModelMetadata> */
		public function listModelMetadata(): array {
			return array(
				$this->create_model( 'e2e-fast', 'E2E Fast Model', true ),
				$this->create_model( 'e2e-careful', 'E2E Careful Model', true ),
				// Mirrors Claude Opus 4.7/4.8 + Fable 5: does not advertise temperature.
				$this->create_model( 'e2e-no-sampling', 'E2E No-Sampling Model', false ),
			);
		}

		public function hasModelMetadata( string $modelId ): bool {
			return in_array( $modelId, array( 'e2e-fast', 'e2e-careful', 'e2e-no-sampling' ), true );
		}

		public function getModelMetadata( string $modelId ): ModelMetadata {
			foreach ( $this->listModelMetadata() as $metadata ) {
				if ( $metadata->getId() === $modelId ) {
					return $metadata;
				}
			}

			throw new InvalidArgumentException( 'Unknown E2E model: ' . $modelId );
		}

		private function create_model( string $id, string $name, bool $supports_temperature ): ModelMetadata {
			$options = array(
				new SupportedOption( OptionEnum::systemInstruction() ),
				new SupportedOption( OptionEnum::maxTokens() ),
				new SupportedOption( OptionEnum::outputMimeType() ),
			);
			if ( $supports_temperature ) {
				$options[] = new SupportedOption( OptionEnum::temperature() );
			}

			return new ModelMetadata( $id, $name, array( CapabilityEnum::textGeneration() ), $options );
		}
	}

	final class Model implements ModelInterface {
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
}

namespace {
	use PressWOW\AI\E2E\Provider;
	use PressWOW\AI\Options\Settings_Repository;
	use PressWOW\AI\Plugin;
	use PressWOW\AI\Services\Multilingual_Bridge;
	use WordPress\AiClient\AiClient;

	final class Pwai_E2E_AI_Prompt_Builder {
		private string $system_prompt    = '';
		private int $max_tokens          = 4096;
		private ?float $temperature      = null;
		private bool $temperature_called = false;
		private bool $top_p_called       = false;
		private bool $top_k_called       = false;
		private string $provider         = '';
		private string $model            = '';

		/** @var array<int, array{data: string, mime_type: string}> */
		private array $files = array();

		public function __construct( private readonly string $user_content ) {}

		public function using_system_instruction( string $system_prompt ): self {
			$this->system_prompt = $system_prompt;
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
			unset( $top_p );
			$this->top_p_called = true;
			return $this;
		}

		public function using_top_k( int $top_k ): self {
			unset( $top_k );
			$this->top_k_called = true;
			return $this;
		}

		public function using_provider( string $provider ): self {
			$this->provider = $provider;
			return $this;
		}

		public function using_model( object $model ): self {
			if ( method_exists( $model, 'providerMetadata' ) && method_exists( $model->providerMetadata(), 'getId' ) ) {
				$this->provider = (string) $model->providerMetadata()->getId();
			}
			if ( method_exists( $model, 'metadata' ) && method_exists( $model->metadata(), 'getId' ) ) {
				$this->model = (string) $model->metadata()->getId();
			}
			return $this;
		}

		public function as_json_response(): self {
			return $this;
		}

		public function using_request_options( mixed $options ): self {
			unset( $options );
			return $this;
		}

		public function with_file( string $data, string $mime_type ): self {
			$this->files[] = array( 'data' => $data, 'mime_type' => $mime_type );
			return $this;
		}

		public function is_supported_for_text_generation(): bool {
			return true;
		}

		public function generate_text(): string|\WP_Error {
			$calls   = get_option( 'pwai_e2e_ai_calls', array() );
			$calls   = is_array( $calls ) ? $calls : array();
			$calls[] = array(
				'system'             => $this->system_prompt,
				'user'               => $this->user_content,
				'max_tokens'         => $this->max_tokens,
				'temperature'        => $this->temperature,
				'temperature_called' => $this->temperature_called,
				'provider'           => $this->provider,
				'model'              => $this->model,
				'files'              => $this->files,
			);
			update_option( 'pwai_e2e_ai_calls', $calls, false );

			if ( 'pwai-e2e' === $this->provider && 'e2e-no-sampling' === $this->model && ( $this->temperature_called || $this->top_p_called || $this->top_k_called ) ) {
				return new \WP_Error( 'pwai_e2e_unsupported_parameter', 'sampling parameter is deprecated for this model', array( 'status' => 400 ) );
			}

			$responses = get_option( 'pwai_e2e_ai_responses', array() );
			if ( is_array( $responses ) && array() !== $responses ) {
				$response = array_shift( $responses );
				update_option( 'pwai_e2e_ai_responses', $responses, false );

				return is_scalar( $response ) ? (string) $response : (string) wp_json_encode( $response );
			}

			return (string) wp_json_encode( array( 'value' => 'Generated E2E value' ) );
		}
	}

	add_action(
		'init',
		static function (): void {
			if ( class_exists( AiClient::class ) && ! AiClient::defaultRegistry()->hasProvider( 'pwai-e2e' ) ) {
				AiClient::defaultRegistry()->registerProvider( Provider::class );
			}
		},
		1
	);

	add_action(
		'rest_api_init',
		static function (): void {
			$admin = static fn(): bool => current_user_can( 'manage_options' );

			register_rest_route(
				'pwai-test/v1',
				'/reset',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => static function (): WP_REST_Response {
						global $wpdb;

						foreach ( array( 'pwai_settings', 'pwai_url_content', 'pwai_e2e_ai_responses', 'pwai_e2e_ai_calls' ) as $option ) {
							delete_option( $option );
						}
						foreach ( array( 'en', 'de', 'xx' ) as $lang ) {
							foreach ( Settings_Repository::MULTILINGUAL_FIELDS as $field ) {
								delete_option( "options_{$field}_{$lang}" );
							}
							delete_option( "pwai_url_content_{$lang}" );
						}

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- E2E test-only full reset.
						$post_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'post', 'page', 'attachment' )" );
						foreach ( (array) $post_ids as $post_id ) {
							wp_delete_post( (int) $post_id, true );
						}

						wp_cache_flush();

						return new WP_REST_Response( array( 'reset' => true ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/ai-responses',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$responses = $request->get_param( 'responses' );
						update_option( 'pwai_e2e_ai_responses', is_array( $responses ) ? array_values( $responses ) : array(), false );
						delete_option( 'pwai_e2e_ai_calls' );

						return new WP_REST_Response( array( 'success' => true ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/ai-calls',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $admin,
					'callback'            => static fn(): WP_REST_Response => new WP_REST_Response(
						array( 'calls' => get_option( 'pwai_e2e_ai_calls', array() ) )
					),
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/settings',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$settings = $request->get_param( 'settings' );
						if ( is_object( $settings ) ) {
							$settings = (array) $settings;
						}
						update_option( 'pwai_settings', is_array( $settings ) ? $settings : array(), false );

						return new WP_REST_Response( array( 'success' => true ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/options',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$options = array();
						foreach ( (array) $request->get_param( 'keys' ) as $key ) {
							$key = sanitize_key( (string) $key );
							if ( '' !== $key ) {
								$options[ $key ] = get_option( $key, null );
							}
						}

						return new WP_REST_Response( array( 'options' => $options ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/plugins/activate',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'activate_plugins' ),
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
						$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
						if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
							return new WP_Error( 'pwai_e2e_plugin_missing', 'Plugin file does not exist.', array( 'status' => 404 ) );
						}
						if ( ! is_plugin_active( $plugin ) ) {
							$result = activate_plugin( $plugin );
							if ( is_wp_error( $result ) ) {
								return $result;
							}
						}

						return new WP_REST_Response( array( 'plugin' => $plugin, 'status' => 'active' ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/multilingual/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$bridge  = Plugin::instance()->get_service( 'multilingual' );
						$bridge  = $bridge instanceof Multilingual_Bridge ? $bridge : new Multilingual_Bridge( new Settings_Repository() );
						$post_id = absint( $request->get_param( 'post_id' ) );

						return new WP_REST_Response(
							array(
								'provider'          => $bridge->get_provider(),
								'languages'         => $bridge->get_languages(),
								'current_language'  => $bridge->get_current_language(),
								'default_language'  => $bridge->get_default_language(),
								'post_language'     => $bridge->get_post_language( $post_id ),
								'post_translations' => $post_id > 0 && function_exists( 'pwmlang_get_post_translations' ) ? pwmlang_get_post_translations( $post_id ) : array(),
								'post_type_mode'    => function_exists( 'pwmlang_get_post_type_mode' ) ? pwmlang_get_post_type_mode( 'post' ) : '',
								'pwmlang_active'    => function_exists( 'pwmlang_get_languages' ),
							)
						);
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/multilingual/language-home',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
						$language = sanitize_key( (string) $request->get_param( 'language' ) );
						$url      = function_exists( 'pwmlang_get_language_home_url' ) ? pwmlang_get_language_home_url( $language ) : '';

						return '' !== $url
							? new WP_REST_Response( array( 'url' => $url ) )
							: new WP_Error( 'pwai_e2e_language_home_unavailable', 'Language home URL is unavailable.', array( 'status' => 500 ) );
					},
				)
			);

			register_rest_route(
				'pwai-test/v1',
				'/multilingual/post-language',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => $admin,
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
						if ( ! function_exists( 'pwmlang_set_post_language' ) ) {
							return new WP_Error( 'pwai_e2e_provider_unavailable', 'PressWOW Multi-Language is not active.', array( 'status' => 500 ) );
						}
						$language = sanitize_key( (string) $request->get_param( 'language' ) );
						$result   = pwmlang_set_post_language( absint( $request->get_param( 'post_id' ) ), $language );

						return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'language' => $language ) );
					},
				)
			);
		}
	);

	add_action(
		'template_redirect',
		static function (): void {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only E2E probe guarded by capability.
			if ( ! isset( $_GET['pwai_e2e_current_context'] ) ) {
				return;
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => 'Forbidden.' ), 403 );
			}

			$bridge = Plugin::instance()->get_service( 'multilingual' );
			$bridge = $bridge instanceof Multilingual_Bridge ? $bridge : new Multilingual_Bridge( new Settings_Repository() );
			$result = pwai_generate(
				array(
					'template_path' => '/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
					'prompt'        => 'Generate from the provider request context.',
				)
			);
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( $result->get_error_data(), 500 );
			}

			$calls = get_option( 'pwai_e2e_ai_calls', array() );
			$call  = is_array( $calls ) && array() !== $calls ? end( $calls ) : array();
			wp_send_json(
				array(
					'provider'         => $bridge->get_provider(),
					'current_language' => $bridge->get_current_language(),
					'value'            => $result,
					'system'           => is_array( $call ) ? (string) ( $call['system'] ?? '' ) : '',
				),
				200
			);
		},
		20
	);

	add_filter(
		'pre_http_request',
		static fn( mixed $preempt, array $args, string $url ): mixed => 'https://example.org/presswow-ai-real-fetch' === $url
			? array(
				'headers'  => array(),
				'body'     => '<html><head><title>Hidden</title></head><body><nav>Menu</nav><main><h1>PressWOW E2E Article</h1><p>Real REST fetch content.</p></main><script>bad()</script></body></html>',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'filename' => null,
			)
			: $preempt,
		10,
		3
	);
}
