<?php
/**
 * Integration interface.
 *
 * @package PressWOW\AI\Integrations
 */

declare( strict_types=1 );

namespace PressWOW\AI\Integrations;

/**
 * Contract for admin AI field button integrations.
 */
interface Integration_Interface {

	public function is_active(): bool;

	public function register_hooks(): void;
}
