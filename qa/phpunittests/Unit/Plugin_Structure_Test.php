<?php
/**
 * Plugin-specific boot, uninstall, and release-configuration smoke tests.
 *
 * Shared Plugin_Kernel and Console_Update_Client contracts are verified centrally
 * in workspace root `scripts/tests/plugin-kernel-test.php`.
 *
 * @package PressWOW\AI\Tests
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Plugin_Structure_Test extends TestCase {
	public function test_release_config_excludes_plugin_specific_non_runtime_files(): void {
		$config = require dirname( __DIR__, 3 ) . '/bin/build-config.php';

		self::assertIsArray( $config );
		self::assertContains( 'phpunit-multilanguage.xml.dist', $config['extra_release_exclusions'] ?? array() );
	}

	public function test_entry_file_defines_constants_wires_kernel_hooks_and_exposes_public_helpers(): void {
		$plugin_dir = dirname( __DIR__, 3 );
		$probe      = sprintf(
			<<<'PHP'
declare( strict_types=1 );
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['actions'] = array();
$GLOBALS['lifecycle'] = 0;
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return 'https://example.test/wp-content/plugins/presswow-ai/'; }
function plugin_basename( string $file ): string { return 'presswow-ai/' . basename( $file ); }
function add_action( string $hook, callable $callback ): void { $GLOBALS['actions'][ $hook ][] = $callback; }
function register_activation_hook( string $file, callable $callback ): void { ++$GLOBALS['lifecycle']; }
function register_deactivation_hook( string $file, callable $callback ): void { ++$GLOBALS['lifecycle']; }
require %s;
$ok = defined( 'PWAI_VERSION' ) && defined( 'PWAI_FILE' ) && defined( 'PWAI_PATH' ) && defined( 'PWAI_URL' ) && defined( 'PWAI_BASENAME' )
	&& 1 === count( $GLOBALS['actions']['plugins_loaded'] ?? array() )
	&& 1 === count( $GLOBALS['actions']['init'] ?? array() )
	&& 0 === $GLOBALS['lifecycle']
	&& function_exists( 'pwai_generate' )
	&& function_exists( 'pwai_get_template_from_path' )
	&& function_exists( 'pwai_render_field_button' );
exit( $ok ? 0 : 1 );
PHP,
			var_export( $plugin_dir . '/presswow-ai.php', true )
		);

		$this->assert_probe_exits_zero( $probe );
	}

	public function test_uninstall_guards_direct_access_and_cleans_multisite_blogs(): void {
		$uninstall_file = var_export( dirname( __DIR__, 3 ) . '/uninstall.php', true );

		$guard_probe = sprintf(
			'declare( strict_types=1 ); $GLOBALS["deleted"] = array(); function is_multisite(): bool { $GLOBALS["deleted"][] = "x"; return false; } function delete_option( string $n ): bool { $GLOBALS["deleted"][] = $n; return true; } require %s; exit( array() === $GLOBALS["deleted"] ? 0 : 1 );',
			$uninstall_file
		);
		$this->assert_probe_exits_zero( $guard_probe );

		$multisite_probe = sprintf(
			<<<'PHP'
declare( strict_types=1 );
define( 'WP_UNINSTALL_PLUGIN', 'presswow-ai/presswow-ai.php' );
$GLOBALS['blog']  = 1;
$GLOBALS['stack'] = array();
$GLOBALS['opts']  = array(
	1 => array( 'pwai_settings' => array(), 'pwai_url_content' => array(), 'pwai_url_content_de' => array(), 'options_identity_de' => 'DE', '_transient_pwai_x' => '1', 'blogname' => 'Site 1' ),
	2 => array( 'pwai_settings' => array(), 'options_audience_en' => 'EN', 'blogname' => 'Site 2' ),
);
$wpdb = new class() {
	public string $options = 'wp_options';
	public function esc_like( string $t ): string { return $t; }
	public function prepare( string $q, mixed ...$a ): array { return $a; }
	public function get_col( array $patterns ): array {
		$hits = array();
		foreach ( array_keys( $GLOBALS['opts'][ $GLOBALS['blog'] ] ?? array() ) as $name ) {
			foreach ( $patterns as $pattern ) {
				if ( str_starts_with( $name, rtrim( (string) $pattern, '%%' ) ) ) { $hits[] = $name; break; }
			}
		}
		return $hits;
	}
};
function is_multisite(): bool { return true; }
function get_sites( array $args = array() ): array { return array( 1, 2 ); }
function switch_to_blog( int $id ): void { $GLOBALS['stack'][] = $GLOBALS['blog']; $GLOBALS['blog'] = $id; }
function restore_current_blog(): void { $GLOBALS['blog'] = array_pop( $GLOBALS['stack'] ); }
function delete_option( string $n ): bool { unset( $GLOBALS['opts'][ $GLOBALS['blog'] ][ $n ] ); return true; }
require %s;
exit( 1 === $GLOBALS['blog'] && array() === $GLOBALS['stack'] && array( 'blogname' => 'Site 1' ) === $GLOBALS['opts'][1] && array( 'blogname' => 'Site 2' ) === $GLOBALS['opts'][2] ? 0 : 1 );
PHP,
			$uninstall_file
		);
		$this->assert_probe_exits_zero( $multisite_probe );
	}

	private function assert_probe_exits_zero( string $probe ): void {
		$output = array();
		$code   = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe ) . ' 2>&1', $output, $code );

		self::assertSame( 0, $code, implode( "\n", $output ) );
	}
}
