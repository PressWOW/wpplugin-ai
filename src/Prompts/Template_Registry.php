<?php
/**
 * Template registry for prompt templates.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Lazily discovers, parses, and stores prompt templates.
 */
final class Template_Registry {

	/** @var array<string, Prompt_Template> */
	private array $templates = array();

	private bool $hooks_fired = false;

	public function __construct(
		private readonly string $templates_dir,
		private readonly Template_Path_Resolver $path_resolver,
	) {}

	public function get( string $name ): ?Prompt_Template {
		$this->ensure_hooks_fired();

		if ( ! isset( $this->templates[ $name ] ) && 1 === preg_match( '/^[a-z0-9_-]+$/i', $name ) ) {
			$file = rtrim( $this->templates_dir, '/' ) . '/' . $name . '.md';
			if ( is_file( $file ) ) {
				$this->register_file( $file );
			}
		}

		return $this->templates[ $name ] ?? null;
	}

	public function has( string $name ): bool {
		return null !== $this->get( $name );
	}

	/**
	 * Register a template from inline code.
	 *
	 * @param array{name: string, template: string, parent?: string, max_tokens?: ?int, temperature?: float} $args Template arguments.
	 */
	public function register( array $args ): void {
		if ( '' === $args['name'] ) {
			return;
		}

		$this->templates[ $args['name'] ] = new Prompt_Template(
			name:        $args['name'],
			parent:      $args['parent'] ?? null,
			body:        $args['template'],
			max_tokens:  isset( $args['max_tokens'] ) ? (int) $args['max_tokens'] : null,
			temperature: (float) ( $args['temperature'] ?? 0.7 ),
		);
	}

	/** Register a template from an absolute .md file path. */
	public function register_file( string $file_path ): void {
		$template = $this->parse_file( $file_path );
		if ( null !== $template ) {
			$this->templates[ $template->name ] = $template;
		}
	}

	/** Load and parse a leaf template from a caller-supplied template_path without registering it globally. */
	public function get_from_path( string $template_path ): Prompt_Template|WP_Error {
		$absolute = $this->path_resolver->resolve( $template_path );
		if ( is_wp_error( $absolute ) ) {
			return $absolute;
		}

		$template = $this->parse_file( $absolute, dirname( $absolute ) );

		return $template ?? new WP_Error(
			'pwai_template_read_error',
			/* translators: %s: logical template path supplied by the caller */
			sprintf( __( 'Could not read template file: %s', 'presswow-ai' ), $template_path )
		);
	}

	private function ensure_hooks_fired(): void {
		if ( $this->hooks_fired ) {
			return;
		}

		$this->hooks_fired = true;

		/**
		 * Fires once on first template lookup so external plugins can register templates.
		 *
		 * @param Template_Registry $registry The template registry instance.
		 */
		do_action( 'pwai_register_templates', $this );
	}

	private function parse_file( string $file_path, ?string $source_dir = null ): ?Prompt_Template {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin-local prompt template files.
		$raw = file_get_contents( $file_path );
		if ( false === $raw ) {
			return null;
		}

		$parsed = $this->parse_front_matter( $raw );
		$fm     = $parsed['front_matter'];

		return new Prompt_Template(
			name:        basename( $file_path, '.md' ),
			parent:      $fm['parent'] ?? null,
			body:        $parsed['body'],
			max_tokens:  isset( $fm['max_tokens'] ) && '' !== $fm['max_tokens'] ? (int) $fm['max_tokens'] : null,
			temperature: (float) ( $fm['temperature'] ?? 0.7 ),
			source_dir:  $source_dir,
		);
	}

	/** @return array{front_matter: array<string, string>, body: string} */
	private function parse_front_matter( string $raw ): array {
		$raw = ltrim( $raw );
		if ( ! str_starts_with( $raw, '---' ) ) {
			return array(
				'front_matter' => array(),
				'body'         => $raw,
			);
		}

		$closing = strpos( $raw, '---', 3 );
		if ( false === $closing ) {
			return array(
				'front_matter' => array(),
				'body'         => $raw,
			);
		}

		$data = array();
		foreach ( explode( "\n", trim( substr( $raw, 3, $closing - 3 ) ) ) as $line ) {
			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}
			$key = trim( substr( $line, 0, $colon ) );
			if ( '' !== $key ) {
				$data[ $key ] = trim( substr( $line, $colon + 1 ) );
			}
		}

		return array(
			'front_matter' => $data,
			'body'         => ltrim( substr( $raw, $closing + 3 ) ),
		);
	}
}
