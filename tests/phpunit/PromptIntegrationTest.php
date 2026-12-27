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

	public function test_external_template_path_resolves_only_wp_content_plugins_or_themes_files(): void {
		$template = pwai_get_template_from_path( '/plugins/presswow-ai/tests/fixtures/external-template' );

		$this->assertInstanceOf( Prompt_Template::class, $template );
		$this->assertSame( 'external-template', $template->name );
		$this->assertSame( 'default', $template->parent );
		$this->assertSame( 99, $template->max_tokens );
		$this->assertSame( 0.1, $template->temperature );
		$this->assertSame( 'External template body.', trim( $template->body ) );

		$resolver = new Template_Path_Resolver();

		$missing_slash = $resolver->resolve( 'plugins/presswow-ai/tests/fixtures/external-template' );
		$this->assertWPError( $missing_slash );
		$this->assertSame( 'pwai_invalid_template_path', $missing_slash->get_error_code() );

		$with_extension = $resolver->resolve( '/plugins/presswow-ai/tests/fixtures/external-template.md' );
		$this->assertWPError( $with_extension );
		$this->assertSame( 'pwai_invalid_template_path', $with_extension->get_error_code() );

		$outside_allowed_roots = $resolver->resolve( '/uploads/not-allowed' );
		$this->assertWPError( $outside_allowed_roots );
		$this->assertSame( 'pwai_template_not_found', $outside_allowed_roots->get_error_code() );
	}

	public function test_placeholder_registry_validates_callbacks_and_resolves_only_requested_values(): void {
		$registry = new Placeholder_Registry();

		add_filter(
			Placeholder_Registry::FILTER,
			static function (): array {
				return array(
					'title_separator' => static fn( array $request ): string => 'key=' . $request['key'],
					'unused_value'    => static fn(): string => 'unused',
				);
			}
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
