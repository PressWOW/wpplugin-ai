<?php
/**
 * Integration interface.
 *
 * Contract for integrator classes that add AI buttons to specific
 * WordPress admin contexts (e.g., Quick Edit, Bulk Edit).
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

/**
 * Interface for AI field button integrations.
 */
interface Integration_Interface {

	/**
	 * Whether this integration's target is available.
	 *
	 * Called on admin_init. Return false to skip hook registration.
	 *
	 * @return bool
	 */
	public function is_active(): bool;

	/**
	 * Register WordPress hooks for this integration.
	 *
	 * Called only when is_active() returns true.
	 *
	 * @return void
	 */
	public function register_hooks(): void;
}
