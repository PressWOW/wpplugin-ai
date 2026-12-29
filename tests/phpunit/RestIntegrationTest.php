<?php
/**
 * REST integration tests.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

final class RestIntegrationTest extends WP_UnitTestCase {

	/** @var array<int, string> */
	private array $temp_files = array();

	public function set_up(): void {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );
		Pwai_Test_AI_Prompt_Builder::reset();
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		Pwai_Test_AI_Prompt_Builder::reset();
		foreach ( $this->temp_files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp_files = array();

		parent::tear_down();
	}

	/**
	 * @dataProvider admin_only_routes
	 * @param array<string, mixed> $params
	 */
	public function test_admin_routes_enforce_manage_options( string $route, array $params ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( 403, $this->post( $route, $params )->get_status() );
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function admin_only_routes(): array {
		return array(
			'generate'      => array( '/pwai/v1/generate', array( 'field' => 'audience' ) ),
			'fetch-urls'    => array( '/pwai/v1/fetch-urls', array( 'urls' => array( 'https://example.org/a' ) ) ),
			'copy-language' => array( '/pwai/v1/copy-language', array( 'from_lang' => 'en', 'to_lang' => 'de' ) ),
		);
	}

	public function test_settings_generation_route_validates_fields_and_returns_single_and_all_payloads(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$invalid = $this->post( '/pwai/v1/generate', array( 'field' => 'not_registered' ) );
		$this->assertSame( 400, $invalid->get_status() );
		$this->assertSame( 'pwai_invalid_field', $invalid->get_data()['code'] );
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );

		Pwai_Test_AI_Prompt_Builder::$responses = array( '{"value":"Generated audience"}' );
		$single                                 = $this->post( '/pwai/v1/generate', array( 'field' => 'audience' ) );
		$this->assertSame( 200, $single->get_status() );
		$this->assertSame( array( 'value' => 'Generated audience' ), $single->get_data() );

		Pwai_Test_AI_Prompt_Builder::$responses = array(
			'{"value":"A"}',
			'{"value":"I"}',
			'{"value":"B"}',
			'{"value":"K"}',
			'{"value":"O"}',
			'{"value":"N"}',
		);
		$all                                    = $this->post( '/pwai/v1/generate', array( 'field' => 'all' ) );
		$this->assertSame( 200, $all->get_status() );
		$this->assertSame(
			array( 'audience' => 'A', 'identity' => 'I', 'brand_voice' => 'B', 'key_terms' => 'K', 'offerings' => 'O', 'anti_voice' => 'N' ),
			$all->get_data()['fields'] ?? null
		);
	}

	public function test_field_generation_route_enforces_post_ownership_and_validates_prompt_source(): void {
		$author       = self::factory()->user->create( array( 'role' => 'author' ) );
		$other_author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post_id      = self::factory()->post->create( array( 'post_status' => 'publish', 'post_author' => $author ) );

		foreach ( array( self::factory()->user->create( array( 'role' => 'subscriber' ) ), $other_author ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame(
				403,
				$this->post( '/pwai/v1/field-generate', array( 'post_id' => $post_id, 'template' => 'post-context' ) )->get_status()
			);
		}
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );

		wp_set_current_user( $author );
		$missing = $this->post( '/pwai/v1/field-generate', array( 'post_id' => $post_id ) );
		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'pwai_missing_prompt', $missing->get_data()['code'] );

		Pwai_Test_AI_Prompt_Builder::$responses = array( '{"value":"Author generated title"}' );
		$ok                                     = $this->post( '/pwai/v1/field-generate', array( 'post_id' => $post_id, 'prompt' => 'Write a title' ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( array( 'value' => 'Author generated title' ), $ok->get_data() );
	}

	public function test_copy_language_route_reports_inactive_multilingual_provider(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->post( '/pwai/v1/copy-language', array( 'from_lang' => 'en', 'to_lang' => 'de' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_multilingual_inactive', $response->get_data()['code'] );
	}

	/**
	 * @dataProvider unknown_language_routes
	 * @param array<string, mixed> $params
	 */
	public function test_routes_reject_unknown_nonempty_language_before_side_effects( string $route, array $params ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->post( $route, $params );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'pwai_invalid_language', $response->get_data()['code'] );
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );
		$this->assertFalse( get_option( 'pwai_url_content_unknown', false ) );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function unknown_language_routes(): array {
		return array(
			'generate'   => array( '/pwai/v1/generate', array( 'field' => 'identity', 'language' => 'unknown' ) ),
			'fetch-urls' => array( '/pwai/v1/fetch-urls', array( 'urls' => array( 'https://example.org/test' ), 'language' => 'unknown' ) ),
		);
	}

	public function test_field_generation_route_rejects_disallowed_images_and_passes_readable_image_bytes(): void {
		$author_a       = self::factory()->user->create( array( 'role' => 'author' ) );
		$author_b       = self::factory()->user->create( array( 'role' => 'author' ) );
		$target_post    = self::factory()->post->create( array( 'post_author' => $author_a, 'post_status' => 'draft' ) );
		$regular_post   = self::factory()->post->create( array( 'post_author' => $author_a, 'post_status' => 'publish' ) );
		$private_parent = self::factory()->post->create( array( 'post_author' => $author_b, 'post_status' => 'private' ) );
		$private_image  = wp_insert_attachment(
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

		$this->assertSame(
			403,
			$this->post( '/pwai/v1/field-generate', array( 'post_id' => $target_post, 'template' => 'field-alt-text', 'image' => $regular_post ) )->get_status()
		);
		$this->assertSame(
			403,
			$this->post( '/pwai/v1/field-generate', array( 'post_id' => $target_post, 'template' => 'field-alt-text', 'image' => $private_image ) )->get_status()
		);
		$this->assertCount( 0, Pwai_Test_AI_Prompt_Builder::$calls );

		$png_bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=' );
		$upload    = wp_upload_bits( 'pwai-rest-test.png', null, $png_bytes );
		$this->assertFalse( $upload['error'] );
		$this->temp_files[] = $upload['file'];

		$own_image = wp_insert_attachment(
			array(
				'post_title'     => 'Own readable attachment',
				'post_author'    => $author_a,
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
				'post_parent'    => $target_post,
			),
			$upload['file']
		);
		$this->assertIsInt( $own_image );

		Pwai_Test_AI_Prompt_Builder::$responses = array( '{"value":"Alt text for pixel"}' );
		$own_response                           = $this->post(
			'/pwai/v1/field-generate',
			array( 'post_id' => $target_post, 'template' => 'field-alt-text', 'image' => $own_image )
		);

		$this->assertSame( 200, $own_response->get_status() );
		$this->assertSame( array( 'value' => 'Alt text for pixel' ), $own_response->get_data() );
		$this->assertCount( 1, Pwai_Test_AI_Prompt_Builder::$calls );
		$this->assertSame(
			array( array( 'data' => base64_encode( $png_bytes ), 'mime_type' => 'image/png' ) ),
			Pwai_Test_AI_Prompt_Builder::$calls[0]['files']
		);
	}

	/** @param array<string, mixed> $params */
	private function post( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}
}
