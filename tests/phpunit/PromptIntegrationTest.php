<?php
/**
 * Prompt integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

use PressWOW\AI\Prompts\Placeholder_Registry;
use PressWOW\AI\Prompts\Prompt_Template;
use PressWOW\AI\Prompts\Template_Path_Resolver;

final class PromptIntegrationTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( Placeholder_Registry::FILTER );

		parent::tear_down();
	}

	public function test_external_template_path_parses_allowed_template(): void {
		$template = pwai_get_template_from_path( '/plugins/presswow-ai/tests/fixtures/external-template' );

		$this->assertInstanceOf( Prompt_Template::class, $template );
		$this->assertSame( 'external-template', $template->name );
		$this->assertSame( 'default', $template->parent );
		$this->assertSame( 99, $template->max_tokens );
		$this->assertSame( 0.1, $template->temperature );
		$this->assertSame( 'External template body.', trim( $template->body ) );
	}

	/**
	 * @dataProvider invalid_template_paths
	 */
	public function test_external_template_path_rejects_malformed_or_missing_paths( string $path, string $expected_code ): void {
		$result = ( new Template_Path_Resolver() )->resolve( $path );

		$this->assertWPError( $result );
		$this->assertSame( $expected_code, $result->get_error_code() );
	}

	/** @return array<string, array{string, string}> */
	public static function invalid_template_paths(): array {
		return array(
			'missing leading slash' => array( 'plugins/presswow-ai/tests/fixtures/external-template', 'pwai_invalid_template_path' ),
			'includes extension'    => array( '/plugins/presswow-ai/tests/fixtures/external-template.md', 'pwai_invalid_template_path' ),
			'nonexistent file'      => array( '/plugins/presswow-ai/tests/fixtures/does-not-exist', 'pwai_template_not_found' ),
		);
	}

	public function test_external_template_path_blocks_existing_files_outside_plugins_and_themes(): void {
		$uploads_dir = WP_CONTENT_DIR . '/uploads';
		if ( ! is_dir( $uploads_dir ) ) {
			wp_mkdir_p( $uploads_dir );
		}
		$slug      = 'pwai-disallowed-' . wp_generate_password( 8, false, false );
		$temp_file = $uploads_dir . '/' . $slug . '.md';
		file_put_contents( $temp_file, "Disallowed template.\n" );

		try {
			$resolver = new Template_Path_Resolver();

			foreach ( array( '/uploads/' . $slug, '/plugins/presswow-ai/../../uploads/' . $slug ) as $disallowed ) {
				$result = $resolver->resolve( $disallowed );
				$this->assertWPError( $result );
				$this->assertSame( 'pwai_template_path_not_allowed', $result->get_error_code(), "Expected containment error for {$disallowed}" );
			}
		} finally {
			if ( is_file( $temp_file ) ) {
				unlink( $temp_file );
			}
		}
	}

	public function test_placeholder_registry_validates_callbacks_and_resolves_only_requested_values(): void {
		$registry = new Placeholder_Registry();
		add_filter(
			Placeholder_Registry::FILTER,
			static fn(): array => array(
				'title_separator' => static fn( array $request ): string => 'key=' . $request['key'],
				'unused_value'    => static function (): string {
					throw new RuntimeException( 'Unused placeholder callback must not execute.' );
				},
			)
		);

		$resolved = $registry->resolve_requested(
			array( 'existing', 'title_separator' ),
			array(
				'post_id'                => 123,
				'language'               => 'en',
				'caller_context'         => array(),
				'resolved_context'       => array( 'existing' => 'already-set' ),
				'requested_placeholders' => array( 'existing', 'title_separator' ),
			)
		);
		$this->assertSame( array( 'title_separator' => 'key=title_separator' ), $resolved );

		remove_all_filters( Placeholder_Registry::FILTER );
		add_filter( Placeholder_Registry::FILTER, static fn(): array => array( 'Bad Key' => '__return_empty_string' ) );

		$invalid = $registry->resolve_requested(
			array( 'Bad Key' ),
			array(
				'post_id'                => 0,
				'language'               => '',
				'caller_context'         => array(),
				'resolved_context'       => array(),
				'requested_placeholders' => array( 'Bad Key' ),
			)
		);

		$this->assertWPError( $invalid );
		$this->assertSame( 'pwai_invalid_placeholder_key', $invalid->get_error_code() );
	}
}
