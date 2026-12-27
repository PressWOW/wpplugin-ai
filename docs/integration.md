# Integration

PressWOW AI provides guarded PHP functions, template/placeholder/integration hooks, a Gutenberg button component, REST routes, and WordPress 7.2 Abilities. Guard PHP calls with `defined( 'PWAI_VERSION' )` and `function_exists()`; internal services, prompt classes, and option keys are not public contracts.

## Constants and Native Updates

| Constant | Purpose |
| --- | --- |
| `PWAI_VERSION` | Active plugin version and availability check |
| `PWAI_FILE` | Plugin entry file path |
| `PWAI_PATH` | Plugin directory path |
| `PWAI_URL` | Plugin directory URL |
| `PWAI_BASENAME` | WordPress plugin basename |

The plugin header declares `Update URI: https://console.presswow.com/plugins/presswow-ai`. Consuming installations define `PW_CONSOLE_USER` and `PW_CONSOLE_LICENSE` in `wp-config.php`; requests authenticate over HTTPS against `console.presswow.com` with redirect blocking and SHA-256 verification.

## PHP Functions

### `pwai_generate( array $args ): string|WP_Error`

Runs the generation pipeline using prompt precedence `template_path`, then `template`, then `prompt`:

| Key | Type | Notes |
| --- | --- | --- |
| `template_path` | `string` | Slash-prefixed path relative to `WP_CONTENT_DIR`, without `.md`; must resolve inside `wp-content/plugins` or `wp-content/themes` |
| `template` | `string` | Registered template slug (builtin or via `pwai_register_templates`) |
| `prompt` | `string` | Instruction text paired with a named template or passed to a default template |
| `context` | `array` | Reserved keys: `post_id` and `language`; any other key overrides matching requested placeholders (empty `audience` override does not clear resolved audience) |
| `target` | `array` | Storage target (`return`, `option` -> sanitized `options_{key}` [`manage_options`, `autoload => false`, legacy ACF options-page naming], `post_meta` [`edit_post`], `user_meta` [`edit_user`]); omit to return text only |
| `image` | `int` | Optional image attachment ID (prefers `medium` intermediate on disk) |

### `pwai_get_template_from_path( string $template_path ): PressWOW\AI\Prompts\Prompt_Template|WP_Error`

Validates and parses an external Markdown template without global registration, returning `pwai_invalid_template_path`, `pwai_template_not_found`, or `pwai_template_path_not_allowed` on invalid input.

### `pwai_render_field_button( array $args ): void`

Renders an admin `.pwai-field-btn` control when Core AI credentials exist. Requires `target` (CSS selector) and one prompt source (`template_path` > `template` > `prompt`); accepts `post_id` (`int|numeric string`) and optional `image` attachment ID.

## Hooks and Filters

| Hook | Type | Signature / Payload | Notes |
| --- | --- | --- | --- |
| `pwai_register_templates` | Action | `fn( PressWOW\AI\Prompts\Template_Registry $registry ): void` | Fires once when built-in templates load; attach by `plugins_loaded`. Use `register_file()` with an absolute `.md` path (preferred cross-plugin alternative is passing `template_path` directly). |
| `pwai_register_placeholders` | Filter | `fn( array $callbacks ): array` | Keyed by lowercase snake_case name (`^[a-z][a-z0-9_]*$`, without `%`). Callback receives `{ key, post_id, language, caller_context, resolved_context, requested_placeholders }` and returns `string\|int\|float\|bool\|null\|WP_Error`. Runs lazily only for placeholders present in the composed prompt. |
| `pwai_register_integrations` | Filter | `fn( array $integrations ): array` | Collects `PressWOW\AI\Integrations\Integration_Interface` objects on `admin_init` when text generation is available. `is_active()` detects context; `register_hooks()` connects hooks. |
| `pwai_request_timeout` | Filter | `fn( float $timeout, array $config_overrides ): float` | Filters non-negative `RequestOptions` timeout in seconds passed to Core AI (default `120.0`). |

## Bulk Edit and Gutenberg Integrations

- **PressWOW Bulk Edit**: `Integrations\Bulk_Edit` listens on `pwbulk_after_field_input`. External `meta` fields registered with `pwbulk_register_fields` opt in with `'ai' => true` and `'ai_template_path'` (preferred) or `'ai_prompt'`.
- **Gutenberg Editor**: `Integrations\Block_Editor` enqueues script handle `pwai-gutenberg` on `enqueue_block_editor_assets` priority `5` whenever an AI provider is configured, exposing `window.pwai.FieldButton` (props: `postId`, `prompt`, `templatePath`, `onGenerated`, `disabled`). Sibling editor plugins should add `'pwai-gutenberg'` as a script dependency only when `wp_script_is( 'pwai-gutenberg', 'enqueued' )`.

## REST API

All routes use `POST` under namespace `pwai/v1`. Cookie-authenticated browser requests require an `X-WP-Nonce` for `wp_rest`; application passwords use HTTP Basic Auth without a nonce.

| Route | Permission | Parameters | Response |
| --- | --- | --- | --- |
| `/generate` | `manage_options` | `field` (`audience`, `identity`, `brand_voice`, `key_terms`, `offerings`, `anti_voice`, or `all`), optional `language` | `{ value }` for one field or `{ fields }` for `all` |
| `/copy-language` | `manage_options` | `from_lang`, `to_lang` | `{ success: true }` |
| `/fetch-urls` | `manage_options` | `urls` (`string[]`), optional `language` | `{ results: { [url]: { text, fetched_at, error } } }` |
| `/field-generate` | `edit_post` for `post_id`, plus `attachment` type and `read_post` or `edit_post` when `image > 0` | `post_id` (>= 1), `prompt?`, `template?`, `template_path?`, `image?` (>= 0) | `{ value }` |

Error codes include `pwai_invalid_field`, `pwai_polylang_inactive` (retained legacy code meaning neither supported multilingual provider is active), `pwai_invalid_language`, `pwai_missing_prompt`, `pwai_post_not_found`, `pwai_image_not_found`, `pwai_invalid_image_type`, `pwai_json_parse_error`, and `pwai_ai_unavailable`.

## WordPress Abilities API

Registered under category `presswow-ai` (`wp_abilities_api_categories_init` / `wp_abilities_api_init`), both REST-exposed (`meta.public = true`, `meta.show_in_rest = true`):

| Ability | Required Capabilities | Permission | Input Schema (`additionalProperties: false`) | Output Schema | Annotations |
| --- | --- | --- | --- | --- | --- |
| `presswow-ai/get-provider-status` | `manage_options` | `manage_options` | `{}` | `{ ai_available, selected_provider, selected_model, providers: [{ id, name, key_source, provider_registered, provider_configured }] }` (omits `setting_name`) | `readonly`, `idempotent`, non-destructive |
| `presswow-ai/generate-field` | `edit_posts` | `edit_post` for `post_id` (falls back to `edit_posts`), plus `attachment` type and `read_post` or `edit_post` when `image > 0` | `{ post_id (int >= 1), prompt?, template?, template_path?, image? }` | `{ post_id: int, value: string }` | `readonly`, non-destructive, non-idempotent |

## Multilingual Runtime and Settings Storage

PressWOW AI selects one provider at runtime: PressWOW Multi-Language (`pwmlang_get_languages()`, `pwmlang_get_current_language()`, `pwmlang_get_default_language()`, `pwmlang_get_post_language()`) first, Polylang (`pll_languages_list()`, `pll_current_language()`, `pll_default_language()`, `pll_get_post_language()` with parent-post fallback for attachments) second, and unsuffixed neutral options last. Linked and integrated Multi-Language modes share language settings without creating translation siblings.

Option names `pwai_settings`, `options_{field}_{language}`, and `pwai_url_content*` are internal storage: `Settings_Repository` preserves unknown keys, but external code must use the PHP helpers, filters, REST routes, or Abilities API rather than reading options directly.
