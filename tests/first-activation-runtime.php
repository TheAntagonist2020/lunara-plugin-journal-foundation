<?php
/**
 * First activation on a site with no stored Journal or Dispatch data.
 *
 * Building the first Control Plane version used to ask Dispatch for its
 * sources, and Dispatch reads its sources from the Control Plane. With both
 * halves in one plugin that loop ran on every new site until PHP ran out of
 * memory. This runs the real bootstrap and the real activation callbacks, in
 * WordPress's order, against an empty options table.
 *
 * The second pass (argument "stored-empty") is a site that saved an empty
 * source list before: the list stays empty.
 *
 * Run: php tests/first-activation-runtime.php
 */

$first_activation_mode = isset( $argv[1] ) ? (string) $argv[1] : 'new-site';

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['fa_options']    = 'stored-empty' === $first_activation_mode ? array( 'lunara_dispatch_sources' => array() ) : array();
$GLOBALS['fa_hooks']      = array();
$GLOBALS['fa_activation'] = array();
$GLOBALS['fa_cron']       = array();
$GLOBALS['fa_failures']   = array();
$GLOBALS['fa_checks']     = 0;

function fa_check( $condition, $message ) {
	$GLOBALS['fa_checks']++;
	if ( ! $condition ) {
		$GLOBALS['fa_failures'][] = $message;
	}
}

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['fa_hooks'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
	return true;
}
function did_action( $tag ) { return 'plugins_loaded' === $tag ? 1 : 0; }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}
function apply_filters( $tag, $value ) {
	$args = func_get_args();
	array_shift( $args );
	if ( empty( $GLOBALS['fa_hooks'][ $tag ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['fa_hooks'][ $tag ] );
	foreach ( $GLOBALS['fa_hooks'][ $tag ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$args[0] = call_user_func_array( $entry[0], array_slice( $args, 0, max( 1, (int) $entry[1] ) ) );
		}
	}
	return $args[0];
}
function do_action( $tag ) {
	$args = func_get_args();
	array_shift( $args );
	if ( empty( $GLOBALS['fa_hooks'][ $tag ] ) ) {
		return;
	}
	ksort( $GLOBALS['fa_hooks'][ $tag ] );
	foreach ( $GLOBALS['fa_hooks'][ $tag ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			call_user_func_array( $entry[0], array_slice( $args, 0, (int) $entry[1] ) );
		}
	}
}
function register_activation_hook( $file, $callback ) {
	unset( $file );
	$GLOBALS['fa_activation'][] = $callback;
}
function register_deactivation_hook( $file, $callback ) {
	unset( $file, $callback );
}
function plugin_dir_path( $file ) {
	return dirname( $file ) . DIRECTORY_SEPARATOR;
}
function plugin_dir_url( $file ) {
	return 'https://example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}
function is_admin() {
	return false;
}

function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['fa_options'] ) ? $GLOBALS['fa_options'][ $key ] : $default;
}
function update_option( $key, $value ) {
	$GLOBALS['fa_options'][ $key ] = $value;
	return true;
}
function add_option( $key, $value ) {
	if ( array_key_exists( $key, $GLOBALS['fa_options'] ) ) {
		return false;
	}
	$GLOBALS['fa_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) {
	unset( $GLOBALS['fa_options'][ $key ] );
	return true;
}
function get_transient() {
	return false;
}
function set_transient() {
	return true;
}
function delete_transient() {
	return true;
}
function wp_cache_delete() {
	return true;
}

function wp_next_scheduled( $hook ) {
	return isset( $GLOBALS['fa_cron'][ $hook ] ) ? $GLOBALS['fa_cron'][ $hook ]['time'] : false;
}
function wp_schedule_event( $time, $recurrence, $hook ) {
	// WordPress refuses an interval it does not know.
	$schedules = apply_filters( 'cron_schedules', array( 'daily' => array( 'interval' => DAY_IN_SECONDS ) ) );
	if ( ! isset( $schedules[ $recurrence ] ) ) {
		return false;
	}
	$GLOBALS['fa_cron'][ $hook ] = array( 'time' => (int) $time, 'recurrence' => $recurrence );
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	unset( $GLOBALS['fa_cron'][ $hook ] );
	return 0;
}

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}
function sanitize_textarea_field( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function sanitize_key( $value ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}
function sanitize_title( $value ) {
	return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' );
}
function wp_strip_all_tags( $value ) {
	return trim( strip_tags( (string) $value ) );
}
function wp_kses( $value ) {
	return (string) $value;
}
function wp_kses_post( $value ) {
	return (string) $value;
}
function wp_kses_allowed_html() {
	return array();
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}
function esc_url_raw( $value ) {
	return filter_var( (string) $value, FILTER_SANITIZE_URL );
}
function wp_slash( $value ) {
	return $value;
}
function wp_unslash( $value ) {
	return $value;
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function absint( $value ) {
	return abs( (int) $value );
}
function current_time( $type, $gmt = false ) {
	unset( $gmt );
	return 'timestamp' === $type ? time() : gmdate( 'Y-m-d H:i:s' );
}
function wp_timezone() {
	return new DateTimeZone( 'UTC' );
}
function get_bloginfo() {
	return 'UTF-8';
}
function wp_generate_password( $length = 12 ) {
	return substr( str_repeat( 'a1b2c3d4', 8 ), 0, (int) $length );
}
function wp_hash( $value ) {
	return hash( 'sha256', (string) $value );
}
function wp_hash_password( $value ) {
	return 'hashed:' . hash( 'sha256', (string) $value );
}
function is_user_logged_in() {
	return false;
}
function current_user_can() {
	return false;
}
function wp_get_current_user() {
	return (object) array( 'ID' => 0, 'display_name' => '', 'user_login' => '' );
}
function get_current_user_id() {
	return 0;
}
function register_post_type() {}
function register_taxonomy() {}
function register_taxonomy_for_object_type() {}
function taxonomy_exists() {
	return false;
}
function term_exists() {
	return 0;
}
function wp_insert_term( $name ) {
	return array( 'term_id' => crc32( (string) $name ) % 100000 );
}
function flush_rewrite_rules() {}
function get_posts() {
	return array();
}
function __( $text ) {
	return $text;
}

require dirname( __DIR__ ) . '/lunara-journal-foundation.php';

// WordPress fires the registered activation callbacks in order. A loop here
// ends the process on its memory limit, which fails the test.
foreach ( $GLOBALS['fa_activation'] as $fa_callback ) {
	call_user_func( $fa_callback );
}

$fa_versions = get_option( Lunara_Journal_Config_Repository::OPTION_VERSIONS, array() );
fa_check( is_array( $fa_versions ) && 1 === count( $fa_versions ), 'activation did not store exactly one first Control Plane version' );
fa_check( Lunara_Journal_Config_Repository::get_active_version_id() > 0, 'the first Control Plane version is not active' );

$fa_config  = Lunara_Journal_Config_Repository::get_active_config();
$fa_sources = isset( $fa_config['sources'] ) && is_array( $fa_config['sources'] ) ? $fa_config['sources'] : array();
$fa_runtime = Lunara_Journal_Control_Plane::get_dispatch_runtime_config();
fa_check( Lunara_Dispatch_Control_Plane_Client::available(), 'Dispatch cannot reach the Control Plane after activation' );
fa_check( count( $fa_sources ) === count( $fa_runtime['sources'] ) && count( $fa_sources ) === count( Lunara_Dispatch_Sources::all() ), 'the Control Plane and Dispatch disagree about the source list' );

if ( 'stored-empty' === $first_activation_mode ) {
	fa_check( array() === $fa_sources, 'a stored empty source list was replaced with the default feeds' );
} else {
	$fa_default_urls = array_map(
		static function ( $row ) {
			return (string) wp_parse_url( $row['url'], PHP_URL_HOST );
		},
		Lunara_Dispatch_Sources::defaults()
	);
	$fa_stored_urls  = array_map(
		static function ( $row ) {
			return (string) wp_parse_url( $row['url'], PHP_URL_HOST );
		},
		$fa_sources
	);
	fa_check( count( $fa_default_urls ) > 0 && $fa_default_urls === $fa_stored_urls, 'a new site did not start from the Dispatch default feeds' );
	fa_check( null === get_option( Lunara_Dispatch_Sources::OPTION, null ), 'activation wrote a second, legacy copy of the source list' );
}

fa_check( false === $fa_runtime['enabled'] && ! Lunara_Dispatch_Control_Plane_Client::enabled(), 'automation was switched on by activation' );
fa_check( isset( $GLOBALS['fa_cron'][ Lunara_Dispatch_Plugin::CRON_HOOK ] ), 'activation did not schedule the Dispatch worker' );
fa_check( 'daily' === ( $GLOBALS['fa_cron'][ Lunara_Dispatch_Plugin::CRON_HOOK ]['recurrence'] ?? '' ), 'the first schedule does not follow the Control Plane (daily)' );
fa_check( ! isset( $GLOBALS['fa_cron'][ Lunara_Journal_Foundation::CRON_HOOK ] ), 'activation scheduled the retired conversion scan' );

if ( $GLOBALS['fa_failures'] ) {
	fwrite( STDERR, 'First activation (' . $first_activation_mode . ") failed:\n- " . implode( "\n- ", $GLOBALS['fa_failures'] ) . "\n" );
	exit( 1 );
}

$fa_total = $GLOBALS['fa_checks'];
if ( 'new-site' === $first_activation_mode ) {
	// Constants and classes cannot be reset, so the second site is a second process.
	$fa_output = array();
	$fa_status = 1;
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' stored-empty 2>&1', $fa_output, $fa_status );
	if ( 0 !== $fa_status ) {
		fwrite( STDERR, implode( "\n", $fa_output ) . "\n" );
		exit( 1 );
	}
	echo 'First activation passed: ' . $fa_total . ' checks on a new site; ' . trim( implode( ' ', $fa_output ) ) . "\n";
	exit( 0 );
}

echo $fa_total . ' checks on a site with a stored empty source list.';
