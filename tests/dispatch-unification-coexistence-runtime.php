<?php
/**
 * Runtime contract for unified Journal Foundation + embedded Dispatch mode,
 * alphabetical coexistence with legacy standalone Dispatch, and OPcache double-load safety.
 *
 * Run: php tests/dispatch-unification-coexistence-runtime.php
 */

$root = dirname( __DIR__ );
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['uni_actions']           = array();
$GLOBALS['uni_filters']           = array();
$GLOBALS['uni_activation_hooks']  = array();
$GLOBALS['uni_deactivation_hooks'] = array();
$GLOBALS['uni_options']           = array();
$GLOBALS['uni_transients']        = array();
$GLOBALS['uni_unscheduled']       = array();
$GLOBALS['uni_scheduled']         = array();
$GLOBALS['uni_flushed']           = 0;
$GLOBALS['uni_caps']              = array( 'manage_options' => true, 'activate_plugins' => true, 'edit_others_posts' => true );
$GLOBALS['uni_checks']            = 0;

function uni_assert( $condition, $message ) {
	$GLOBALS['uni_checks']++;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

class WP_REST_Request {
	private $params;
	private $method;
	public function __construct( $method = 'GET', array $params = array() ) {
		$this->method = $method;
		$this->params = $params;
	}
	public function get_method() { return $this->method; }
	public function get_param( $key ) { return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null; }
	public function get_header( $key ) { unset( $key ); return ''; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . DIRECTORY_SEPARATOR; }
function plugin_dir_url( $file ) { unset( $file ); return 'https://example.test/wp-content/plugins/lunara-plugin-journal-foundation/'; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function is_admin() { return true; }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['uni_actions'][ $tag ][] = array( 'callback' => $callback, 'priority' => $priority, 'args' => $accepted_args );
	return true;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['uni_filters'][ $tag ][] = array( 'callback' => $callback, 'priority' => $priority, 'args' => $accepted_args );
	return true;
}
function apply_filters( $tag, $value ) {
	$args = func_get_args();
	array_shift( $args );
	if ( empty( $GLOBALS['uni_filters'][ $tag ] ) ) {
		return $value;
	}
	$list = $GLOBALS['uni_filters'][ $tag ];
	usort( $list, static function ( $a, $b ) { return $a['priority'] - $b['priority']; } );
	foreach ( $list as $entry ) {
		$args[0] = $value;
		$value   = call_user_func_array( $entry['callback'], array_slice( $args, 0, max( 1, (int) $entry['args'] ) ) );
	}
	return $value;
}
function do_action( $tag ) {
	$args = func_get_args();
	array_shift( $args );
	if ( empty( $GLOBALS['uni_actions'][ $tag ] ) ) {
		return;
	}
	$list = $GLOBALS['uni_actions'][ $tag ];
	usort( $list, static function ( $a, $b ) { return $a['priority'] - $b['priority']; } );
	foreach ( $list as $entry ) {
		call_user_func_array( $entry['callback'], array_slice( $args, 0, max( 0, (int) $entry['args'] ) ) );
	}
}
function register_activation_hook( $file, $callback ) {
	$GLOBALS['uni_activation_hooks'][] = array( 'file' => $file, 'callback' => $callback );
}
function register_deactivation_hook( $file, $callback ) {
	$GLOBALS['uni_deactivation_hooks'][] = array( 'file' => $file, 'callback' => $callback );
}
function current_user_can( $cap ) { return ! empty( $GLOBALS['uni_caps'][ $cap ] ); }
function get_current_user_id() { return 1; }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['uni_options'] ) ? $GLOBALS['uni_options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = false ) { unset( $autoload ); $GLOBALS['uni_options'][ $key ] = $value; return true; }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
	unset( $deprecated, $autoload );
	if ( array_key_exists( $key, $GLOBALS['uni_options'] ) ) {
		return false;
	}
	$GLOBALS['uni_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) { unset( $GLOBALS['uni_options'][ $key ] ); return true; }
function get_transient( $key ) { return array_key_exists( $key, $GLOBALS['uni_transients'] ) ? $GLOBALS['uni_transients'][ $key ] : false; }
function set_transient( $key, $value, $ttl = 0 ) { unset( $ttl ); $GLOBALS['uni_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['uni_transients'][ $key ] ); return true; }
function wp_unschedule_hook( $hook ) { $GLOBALS['uni_unscheduled'][] = $hook; return 1; }
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['uni_unscheduled'][] = $hook; unset( $GLOBALS['uni_scheduled'][ $hook ] ); return 1; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['uni_scheduled'][ $hook ] ) ? $GLOBALS['uni_scheduled'][ $hook ]['time'] : false; }
function wp_schedule_event( $time, $recurrence, $hook ) { $GLOBALS['uni_scheduled'][ $hook ] = array( 'time' => $time, 'recurrence' => $recurrence ); return true; }
function flush_rewrite_rules() { $GLOBALS['uni_flushed']++; }
function post_type_exists( $type ) { return 'journal' === $type; }
function current_time( $type ) { return 'mysql' === $type ? '2026-12-15 12:00:00' : time(); }
function rest_ensure_response( $data ) { return $data; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function wp_nonce_url( $url, $action ) { return $url . '&_wpnonce=' . rawurlencode( 'nonce_' . $action ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( 'nonce_' . $action ) . '" />'; }
function submit_button( $text = 'Submit', $type = 'primary', $name = 'submit', $wrap = true ) {
	$btn = '<button type="submit" class="button ' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '">' . esc_html( $text ) . '</button>';
	echo $wrap ? '<p class="submit">' . $btn . '</p>' : $btn;
}
function checked( $checked, $current = true, $display = true ) {
	$out = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
	if ( $display ) { echo $out; }
	return $out;
}
function selected( $selected, $current = true, $display = true ) {
	$out = ( (string) $selected === (string) $current ) ? ' selected="selected"' : '';
	if ( $display ) { echo $out; }
	return $out;
}
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $value, $protocols = null ) { unset( $protocols ); return trim( filter_var( (string) $value, FILTER_SANITIZE_URL ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_get_current_user() { return (object) array( 'user_login' => 'tester' ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
function wp_json_encode( $data, $options = 0 ) { return json_encode( $data, $options ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }

// --- Scenario 1: Unified embedded mode ---
require_once $root . '/lunara-journal-foundation.php';

uni_assert( defined( 'LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED' ) && true === LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED, 'Unified mode must define LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED = true.' );
uni_assert( defined( 'LUNARA_DISPATCH_VERSION' ) && version_compare( LUNARA_DISPATCH_VERSION, '3.4.9', '>=' ), 'Embedded LUNARA_DISPATCH_VERSION must be >= 3.4.9.' );
uni_assert( defined( 'LUNARA_DISPATCH_FILE' ) && realpath( LUNARA_DISPATCH_FILE ) === realpath( $root . '/lunara-journal-foundation.php' ), 'Embedded LUNARA_DISPATCH_FILE must point to the unified plugin entry file.' );

$eager_classes = array(
	'Lunara_Dispatch_Control_Plane_Client',
	'Lunara_Dispatch_Journal_Ingest_Bridge',
	'Lunara_Dispatch_Prompts',
	'Lunara_Dispatch_Sources',
	'Lunara_Dispatch_Blocks',
	'Lunara_Dispatch_Voice',
	'Lunara_Dispatch_Local_Composer',
	'Lunara_Dispatch_Cadence',
	'Lunara_Dispatch_Plugin',
	'Lunara_Dispatch_Pitches',
	'Lunara_Dispatch_Admin',
);
foreach ( $eager_classes as $class_name ) {
	uni_assert( class_exists( $class_name, false ), 'Missing eager embedded Dispatch class: ' . $class_name );
}
uni_assert( function_exists( 'lunara_dispatch_register_site_studio' ) && function_exists( 'lunara_dispatch_contribute_site_studio_surface' ), 'Missing embedded Dispatch Site Studio helpers.' );

// Verify lazy service loading via __DIR__ in embedded mode.
$dispatch = Lunara_Dispatch_Plugin::instance();
$dispatch->ensure_services();
$lazy_classes = array(
	'Lunara_Dispatch_Feed_Fetcher',
	'Lunara_Dispatch_AI_Client',
	'Lunara_Dispatch_Image_Handler',
	'Lunara_Dispatch_Source_Packet_Builder',
	'Lunara_Dispatch_Post_Builder',
	'Lunara_Dispatch_Source_Reader',
);
foreach ( $lazy_classes as $class_name ) {
	uni_assert( class_exists( $class_name, false ), 'ensure_services() failed to load lazy class: ' . $class_name );
}
uni_assert( $dispatch->feed_fetcher instanceof Lunara_Dispatch_Feed_Fetcher && $dispatch->source_reader instanceof Lunara_Dispatch_Source_Reader, 'ensure_services() must instantiate feed_fetcher and source_reader.' );

// Verify Voice Upgrade & protocol compatibility in unified mode.
uni_assert( Lunara_Journal_Voice_Upgrade::dispatch_ready(), 'Voice upgrade must report dispatch_ready() in embedded mode.' );
uni_assert( Lunara_Dispatch_Control_Plane_Client::supports_protocol( Lunara_Journal_Protocol::VERSION ), 'Embedded Dispatch must support the current Journal protocol version.' );

// Verify dependency notice stays silent in embedded mode.
ob_start();
Lunara_Journal_Foundation::render_dependency_notice();
$dep_notice = (string) ob_get_clean();
uni_assert( '' === trim( $dep_notice ), 'Embedded mode must not render a missing/incompatible Dispatch dependency notice.' );

// Verify health endpoint includes dispatch_embedded & compatible version.
$health = Lunara_Journal_Foundation::rest_health( new WP_REST_Request( 'GET' ) );
uni_assert( true === ( $health['dispatch_embedded'] ?? null ), 'rest_health() must report dispatch_embedded = true.' );
uni_assert( true === ( $health['dispatch_protocol_compatible'] ?? null ), 'rest_health() must report dispatch_protocol_compatible = true.' );
uni_assert( version_compare( (string) ( $health['dispatch_version'] ?? '' ), '3.4.9', '>=' ), 'rest_health() must report embedded dispatch_version >= 3.4.9.' );

// Verify both Site Studio surfaces register without collision.
$surfaces = apply_filters( 'lunara_site_studio_surfaces', array() );
uni_assert( isset( $surfaces['journal-workflow'] ) && isset( $surfaces['dispatch-automation'] ), 'Both journal-workflow and dispatch-automation Site Studio surfaces must register.' );

// Verify separate activation hook for embedded Dispatch.
$found_dispatch_activate = false;
foreach ( $GLOBALS['uni_activation_hooks'] as $hook ) {
	if ( array( 'Lunara_Dispatch_Plugin', 'on_activate' ) === $hook['callback'] ) {
		$found_dispatch_activate = true;
	}
}
uni_assert( $found_dispatch_activate, 'Embedded mode must register Lunara_Dispatch_Plugin::on_activate activation hook.' );

// Verify Unison #3 measured sizes & hero eager no-auto normalization.
$hero_sizes = Lunara_Dispatch_Blocks::image_sizes_for( 'hero' );
$list_sizes = Lunara_Dispatch_Blocks::image_sizes_for( 'list' );
$grid_sizes = Lunara_Dispatch_Blocks::image_sizes_for( 'grid' );
uni_assert( false !== strpos( $hero_sizes, '860px' ) && false !== strpos( $list_sizes, '180px' ) && false !== strpos( $grid_sizes, '420px' ), 'Measured block sizes must reflect CSS frame widths.' );
$normalized_hero = Lunara_Dispatch_Blocks::normalize_thumbnail_html( '<img loading="eager" sizes="auto, ' . $hero_sizes . '" src="x.jpg">', 'hero' );
uni_assert( false === strpos( $normalized_hero, 'sizes="auto' ) && false !== strpos( $normalized_hero, 'sizes="' . $hero_sizes . '"' ), 'Hero normalization must strip leading auto, prefix.' );
$normalized_bare_auto = Lunara_Dispatch_Blocks::normalize_thumbnail_html( '<img loading="eager" sizes="auto" src="x.jpg">', 'hero' );
uni_assert( false !== strpos( $normalized_bare_auto, 'sizes="' . $hero_sizes . '"' ), 'Hero normalization must replace bare sizes="auto" with measured sizes.' );
$normalized_lazy = Lunara_Dispatch_Blocks::normalize_thumbnail_html( '<img loading="lazy" sizes="auto, ' . $grid_sizes . '" src="x.jpg">', 'grid' );
uni_assert( false !== strpos( $normalized_lazy, 'sizes="auto, ' . $grid_sizes . '"' ), 'Lazy cards must retain WordPress auto sizes prefix.' );

// Verify embedded deactivation clears Dispatch cron hooks as well as JF cron hooks.
$GLOBALS['uni_unscheduled'] = array();
Lunara_Journal_Foundation::deactivate();
uni_assert( in_array( 'lunara_dispatch_scheduled', $GLOBALS['uni_unscheduled'], true ), 'Unified deactivate() must clear lunara_dispatch_scheduled.' );
uni_assert( in_array( 'lunara_dispatch_manual_requested', $GLOBALS['uni_unscheduled'], true ), 'Unified deactivate() must clear lunara_dispatch_manual_requested.' );

// Verify Control Plane screen links to preserved Dispatch Settings URL.
ob_start();
Lunara_Journal_Control_Plane::render_admin_page();
$cp_html = (string) ob_get_clean();
uni_assert( false !== strpos( $cp_html, 'options-general.php?page=lunara-dispatch-settings' ), 'Control Plane admin screen must link to Dispatch Settings.' );
uni_assert( false !== strpos( $cp_html, 'Embedded in LUNARA FILM Journal Foundation' ), 'Control Plane admin screen must show embedded Dispatch status.' );

// --- Scenario 2: Alphabetical coexistence with unmodified legacy standalone Dispatch (OPcache subprocess) ---
$probe_dir = sys_get_temp_dir() . '/lunara-jf-coexist-' . getmypid();
@mkdir( $probe_dir, 0777, true );
$cache_dir = $probe_dir . '/opcache';
@mkdir( $cache_dir, 0777, true );
$legacy_dir = $probe_dir . '/lunara-plugin-dispatch';
@mkdir( $legacy_dir, 0777, true );
$legacy_file = $legacy_dir . '/lunara-dispatch.php';
file_put_contents( $legacy_file, "<?php\n" );

$probe_script = $probe_dir . '/coexist-probe.php';
$probe_code = <<<'PHP'
<?php
$root        = $argv[1];
$legacy_file = $argv[2];
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_VERSION', '3.4.9' );
define( 'LUNARA_DISPATCH_FILE', $legacy_file );

$GLOBALS['actions']     = array();
$GLOBALS['unscheduled'] = array();
$GLOBALS['can_activate'] = true;

class WP_REST_Request {
	public function get_header( $k ) { unset( $k ); return ''; }
}
class Lunara_Dispatch_Plugin {
	const CRON_HOOK        = 'lunara_dispatch_scheduled';
	const MANUAL_CRON_HOOK = 'lunara_dispatch_manual_requested';
	public static $legacy_marker = true;
}
class Lunara_Dispatch_Control_Plane_Client {
	public static function supports_protocol( $v ) { return is_string( $v ) && '' !== $v; }
}

function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/\\' ) . DIRECTORY_SEPARATOR; }
function plugin_basename( $f ) { return basename( dirname( $f ) ) . '/' . basename( $f ); }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['actions'][ $tag ][] = $cb; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {}
function do_action( $tag ) {
	foreach ( $GLOBALS['actions'][ $tag ] ?? array() as $cb ) {
		call_user_func( $cb );
	}
}
function apply_filters( $tag, $val ) { return $val; }
function register_activation_hook( $f, $cb ) {}
function register_deactivation_hook( $f, $cb ) {}
function current_user_can( $cap ) {
	if ( 'activate_plugins' === $cap ) {
		return (bool) $GLOBALS['can_activate'];
	}
	return true;
}
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function wp_nonce_url( $url, $action ) { return $url . '&_wpnonce=' . rawurlencode( 'n_' . $action ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function wp_unschedule_hook( $h ) { $GLOBALS['unscheduled'][] = $h; }
function flush_rewrite_rules() {}
function post_type_exists( $t ) { return 'journal' === $t; }
function get_option( $k, $d = false ) { return $d; }
function current_time( $t ) { return '2026-12-15 12:00:00'; }
function rest_ensure_response( $d ) { return $d; }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }

require_once $root . '/lunara-journal-foundation.php';

if ( defined( 'LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED' ) ) {
	fwrite( STDERR, "Embedded constant must not be defined when standalone Dispatch loaded first.\n" );
	exit( 1 );
}
if ( empty( Lunara_Dispatch_Plugin::$legacy_marker ) ) {
	fwrite( STDERR, "Standalone Dispatch class was unexpectedly replaced.\n" );
	exit( 1 );
}

// Re-requiring every embedded file under OPcache must NOT fatal when classes already exist.
foreach ( glob( $root . '/includes/dispatch/class-*.php' ) as $embedded_file ) {
	require $embedded_file;
}

// Verify retirement notice shows nonce-protected deactivate link for activate_plugins.
ob_start();
do_action( 'admin_notices' );
$notice_with_cap = (string) ob_get_clean();
if ( false === strpos( $notice_with_cap, 'plugins.php?action=deactivate' ) || false === strpos( $notice_with_cap, '_wpnonce=' ) ) {
	fwrite( STDERR, "Missing nonce-protected deactivate link in coexistence admin notice.\n" );
	exit( 1 );
}
if ( false === strpos( $notice_with_cap, 'Lunara Film Dispatch' ) ) {
	fwrite( STDERR, "Coexistence admin notice must use full Lunara Film brand.\n" );
	exit( 1 );
}

// Verify notice is hidden for users without activate_plugins.
$GLOBALS['can_activate'] = false;
ob_start();
do_action( 'admin_notices' );
$notice_without_cap = (string) ob_get_clean();
if ( false !== strpos( $notice_without_cap, 'Deactivate standalone' ) ) {
	fwrite( STDERR, "Coexistence admin notice leaked to user without activate_plugins.\n" );
	exit( 1 );
}

// Verify rest_health() reports dispatch_embedded === false.
$health = Lunara_Journal_Foundation::rest_health( new WP_REST_Request() );
if ( false !== ( $health['dispatch_embedded'] ?? null ) ) {
	fwrite( STDERR, "rest_health() must report dispatch_embedded = false in standalone coexistence mode.\n" );
	exit( 1 );
}

// Verify JF deactivate() does NOT touch standalone Dispatch cron hooks.
Lunara_Journal_Foundation::deactivate();
if ( in_array( 'lunara_dispatch_scheduled', $GLOBALS['unscheduled'], true ) || in_array( 'lunara_dispatch_manual_requested', $GLOBALS['unscheduled'], true ) ) {
	fwrite( STDERR, "JF deactivate() must not clear standalone Dispatch crons during coexistence.\n" );
	exit( 1 );
}

echo 'coexist-opcache-ok';
PHP;
file_put_contents( $probe_script, $probe_code );

$cmd = escapeshellarg( PHP_BINARY )
	. ' -d opcache.enable=1'
	. ' -d opcache.enable_cli=1'
	. ' -d opcache.file_cache_only=1'
	. ' -d opcache.validate_timestamps=0'
	. ' -d opcache.file_update_protection=0'
	. ' -d opcache.file_cache=' . escapeshellarg( $cache_dir )
	. ' ' . escapeshellarg( $probe_script )
	. ' ' . escapeshellarg( $root )
	. ' ' . escapeshellarg( $legacy_file );
$descriptors = array(
	1 => array( 'pipe', 'w' ),
	2 => array( 'pipe', 'w' ),
);
$proc   = proc_open( $cmd, $descriptors, $pipes );
$stdout = is_resource( $proc ) ? (string) stream_get_contents( $pipes[1] ) : '';
$stderr = is_resource( $proc ) ? (string) stream_get_contents( $pipes[2] ) : '';
if ( is_resource( $proc ) ) {
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$rc = proc_close( $proc );
} else {
	$rc = 1;
}

// Cleanup temp probe directory.
$clean_dir = static function ( $dir ) use ( &$clean_dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$p = $dir . '/' . $entry;
		if ( is_dir( $p ) ) {
			$clean_dir( $p );
		} else {
			@unlink( $p );
		}
	}
	@rmdir( $dir );
};
$clean_dir( $probe_dir );

uni_assert( 0 === $rc && 'coexist-opcache-ok' === trim( $stdout ), 'Alphabetical coexistence OPcache probe failed: rc=' . $rc . ' stdout=' . trim( $stdout ) . ' stderr=' . trim( $stderr ) );

// --- Scenario 3: Outdated standalone Dispatch still triggers dependency warning ---
$outdated_code = <<<'PHP'
<?php
$root = $argv[1];
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_VERSION', '3.1.0' );
define( 'LUNARA_DISPATCH_FILE', '/tmp/legacy/lunara-dispatch.php' );
class Lunara_Dispatch_Plugin {}
function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/\\' ) . DIRECTORY_SEPARATOR; }
function add_action( $t, $c, $p = 10, $a = 1 ) {}
function add_filter( $t, $c, $p = 10, $a = 1 ) {}
function register_activation_hook( $f, $c ) {}
function register_deactivation_hook( $f, $c ) {}
function current_user_can( $c ) { return true; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
require_once $root . '/lunara-journal-foundation.php';
ob_start();
Lunara_Journal_Foundation::render_dependency_notice();
$html = (string) ob_get_clean();
if ( false === strpos( $html, '3.2.0 or newer' ) ) {
	fwrite( STDERR, "Outdated standalone Dispatch did not trigger dependency warning.\n" );
	exit( 1 );
}
echo 'outdated-warning-ok';
PHP;
$outdated_file = sys_get_temp_dir() . '/lunara-jf-outdated-' . getmypid() . '.php';
file_put_contents( $outdated_file, $outdated_code );
$out2 = array();
$rc2  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $outdated_file ) . ' ' . escapeshellarg( $root ) . ' 2>&1', $out2, $rc2 );
@unlink( $outdated_file );
uni_assert( 0 === $rc2 && 'outdated-warning-ok' === trim( implode( "\n", $out2 ) ), 'Outdated standalone warning check failed: ' . implode( "\n", $out2 ) );

fwrite( STDOUT, "Dispatch unification & coexistence runtime passed: {$GLOBALS['uni_checks']} checks.\n" );
