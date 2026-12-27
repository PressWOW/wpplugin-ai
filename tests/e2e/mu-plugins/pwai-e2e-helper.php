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
			return new ProviderMetadata(
				'pwai-e2e',
				'PressWOW E2E Provider',
				ProviderTypeEnum::server(),
				null,
				null,
				'Deterministic provider for PressWOW AI browser tests.'
			);
		}

		public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
			return new Model( self::modelMetadataDirectory()->getModelMetadata( $modelId ), self::metadata(), $modelConfig );
		}

		public static function availability(): ProviderAvailabilityInterface {
			return new Availability();
		}

		public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
			return new Model_Directory();
		}
	}

	final class Availability implements ProviderAvailabilityInterface {
		public function isConfigured(): bool {
			return true;
		}
	}

	final class Model_Directory implements ModelMetadataDirectoryInterface {
		/**
		 * @return list<ModelMetadata>
		 */
		public function listModelMetadata(): array {
			return array(
				$this->create_model( 'e2e-fast', 'E2E Fast Model' ),
				$this->create_model( 'e2e-careful', 'E2E Careful Model' ),
				// Mirrors Claude Opus 4.7/4.8 + Fable 5: does not advertise the temperature option.
				$this->create_model( 'e2e-no-sampling', 'E2E No-Sampling Model', false ),
			);
		}

		public function hasModelMetadata( string $modelId ): bool {
			foreach ( $this->listModelMetadata() as $metadata ) {
				if ( $metadata->getId() === $modelId ) {
					return true;
				}
			}

			return false;
		}

		public function getModelMetadata( string $modelId ): ModelMetadata {
			foreach ( $this->listModelMetadata() as $metadata ) {
				if ( $metadata->getId() === $modelId ) {
					return $metadata;
				}
			}

			throw new InvalidArgumentException( 'Unknown E2E model: ' . $modelId );
		}

		private function create_model( string $id, string $name, bool $supports_temperature = true ): ModelMetadata {
			$options = array(
				new SupportedOption( OptionEnum::systemInstruction() ),
				new SupportedOption( OptionEnum::maxTokens() ),
				new SupportedOption( OptionEnum::outputMimeType() ),
			);

			if ( $supports_temperature ) {
				$options[] = new SupportedOption( OptionEnum::temperature() );
			}

			return new ModelMetadata(
				$id,
				$name,
				array( CapabilityEnum::textGeneration() ),
				$options
			);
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
	use WordPress\AiClient\AiClient;

	final class Pwai_E2E_AI_Prompt_Builder {
		private string $system_prompt    = '';
		private int $max_tokens          = 4096;
		private ?float $temperature      = null;
		private ?float $top_p            = null;
		private ?int $top_k              = null;
		private bool $temperature_called = false;
		private bool $top_p_called       = false;
		private bool $top_k_called       = false;
		private string $provider         = '';
		private string $model            = '';

		/**
		 * @var array<int, array{data: string, mime_type: string}>
		 */
		private array $files = array();

		public function __construct(
			private readonly string $user_content,
		) {}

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
			$this->top_p        = $top_p;
			$this->top_p_called = true;

			return $this;
		}

		public function using_top_k( int $top_k ): self {
			$this->top_k        = $top_k;
			$this->top_k_called = true;

			return $this;
		}

		public function using_provider( string $provider ): self {
			$this->provider = $provider;

			return $this;
		}

		public function using_model( object $model ): self {
			if ( method_exists( $model, 'providerMetadata' ) ) {
				$provider = $model->providerMetadata();
				if ( is_object( $provider ) && method_exists( $provider, 'getId' ) ) {
					$this->provider = (string) $provider->getId();
				}
			}

			if ( method_exists( $model, 'metadata' ) ) {
				$metadata = $model->metadata();
				if ( is_object( $metadata ) && method_exists( $metadata, 'getId' ) ) {
					$this->model = (string) $metadata->getId();
				}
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
			$this->files[] = array(
				'data'      => $data,
				'mime_type' => $mime_type,
			);

			return $this;
		}

		public function is_supported_for_text_generation(): bool {
			return true;
		}

		/**
		 * Returns the name of a sampling parameter the selected model does not
		 * support, or null when every applied sampling parameter is allowed.
		 */
		private function unsupported_sampling_parameter(): ?string {
			if ( 'pwai-e2e' !== $this->provider || '' === $this->model ) {
				return null;
			}

			if ( ! $this->temperature_called && ! $this->top_p_called && ! $this->top_k_called ) {
				return null;
			}

			try {
				$metadata = \PressWOW\AI\E2E\Provider::modelMetadataDirectory()->getModelMetadata( $this->model );
			} catch ( \Throwable ) {
				return null;
			}

			$supports_temperature = false;
			foreach ( $metadata->getSupportedOptions() as $option ) {
				if ( $option->getName()->isTemperature() ) {
					$supports_temperature = true;
				}
			}

			if ( $this->temperature_called && ! $supports_temperature ) {
				return 'temperature';
			}

			// The E2E provider never advertises top_p/top_k, so any use is unsupported.
			if ( $this->top_p_called ) {
				return 'top_p';
			}

			if ( $this->top_k_called ) {
				return 'top_k';
			}

			return null;
		}

		public function generate_text(): string|\WP_Error {
			$calls = get_option( 'pwai_e2e_ai_calls', array() );
			$calls = is_array( $calls ) ? $calls : array();
			$calls[] = array(
				'system'             => $this->system_prompt,
				'user'               => $this->user_content,
				'max_tokens'         => $this->max_tokens,
				'temperature'        => $this->temperature,
				'top_p'              => $this->top_p,
				'top_k'              => $this->top_k,
				'temperature_called' => $this->temperature_called,
				'provider'           => $this->provider,
				'model'              => $this->model,
				'files'              => $this->files,
			);
			update_option( 'pwai_e2e_ai_calls', $calls, false );

			// Faithfully reproduce the provider contract: a model that does not
			// advertise a sampling option rejects it with HTTP 400, exactly like
			// Claude Opus 4.7/4.8 and Fable 5 do for `temperature`.
			$unsupported = $this->unsupported_sampling_parameter();
			if ( null !== $unsupported ) {
				return new \WP_Error(
					'pwai_e2e_unsupported_parameter',
					sprintf( '%s is deprecated for this model', $unsupported ),
					array( 'status' => 400 )
				);
			}

			$responses = get_option( 'pwai_e2e_ai_responses', array() );
			$responses = is_array( $responses ) ? $responses : array();

			if ( array() !== $responses ) {
				$response = array_shift( $responses );
				update_option( 'pwai_e2e_ai_responses', $responses, false );

				return is_scalar( $response ) ? (string) $response : wp_json_encode( $response );
			}

			return wp_json_encode(
				array(
					'value' => 'Generated E2E value',
				)
			);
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
			register_rest_route(
				'pwai-e2e/v1',
				'/reset',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static function (): WP_REST_Response {
						foreach ( array( 'pwai_settings', 'pwai_url_content', 'pwai_e2e_ai_responses', 'pwai_e2e_ai_calls', 'pwai_e2e_pwmlang_provider' ) as $option ) {
							delete_option( $option );
						}

						foreach ( array( 'en', 'de' ) as $lang ) {
							foreach ( array( 'audience', 'identity', 'brand_voice', 'key_terms', 'offerings', 'anti_voice', 'example_urls' ) as $field ) {
								delete_option( "options_{$field}_{$lang}" );
							}
							delete_option( "pwai_url_content_{$lang}" );
						}

						$post_ids = get_posts(
							array(
								'post_type'        => 'post',
								'post_status'      => 'any',
								'fields'           => 'ids',
								'numberposts'      => -1,
								'suppress_filters' => true,
							)
						);
						foreach ( $post_ids as $post_id ) {
							wp_delete_post( (int) $post_id, true );
						}

						return new WP_REST_Response( array( 'success' => true ) );
					},
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/ai-responses',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$responses = $request->get_param( 'responses' );
						update_option( 'pwai_e2e_ai_responses', is_array( $responses ) ? array_values( $responses ) : array(), false );
						delete_option( 'pwai_e2e_ai_calls' );

						return new WP_REST_Response( array( 'success' => true ) );
					},
					'args'                => array(
						'responses' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/ai-calls',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static fn(): WP_REST_Response => new WP_REST_Response(
						array(
							'calls' => get_option( 'pwai_e2e_ai_calls', array() ),
						)
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/settings',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$settings = $request->get_param( 'settings' );
						if ( is_object( $settings ) ) {
							$settings = (array) $settings;
						}
						update_option( 'pwai_settings', is_array( $settings ) ? $settings : array(), false );

						return new WP_REST_Response( array( 'success' => true ) );
					},
					'args'                => array(
						'settings' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/options',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response {
						$keys    = $request->get_param( 'keys' );
						$keys    = is_array( $keys ) ? $keys : array();
						$options = array();

						foreach ( $keys as $key ) {
							$key = sanitize_key( (string) $key );

							if ( '' === $key ) {
								continue;
							}

							$options[ $key ] = get_option( $key, null );
						}

						return new WP_REST_Response( array( 'options' => $options ) );
					},
					'args'                => array(
						'keys' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/plugins/(?P<action>activate|deactivate|status)',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'activate_plugins' ),
					'callback'            => 'pwai_e2e_plugin_action',
					'args'                => array(
						'action' => array(
							'type'     => 'string',
							'required' => true,
						),
						'plugin' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/polylang/languages',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => 'pwai_e2e_create_polylang_languages',
					'args'                => array(
						'languages' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/multilingual/status',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => 'pwai_e2e_multilingual_status',
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/multilingual/language-home',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => static function ( WP_REST_Request $request ): WP_REST_Response|WP_Error {
						$language = sanitize_key( (string) $request->get_param( 'language' ) );
						if ( function_exists( 'pwmlang_get_language_home_url' ) ) {
							$url = pwmlang_get_language_home_url( $language );
						} elseif ( function_exists( 'pll_home_url' ) ) {
							$url = pll_home_url( $language );
						} else {
							$url = '';
						}

						return '' !== $url
							? new WP_REST_Response( array( 'url' => $url ) )
							: new WP_Error( 'pwai_e2e_language_home_unavailable', 'The provider language home URL is unavailable.', array( 'status' => 500 ) );
					},
					'args'                => array(
						'language' => array( 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
					),
				)
			);

			register_rest_route(
				'pwai-e2e/v1',
				'/multilingual/post-language',
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'permission_callback' => static fn(): bool => current_user_can( 'manage_options' ),
					'callback'            => 'pwai_e2e_set_post_language',
					'args'                => array(
						'post_id'  => array( 'required' => true, 'type' => 'integer' ),
						'language' => array( 'required' => true, 'type' => 'string' ),
					),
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

			$bridge = \PressWOW\AI\Plugin::instance()->get_service( 'multilingual' );
			if ( ! $bridge instanceof \PressWOW\AI\Services\Multilingual_Bridge ) {
				$bridge = new \PressWOW\AI\Services\Multilingual_Bridge( new \PressWOW\AI\Options\Settings_Repository() );
			}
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
		static function ( mixed $preempt, array $args, string $url ): mixed {
			if ( 'https://example.org/presswow-ai-real-fetch' !== $url ) {
				return $preempt;
			}

			return array(
				'headers'  => array(),
				'body'     => '<html><head><title>Hidden</title></head><body><nav>Menu</nav><main><h1>PressWOW E2E Article</h1><p>Real REST fetch content.</p></main><script>bad()</script></body></html>',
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

	function pwai_e2e_plugin_action( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$plugin = sanitize_text_field( (string) $request->get_param( 'plugin' ) );
		$action = sanitize_key( (string) $request->get_param( 'action' ) );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		if ( ! file_exists( WP_PLUGIN_DIR . '/' . $plugin ) ) {
			return new WP_Error(
				'pwai_e2e_plugin_missing',
				'Plugin file does not exist.',
				array( 'status' => 404 )
			);
		}

		if ( 'activate' === $action && ! is_plugin_active( $plugin ) ) {
			$result = activate_plugin( $plugin );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( 'deactivate' === $action && is_plugin_active( $plugin ) ) {
			deactivate_plugins( $plugin );
		}

		return new WP_REST_Response(
			array(
				'plugin' => $plugin,
				'status' => is_plugin_active( $plugin ) ? 'active' : 'inactive',
			)
		);
	}

	function pwai_e2e_create_polylang_languages( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! function_exists( 'PLL' ) || ! isset( PLL()->model ) ) {
			return new WP_Error(
				'pwai_e2e_polylang_unavailable',
				'Polylang language model is unavailable.',
				array( 'status' => 500 )
			);
		}

		$languages = $request->get_param( 'languages' );
		$languages = is_array( $languages ) ? $languages : array();
		$created   = array();

		foreach ( $languages as $language ) {
			$language = is_array( $language ) ? $language : array();
			$slug     = sanitize_key( (string) ( $language['slug'] ?? '' ) );

			if ( '' === $slug ) {
				continue;
			}

			if ( PLL()->model->get_language( $slug ) ) {
				$created[] = $slug;
				continue;
			}

			$result = PLL()->model->add_language(
				array(
					'locale'         => sanitize_text_field( (string) ( $language['locale'] ?? '' ) ),
					'name'           => sanitize_text_field( (string) ( $language['name'] ?? $slug ) ),
					'slug'           => $slug,
					'flag_code'      => sanitize_key( (string) ( $language['flag_code'] ?? $slug ) ),
					'no_default_cat' => true,
				)
			);

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$created[] = $slug;
		}

		if ( in_array( 'en', $created, true ) ) {
			PLL()->model->update_default_lang( 'en' );
		}

		return new WP_REST_Response( array( 'languages' => $created ) );
	}

	function pwai_e2e_multilingual_status( WP_REST_Request $request ): WP_REST_Response {
		$bridge = \PressWOW\AI\Plugin::instance()->get_service( 'multilingual' );
		if ( ! $bridge instanceof \PressWOW\AI\Services\Multilingual_Bridge ) {
			$bridge = new \PressWOW\AI\Services\Multilingual_Bridge( new \PressWOW\AI\Options\Settings_Repository() );
		}
		$post_id = absint( $request->get_param( 'post_id' ) );
		$provider = $bridge->get_provider();

		$translations = array();
		if ( $post_id > 0 ) {
			if ( 'presswow-multilanguage' === $provider && function_exists( 'pwmlang_get_post_translations' ) ) {
				$translations = pwmlang_get_post_translations( $post_id );
			} elseif ( 'polylang' === $provider && function_exists( 'pll_get_post_translations' ) ) {
				$translations = pll_get_post_translations( $post_id );
			}
		}

		return new WP_REST_Response(
			array(
				'provider'         => $provider,
				'configured'       => defined( 'PWAI_E2E_MULTILINGUAL_PROVIDER' ) ? PWAI_E2E_MULTILINGUAL_PROVIDER : '',
				'languages'        => $bridge->get_languages(),
				'current_language' => $bridge->get_current_language(),
				'default_language' => $bridge->get_default_language(),
				'post_language'    => $bridge->get_post_language( $post_id ),
				'post_translations'=> $translations,
				'post_type_mode'   => function_exists( 'pwmlang_get_post_type_mode' ) ? pwmlang_get_post_type_mode( 'post' ) : '',
				'functions'        => array(
					'polylang'               => function_exists( 'pll_languages_list' ),
					'presswow_multilanguage' => function_exists( 'pwmlang_get_languages' ),
				),
			)
		);
	}

	function pwai_e2e_set_post_language( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id  = absint( $request->get_param( 'post_id' ) );
		$language = sanitize_key( (string) $request->get_param( 'language' ) );

		if ( function_exists( 'pwmlang_set_post_language' ) ) {
			$result = pwmlang_set_post_language( $post_id, $language );
		} elseif ( function_exists( 'pll_set_post_language' ) ) {
			$result = pll_set_post_language( $post_id, $language );
		} else {
			return new WP_Error( 'pwai_e2e_provider_unavailable', 'No real multilingual provider is active.', array( 'status' => 500 ) );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'language' => $language ) );
	}
}
