<?php
/**
 * Test double for namespaced Core AI Client calls.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\AI\Services {
	function wp_supports_ai(): bool {
		return \Pwai_Test_AI_Prompt_Builder::$supported;
	}

	function wp_ai_client_prompt( string $user_content ): \Pwai_Test_AI_Prompt_Builder {
		return new \Pwai_Test_AI_Prompt_Builder( $user_content );
	}
}

namespace {
	final class Pwai_Test_AI_Prompt_Builder {

		public static bool $supported = true;

		/** @var array<int, string|\WP_Error> */
		public static array $responses = array();

		/** @var array<int, array<string, mixed>> */
		public static array $calls = array();

		private string $system_prompt    = '';
		private int $max_tokens          = 4096;
		private ?float $temperature      = null;
		private ?float $top_p            = null;
		private ?int $top_k              = null;
		private bool $temperature_called = false;
		private bool $top_p_called       = false;
		private bool $top_k_called       = false;
		private mixed $request_options   = null;
		private string $provider         = '';
		private string $model            = '';

		/** @var array<int, array{data: string, mime_type: string}> */
		private array $files = array();

		public function __construct( private readonly string $user_content ) {}

		public static function reset(): void {
			self::$supported = true;
			self::$responses = array();
			self::$calls     = array();
		}

		public static function register_provider(): void {
			if ( ! class_exists( \WordPress\AiClient\AiClient::class ) ) {
				return;
			}

			require_once __DIR__ . '/test-ai-provider.php';

			$registry = \WordPress\AiClient\AiClient::defaultRegistry();
			if ( ! $registry->hasProvider( 'pwai-test' ) ) {
				$registry->registerProvider( \PressWOW\AI\Tests\Support\Test_AI_Provider::class );
			}
		}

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
			$this->request_options = $options;
			return $this;
		}

		public function with_file( string $data, string $mime_type ): self {
			$this->files[] = array( 'data' => $data, 'mime_type' => $mime_type );
			return $this;
		}

		public function is_supported_for_text_generation(): bool {
			return self::$supported;
		}

		public function generate_text(): string|\WP_Error {
			self::$calls[] = array(
				'system'             => $this->system_prompt,
				'user'               => $this->user_content,
				'max_tokens'         => $this->max_tokens,
				'temperature'        => $this->temperature,
				'top_p'              => $this->top_p,
				'top_k'              => $this->top_k,
				'temperature_called' => $this->temperature_called,
				'top_p_called'       => $this->top_p_called,
				'top_k_called'       => $this->top_k_called,
				'request_options'    => $this->request_options,
				'provider'           => $this->provider,
				'model'              => $this->model,
				'files'              => $this->files,
			);

			if ( array() === self::$responses ) {
				return '{"value":"Generated fallback"}';
			}

			return array_shift( self::$responses );
		}
	}
}
