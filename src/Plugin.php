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
use PressWOW\AI\REST\Field_Generate_Controller;
use PressWOW\AI\REST\Generate_Controller;
use PressWOW\AI\Prompts\AI_Pipeline;
use PressWOW\AI\Prompts\Audience_Context_Resolver;
use PressWOW\AI\Prompts\Placeholder_Registry;
use PressWOW\AI\Prompts\Template_Path_Resolver;
use PressWOW\AI\Prompts\Template_Registry;
use PressWOW\AI\Prompts\Template_Resolver;
use PressWOW\AI\Services\Content_Fetcher;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;
use PressWOW\AI\Options\Settings_Repository;

/**
 * Plugin singleton class.
 */
final class Plugin {

	/**
	 * Plugin instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Services container.
	 *
	 * @var array<string, object>
	 */
	private array $services = array();

	/**
	 * Whether init() has already run for this instance.
	 *
	 * @var bool
	 */
	private bool $initialized = false;

	/**
	 * Get plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning.
	 */
	private function __clone() {}

	/**
	 * Initialize plugin services and hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( $this->initialized ) {
			return;
		}

		$this->initialized = true;

		$this->init_shared_services();
		$this->register_shared_hooks();
		$this->register_deferred_audiences();

		if ( is_admin() ) {
			$this->init_admin_services();
			$this->register_admin_hooks();
		}
	}

	/**
	 * Initialize services.
	 *
	 * @return void
	 */
	private function init_shared_services(): void {
		$this->services['settings_repository']       = new Settings_Repository();
		$this->services['multilingual']              = new Multilingual_Bridge( $this->services['settings_repository'] );
		$this->services['core_ai']                   = new Core_AI_Service();
		$this->services['audience_context_resolver'] = new Audience_Context_Resolver( $this->services['settings_repository'] );
		$this->services['template_path_resolver']    = new Template_Path_Resolver();
		$this->services['template_registry']         = new Template_Registry(
			templates_dir: PWAI_PATH . 'prompt-templates',
			path_resolver: $this->services['template_path_resolver'],
		);
		$this->services['placeholder_registry']      = new Placeholder_Registry();
		$this->services['template_resolver']         = new Template_Resolver();
		$this->services['ai_pipeline']               = new AI_Pipeline(
			registry:             $this->services['template_registry'],
			resolver:             $this->services['template_resolver'],
			placeholder_registry: $this->services['placeholder_registry'],
			settings:             $this->services['settings_repository'],
			multilingual:         $this->services['multilingual'],
			core_ai:              $this->services['core_ai'],
			audience_resolver:    $this->services['audience_context_resolver'],
		);
	}

	/** Compose administrator-only settings and integrations. */
	private function init_admin_services(): void {
		if ( isset( $this->services['settings_page'] ) ) {
			return;
		}

		$this->services['settings_page']      = new Settings_Page(
			multilingual: $this->services['multilingual'],
			core_ai:      $this->services['core_ai'],
			settings:     $this->services['settings_repository'],
		);
		$this->services['integration_loader'] = new Integration_Loader(
			core_ai: $this->services['core_ai'],
		);
	}

	/** Compose REST-only controllers and their request services. */
	private function init_rest_services(): void {
		if ( isset( $this->services['generate'] ) ) {
			return;
		}

		$this->services['content_fetcher'] = new Content_Fetcher();
		$this->services['generate']        = new Generate_Controller(
			content_fetcher:   $this->services['content_fetcher'],
			multilingual:      $this->services['multilingual'],
			pipeline:          $this->services['ai_pipeline'],
			settings:          $this->services['settings_repository'],
		);
		$this->services['field_generate']  = new Field_Generate_Controller(
			pipeline: $this->services['ai_pipeline'],
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	private function register_shared_hooks(): void {
		$this->services['settings_repository']->register_hooks();
	}

	/** Register administrators after their services have been composed. */
	private function register_admin_hooks(): void {
		$this->services['settings_page']->register_hooks();
		$this->services['integration_loader']->register_hooks();
	}

	/** Register lazy audience entry points without constructing their graphs. */
	private function register_deferred_audiences(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_hooks' ), 5 );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/** Compose the Abilities API registrar lazily on demand. */
	private function init_abilities_service(): Abilities_Registrar {
		$this->services['abilities'] ??= new Abilities_Registrar(
			pipeline: $this->services['ai_pipeline'],
			core_ai:  $this->services['core_ai'],
			settings: $this->services['settings_repository'],
		);

		/** @var Abilities_Registrar $registrar */
		$registrar = $this->services['abilities'];

		return $registrar;
	}

	/** Register PressWOW AI ability category on wp_abilities_api_categories_init. */
	public function register_ability_categories(): void {
		$this->init_abilities_service()->register_categories();
	}

	/** Register PressWOW AI abilities on wp_abilities_api_init. */
	public function register_abilities(): void {
		$this->init_abilities_service()->register_abilities();
	}

	/** Compose REST services before controllers register routes at priority 10. */
	public function register_rest_hooks(): void {
		$this->init_rest_services();
		$this->services['generate']->register_hooks();
		$this->services['field_generate']->register_hooks();
	}

	/**
	 * Get a service from the container.
	 *
	 * @param string $name Service name.
	 * @return object|null
	 */
	public function get_service( string $name ): ?object {
		if ( ! $this->initialized ) {
			return null;
		}

		if ( ! isset( $this->services[ $name ] ) && in_array( $name, array( 'content_fetcher', 'generate', 'field_generate' ), true ) ) {
			$this->init_rest_services();
		}

		if ( ! isset( $this->services[ $name ] ) && in_array( $name, array( 'settings_page', 'integration_loader' ), true ) ) {
			$this->init_admin_services();
		}

		if ( ! isset( $this->services[ $name ] ) && 'abilities' === $name ) {
			$this->init_abilities_service();
		}

		return $this->services[ $name ] ?? null;
	}
}
