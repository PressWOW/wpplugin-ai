<?php
/**
 * Settings page.
 *
 * @package PressWOW\AI\Admin
 */

declare( strict_types=1 );

namespace PressWOW\AI\Admin;

use PressWOW\AI\Options\Settings_Repository;
use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;

/**
 * Plugin settings page using the WordPress Settings API.
 */
class Settings_Page {

	public const OPTION_NAME  = Settings_Repository::OPTION;
	public const OPTION_GROUP = 'pwai_settings';
	public const MENU_SLUG    = 'pwai-settings';

	private bool $multilang_saved = false;

	public function __construct(
		private readonly ?Multilingual_Bridge $multilingual,
		private readonly Core_AI_Service $core_ai,
		private readonly Settings_Repository $settings,
	) {}

	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_options_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_render_admin_ui' ) );
		add_action( 'update_option_' . self::OPTION_NAME, array( $this, 'clean_stale_url_content' ), 10, 0 );
	}

	public function register_options_page(): void {
		add_options_page( __( 'AI Settings', 'presswow-ai' ), __( 'PressWOW AI', 'presswow-ai' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}

	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Settings_Repository::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	public function maybe_render_admin_ui( mixed $hook_suffix = '' ): void {
		if ( ! is_string( $hook_suffix ) || 'settings_page_pwai-settings' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'pwai-admin',
			PWAI_URL . 'assets/js/pwai-admin.js',
			array(),
			PWAI_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_enqueue_style( 'pwai-admin', PWAI_URL . 'assets/css/pwai-admin.css', array( 'wp-theme' ), PWAI_VERSION );
		wp_localize_script(
			'pwai-admin',
			'pwaiAdmin',
			array(
				'restUrl'    => rest_url( 'pwai/v1/' ),
				'nonce'      => wp_create_nonce( 'wp_rest' ),
				'urlContent' => array(),
				'fields'     => Settings_Repository::CONTEXT_TEXT_FIELDS,
				'i18n'       => array(
					'generateAll'        => __( 'Generate All Context', 'presswow-ai' ),
					'generating'         => __( 'Generating...', 'presswow-ai' ),
					'undo'               => __( 'Undo', 'presswow-ai' ),
					'error'              => __( 'Generation failed: ', 'presswow-ai' ),
					'removeUrl'          => __( 'Remove', 'presswow-ai' ),
					'progressAnalyzing'  => __( 'Analyzing content with AI...', 'presswow-ai' ),
					'progressGenerating' => __( 'Generating context fields...', 'presswow-ai' ),
					'progressAlmost'     => __( 'Almost done...', 'presswow-ai' ),
					'noContent'          => __( 'No content was generated.', 'presswow-ai' ),
					'fetching'           => __( 'Fetching...', 'presswow-ai' ),
					'notFetched'         => __( 'Not fetched', 'presswow-ai' ),
					'showPreview'        => __( 'Preview', 'presswow-ai' ),
					'hidePreview'        => __( 'Hide', 'presswow-ai' ),
				),
			)
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'presswow-ai' ) );
		}

		$settings   = $this->settings->all();
		$sections   = $this->get_language_sections( $settings );
		$active_tab = $this->get_active_tab();
		$tabs       = array(
			'api'     => __( 'AI Providers', 'presswow-ai' ),
			'context' => __( 'AI Context', 'presswow-ai' ),
			'urls'    => __( 'Example URLs', 'presswow-ai' ),
		);
		?>
		<div class="wrap pwai-settings">
			<h1><?php esc_html_e( 'AI Settings', 'presswow-ai' ); ?></h1>
			<nav class="nav-tab-wrapper">
		<?php foreach ( $tabs as $slug => $label ) : ?>
			<?php
			$tab_url = add_query_arg(
				array(
					'page' => self::MENU_SLUG,
					'tab'  => $slug,
				),
				admin_url( 'options-general.php' )
			);
			?>
				<a href="<?php echo esc_url( $tab_url ); ?>" class="<?php echo esc_attr( $active_tab === $slug ? 'nav-tab nav-tab-active' : 'nav-tab' ); ?>"<?php echo $active_tab === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
			</nav>
			<hr class="wp-header-end" />
			<div class="pwai-tab-content">
		<?php settings_errors( self::OPTION_NAME ); ?>
				<form method="post" action="options.php" class="pwai-settings-form">
		<?php settings_fields( self::OPTION_GROUP ); ?>
		<?php wp_nonce_field( 'pwai_save_multilang', '_pwai_lang_nonce' ); ?>
					<div class="pwai-tab-panel" id="pwai-tab-api"<?php echo 'api' !== $active_tab ? ' hidden' : ''; ?>>
						<h2><?php esc_html_e( 'AI Providers', 'presswow-ai' ); ?></h2>
		<?php $this->render_connector_panel(); ?>
					</div>
					<div class="pwai-tab-panel" id="pwai-tab-context"<?php echo 'context' !== $active_tab ? ' hidden' : ''; ?>>
						<h2><?php esc_html_e( 'AI Context', 'presswow-ai' ); ?></h2>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><?php esc_html_e( 'SEO Audiences', 'presswow-ai' ); ?></th>
								<td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[use_seo_audiences]" value="1" <?php checked( (bool) $settings['use_seo_audiences'] ); ?> /> <?php esc_html_e( 'Use PressWOW SEO audiences when available', 'presswow-ai' ); ?></label></td>
							</tr>
						</table>
		<?php
		foreach ( $sections as $section ) {
			$this->render_context_section( $section['slug'], $section['context_heading'], $section['values'], $section['prefix'] );
		}
		?>
					</div>
					<div class="pwai-tab-panel" id="pwai-tab-urls"<?php echo 'urls' !== $active_tab ? ' hidden' : ''; ?>>
						<h2><?php esc_html_e( 'Example URLs', 'presswow-ai' ); ?></h2>
		<?php
		foreach ( $sections as $section ) {
			$this->render_urls_section( $section['slug'], $section['values']['example_urls'] ?? array(), $section['prefix'] . '[example_urls]', $section['urls_heading'] );
		}
		?>
					</div>
		<?php submit_button( __( 'Save Settings', 'presswow-ai' ) ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/** @return array<string, mixed> */
	public function sanitize( mixed $input ): array {
		$this->save_multilang_fields();

		return $this->settings->sanitize( $input );
	}

	public function save_multilang_fields(): void {
		if ( $this->multilang_saved || ! current_user_can( 'manage_options' ) || null === $this->multilingual || ! $this->multilingual->is_active() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only request shape check; nonce verified below.
		$option_page = isset( $_POST['option_page'] ) && is_string( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check; nonce verified below.
		if ( self::OPTION_GROUP !== $option_page || ! isset( $_POST['pwai_lang'] ) || ! is_array( $_POST['pwai_lang'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via wp_verify_nonce().
		$nonce = isset( $_POST['_pwai_lang_nonce'] ) && is_string( $_POST['_pwai_lang_nonce'] ) ? wp_unslash( $_POST['_pwai_lang_nonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'pwai_save_multilang' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; sanitized in save_all_language_values().
		$raw_lang = wp_unslash( $_POST['pwai_lang'] );
		if ( is_array( $raw_lang ) ) {
			$this->multilang_saved = true;
			$this->multilingual->save_all_language_values( $raw_lang );
		}
	}

	public function clean_stale_url_content(): void {
		if ( null === $this->multilingual || ! $this->multilingual->is_active() ) {
			$this->settings->prune_url_content( $this->settings->array( 'example_urls' ) );
		}
	}

	/**
	 * @param array<string, mixed> $settings Global settings.
	 * @return array<int, array{slug: string, context_heading: string, urls_heading: string, values: array<string, mixed>, prefix: string}>
	 */
	private function get_language_sections( array $settings ): array {
		$languages = null !== $this->multilingual && $this->multilingual->is_active() ? $this->multilingual->get_languages() : array();
		if ( array() === $languages || null === $this->multilingual ) {
			return array(
				array(
					'slug'            => '',
					'context_heading' => __( 'Default Context', 'presswow-ai' ),
					'urls_heading'    => __( 'Default URLs', 'presswow-ai' ),
					'values'          => $settings,
					'prefix'          => self::OPTION_NAME,
				),
			);
		}

		$language_values = $this->multilingual->get_all_language_values();
		$sections        = array();
		foreach ( $languages as $language ) {
			$slug       = sanitize_key( $language['slug'] );
			$sections[] = array(
				'slug'            => $slug,
				'context_heading' => (string) $language['name'],
				'urls_heading'    => (string) $language['name'],
				'values'          => array_merge( Settings_Repository::DEFAULTS, $language_values[ $slug ] ?? array() ),
				'prefix'          => 'pwai_lang[' . $slug . ']',
			);
		}

		return $sections;
	}

	private function get_active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab state.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'api';

		return in_array( $tab, array( 'api', 'context', 'urls' ), true ) ? $tab : 'api';
	}

	private function render_connector_panel(): void {
		$selected_provider = $this->settings->string( 'ai_provider' );
		$selected_model    = $this->settings->string( 'ai_model' );
		$model_data        = $this->core_ai->get_available_text_models();
		$providers         = is_wp_error( $model_data ) ? array() : $model_data['providers'];
		$warnings          = is_wp_error( $model_data ) ? array( $model_data->get_error_message() ) : $model_data['warnings'];
		$by_id             = array_column( $providers, null, 'id' );
		$provider_missing  = '' !== $selected_provider && ! isset( $by_id[ $selected_provider ] );
		$provider_models   = array_column( $by_id[ $selected_provider ]['models'] ?? array(), 'id' );
		$model_missing     = '' !== $selected_provider && '' !== $selected_model && ! in_array( $selected_model, $provider_models, true );
		?>
		<p><?php esc_html_e( 'PressWOW AI uses WordPress Core AI and Connectors. Configure provider credentials in Core, then PressWOW will use any Core AI provider that supports text generation.', 'presswow-ai' ); ?></p>
		<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'options-connectors.php' ) ); ?>"><?php esc_html_e( 'Open WordPress Connectors', 'presswow-ai' ); ?></a></p>
		<table class="form-table pwai-ai-selection" role="presentation">
			<tr>
				<th scope="row"><label for="pwai-ai-provider"><?php esc_html_e( 'AI Provider', 'presswow-ai' ); ?></label></th>
				<td>
					<select id="pwai-ai-provider" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_provider]">
		<?php
		$this->render_option( '', __( 'Use WordPress Core default', 'presswow-ai' ), '' === $selected_provider );
		foreach ( $providers as $provider ) {
			$this->render_option( $provider['id'], $provider['name'], $selected_provider === $provider['id'] );
		}
		if ( $provider_missing ) {
			/* translators: %s: saved provider ID. */
			$this->render_option( $selected_provider, sprintf( __( '%s - unavailable', 'presswow-ai' ), $selected_provider ), true );
		}
		?>
					</select>
		<?php
		if ( $provider_missing ) {
			$this->render_model_warning( __( 'This saved provider is no longer available. PressWOW falls back to the WordPress Core default until you save an available provider.', 'presswow-ai' ) );
		}
		?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pwai-ai-model"><?php esc_html_e( 'AI Model', 'presswow-ai' ); ?></label></th>
				<td>
					<select id="pwai-ai-model" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_model]">
		<?php
		$this->render_option( '', __( 'Use provider default', 'presswow-ai' ), '' === $selected_model, '' );
		foreach ( $providers as $provider ) {
			foreach ( $provider['models'] as $model ) {
				$this->render_option( $model['id'], $model['name'], $selected_provider === $provider['id'] && $selected_model === $model['id'], $provider['id'] );
			}
		}
		if ( $model_missing ) {
			/* translators: %s: saved model ID. */
			$this->render_option( $selected_model, sprintf( __( '%s - unavailable', 'presswow-ai' ), $selected_model ), true, $selected_provider );
		}
		?>
					</select>
		<?php
		if ( $model_missing ) {
			$this->render_model_warning( __( 'This saved model is no longer available for the saved provider.', 'presswow-ai' ) );
		}
		if ( array() === $providers ) {
			$this->render_model_warning( __( 'No configured Core AI provider currently exposes text-generation models.', 'presswow-ai' ) );
		}
		foreach ( $warnings as $warning ) {
			$this->render_model_warning( $warning );
		}
		?>
				</td>
			</tr>
		</table>
		<?php if ( ! $this->core_ai->is_text_generation_available() ) : ?>
			<p class="description"><?php esc_html_e( 'AI generation controls appear after WordPress Core reports that text generation is available.', 'presswow-ai' ); ?></p>
		<?php endif; ?>
		<?php
	}

	private function render_option( string $value, string $label, bool $is_selected, ?string $provider = null ): void {
		printf(
			'<option value="%s"%s%s>%s</option>',
			esc_attr( $value ),
			null !== $provider ? ' data-provider="' . esc_attr( $provider ) . '"' : '',
			$is_selected ? ' selected' : '',
			esc_html( $label )
		);
	}

	private function render_model_warning( string $message ): void {
		wp_admin_notice(
			esc_html( $message ),
			array(
				'type'               => 'warning',
				'additional_classes' => array( 'inline', 'pwai-model-warning' ),
			)
		);
	}

	/** @param array<string, mixed> $values Field values. */
	private function render_context_section( string $language_slug, string $heading, array $values, string $name_prefix ): void {
		$has_api_key = $this->core_ai->is_text_generation_available();
		$fields      = array(
			'audience'    => __( 'Audience', 'presswow-ai' ),
			'identity'    => __( 'Identity', 'presswow-ai' ),
			'brand_voice' => __( 'Brand Voice', 'presswow-ai' ),
			'key_terms'   => __( 'Key Terms', 'presswow-ai' ),
			'offerings'   => __( 'Offerings', 'presswow-ai' ),
			'anti_voice'  => __( 'Anti-Voice', 'presswow-ai' ),
		);
		?>
		<div class="postbox pwai-lang-section pwai-context-section" data-lang="<?php echo esc_attr( $language_slug ); ?>">
			<div class="postbox-header"><h2 class="pwai-lang-section__heading"><?php echo esc_html( $heading ); ?></h2></div>
			<div class="inside">
		<?php foreach ( $fields as $key => $label ) : ?>
				<div class="pwai-lang-field">
					<label class="pwai-lang-field__label" for="<?php echo esc_attr( 'pwai-' . $language_slug . '-' . $key ); ?>"><?php echo esc_html( $label ); ?></label>
					<textarea id="<?php echo esc_attr( 'pwai-' . $language_slug . '-' . $key ); ?>" class="large-text pwai-lang-field__textarea" rows="4" name="<?php echo esc_attr( $name_prefix ); ?>[<?php echo esc_attr( $key ); ?>]" data-field="<?php echo esc_attr( $key ); ?>"><?php echo esc_textarea( (string) ( $values[ $key ] ?? '' ) ); ?></textarea>
			<?php if ( $has_api_key ) : ?>
						<button type="button" class="button pwai-generate-btn" data-field="<?php echo esc_attr( $key ); ?>" data-language="<?php echo esc_attr( $language_slug ); ?>"><?php esc_html_e( 'Generate', 'presswow-ai' ); ?></button>
			<?php endif; ?>
				</div>
		<?php endforeach; ?>
		<?php if ( $has_api_key ) : ?>
				<div class="pwai-generate-all-wrap"><button type="button" class="button button-primary pwai-generate-all-btn" data-language="<?php echo esc_attr( $language_slug ); ?>"><?php esc_html_e( 'Generate All Context', 'presswow-ai' ); ?></button></div>
		<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private function render_urls_section( string $language_slug, mixed $raw_urls, string $name_prefix, string $heading ): void {
		$urls        = $this->settings->extract_urls( $raw_urls );
		$urls        = array() !== $urls ? $urls : array( '' );
		$url_content = $this->settings->url_content( $language_slug );
		?>
		<div class="postbox pwai-lang-section pwai-url-section" data-lang="<?php echo esc_attr( $language_slug ); ?>">
			<div class="postbox-header"><h2 class="pwai-lang-section__heading"><?php echo esc_html( $heading ); ?></h2></div>
			<div class="inside">
				<div class="pwai-url-list" data-name-prefix="<?php echo esc_attr( $name_prefix ); ?>">
		<?php foreach ( $urls as $url ) : ?>
			<?php
			$content_data = $url_content[ $url ] ?? null;
			$fetched_at   = is_array( $content_data ) && ! empty( $content_data['fetched_at'] ) ? (string) $content_data['fetched_at'] : '';
			$text         = is_array( $content_data ) && ! empty( $content_data['text'] ) ? (string) $content_data['text'] : '';
			?>
					<div class="pwai-url-row">
						<div class="pwai-url-row__inputs">
							<input type="url" class="regular-text" name="<?php echo esc_attr( $name_prefix ); ?>[]" value="<?php echo esc_url( $url ); ?>" placeholder="https://" />
							<button type="button" class="button pwai-url-remove"><?php esc_html_e( 'Remove', 'presswow-ai' ); ?></button>
			<?php
			wp_admin_notice(
				'' !== $fetched_at ? esc_html( $fetched_at ) : esc_html__( 'Not fetched', 'presswow-ai' ),
				array(
					'type'               => '' !== $fetched_at ? 'success' : 'info',
					'additional_classes' => array( 'inline', 'pwai-url-status', '' !== $fetched_at ? 'pwai-url-status--fetched' : 'pwai-url-status--pending' ),
					'attributes'         => array( 'role' => 'status' ),
				)
			);
			?>
						</div>
						<div class="pwai-url-preview"<?php echo '' === $text ? ' hidden' : ''; ?>>
							<a href="#" class="pwai-url-preview__toggle"><?php esc_html_e( 'Preview', 'presswow-ai' ); ?></a>
							<textarea class="pwai-url-preview__text" rows="6" readonly hidden><?php echo esc_textarea( $text ); ?></textarea>
						</div>
					</div>
		<?php endforeach; ?>
				</div>
				<p class="pwai-url-actions">
					<button type="button" class="button pwai-url-add"><?php esc_html_e( 'Add URL', 'presswow-ai' ); ?></button>
					<button type="button" class="button pwai-fetch-all-btn" data-language="<?php echo esc_attr( $language_slug ); ?>"><?php esc_html_e( 'Fetch All URLs', 'presswow-ai' ); ?></button>
				</p>
			</div>
		</div>
		<?php
	}
}
