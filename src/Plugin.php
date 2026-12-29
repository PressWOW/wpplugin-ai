<?php
/**
 * Main plugin orchestrator.
 *
 * @package PressWOW\AI
 */

declare( strict_types=1 );

namespace PressWOW\AI;

use PressWOW\AI\Abilities\Abilities_Registrar;
use PressWOW\AI\Admin\Settings_Page;
use PressWOW\AI\Integrations\Integration_Loader;
use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Prompts\Audience_Context_Resolver;
use PressWOW\AI\Prompts\Placeholder_Registry;
use PressWOW\AI\Prompts\Template_Path_Resolver;
use PressWOW\AI\Prompts\Template_Registry;
use PressWOW\AI\Prompts\Template_Resolver;
use PressWOW\AI\REST\Field_Generate_Controller;
use PressWOW\AI\REST\Generate_Controller;
use PressWOW\AI\Services\Content_Fetcher;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;

/**
 * Plugin singleton orchestrator with lazy per-service instantiation.
 */
final class Plugin {

	private static ?Plugin $instance = null;
	private bool $initialized        = false;

	/** @var array<string, object> */
	private array $services = array();

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	private function __clone() {}

	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );

		if ( is_admin() ) {
			$this->svc( 'settings_page', Settings_Page::class )->register_hooks();
			$this->svc( 'integration_loader', Integration_Loader::class )->register_hooks();
		}
	}

	public function register_ability_categories(): void {
		$this->svc( 'abilities', Abilities_Registrar::class )->register_categories();
	}

	public function register_abilities(): void {
		$this->svc( 'abilities', Abilities_Registrar::class )->register_abilities();
	}

	public function register_rest_hooks(): void {
		$this->svc( 'generate', Generate_Controller::class )->register_hooks();
		$this->svc( 'field_generate', Field_Generate_Controller::class )->register_hooks();
	}

	public function get_service( string $name ): ?object {
		if ( ! $this->initialized ) {
			return null;
		}

		if ( isset( $this->services[ $name ] ) ) {
			return $this->services[ $name ];
		}

		$service = match ( $name ) {
			'settings_repository'       => $this->make_settings(),
			'multilingual'              => new Multilingual_Bridge( $this->svc( 'settings_repository', Settings_Repository::class ) ),
			'core_ai'                   => new Core_AI_Service(),
			'audience_context_resolver' => new Audience_Context_Resolver( $this->svc( 'settings_repository', Settings_Repository::class ) ),
			'template_path_resolver'    => new Template_Path_Resolver(),
			'template_registry'         => new Template_Registry( PWAI_PATH . 'prompt-templates', $this->svc( 'template_path_resolver', Template_Path_Resolver::class ) ),
			'placeholder_registry'      => new Placeholder_Registry(),
			'template_resolver'         => new Template_Resolver(),
			'ai_pipeline'               => new AI_Pipeline(
				$this->svc( 'template_registry', Template_Registry::class ),
				$this->svc( 'template_resolver', Template_Resolver::class ),
				$this->svc( 'placeholder_registry', Placeholder_Registry::class ),
				$this->svc( 'settings_repository', Settings_Repository::class ),
				$this->svc( 'multilingual', Multilingual_Bridge::class ),
				$this->svc( 'core_ai', Core_AI_Service::class ),
				$this->svc( 'audience_context_resolver', Audience_Context_Resolver::class ),
			),
			'settings_page'             => new Settings_Page(
				$this->svc( 'multilingual', Multilingual_Bridge::class ),
				$this->svc( 'core_ai', Core_AI_Service::class ),
				$this->svc( 'settings_repository', Settings_Repository::class ),
			),
			'integration_loader'        => new Integration_Loader( $this->svc( 'core_ai', Core_AI_Service::class ) ),
			'content_fetcher'           => new Content_Fetcher(),
			'generate'                  => new Generate_Controller(
				$this->svc( 'content_fetcher', Content_Fetcher::class ),
				$this->svc( 'multilingual', Multilingual_Bridge::class ),
				$this->svc( 'ai_pipeline', AI_Pipeline::class ),
				$this->svc( 'settings_repository', Settings_Repository::class ),
			),
			'field_generate'            => new Field_Generate_Controller( $this->svc( 'ai_pipeline', AI_Pipeline::class ) ),
			'abilities'                 => new Abilities_Registrar(
				$this->svc( 'ai_pipeline', AI_Pipeline::class ),
				$this->svc( 'core_ai', Core_AI_Service::class ),
				$this->svc( 'settings_repository', Settings_Repository::class ),
			),
			default                     => null,
		};

		if ( null !== $service ) {
			$this->services[ $name ] = $service;
		}

		return $service;
	}

	private function make_settings(): Settings_Repository {
		$settings = new Settings_Repository();
		$settings->register_hooks();

		return $settings;
	}

	/**
	 * @template T of object
	 * @param string          $name Service key.
	 * @param class-string<T> $type Expected class.
	 * @return T
	 */
	private function svc( string $name, string $type ): object {
		$service = $this->get_service( $name );
		if ( ! $service instanceof $type ) {
			throw new \LogicException( 'PressWOW AI service could not be resolved.' );
		}

		return $service;
	}
}
