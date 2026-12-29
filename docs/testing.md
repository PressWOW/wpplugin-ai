# Testing

## Suites and Tooling Notes

PressWOW AI runs standard workspace PHP, Node, and browser gates across `qa/phpunittests` (`composer test:unit`), `tests/phpunit` (`composer test:integration`), `tests/multilingual` (`composer test:multilingual`), Jest (`tests/js`), and Playwright (`tests/e2e`, plus `pnpm run test:e2e:multilingual`).

Plugin-specific tooling and test design decisions:

- `composer.json` uses `@validate:composer` with `--no-check-publish --no-check-lock --no-check-version`.
- `pnpm run test:php` compiles the Gutenberg bundle (`pnpm run build`) before starting wp-env because block-editor integration tests fail intentionally when `build/pwai-gutenberg/index.asset.php` is absent.
- `phpcs.xml.dist` excludes `WordPress.Files.FileName` for PSR-4 filenames, enables `WordPress.WP.I18n` for text domain `'presswow-ai'`, and checks `uninstall.php`.
- `phpstan.neon.dist` runs level 6 with `treatPhpDocTypesAsCertain: false`, analyses `uninstall.php`, and uses two stub files under `qa/phpstan-stubs/`: `multilingual-providers.stub` (PressWOW Multi-Language helpers only) and `plugin-constants.stub` (WP 7.2 AI APIs come from `php-stubs/wordpress-stubs`).
- `pnpm run lint:js` enforces `--max-warnings=0`; Jest (`tests/js`) runs vanilla ES tests covering provider/model filtering, example URL rows/previews, single/bulk generation with undo, and field-generation requests including bubbling native `input`/`change`/`blur` events, while ignoring `<rootDir>/.wp-env-home/` and wiring `bin/jest-retry-setup.cjs`.
- Core AI HTTP calls and external URL fetches are stubbed deterministically per layer: `qa/phpunittests/support/core-ai-stub.php` for pure unit tests, `tests/support/ai-client-stub.php` and `tests/support/test-ai-provider.php` for PHPUnit WordPress integration tests, and `tests/e2e/mu-plugins/pwai-e2e-helper.php` (including the fast `POST /pwai-test/v1/reset` reset endpoint) for Playwright. Multilingual behavior tests run against a real PressWOW Multi-Language checkout rather than provider stubs.
- `qa/phpunittests` covers `Plugin_Structure_Test` (constants, kernel hook wiring, zero lifecycle hooks, public helpers, release exclusions, and single-site/Multisite `uninstall.php` subprocess probes; shared `Plugin_Kernel` and `Console_Update_Client` behavior is tested centrally in workspace `scripts/tests/plugin-kernel-test.php`), `Prompts/Template_Resolver_Test` (nullable `max_tokens` inheritance, circular-parent depth guard, `<system>` tag injection, single-pass `strtr()`), `Services/Multilingual_Bridge_Test` (PressWOW Multi-Language + neutral fallback and superglobal guards), and `Services/Core_AI_Service_Test` (local Core AI availability memoization and request contracts without loading WordPress).
- `tests/phpunit` covers `AbilitiesIntegrationTest` and `RestIntegrationTest` (including capability, ownership, `pwai_multilingual_inactive`, and real attachment image checks), `InfrastructureIntegrationTest` (lazy service instantiation, `Plugin::init()` idempotency, `uninstall.php` DB cleanup, `PressWOW AI` menu label, inline-free `Quick_Edit` template, zero jQuery dependencies), `ContentFetcherIntegrationTest` (`redirection => 0`, `reject_unsafe_urls => true`, `try/finally` hook removal, bracketed IPv6 and RFC1918/AAAA checks, single DNS lookup per URL via namespaced DNS doubles in `tests/support/curl-spy.php`, 15k truncation), `SettingsRepositoryIntegrationTest` (`wp_prime_option_caches()` + sentinel `null` fallback, `switch_blog` cache invalidation, batched URL content priming), `SettingsIntegrationTest` (single `save_multilang_fields` execution, nonce/capability/superglobal guards, SEO audience XML), `FieldButtonIntegrationTest`, `PromptIntegrationTest`, and `AiPipelineIntegrationTest` (`writing-rules` composition, external path containment, retries, direct `$option_key` targets, `wp_slash()`, multimodal image attachment, and lazy `local` debug metadata).
- `tests/e2e` shares `tests/e2e/helpers.js` (`pageerror` + failed-asset/5xx guards across every spec, `beforeAll` activation, and fast `POST /pwai-test/v1/reset` resets in `beforeEach`) across `admin-settings.spec.js` (settings UI, Quick Edit click/save/reload, Gutenberg `FieldButton` click) and `multilingual-behavior.spec.js` (linked and integrated PressWOW Multi-Language browser flows).

## Multilingual Provider Feature Matrix

| Feature / scenario | Shared or provider-specific | PressWOW Multi-Language only |
| --- | --- | --- |
| Provider exclusivity assertion | Shared | Required |
| Normalized language records, names, flags, current language, and default language | Shared | Required |
| Provider-defined non-default request context selects matching AI settings | Shared | Required |
| Per-language AI context fields and explicitly cleared translations | Shared | Required |
| Per-language example URLs and fetched URL content | Shared | Required |
| Copy settings, example URLs, and fetched content, including clearing an empty source | Shared | Required |
| Assigned post language selects matching AI context and generated URL content | Shared | Required |
| Attachment language resolution selects matching AI context | Shared | Required |
| Default post language selects default AI context | Shared | Required |
| Unknown language rejection before AI calls, fetches, or writes | Shared | Required |
| Integrated mode uses language settings without creating translation siblings | Provider-specific (PressWOW Multi-Language) | Required |

`tests/multilingual/MultiLanguageBehaviorIntegrationTest.php` (run via `phpunit-multilanguage.xml.dist` and `tests/bootstrap-multilingual.php`) and `tests/e2e/multilingual-behavior.spec.js` verify PressWOW AI against a real PressWOW Multi-Language checkout. `tests/.presswow-multilanguage-consumer` enables the shared multilingual matrix runner (`bin/run-multilingual-provider-matrix.sh` and `bin/run-multilingual-wp-env-adapter.sh`). Set `PWMLANG_PLUGIN_PATH` locally if PressWOW Multi-Language is outside the sibling checkout; CI uses `PWMLANG_TEST_REF` and `PW_GITHUB_TOKEN`. No custom frontend theme is required because E2E coverage is admin-only.

## wp-env Ports and Locking

- Development environment (`.wp-env.json`): port `8958`.
- Test and matrix environment (`.wp-env.test.json`): port `8959`, mapping `tests/e2e/mu-plugins` into mu-plugins.

Run Docker-backed commands sequentially through `~/projects/presswow/plugins/scripts/with-wp-env-lock` from the plugin directory (`KEEP_WP_ENV=1` keeps containers running).

## Packaging Exceptions

`bin/build-config.php` excludes `phpunit-multilanguage.xml.dist` in addition to shared workspace exclusions.
