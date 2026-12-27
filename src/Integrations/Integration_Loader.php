<?php
/**
 * Integration loader.
 *
 * Auto-discovers integrator classes in this directory and loads
 * external integrators via the pwai_register_integrations filter.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

use PressWOW\AI\Services\Core_AI_Service;

/**
 * Loads and initializes AI field button integrations.
 */
class Integration_Loader {

	/**
	 * Built-in integration class names.
	 *
	 * @var array<int, class-string<Integration_Interface>>
	 */
	private const BUILT_IN = array(
		Bulk_Edit::class,
		Quick_Edit::class,
		Block_Editor::class,
	);

	/**
	 * Constructor.
	 *
	 * @param Core_AI_Service $core_ai Core AI service.
	 */
	public function __construct(
		private readonly Core_AI_Service $core_ai,
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'load_integrations' ) );
	}

	/**
	 * Discover and activate integrations.
	 *
	 * @return void
	 */
	public function load_integrations(): void {
		if ( wp_doing_ajax() || ! $this->core_ai->is_text_generation_available() ) {
			return;
		}

		$integrations = array_map(
			fn( string $class_name ) => new $class_name(),
			self::BUILT_IN
		);

		/**
		 * Filter the list of AI field button integrations.
		 *
		 * Allows external plugins to register their own integrations.
		 *
		 * @param mixed $integrations Registered integrations.
		 */
		$integrations = apply_filters( 'pwai_register_integrations', $integrations );

		if ( ! is_array( $integrations ) ) {
			return;
		}

		foreach ( $integrations as $integration ) {
			if ( $integration instanceof Integration_Interface && $integration->is_active() ) {
				$integration->register_hooks();
			}
		}
	}
}
