<?php
/**
 * Baseline tests for the plugin testing and release scaffold.
 */

declare( strict_types=1 );

namespace PressWOW\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Plugin_Structure_Test extends TestCase {
	private string $plugin_dir;

	protected function setUp(): void {
		$this->plugin_dir = dirname( __DIR__, 3 );
	}

	public function test_plugin_bootstrap_loads_console_client_when_composer_is_missing(): void {
		$this->run_bootstrap_probe(
			'7.2',
			'PressWOW AI: Please run "composer install" in the plugin directory.',
			'PressWOW AI requires WordPress 7.2 or higher.'
		);
	}

	public function test_plugin_bootstrap_loads_console_client_when_wordpress_requirement_fails(): void {
		$this->run_bootstrap_probe(
			'7.1',
			'PressWOW AI requires WordPress 7.2 or higher.',
			'PressWOW AI: Please run "composer install" in the plugin directory.'
		);
	}

	public function test_missing_console_client_is_fail_safe_and_does_not_autoload_it(): void {
		$fixture   = sys_get_temp_dir() . '/pwai-missing-client-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $this->get_generated_kernel_file(), $generated . '/Plugin_Kernel.php' ) );
		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
define( 'PWAI_FILE', __DIR__ . '/presswow-ai.php' );
define( 'PWAI_PATH', __DIR__ . '/' );
$GLOBALS['filters'] = array();
$GLOBALS['autoload_calls'] = array();
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['filters'][ $hook ] = array( $callback, $priority, $accepted_args ); }
function plugin_basename( string $file ): string { return 'presswow-ai/' . basename( $file ); }
spl_autoload_register( static function ( string $class ): void { $GLOBALS['autoload_calls'][] = $class; throw new RuntimeException( 'Unexpected autoload: ' . $class ); } );
require __DIR__ . '/src/Generated/Plugin_Kernel.php';
$thrown = false;
try {
	PressWOW\AI\Generated\Plugin_Kernel::init_update_checker();
} catch ( Throwable $error ) {
	$thrown = true;
}
exit( ! $thrown && array() === $GLOBALS['autoload_calls'] && array() === $GLOBALS['filters'] ? 0 : 1 );
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$this->remove_directory( $fixture );
		}
	}

	public function test_pwai_load_autoloader_declares_bool_return_type_and_returns_false_when_missing(): void {
		$fixture   = sys_get_temp_dir() . '/pwai-autoloader-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $this->get_main_plugin_file(), $fixture . '/presswow-ai.php' ) );
		self::assertTrue( copy( $this->get_generated_kernel_file(), $generated . '/Plugin_Kernel.php' ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
define( 'ABSPATH', __DIR__ . '/' );
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-ai/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {}
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function esc_html__( string $message, string $domain = '' ): string { return $message; }
require __DIR__ . '/presswow-ai.php';
$reflection = new ReflectionFunction( 'pwai_load_autoloader' );
$returnType = $reflection->getReturnType();
$result = pwai_load_autoloader();
exit(
	$returnType instanceof ReflectionNamedType
	&& 'bool' === $returnType->getName()
	&& false === $result
		? 0
		: 1
);
PHP;

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$this->remove_directory( $fixture );
		}
	}

	public function test_uninstall_exits_when_wp_uninstall_plugin_is_undefined(): void {
		$uninstall_file = $this->plugin_dir . '/uninstall.php';
		self::assertFileExists( $uninstall_file );

		$fixture = sys_get_temp_dir() . '/pwai-uninstall-guard-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( mkdir( $fixture, 0775, true ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
$GLOBALS['deleted'] = array();
function is_multisite(): bool { $GLOBALS['deleted'][] = 'is_multisite'; return false; }
function delete_option( string $name ): bool { $GLOBALS['deleted'][] = $name; return true; }
require __UNINSTALL_FILE__;
exit( array() === $GLOBALS['deleted'] ? 0 : 1 );
PHP;
		$probe = str_replace( '__UNINSTALL_FILE__', var_export( $uninstall_file, true ), $probe );

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$this->remove_directory( $fixture );
		}
	}

	public function test_uninstall_cleans_plugin_options_across_multisite_blogs(): void {
		$uninstall_file = $this->plugin_dir . '/uninstall.php';
		self::assertFileExists( $uninstall_file );

		$fixture = sys_get_temp_dir() . '/pwai-uninstall-ms-' . bin2hex( random_bytes( 6 ) );
		self::assertTrue( mkdir( $fixture, 0775, true ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
define( 'WP_UNINSTALL_PLUGIN', 'presswow-ai/presswow-ai.php' );
$GLOBALS['current_blog'] = 1;
$GLOBALS['blog_stack']   = array();
$GLOBALS['site_options'] = array(
	1 => array(
		'pwai_settings'            => array( 'identity' => 'Site 1' ),
		'pwai_legacy_migrated'     => '1',
		'pwai_needs_acf_sync'      => '1',
		'pwai_url_content'         => array( 'https://example.org' => array( 'text' => 'One' ) ),
		'pwai_url_content_de'      => array( 'https://example.org/de' => array( 'text' => 'Eins' ) ),
		'options_identity_de'      => 'Identität 1',
		'options_example_urls_de'  => array( array( 'url' => 'https://example.org/de' ) ),
		'_transient_pwai_probe'    => 'tmp',
		'blogname'                 => 'Site 1 Name',
	),
	2 => array(
		'pwai_settings'         => array( 'identity' => 'Site 2' ),
		'pwai_legacy_migrated'  => '1',
		'options_audience_en'   => 'Site 2 Audience',
		'blogname'              => 'Site 2 Name',
	),
);
$wpdb = new class() {
	public string $options = 'wp_options';
	public function esc_like( string $text ): string { return $text; }
	public function prepare( string $query, mixed ...$args ): array { return $args; }
	public function get_col( array $prefixes ): array {
		$blog = $GLOBALS['current_blog'];
		$matches = array();
		foreach ( array_keys( $GLOBALS['site_options'][ $blog ] ?? array() ) as $name ) {
			foreach ( $prefixes as $pattern ) {
				$prefix = rtrim( (string) $pattern, '%' );
				if ( str_starts_with( $name, $prefix ) ) {
					$matches[] = $name;
					break;
				}
			}
		}
		return $matches;
	}
};
function is_multisite(): bool { return true; }
function get_sites( array $args = array() ): array { return array( 1, 2 ); }
function switch_to_blog( int $blog_id ): void {
	$GLOBALS['blog_stack'][] = $GLOBALS['current_blog'];
	$GLOBALS['current_blog'] = $blog_id;
}
function restore_current_blog(): void {
	$GLOBALS['current_blog'] = array_pop( $GLOBALS['blog_stack'] );
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['site_options'][ $GLOBALS['current_blog'] ][ $name ] );
	return true;
}
require __UNINSTALL_FILE__;
$ok = 1 === $GLOBALS['current_blog']
	&& array() === $GLOBALS['blog_stack']
	&& array( 'blogname' => 'Site 1 Name' ) === $GLOBALS['site_options'][1]
	&& array( 'blogname' => 'Site 2 Name' ) === $GLOBALS['site_options'][2];
exit( $ok ? 0 : 1 );
PHP;
		$probe = str_replace( '__UNINSTALL_FILE__', var_export( $uninstall_file, true ), $probe );

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$this->remove_directory( $fixture );
		}
	}

	private function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
		}
		rmdir( $dir );
	}

	private function run_bootstrap_probe( string $wordpress_version, string $expected_notice, string $unexpected_notice ): void {
		$fixture   = sys_get_temp_dir() . '/pwai-bootstrap-' . bin2hex( random_bytes( 6 ) );
		$generated = $fixture . '/src/Generated';

		self::assertTrue( mkdir( $generated, 0775, true ) );
		self::assertTrue( copy( $this->get_main_plugin_file(), $fixture . '/presswow-ai.php' ) );
		self::assertTrue( copy( $this->get_generated_kernel_file(), $generated . '/Plugin_Kernel.php' ) );
		self::assertTrue( copy( $this->plugin_dir . '/src/Generated/Console_Update_Client.php', $generated . '/Console_Update_Client.php' ) );
		$plugin_stub = <<<'PHP'
<?php
declare( strict_types=1 );
namespace PressWOW\AI;
final class Plugin {
	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }
	public function init(): void {}
}
PHP;
		self::assertIsInt( file_put_contents( $fixture . '/src/Plugin.php', $plugin_stub ) );

		$probe = <<<'PHP'
<?php
declare( strict_types=1 );
define( 'ABSPATH', __DIR__ . '/' );
$wp_version         = __WORDPRESS_VERSION__;
$GLOBALS['actions'] = array();
$GLOBALS['filters'] = array();
$expected_notice    = __EXPECTED_NOTICE__;
$unexpected_notice  = __UNEXPECTED_NOTICE__;
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function plugin_dir_url( string $file ): string { return ''; }
function plugin_basename( string $file ): string { return 'presswow-ai/' . basename( $file ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['actions'][ $hook ][] = array( $callback, $priority, $accepted_args ); }
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['filters'][ $hook ] = array( $callback, $priority, $accepted_args ); }
function register_activation_hook( string $file, callable $callback ): void {}
function register_deactivation_hook( string $file, callable $callback ): void {}
function __( string $message, string $domain = '' ): string { return $message; }
function esc_html( string $message ): string { return $message; }
function esc_html__( string $message, string $domain = '' ): string { return $message; }
function delete_option( string $name ): void {}
require __DIR__ . '/presswow-ai.php';
foreach ( array( 'plugins_loaded', 'init' ) as $hook ) {
	usort( $GLOBALS['actions'][ $hook ], static fn ( array $left, array $right ): int => $left[1] <=> $right[1] );
	foreach ( $GLOBALS['actions'][ $hook ] as $registration ) {
		$registration[0]();
	}
}
ob_start();
foreach ( $GLOBALS['actions']['admin_notices'] ?? array() as $registration ) {
	$registration[0]();
}
$notices = (string) ob_get_clean();
$wrappers_ok = true;
foreach ( array( 'pwai_check_requirements', 'pwai_load_autoloader', 'pwai_init', 'pwai_init_update_checker', 'pwai_activate', 'pwai_deactivate' ) as $wrapper ) {
	if ( ! function_exists( $wrapper ) ) {
		$wrappers_ok = false;
	}
}
exit(
	$wrappers_ok
	&& ! file_exists( __DIR__ . '/vendor/autoload.php' )
	&& class_exists( PressWOW\AI\Generated\Console_Update_Client::class, false )
	&& 3 === count( $GLOBALS['filters'] )
	&& isset( $GLOBALS['filters']['update_plugins_console.presswow.com'] )
	&& isset( $GLOBALS['filters']['plugins_api'] )
	&& isset( $GLOBALS['filters']['upgrader_pre_download'] )
	&& str_contains( $notices, $expected_notice )
	&& ! str_contains( $notices, $unexpected_notice )
		? 0
		: 1
);
PHP;
		$probe = str_replace(
			array( '__WORDPRESS_VERSION__', '__EXPECTED_NOTICE__', '__UNEXPECTED_NOTICE__' ),
			array( var_export( $wordpress_version, true ), var_export( $expected_notice, true ), var_export( $unexpected_notice, true ) ),
			$probe
		);

		try {
			self::assertIsInt( file_put_contents( $fixture . '/probe.php', $probe ) );
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture . '/probe.php' ) . ' 2>&1', $output, $code );
			self::assertSame( 0, $code, implode( "\n", $output ) );
		} finally {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $fixture, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $entry ) {
				$entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
			}
			rmdir( $fixture );
		}
	}

	private function get_generated_kernel_file(): string {
		$kernel = $this->plugin_dir . '/src/Generated/Plugin_Kernel.php';

		self::assertFileExists( $kernel );

		return $kernel;
	}

	private function get_main_plugin_file(): string {
		$plugin_file = $this->plugin_dir . '/presswow-ai.php';

		self::assertFileExists( $plugin_file );

		return $plugin_file;
	}
}
