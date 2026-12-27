# Testing

## Suites and Tooling Notes

PressWOW AI runs standard workspace PHP, Node, and browser gates across `qa/phpunittests` (`composer test:unit`), `tests/phpunit` (`composer test:integration`), `composer test`, Jest (`tests/js`), and Playwright (`tests/e2e`, plus `npm run test:e2e:multilingual`).

Plugin-specific tooling and test design decisions:

- `composer.json` uses `@validate:composer` with `--no-check-publish --no-check-lock --no-check-version`.
- `npm run test:php` compiles the Gutenberg bundle (`npm run build`) before starting wp-env because block-editor integration tests fail intentionally when `build/pwai-gutenberg/index.asset.php` is absent.
- `phpcs.xml.dist` excludes `WordPress.Files.FileName` for PSR-4 filenames, enables `WordPress.WP.I18n` for text domain `'presswow-ai'`, and checks `uninstall.php`.
- `phpstan.neon.dist` runs level 6 with `treatPhpDocTypesAsCertain: false`, analyses `uninstall.php`, and uses two stub files under `qa/phpstan-stubs/`: `multilingual-providers.stub` and `plugin-constants.stub` (WP 7.2 AI APIs come from `php-stubs/wordpress-stubs`).
- `npm run lint:js` enforces `--max-warnings=0`; Jest covers provider/model filtering, example URL rows/previews, and field-generation requests while ignoring `<rootDir>/.wp-env-home/`.
- Core AI HTTP calls and external URL fetches are stubbed deterministically per layer: `qa/phpunittests/support/core-ai-stub.php` for pure unit tests, `tests/support/ai-client-stub.php` and `tests/support/test-ai-provider.php` for PHPUnit WordPress integration tests, and `tests/e2e/mu-plugins/pwai-e2e-helper.php` for Playwright. Multilingual behavior tests run against real Polylang and PressWOW Multi-Language checkouts rather than provider stubs.
- `qa/phpunittests` covers `Plugin_Structure_Test` (bootstrap, `pwai_load_autoloader(): bool`, missing-client fail-safe, and single-site/Multisite `uninstall.php` subprocess probes), `Console_Update_Client_Test`, prompt template resolution (nullable `max_tokens` inheritance, `<system>` tag injection, single-pass `strtr()`), `Multilingual_Bridge_Test` (including superglobal guards), and local Core AI availability memoization without loading WordPress.
- `tests/phpunit` covers `AbilitiesIntegrationTest` and `RestIntegrationTest` (including attachment type and capability checks on `image`), `InfrastructureIntegrationTest` (request-audience deferral, `Plugin::init()` idempotency, `get_service()` side-effect freedom, `uninstall.php` DB cleanup, `PressWOW AI` menu label, inline-free `Quick_Edit` template), `Core_AI_Service_Test`, `ContentFetcherIntegrationTest` (`redirection => 0`, `reject_unsafe_urls => true`, `try/finally` hook removal, bracketed IPv6 checks, single DNS lookup per URL), `SettingsRepositoryIntegrationTest` (`wp_prime_option_caches()` + sentinel `null` fallback, autoloaded migration flag, batched URL content priming), `SettingsIntegrationTest` (single `save_multilang_fields` execution, AJAX migration skip), `Multilingual_Bridge_Test`, prompt/placeholder pipelines, and lazy `local` failure debug metadata.

## Multilingual Provider Feature Matrix

| Feature / scenario | Shared or provider-specific | Polylang only | PressWOW Multi-Language only |
| --- | --- | --- | --- |
| Provider exclusivity assertion | Shared | Required | Required |
| Normalized language records, names, flags, current language, and default language | Shared | Required | Required |
| Provider-defined non-default request context selects matching AI settings | Shared | Required | Required |
| Per-language AI context fields and explicitly cleared translations | Shared | Required | Required |
| Per-language example URLs and fetched URL content | Shared | Required | Required |
| Copy settings, example URLs, and fetched content, including clearing an empty source | Shared | Required | Required |
| Assigned post language selects matching AI context and generated URL content | Shared | Required | Required |
| Attachment language resolution selects matching AI context | Shared | Required | Required |
| Default post language selects default AI context | Shared | Required | Required |
| Unknown language rejection before AI calls, fetches, or writes | Shared | Required | Required |
| Integrated mode uses language settings without creating translation siblings | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |

Polylang has no integrated content mode, so that additive scenario is not applicable there. `tests/.presswow-multilanguage-consumer` enables the shared multilingual matrix runner (`bin/run-multilingual-provider-matrix.sh` and `bin/run-multilingual-wp-env-adapter.sh`). Set `PWMLANG_PLUGIN_PATH` locally if PressWOW Multi-Language is outside the sibling checkout; CI uses `PWMLANG_TEST_REF` and `PW_GITHUB_TOKEN`. No custom frontend theme is required because E2E coverage is admin-only.

## wp-env Ports and Locking

- Development environment (`.wp-env.json`): port `8958`.
- Test and matrix environment (`.wp-env.test.json`): port `8959`, mapping `tests/e2e/mu-plugins` into mu-plugins.

Run Docker-backed commands sequentially through `~/projects/presswow/plugins/scripts/with-wp-env-lock` from the plugin directory (`KEEP_WP_ENV=1` keeps containers running).

## Packaging Exceptions

`bin/build-config.php` excludes `phpunit-multilingual.xml.dist` in addition to shared workspace exclusions.
