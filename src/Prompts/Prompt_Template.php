<?php
/**
 * Prompt template value object.
 *
 * Immutable representation of a parsed prompt template, including
 * its metadata (name, parent, generation parameters) and body text.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

/**
 * Readonly value object for a single prompt template.
 */
final readonly class Prompt_Template {

	/**
	 * Fallback maximum output tokens when no template in the chain defines one.
	 *
	 * @var int
	 */
	public const DEFAULT_MAX_TOKENS = 40000;

	/**
	 * Constructor.
	 *
	 * @param string  $name       Template name (derived from filename or registration).
	 * @param ?string $parent     Parent template name, null for root templates.
	 * @param string  $body       Template body text (front matter stripped).
	 * @param ?int    $max_tokens Maximum output tokens, or null to inherit from ancestor.
	 * @param float   $temperature AI temperature setting.
	 * @param ?string $source_dir Absolute directory of the source .md file; set when
	 *                            loaded via Template_Registry::get_from_path() so that
	 *                            local parent paths can be resolved later.
	 */
	public function __construct(
		public string $name,
		// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Matches prompt template front matter and public integration surface.
		public ?string $parent,
		public string $body,
		public ?int $max_tokens = null,
		public float $temperature = 0.7,
		public ?string $source_dir = null,
	) {}

	/**
	 * Whether this template is a root template (has no parent).
	 *
	 * @return bool True when the template has no parent.
	 */
	public function is_root(): bool {
		return null === $this->parent;
	}
}
