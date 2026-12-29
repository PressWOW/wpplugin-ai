<?php
/**
 * Integration loader.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

use PressWOW\AI\Services\Core_AI_Service;

/**
 * Loads built-in and filtered AI field button integrations on admin_init.
 */
class Integration_Loader {

	/** @var array<int, class-string<Integration_Interface>> */
	private const BUILT_IN = array(
		Bulk_Edit::class,
		Quick_Edit::class,
		Block_Editor::class,
	);

	public function __construct(
		private readonly Core_AI_Service $core_ai,
	) {}

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'load_integrations' ) );
	}

	public function load_integrations(): void {
		if ( wp_doing_ajax() || ! $this->core_ai->is_text_generation_available() ) {
			return;
		}

		$integrations = array_map( static fn( string $class_name ): Integration_Interface => new $class_name(), self::BUILT_IN );

		/**
		 * Filter the list of AI field button integrations.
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
