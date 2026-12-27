<?php
/**
 * Settings page.
 *
 * @package PressWOW\AI\Admin
 */

declare( strict_types=1 );

namespace PressWOW\AI\Admin;

use PressWOW\AI\Services\Core_AI_Service;
use PressWOW\AI\Services\Multilingual_Bridge;
use PressWOW\AI\Options\Settings_Repository;

/**
 * Plugin settings page using the WordPress Settings API.
 */
class Settings_Page {

	public const OPTION_NAME  = Settings_Repository::OPTION;
	public const OPTION_GROUP = 'pwai_settings';
	public const MENU_SLUG    = 'pwai-settings';

	/**
	 * Setting defaults configuration.
	 *
	 * @var array<string, mixed>
	 */
	private const DEFAULTS = Settings_Repository::DEFAULTS;

	/**
	 * Guard against duplicate multilingual saves when sanitize_option fires twice.
	 *
	 * @var bool
	 */
	private bool $multilang_saved = false;

	/**
	 * Constructor.
	 *
	 * @param Multilingual_Bridge|null $multilingual Multilingual bridge (null when not available).
	 * @param Core_AI_Service          $core_ai      WordPress Core AI service.
	 * @param Settings_Repository      $settings     Settings repository.
	 */
	public function __construct(
		private readonly ?Multilingual_Bridge $multilingual,
		private readonly Core_AI_Service $core_ai,
		private readonly Settings_Repository $settings,
	) {}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'maybe_migrate_from_acf' ), 5 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_menu', array( $this, 'register_options_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_render_admin_ui' ) );
		add_action( 'update_option_' . self::OPTION_NAME, array( $this, 'clean_stale_url_content' ), 10, 0 );
	}

	/**
	 * Register native options page.
	 *
	 * @return void
	 */
	public function register_options_page(): void {
		add_options_page(
			__( 'AI Settings', 'presswow-ai' ),
			__( 'PressWOW AI', 'presswow-ai' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the native settings option.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::DEFAULTS,
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Migrate legacy ACF options once.
	 *
	 * @return void
	 */
	public function maybe_migrate_from_acf(): void {
		if ( wp_doing_ajax() ) {
			return;
		}

		$this->settings->migrate_legacy();
	}

	/**
	 * Enqueue admin assets and pass configuration on the settings page.
	 *
	 * @param mixed $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function maybe_render_admin_ui( mixed $hook_suffix = '' ): void {
		if ( ! is_string( $hook_suffix ) || 'settings_page_pwai-settings' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'pwai-admin',
			PWAI_URL . 'assets/js/pwai-admin.js',
			array( 'jquery' ),
			PWAI_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_enqueue_style(
			'pwai-admin',
			PWAI_URL . 'assets/css/pwai-admin.css',
			array( 'wp-theme' ),
			PWAI_VERSION
		);

		$languages       = array();
		$language_values = array();
		$url_content     = array();

		if ( null !== $this->multilingual && $this->multilingual->is_active() ) {
			$languages       = $this->multilingual->get_languages();
			$language_values = $this->multilingual->get_all_language_values();

			foreach ( $languages as $lang ) {
				$url_content[ $lang['slug'] ] = $this->settings->url_content( $lang['slug'] );
			}
		} else {
			$url_content[''] = $this->settings->url_content();
		}

		$field_labels = $this->get_context_field_labels();

		wp_localize_script(
			'pwai-admin',
			'pwaiAdmin',
			array(
				'restUrl'          => rest_url( 'pwai/v1/' ),
				'nonce'            => wp_create_nonce( 'wp_rest' ),
				'langNonce'        => wp_create_nonce( 'pwai_save_multilang' ),
				'hasApiKey'        => $this->core_ai->is_text_generation_available(),
				'selectedProvider' => $this->settings->string( 'ai_provider' ),
				'selectedModel'    => $this->settings->string( 'ai_model' ),
				'languages'        => $languages,
				'languageValues'   => $language_values,
				'urlContent'       => $url_content,
				'fields'           => array_keys( $field_labels ),
				'fieldLabels'      => $field_labels,
				'i18n'             => array(
					'generate'                 => __( 'Generate', 'presswow-ai' ),
					'generateAll'              => __( 'Generate All Context', 'presswow-ai' ),
					'generating'               => __( 'Generating...', 'presswow-ai' ),
					'undo'                     => __( 'Undo', 'presswow-ai' ),
					'undone'                   => __( 'Reverted.', 'presswow-ai' ),
					'error'                    => __( 'Generation failed: ', 'presswow-ai' ),
					'addUrl'                   => __( 'Add URL', 'presswow-ai' ),
					'removeUrl'                => __( 'Remove', 'presswow-ai' ),
					'progressFetching'         => __( 'Fetching website content...', 'presswow-ai' ),
					'progressAnalyzing'        => __( 'Analyzing content with AI...', 'presswow-ai' ),
					'progressGenerating'       => __( 'Generating context fields...', 'presswow-ai' ),
					'progressAlmost'           => __( 'Almost done...', 'presswow-ai' ),
					'noContent'                => __( 'No content was generated.', 'presswow-ai' ),
					'savedProviderUnavailable' => __( 'The saved provider is no longer available in WordPress Core. PressWOW will fall back to Core default selection until you save an available provider.', 'presswow-ai' ),
					'savedModelUnavailable'    => __( 'The saved model is no longer available for this provider. PressWOW will fall back to Core default selection until you save an available model.', 'presswow-ai' ),
					'fetchAll'                 => __( 'Fetch All URLs', 'presswow-ai' ),
					'fetching'                 => __( 'Fetching...', 'presswow-ai' ),
					'notFetched'               => __( 'Not fetched', 'presswow-ai' ),
					'fetchError'               => __( 'Fetch failed: ', 'presswow-ai' ),
					'showPreview'              => __( 'Preview', 'presswow-ai' ),
					'hidePreview'              => __( 'Hide', 'presswow-ai' ),
				),
			)
		);
	}

	/**
	 * Render settings page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'presswow-ai' ) );
		}

		$settings        = $this->settings->all();
		$languages       = null !== $this->multilingual && $this->multilingual->is_active() ? $this->multilingual->get_languages() : array();
		$language_values = null !== $this->multilingual && array() !== $languages ? $this->multilingual->get_all_language_values() : array();
		$active_tab      = $this->get_active_tab();
		?>
		<div class="wrap pwai-settings">
			<h1><?php esc_html_e( 'AI Settings', 'presswow-ai' ); ?></h1>
		<?php $this->render_tabs( $active_tab ); ?>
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
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[use_seo_audiences]" value="1" <?php checked( (bool) $settings['use_seo_audiences'] ); ?> />
		<?php esc_html_e( 'Use PressWOW SEO audiences when available', 'presswow-ai' ); ?>
									</label>
								</td>
							</tr>
						</table>
		<?php
		if ( ! empty( $languages ) ) {
			foreach ( $languages as $language ) {
				$slug   = sanitize_key( $language['slug'] );
				$values = $language_values[ $slug ] ?? array();

				$this->render_context_section(
					$slug,
					(string) $language['name'],
					array_merge( self::DEFAULTS, $values ),
					'pwai_lang[' . $slug . ']'
				);
			}
		} else {
			$this->render_context_section( '', __( 'Default Context', 'presswow-ai' ), $settings, self::OPTION_NAME );
		}
		?>
					</div>

					<div class="pwai-tab-panel" id="pwai-tab-urls"<?php echo 'urls' !== $active_tab ? ' hidden' : ''; ?>>
						<h2><?php esc_html_e( 'Example URLs', 'presswow-ai' ); ?></h2>
		<?php
		if ( ! empty( $languages ) ) {
			foreach ( $languages as $language ) {
				$slug   = sanitize_key( $language['slug'] );
				$values = $language_values[ $slug ] ?? array();

				$this->render_urls_section(
					$slug,
					$values['example_urls'] ?? array(),
					'pwai_lang[' . $slug . '][example_urls]',
					(string) $language['name']
				);
			}
		} else {
			$this->render_urls_section( '', $settings['example_urls'], self::OPTION_NAME . '[example_urls]' );
		}
		?>
					</div>

		<?php submit_button( __( 'Save Settings', 'presswow-ai' ) ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Get the active settings tab.
	 *
	 * @return string
	 */
	private function get_active_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab state.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'api';

		return in_array( $tab, array( 'api', 'context', 'urls' ), true ) ? $tab : 'api';
	}

	/**
	 * Render settings tab navigation.
	 *
	 * @param string $active_tab Active tab slug.
	 * @return void
	 */
	private function render_tabs( string $active_tab ): void {
		$tabs = array(
			'api'     => __( 'AI Providers', 'presswow-ai' ),
			'context' => __( 'AI Context', 'presswow-ai' ),
			'urls'    => __( 'Example URLs', 'presswow-ai' ),
		);

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			$url   = add_query_arg(
				array(
					'page' => self::MENU_SLUG,
					'tab'  => $slug,
				),
				admin_url( 'options-general.php' )
			);
			$class = $active_tab === $slug ? 'nav-tab nav-tab-active' : 'nav-tab';

			printf(
				'<a href="%s" class="%s"%s>%s</a>',
				esc_url( $url ),
				esc_attr( $class ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static aria-current attribute string.
				$active_tab === $slug ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Sanitize settings.
	 *
	 * @param mixed $input Raw settings.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input ): array {
		$this->save_multilang_fields();

		return $this->settings->sanitize( $input );
	}

	/**
	 * Render Core connector status guidance.
	 *
	 * @return void
	 */
	private function render_connector_panel(): void {
		$connectors_url = admin_url( 'options-connectors.php' );
		?>
		<p>
		<?php esc_html_e( 'PressWOW AI uses WordPress Core AI and Connectors. Configure provider credentials in Core, then PressWOW will use any Core AI provider that supports text generation.', 'presswow-ai' ); ?>
		</p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( $connectors_url ); ?>">
		<?php esc_html_e( 'Open WordPress Connectors', 'presswow-ai' ); ?>
			</a>
		</p>
		<?php $this->render_ai_model_selection(); ?>
		<?php if ( ! $this->core_ai->is_text_generation_available() ) : ?>
			<p class="description">
			<?php esc_html_e( 'AI generation controls appear after WordPress Core reports that text generation is available.', 'presswow-ai' ); ?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render provider and model selectors.
	 *
	 * @return void
	 */
	private function render_ai_model_selection(): void {
		$settings          = $this->settings->all();
		$selected_provider = (string) $settings['ai_provider'];
		$selected_model    = (string) $settings['ai_model'];
		$model_data        = $this->core_ai->get_available_text_models();
		$providers         = is_wp_error( $model_data ) ? array() : $model_data['providers'];
		$warnings          = is_wp_error( $model_data ) ? array( $model_data->get_error_message() ) : $model_data['warnings'];
		$provider_ids      = wp_list_pluck( $providers, 'id' );
		$model_available   = false;

		foreach ( $providers as $provider ) {
			if ( $provider['id'] !== $selected_provider ) {
				continue;
			}

			foreach ( $provider['models'] as $model ) {
				if ( $model['id'] === $selected_model ) {
					$model_available = true;
					break 2;
				}
			}
		}
		?>
		<table class="form-table pwai-ai-selection" role="presentation">
			<tr>
				<th scope="row"><label for="pwai-ai-provider"><?php esc_html_e( 'AI Provider', 'presswow-ai' ); ?></label></th>
				<td>
					<select id="pwai-ai-provider" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_provider]">
						<option value=""><?php esc_html_e( 'Use WordPress Core default', 'presswow-ai' ); ?></option>
		<?php foreach ( $providers as $provider ) : ?>
							<option value="<?php echo esc_attr( $provider['id'] ); ?>" <?php selected( $selected_provider, $provider['id'] ); ?>>
			<?php echo esc_html( $provider['name'] ); ?>
							</option>
						<?php endforeach; ?>
		<?php if ( '' !== $selected_provider && ! in_array( $selected_provider, $provider_ids, true ) ) : ?>
							<option value="<?php echo esc_attr( $selected_provider ); ?>" selected>
			<?php
			printf(
									/* translators: %s: saved provider ID. */
				esc_html__( '%s - unavailable', 'presswow-ai' ),
				esc_html( $selected_provider )
			);
			?>
							</option>
						<?php endif; ?>
					</select>
		<?php if ( '' !== $selected_provider && ! in_array( $selected_provider, $provider_ids, true ) ) : ?>
						<div class="notice notice-warning inline pwai-model-warning"><p><?php esc_html_e( 'This saved provider is no longer available. PressWOW falls back to the WordPress Core default until you save an available provider.', 'presswow-ai' ); ?></p></div>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pwai-ai-model"><?php esc_html_e( 'AI Model', 'presswow-ai' ); ?></label></th>
				<td>
					<select id="pwai-ai-model" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_model]">
						<option value="" data-provider=""><?php esc_html_e( 'Use provider default', 'presswow-ai' ); ?></option>
		<?php foreach ( $providers as $provider ) : ?>
			<?php foreach ( $provider['models'] as $model ) : ?>
								<option
									value="<?php echo esc_attr( $model['id'] ); ?>"
									data-provider="<?php echo esc_attr( $provider['id'] ); ?>"
				<?php selected( $selected_provider === $provider['id'] && $selected_model === $model['id'] ); ?>
								>
				<?php echo esc_html( $model['name'] ); ?>
								</option>
							<?php endforeach; ?>
						<?php endforeach; ?>
		<?php if ( '' !== $selected_provider && '' !== $selected_model && ! $model_available ) : ?>
							<option value="<?php echo esc_attr( $selected_model ); ?>" data-provider="<?php echo esc_attr( $selected_provider ); ?>" selected>
			<?php
			printf(
									/* translators: %s: saved model ID. */
				esc_html__( '%s - unavailable', 'presswow-ai' ),
				esc_html( $selected_model )
			);
			?>
							</option>
						<?php endif; ?>
					</select>
		<?php if ( '' !== $selected_provider && '' !== $selected_model && ! $model_available ) : ?>
						<div class="notice notice-warning inline pwai-model-warning"><p><?php esc_html_e( 'This saved model is no longer available for the saved provider.', 'presswow-ai' ); ?></p></div>
					<?php endif; ?>
		<?php if ( array() === $providers ) : ?>
						<div class="notice notice-warning inline pwai-model-warning"><p><?php esc_html_e( 'No configured Core AI provider currently exposes text-generation models.', 'presswow-ai' ); ?></p></div>
					<?php endif; ?>
		<?php foreach ( $warnings as $warning ) : ?>
						<div class="notice notice-warning inline pwai-model-warning"><p><?php echo esc_html( $warning ); ?></p></div>
					<?php endforeach; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Render the context textareas.
	 *
	 * @param string               $language_slug Language slug or empty string.
	 * @param string               $heading       Section heading.
	 * @param array<string, mixed> $values        Field values.
	 * @param string               $name_prefix   Input name prefix.
	 * @return void
	 */
	private function render_context_section( string $language_slug, string $heading, array $values, string $name_prefix ): void {
		$fields      = $this->get_context_field_labels();
		$has_api_key = $this->core_ai->is_text_generation_available();
		?>
		<div class="postbox pwai-lang-section pwai-context-section" data-lang="<?php echo esc_attr( $language_slug ); ?>">
			<div class="postbox-header"><h2 class="pwai-lang-section__heading"><?php echo esc_html( $heading ); ?></h2></div>
			<div class="inside">
		<?php foreach ( $fields as $key => $label ) : ?>
				<div class="pwai-lang-field">
					<label class="pwai-lang-field__label" for="<?php echo esc_attr( 'pwai-' . $language_slug . '-' . $key ); ?>">
			<?php echo esc_html( $label ); ?>
					</label>
					<textarea
						id="<?php echo esc_attr( 'pwai-' . $language_slug . '-' . $key ); ?>"
						class="large-text pwai-lang-field__textarea"
						rows="4"
						name="<?php echo esc_attr( $name_prefix ); ?>[<?php echo esc_attr( $key ); ?>]"
						data-field="<?php echo esc_attr( $key ); ?>"
					><?php echo esc_textarea( (string) ( $values[ $key ] ?? '' ) ); ?></textarea>
			<?php if ( $has_api_key ) : ?>
						<button type="button" class="button pwai-generate-btn" data-field="<?php echo esc_attr( $key ); ?>" data-language="<?php echo esc_attr( $language_slug ); ?>">
				<?php esc_html_e( 'Generate', 'presswow-ai' ); ?>
						</button>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		<?php if ( $has_api_key ) : ?>
				<div class="pwai-generate-all-wrap">
					<button type="button" class="button button-primary pwai-generate-all-btn" data-language="<?php echo esc_attr( $language_slug ); ?>">
			<?php esc_html_e( 'Generate All Context', 'presswow-ai' ); ?>
					</button>
				</div>
			<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render URL repeater-like rows.
	 *
	 * @param string $language_slug Language slug or empty string.
	 * @param mixed  $raw_urls      Stored URL rows.
	 * @param string $name_prefix   Input name prefix.
	 * @param string $heading       Section heading.
	 * @return void
	 */
	private function render_urls_section( string $language_slug, mixed $raw_urls, string $name_prefix, string $heading = '' ): void {
		$urls        = $this->settings->extract_urls( $raw_urls );
		$url_content = $this->settings->url_content( $language_slug );
		$heading     = '' !== $heading ? $heading : __( 'Default URLs', 'presswow-ai' );

		if ( array() === $urls ) {
			$urls[] = '';
		}
		?>
		<div class="postbox pwai-lang-section pwai-url-section" data-lang="<?php echo esc_attr( $language_slug ); ?>">
			<div class="postbox-header"><h2 class="pwai-lang-section__heading"><?php echo esc_html( $heading ); ?></h2></div>
			<div class="inside">
			<div class="pwai-url-list" data-name-prefix="<?php echo esc_attr( $name_prefix ); ?>">
		<?php foreach ( $urls as $url ) : ?>
			<?php $this->render_url_row( $url, $url_content[ $url ] ?? null, $name_prefix ); ?>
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

	/**
	 * Render one URL row.
	 *
	 * @param string     $url          URL value.
	 * @param mixed      $content_data Stored content metadata.
	 * @param string     $name_prefix  Input name prefix.
	 * @return void
	 */
	private function render_url_row( string $url, mixed $content_data, string $name_prefix ): void {
		$fetched_at = is_array( $content_data ) && ! empty( $content_data['fetched_at'] ) ? (string) $content_data['fetched_at'] : '';
		$text       = is_array( $content_data ) && ! empty( $content_data['text'] ) ? (string) $content_data['text'] : '';
		?>
		<div class="pwai-url-row">
			<div class="pwai-url-row__inputs">
				<input type="url" class="regular-text" name="<?php echo esc_attr( $name_prefix ); ?>[]" value="<?php echo esc_url( $url ); ?>" placeholder="https://" />
				<button type="button" class="button pwai-url-remove"><?php esc_html_e( 'Remove', 'presswow-ai' ); ?></button>
				<div class="notice inline pwai-url-status <?php echo '' !== $fetched_at ? 'notice-success pwai-url-status--fetched' : 'notice-info pwai-url-status--pending'; ?>" role="status">
					<p><?php echo '' !== $fetched_at ? esc_html( $fetched_at ) : esc_html__( 'Not fetched', 'presswow-ai' ); ?></p>
				</div>
			</div>
			<div class="pwai-url-preview" <?php echo '' === $text ? 'style="display:none;"' : ''; ?>>
				<a href="#" class="pwai-url-preview__toggle"><?php esc_html_e( 'Preview', 'presswow-ai' ); ?></a>
				<textarea class="pwai-url-preview__text" rows="6" readonly style="display:none;"><?php echo esc_textarea( $text ); ?></textarea>
			</div>
		</div>
		<?php
	}

	/**
	 * Return the localized labels for the six AI context fields.
	 *
	 * @return array<string, string>
	 */
	private function get_context_field_labels(): array {
		return array(
			'audience'    => __( 'Audience', 'presswow-ai' ),
			'identity'    => __( 'Identity', 'presswow-ai' ),
			'brand_voice' => __( 'Brand Voice', 'presswow-ai' ),
			'key_terms'   => __( 'Key Terms', 'presswow-ai' ),
			'offerings'   => __( 'Offerings', 'presswow-ai' ),
			'anti_voice'  => __( 'Anti-Voice', 'presswow-ai' ),
		);
	}

	/**
	 * Save per-language field values on native settings submit.
	 *
	 * @return void
	 */
	public function save_multilang_fields(): void {
		if ( $this->multilang_saved ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( null === $this->multilingual || ! $this->multilingual->is_active() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only request shape check; nonce verified below.
		$option_page = isset( $_POST['option_page'] ) && is_string( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : '';
		if ( self::OPTION_GROUP !== $option_page ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only check; nonce verified below.
		if ( ! isset( $_POST['pwai_lang'] ) || ! is_array( $_POST['pwai_lang'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce value verified via wp_verify_nonce().
		$nonce = isset( $_POST['_pwai_lang_nonce'] ) && is_string( $_POST['_pwai_lang_nonce'] ) ? wp_unslash( $_POST['_pwai_lang_nonce'] ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'pwai_save_multilang' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above via _pwai_lang_nonce. Sanitized in save_all_language_values().
		$raw_lang = wp_unslash( $_POST['pwai_lang'] );
		if ( ! is_array( $raw_lang ) ) {
			return;
		}

		$this->multilang_saved = true;
		$this->multilingual->save_all_language_values( $raw_lang );
	}

	/**
	 * Clean stale stored URL content after native settings save.
	 *
	 * Only runs in neutral mode. The multilingual path handles cleanup inside
	 * Multilingual_Bridge::save_all_language_values().
	 *
	 * @return void
	 */
	public function clean_stale_url_content(): void {
		if ( null !== $this->multilingual && $this->multilingual->is_active() ) {
			return;
		}

		$this->settings->prune_url_content( $this->settings->array( 'example_urls' ) );
	}
}
