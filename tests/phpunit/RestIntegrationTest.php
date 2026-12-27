<?php
/**
 * REST integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

final class RestIntegrationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_settings_generation_route_requires_manage_options_and_rejects_unknown_field_before_ai_call(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$unauthorized = new WP_REST_Request( 'POST', '/pwai/v1/generate' );
		$unauthorized->set_body_params( array( 'field' => 'audience' ) );

		$this->assertSame( 403, rest_do_request( $unauthorized )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$invalid = new WP_REST_Request( 'POST', '/pwai/v1/generate' );
		$invalid->set_body_params( array( 'field' => 'not_registered' ) );
		$response = rest_do_request( $invalid );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_invalid_field', $response->get_data()['code'] );
	}

	public function test_field_generation_route_checks_post_capability_and_validates_prompt_source(): void {
		$post_id    = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$author     = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $subscriber );

		$forbidden = new WP_REST_Request( 'POST', '/pwai/v1/field-generate' );
		$forbidden->set_body_params(
			array(
				'post_id'  => $post_id,
				'template' => 'post-context',
			)
		);

		$this->assertSame( 403, rest_do_request( $forbidden )->get_status() );

		wp_set_current_user( $author );
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_author' => $author,
			)
		);

		$missing_prompt = new WP_REST_Request( 'POST', '/pwai/v1/field-generate' );
		$missing_prompt->set_body_params( array( 'post_id' => $post_id ) );
		$response = rest_do_request( $missing_prompt );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_missing_prompt', $response->get_data()['code'] );
	}

	public function test_copy_language_route_reports_inactive_multilingual_provider(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/pwai/v1/copy-language' );
		$request->set_body_params(
			array(
				'from_lang' => 'en',
				'to_lang'   => 'de',
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_polylang_inactive', $response->get_data()['code'] );
	}

	public function test_generate_rejects_unknown_nonempty_language_before_provider_call(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Pwai_Test_AI_Prompt_Builder::reset();

		$request = new WP_REST_Request( 'POST', '/pwai/v1/generate' );
		$request->set_body_params(
			array(
				'field'    => 'identity',
				'language' => 'unknown',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_invalid_language', $response->get_data()['code'] );
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );
	}

	public function test_fetch_urls_rejects_unknown_nonempty_language_before_write(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'POST', '/pwai/v1/fetch-urls' );
		$request->set_body_params(
			array(
				'urls'     => array( 'https://example.org/presswow-ai-real-fetch' ),
				'language' => 'unknown',
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_invalid_language', $response->get_data()['code'] );
		$this->assertFalse( get_option( 'pwai_url_content_unknown', false ) );
	}

	public function test_field_generation_route_rejects_non_attachment_and_unreadable_images(): void {
		Pwai_Test_AI_Prompt_Builder::reset();

		$author_a = self::factory()->user->create( array( 'role' => 'author' ) );
		$author_b = self::factory()->user->create( array( 'role' => 'author' ) );

		$target_post = self::factory()->post->create(
			array(
				'post_author' => $author_a,
				'post_status' => 'draft',
			)
		);
		$regular_post = self::factory()->post->create(
			array(
				'post_author' => $author_a,
				'post_status' => 'publish',
			)
		);
		$private_parent = self::factory()->post->create(
			array(
				'post_author' => $author_b,
				'post_status' => 'private',
			)
		);
		$private_image = wp_insert_attachment(
			array(
				'post_title'     => 'Private attachment',
				'post_author'    => $author_b,
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $private_parent,
			)
		);
		$this->assertIsInt( $private_image );

		wp_set_current_user( $author_a );

		$non_attachment_request = new WP_REST_Request( 'POST', '/pwai/v1/field-generate' );
		$non_attachment_request->set_body_params(
			array(
				'post_id'  => $target_post,
				'template' => 'field-alt-text',
				'image'    => $regular_post,
			)
		);
		$this->assertSame( 403, rest_do_request( $non_attachment_request )->get_status() );

		$private_image_request = new WP_REST_Request( 'POST', '/pwai/v1/field-generate' );
		$private_image_request->set_body_params(
			array(
				'post_id'  => $target_post,
				'template' => 'field-alt-text',
				'image'    => $private_image,
			)
		);
		$this->assertSame( 403, rest_do_request( $private_image_request )->get_status() );
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );

		$own_image = wp_insert_attachment(
			array(
				'post_title'     => 'Own readable attachment',
				'post_author'    => $author_a,
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $target_post,
			)
		);
		$this->assertIsInt( $own_image );

		$own_image_request = new WP_REST_Request( 'POST', '/pwai/v1/field-generate' );
		$own_image_request->set_body_params(
			array(
				'post_id'  => $target_post,
				'template' => 'field-alt-text',
				'image'    => $own_image,
			)
		);
		$own_response = rest_do_request( $own_image_request );
		$this->assertNotSame( 403, $own_response->get_status() );
	}
}
