<?php
/**
 * Template registry for prompt templates.
 *
 * Discovers, parses, and stores Prompt_Template instances from Markdown
 * files with YAML-like front matter, and supports inline registration
 * from plugin code or third-party extensions.
 *
 * @package PressWOW\AI\Prompts
 */

declare( strict_types=1 );

namespace PressWOW\AI\Prompts;

use WP_Error;

/**
 * Registry that lazily loads and stores prompt templates.
 */
final class Template_Registry {

	/**
	 * Indexed collection of registered templates.
	 *
	 * @var array<string, Prompt_Template>
	 */
	private array $templates = array();

	/**
	 * Whether built-in templates have been loaded.
	 *
	 * @var bool
	 */
	private bool $loaded = false;

	/**
	 * Constructor.
	 *
	 * @param string                $templates_dir  Absolute path to the prompt-templates/ directory.
	 * @param Template_Path_Resolver $path_resolver  Resolver for caller-supplied template_path values.
	 */
	public function __construct(
		private readonly string $templates_dir,
		private readonly Template_Path_Resolver $path_resolver,
	) {}

	/**
	 * Retrieve a template by name.
	 *
	 * @param string $name Template name (filename without .md extension).
	 *
	 * @return ?Prompt_Template Template instance or null when not found.
	 */
	public function get( string $name ): ?Prompt_Template {
		$this->ensure_loaded();

		return $this->templates[ $name ] ?? null;
	}

	/**
	 * Check whether a template with the given name exists.
	 *
	 * @param string $name Template name.
	 *
	 * @return bool True when the template is registered.
	 */
	public function has( string $name ): bool {
		$this->ensure_loaded();

		return isset( $this->templates[ $name ] );
	}

	/**
	 * Register a template from inline code.
	 *
	 * Allows plugins and extensions to register templates without
	 * a Markdown file on disk.
	 *
	 * @param array{
	 *     name:        string,
	 *     template:    string,
	 *     parent?:     string,
	 *     max_tokens?: ?int,
	 *     temperature?:float,
	 * } $args Template arguments.
	 */
	public function register( array $args ): void {
		$name = $args['name'];

		if ( '' === $name ) {
			return;
		}

		$this->templates[ $name ] = new Prompt_Template(
			name:        $name,
			parent:      $args['parent'] ?? null,
			body:        $args['template'],
			max_tokens:  isset( $args['max_tokens'] ) ? (int) $args['max_tokens'] : null,
			temperature: (float) ( $args['temperature'] ?? 0.7 ),
		);
	}

	/**
	 * Register a template from a Markdown file on disk.
	 *
	 * Reads the file, parses optional front matter, and stores the
	 * resulting Prompt_Template keyed by filename (without .md).
	 *
	 * @param string $file_path Absolute path to the .md template file.
	 */
	public function register_file( string $file_path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin-local prompt template files.
		$raw = file_get_contents( $file_path );

		if ( false === $raw ) {
			return;
		}

		$parsed       = $this->parse_front_matter( $raw );
		$front_matter = $parsed['front_matter'];
		$body         = $parsed['body'];
		$name         = basename( $file_path, '.md' );

		$this->templates[ $name ] = new Prompt_Template(
			name:        $name,
			parent:      $front_matter['parent'] ?? null,
			body:        $body,
			max_tokens:  isset( $front_matter['max_tokens'] ) && '' !== $front_matter['max_tokens'] ? (int) $front_matter['max_tokens'] : null,
			temperature: (float) ( $front_matter['temperature'] ?? 0.7 ),
		);
	}

	/**
	 * Load and parse a leaf template from a caller-supplied template_path.
	 *
	 * The path is validated and resolved by Template_Path_Resolver before the
	 * file is read. The returned Prompt_Template carries source_dir so that
	 * local parent paths can be resolved in a later step.
	 *
	 * This method does NOT register the template in the internal map; it is
	 * an on-demand loader for externally-located templates.
	 *
	 * @param string $template_path Slash-prefixed path relative to WP_CONTENT_DIR,
	 *                              without the .md extension.
	 *
	 * @return Prompt_Template|WP_Error Parsed template or WP_Error on failure.
	 */
	public function get_from_path( string $template_path ): Prompt_Template|WP_Error {
		$absolute = $this->path_resolver->resolve( $template_path );

		if ( is_wp_error( $absolute ) ) {
			return $absolute;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin-local prompt template files.
		$raw = file_get_contents( $absolute );

		if ( false === $raw ) {
			return new WP_Error(
				'pwai_template_read_error',
				sprintf(
					/* translators: %s: logical template path supplied by the caller */
					__( 'Could not read template file: %s', 'presswow-ai' ),
					$template_path
				)
			);
		}

		$parsed       = $this->parse_front_matter( $raw );
		$front_matter = $parsed['front_matter'];
		$body         = $parsed['body'];
		$name         = basename( $absolute, '.md' );

		return new Prompt_Template(
			name:        $name,
			parent:      $front_matter['parent'] ?? null,
			body:        $body,
			max_tokens:  isset( $front_matter['max_tokens'] ) && '' !== $front_matter['max_tokens'] ? (int) $front_matter['max_tokens'] : null,
			temperature: (float) ( $front_matter['temperature'] ?? 0.7 ),
			source_dir:  dirname( $absolute ),
		);
	}

	/**
	 * Ensure templates are loaded, triggering discovery on first access.
	 */
	private function ensure_loaded(): void {
		if ( $this->loaded ) {
			return;
		}

		$this->loaded = true;

		$this->load_builtin_templates();

		/**
		 * Fires after built-in templates are loaded, allowing third-party
		 * code to register additional prompt templates.
		 *
		 * @param Template_Registry $registry The template registry instance.
		 */
		do_action( 'pwai_register_templates', $this );
	}

	/**
	 * Load all Markdown files from the templates directory.
	 */
	private function load_builtin_templates(): void {
		if ( ! is_dir( $this->templates_dir ) ) {
			return;
		}

		$pattern = rtrim( $this->templates_dir, '/' ) . '/*.md';
		$files   = glob( $pattern );

		if ( false === $files ) {
			return;
		}

		foreach ( $files as $file ) {
			$this->register_file( $file );
		}
	}

	/**
	 * Parse simple YAML-like front matter from raw template content.
	 *
	 * Supports flat `key: value` pairs delimited by `---` lines.
	 * No YAML library is required.
	 *
	 * @param string $raw Raw file contents.
	 *
	 * @return array{front_matter: array<string, string>, body: string}
	 */
	private function parse_front_matter( string $raw ): array {
		$raw = ltrim( $raw );

		if ( ! str_starts_with( $raw, '---' ) ) {
			return array(
				'front_matter' => array(),
				'body'         => $raw,
			);
		}

		$closing_pos = strpos( $raw, '---', 3 );

		if ( false === $closing_pos ) {
			return array(
				'front_matter' => array(),
				'body'         => $raw,
			);
		}

		$front_raw = substr( $raw, 3, $closing_pos - 3 );
		$body      = ltrim( substr( $raw, $closing_pos + 3 ) );
		$lines     = explode( "\n", trim( $front_raw ) );
		$data      = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );

			if ( '' === $line ) {
				continue;
			}

			$colon_pos = strpos( $line, ':' );

			if ( false === $colon_pos ) {
				continue;
			}

			$key   = trim( substr( $line, 0, $colon_pos ) );
			$value = trim( substr( $line, $colon_pos + 1 ) );

			if ( '' !== $key ) {
				$data[ $key ] = $value;
			}
		}

		return array(
			'front_matter' => $data,
			'body'         => $body,
		);
	}
}
