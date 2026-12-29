<?php
/**
 * Prompt template value object.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

/**
 * Immutable representation of a parsed prompt template.
 */
final readonly class Prompt_Template {

	public const DEFAULT_MAX_TOKENS = 40000;

	public function __construct(
		public string $name,
		// phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- Matches prompt template front matter and public integration surface.
		public ?string $parent,
		public string $body,
		public ?int $max_tokens = null,
		public float $temperature = 0.7,
		public ?string $source_dir = null,
	) {}

	public function is_root(): bool {
		return null === $this->parent;
	}
}
