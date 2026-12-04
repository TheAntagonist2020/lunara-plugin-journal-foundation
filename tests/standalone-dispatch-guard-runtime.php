<?php
/**
 * The retired standalone Dispatch plugin beside the unified Journal plugin.
 *
 * Until 4.0.0 Dispatch was its own plugin. On a site where that copy is still
 * active, it declares the Dispatch classes. This runs the real Journal
 * bootstrap in both load orders. The Journal plugin must load without
 * declaring them again, must leave the standalone copy in charge of its own
 * schedule, and must tell the administrator to deactivate it.
 *
 * Run: php tests/standalone-dispatch-guard-runtime.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['guard_hooks']        = array();
$GLOBALS['guard_activation']   = array();
$GLOBALS['guard_deactivation'] = array();
$GLOBALS['guard_failures']     = array();
$GLOBALS['guard_checks']       = 0;

function guard_check( $condition, $message ) {
	$GLOBALS['guard_checks']++;
	if ( ! $condition ) {
		$GLOBALS['guard_failures'][] = $message;
	}
}

// WordPress loads every active plugin file before firing plugins_loaded.
function did_action( $tag ) {
	return 'plugins_loaded' === $tag && ! empty( $GLOBALS['guard_plugins_loaded'] ) ? 1 : 0;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	unset( $priority, $accepted_args );
	$GLOBALS['guard_hooks'][ $tag ][] = $callback;
	return true;
}
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}
function register_activation_hook( $file, $callback ) {
	unset( $file );
	$GLOBALS['guard_activation'][] = $callback;
}
function register_deactivation_hook( $file, $callback ) {
	unset( $file );
	$GLOBALS['guard_deactivation'][] = $callback;
}
function plugin_dir_path( $file ) {
	return dirname( $file ) . DIRECTORY_SEPARATOR;
}
function plugin_dir_url( $file ) {
	return 'https://example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}
function is_admin() {
	return true;
}
function current_user_can( $capability ) {
	return 'manage_options' === $capability;
}
function esc_html( $value ) {
	return htmlspecialchars( (string) $value, ENT_QUOTES );
}
// ACF Pro is present, so the only notice left is the one under test.
function acf_add_local_field_group() {}

// These classes are declared only when the standalone plugin file runs.
function guard_load_standalone() {
	define( 'LUNARA_DISPATCH_VERSION', '3.4.7' );
	class Lunara_Dispatch_Plugin {
		const CRON_HOOK = 'lunara_dispatch_scheduled';
		public static function instance() {
			return new self();
		}
	}
	final class Lunara_Dispatch_Control_Plane_Client {
		public static function supports_protocol( $version ) {
			return is_string( $version ) && 0 === strpos( $version, '1.' );
		}
	}
}

$guard_journal_first = ( $argv[1] ?? '' ) === 'journal-first';
if ( ! $guard_journal_first ) {
	guard_load_standalone();
}
require dirname( __DIR__ ) . '/lunara-journal-foundation.php';
if ( $guard_journal_first ) {
	guard_load_standalone();
}
$GLOBALS['guard_plugins_loaded'] = true;
foreach ( $GLOBALS['guard_hooks']['plugins_loaded'] ?? array() as $guard_callback ) {
	call_user_func( $guard_callback );
}

guard_check( false === LUNARA_JOURNAL_BUNDLED_DISPATCH && ! Lunara_Journal_Foundation::dispatch_is_bundled(), 'the plugin loaded its own Dispatch beside an active standalone copy' );
guard_check( '3.4.7' === LUNARA_DISPATCH_VERSION, 'the standalone copy no longer reports its own version' );
guard_check( ! defined( 'LUNARA_DISPATCH_DIR' ) && ! defined( 'LUNARA_DISPATCH_URL' ), 'the plugin claimed the Dispatch paths of an active standalone copy' );
foreach ( array( 'Lunara_Dispatch_Pitches', 'Lunara_Dispatch_Blocks', 'Lunara_Dispatch_Cadence', 'Lunara_Dispatch_Sources', 'Lunara_Dispatch_Admin', 'Lunara_Dispatch_Journal_Ingest_Bridge' ) as $guard_class ) {
	guard_check( ! class_exists( $guard_class, false ), 'the plugin declared ' . $guard_class . ' beside an active standalone copy' );
}
guard_check( class_exists( 'Lunara_Journal_Foundation', false ) && class_exists( 'Lunara_Journal_Control_Plane', false ) && class_exists( 'Lunara_Journal_Ingest', false ), 'the Journal half did not load beside an active standalone copy' );

$guard_callbacks = static function ( array $callbacks ) {
	return array_map(
		static function ( $callback ) {
			return is_array( $callback ) ? implode( '::', array_map( 'strval', $callback ) ) : ( is_string( $callback ) ? $callback : 'closure' );
		},
		$callbacks
	);
};
$guard_activation   = $guard_callbacks( $GLOBALS['guard_activation'] );
$guard_deactivation = $guard_callbacks( $GLOBALS['guard_deactivation'] );
guard_check( in_array( 'Lunara_Journal_Foundation::activate', $guard_activation, true ), 'the Journal activation was not registered' );
guard_check( ! in_array( 'Lunara_Dispatch_Plugin::on_activate', $guard_activation, true ), 'the plugin would run the standalone copy\'s activation' );
guard_check( ! in_array( 'Lunara_Dispatch_Plugin::on_deactivate', $guard_deactivation, true ), 'deactivating the Journal plugin would clear the standalone copy\'s schedule' );
guard_check( ! in_array( 'Lunara_Dispatch_Plugin::instance', $guard_callbacks( $GLOBALS['guard_hooks']['plugins_loaded'] ?? array() ), true ), 'the plugin would start a second Dispatch worker' );

ob_start();
Lunara_Journal_Foundation::render_dependency_notice();
$guard_notice = (string) ob_get_clean();
guard_check( false !== strpos( $guard_notice, 'notice-error' ), 'no notice was shown while the standalone copy is active' );
guard_check( false !== strpos( $guard_notice, 'Deactivate and delete the separate plugin' ), 'the notice does not say what to do with the standalone copy' );
guard_check( false !== strpos( $guard_notice, 'settings, provider keys, sources and run history stay in place' ), 'the notice does not say the stored Dispatch data is kept' );
guard_check( false === strpos( $guard_notice, 'not compatible' ) && false === strpos( $guard_notice, 'protocol' ), 'a compatible standalone copy was reported as incompatible' );

if ( $GLOBALS['guard_failures'] ) {
	fwrite( STDERR, "Standalone Dispatch guard failed:\n- " . implode( "\n- ", $GLOBALS['guard_failures'] ) . "\n" );
	exit( 1 );
}

echo ( $guard_journal_first ? 'Journal first' : 'Standalone Dispatch first' ) . ' passed ' . $GLOBALS['guard_checks'] . " checks.\n";
if ( ! $guard_journal_first ) {
	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' journal-first', $guard_status );
	exit( $guard_status );
}
