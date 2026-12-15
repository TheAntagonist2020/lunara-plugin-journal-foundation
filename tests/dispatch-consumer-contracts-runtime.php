<?php
/**
 * Consumer contracts for unified LUNARA FILM Journal Foundation:
 * - LUNARA-HUB Basic Auth REST routes (/lunara/v1/dispatch/pitches*)
 * - lunara-film-mcp direct Lunara_Dispatch_Pitches PHP surface & pending_only CAS conflict
 * - Gutenberg lunara-dispatch/* block registration
 *
 * Run: php tests/dispatch-consumer-contracts-runtime.php
 */

$root = dirname( __DIR__ );
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['cc_actions']          = array();
$GLOBALS['cc_filters']          = array();
$GLOBALS['cc_routes']           = array();
$GLOBALS['cc_blocks']           = array();
$GLOBALS['cc_styles']           = array();
$GLOBALS['cc_scripts']          = array();
$GLOBALS['cc_options']          = array();
$GLOBALS['cc_scheduled_single'] = array();
$GLOBALS['cc_can_edit_others']  = true;
$GLOBALS['cc_checks']           = 0;

function cc_assert( $condition, $message ) {
	$GLOBALS['cc_checks']++;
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

class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
	const EDITABLE  = 'POST, PUT, PATCH';
	const DELETABLE = 'DELETE';
}

class WP_REST_Request {
	private $method;
	private $params;
	public function __construct( $method = 'GET', array $params = array() ) {
		$this->method = strtoupper( (string) $method );
		$this->params = $params;
	}
	public function get_method() { return $this->method; }
	public function get_param( $key ) { return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null; }
	public function get_header( $key ) { unset( $key ); return ''; }
}

class CC_WPDB {
	public $options    = 'wp_options';
	public $last_error = '';
	public function prepare( $query ) {
		$args = func_get_args();
		array_shift( $args );
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return array( 'sql' => $query, 'args' => $args );
	}
	public function get_var( $prepared ) {
		$name = (string) $prepared['args'][0];
		if ( ! array_key_exists( $name, $GLOBALS['cc_options'] ) ) {
			return null;
		}
		return maybe_serialize( $GLOBALS['cc_options'][ $name ] );
	}
	public function query( $prepared ) {
		$sql  = (string) $prepared['sql'];
		$args = $prepared['args'];
		if ( 0 === strpos( $sql, 'INSERT IGNORE INTO' ) ) {
			$name = (string) $args[0];
			if ( array_key_exists( $name, $GLOBALS['cc_options'] ) ) {
				return 0;
			}
			$GLOBALS['cc_options'][ $name ] = maybe_unserialize( $args[1] );
			return 1;
		}
		if ( 0 === strpos( $sql, 'UPDATE ' ) ) {
			$new_val  = $args[0];
			$name     = (string) $args[1];
			$expected = $args[2];
			$current  = array_key_exists( $name, $GLOBALS['cc_options'] ) ? maybe_serialize( $GLOBALS['cc_options'][ $name ] ) : null;
			if ( $current !== $expected ) {
				return 0;
			}
			$GLOBALS['cc_options'][ $name ] = maybe_unserialize( $new_val );
			return 1;
		}
		return 0;
	}
}
$GLOBALS['wpdb'] = new CC_WPDB();

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function maybe_serialize( $data ) { return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data; }
function maybe_unserialize( $data ) {
	if ( ! is_string( $data ) ) {
		return $data;
	}
	$trimmed = trim( $data );
	if ( 'N;' === $trimmed || preg_match( '/^[aOsibd]:/', $trimmed ) ) {
		$val = @unserialize( $trimmed );
		if ( false !== $val || 'b:0;' === $trimmed ) {
			return $val;
		}
	}
	return $data;
}
function wp_cache_delete( $key, $group = '' ) { unset( $key, $group ); return true; }
function plugin_dir_path( $file ) { return rtrim( dirname( $file ), '/\\' ) . DIRECTORY_SEPARATOR; }
function plugin_dir_url( $file ) { unset( $file ); return 'https://example.test/wp-content/plugins/lunara-plugin-journal-foundation/'; }
function is_admin() { return false; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['cc_actions'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio, 'args' => $args ); }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['cc_filters'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio, 'args' => $args ); }
function do_action( $tag ) {
	$args = func_get_args();
	array_shift( $args );
	$list = $GLOBALS['cc_actions'][ $tag ] ?? array();
	usort( $list, static function ( $a, $b ) { return $a['prio'] - $b['prio']; } );
	foreach ( $list as $entry ) {
		call_user_func_array( $entry['cb'], array_slice( $args, 0, max( 0, (int) $entry['args'] ) ) );
	}
}
function apply_filters( $tag, $value ) {
	$args = func_get_args();
	array_shift( $args );
	$list = $GLOBALS['cc_filters'][ $tag ] ?? array();
	usort( $list, static function ( $a, $b ) { return $a['prio'] - $b['prio']; } );
	foreach ( $list as $entry ) {
		$args[0] = $value;
		$value   = call_user_func_array( $entry['cb'], array_slice( $args, 0, max( 1, (int) $entry['args'] ) ) );
	}
	return $value;
}
function register_activation_hook( $file, $cb ) { unset( $file, $cb ); }
function register_deactivation_hook( $file, $cb ) { unset( $file, $cb ); }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['cc_routes'][ $ns . $route ] = $args; return true; }
function register_block_type( $name, $args ) { $GLOBALS['cc_blocks'][ $name ] = $args; return true; }
function wp_register_style( $handle, $src, $deps = array(), $ver = false ) { $GLOBALS['cc_styles'][ $handle ] = array( 'src' => $src, 'ver' => $ver ); }
function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) { unset( $deps, $in_footer ); $GLOBALS['cc_scripts'][ $handle ] = array( 'src' => $src, 'ver' => $ver ); }
function register_post_type( $type, $args ) { unset( $type, $args ); }
function register_taxonomy( $tax, $types, $args ) { unset( $tax, $types, $args ); }
function register_taxonomy_for_object_type( $tax, $type ) { unset( $tax, $type ); }
function register_post_meta( $post_type, $meta_key, $args ) { unset( $post_type, $meta_key, $args ); }
function current_user_can( $cap ) {
	if ( 'edit_others_posts' === $cap ) {
		return (bool) $GLOBALS['cc_can_edit_others'];
	}
	return true;
}
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['cc_options'] ) ? $GLOBALS['cc_options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = false ) { unset( $autoload ); $GLOBALS['cc_options'][ $key ] = $value; return true; }
function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
	unset( $deprecated, $autoload );
	if ( array_key_exists( $key, $GLOBALS['cc_options'] ) ) {
		return false;
	}
	$GLOBALS['cc_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ) { unset( $GLOBALS['cc_options'][ $key ] ); return true; }
function wp_next_scheduled( $hook ) { return $GLOBALS['cc_scheduled_single'][ $hook ] ?? false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['cc_scheduled_single'][ $hook ] = $time; return true; }
function wp_schedule_event( $time, $rec, $hook ) { unset( $rec ); $GLOBALS['cc_scheduled_single'][ $hook ] = $time; return true; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['cc_scheduled_single'][ $hook ] ); return 1; }
function wp_unschedule_hook( $hook ) { unset( $GLOBALS['cc_scheduled_single'][ $hook ] ); return 1; }
function spawn_cron() { return true; }
function rest_ensure_response( $data ) { return $data; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
function get_current_user_id() { return 1; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function current_time( $type ) { return 'mysql' === $type ? '2026-12-15 12:00:00' : time(); }
function post_type_exists( $t ) { return 'journal' === $t; }
function taxonomy_exists( $t ) { return in_array( $t, array( 'journal_section', 'journal_topic', 'journal_type' ), true ); }
function add_rewrite_rule( $regex, $query, $after = 'bottom' ) { unset( $regex, $query, $after ); }
function flush_rewrite_rules( $hard = true ) { unset( $hard ); }
function esc_url_raw( $value, $protocols = null ) { unset( $protocols ); return trim( filter_var( (string) $value, FILTER_SANITIZE_URL ) ); }
function wp_get_current_user() { return (object) array( 'user_login' => 'tester' ); }
function wp_strip_all_tags( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_transient( $key ) { unset( $key ); return false; }
function set_transient( $key, $value, $ttl = 0 ) { unset( $key, $value, $ttl ); return true; }
function delete_transient( $key ) { unset( $key ); return true; }

// Boot unified plugin and run WP lifecycle hooks.
require_once $root . '/lunara-journal-foundation.php';
do_action( 'plugins_loaded' );
do_action( 'init' );
do_action( 'rest_api_init' );

// --- 1. Gutenberg Block Registration Contract ---
$categories = apply_filters( 'block_categories_all', array( array( 'slug' => 'widgets', 'title' => 'Widgets' ) ) );
cc_assert( 'lunara' === ( $categories[0]['slug'] ?? '' ) && 'Lunara Film' === ( $categories[0]['title'] ?? '' ), 'Block category lunara must be registered with title Lunara Film.' );
foreach ( array( 'lunara-dispatch/journal-feed', 'lunara-dispatch/journal-spotlight', 'lunara-dispatch/journal-lanes' ) as $block_name ) {
	cc_assert( isset( $GLOBALS['cc_blocks'][ $block_name ] ), 'Missing Gutenberg block registration: ' . $block_name );
	cc_assert( is_callable( $GLOBALS['cc_blocks'][ $block_name ]['render_callback'] ?? null ), 'Block render_callback must be callable: ' . $block_name );
}
cc_assert( isset( $GLOBALS['cc_styles']['lunara-dispatch-blocks'] ) && isset( $GLOBALS['cc_scripts']['lunara-dispatch-blocks'] ), 'Dispatch block CSS and JS handles must be registered.' );

// --- 2. REST Route & Auth Contract (LUNARA-HUB Basic Auth + MCP OAuth + Desk) ---
foreach ( array( 'lunara/v1/dispatch/pitches', 'lunara/v1/dispatch/pitches/decide', 'lunara/v1/dispatch/pitches/mode' ) as $route ) {
	cc_assert( isset( $GLOBALS['cc_routes'][ $route ] ), 'Missing Dispatch pitches REST route: ' . $route );
	$perm = $GLOBALS['cc_routes'][ $route ]['permission_callback'] ?? null;
	cc_assert( array( 'Lunara_Dispatch_Pitches', 'permissions_check' ) === $perm, 'Route must use Lunara_Dispatch_Pitches::permissions_check: ' . $route );
}
// JF routes must coexist with zero collision.
foreach ( array( 'lunara/v1/dispatch/health', 'lunara/v1/dispatch/ingest', 'lunara/v1/dispatch/drafts' ) as $jf_route ) {
	cc_assert( isset( $GLOBALS['cc_routes'][ $jf_route ] ), 'Missing JF Dispatch REST route alongside pitches routes: ' . $jf_route );
}

// Verify Basic Auth / capability-only permission check (no nonce or bridge token required).
$GLOBALS['cc_can_edit_others'] = true;
cc_assert( true === Lunara_Dispatch_Pitches::permissions_check(), 'User with edit_others_posts must pass permissions_check() with 0 args.' );
$GLOBALS['cc_can_edit_others'] = false;
cc_assert( false === Lunara_Dispatch_Pitches::permissions_check(), 'User without edit_others_posts must fail permissions_check().' );
$GLOBALS['cc_can_edit_others'] = true;

// --- 3. lunara-film-mcp Direct PHP Class Contract ---
cc_assert( class_exists( 'Lunara_Dispatch_Pitches', false ), 'Lunara_Dispatch_Pitches class must exist.' );
cc_assert( method_exists( 'Lunara_Dispatch_Pitches', 'decide_pending' ), 'Lunara_Dispatch_Pitches::decide_pending must exist for lunara-film-mcp.' );
cc_assert( false === Lunara_Dispatch_Pitches::enabled(), 'Pitch mode defaults to disabled.' );

$added = Lunara_Dispatch_Pitches::add_items( array(
	array(
		'url'          => 'https://variety.com/2026/film/news/story-one',
		'title'        => 'First Festival Acquisition Story',
		'source_label' => 'Variety',
		'description'  => 'Major acquisition after premiere screening.',
		'published_at' => '2026-12-15T10:00:00Z',
		'image_url'    => 'https://variety.com/img/one.jpg',
	),
	array(
		'url'          => 'https://hollywoodreporter.com/movies/story-two',
		'title'        => 'Second Studio Slate Announcement',
		'source_label' => 'The Hollywood Reporter',
		'description'  => 'Fall release calendar moves two contenders.',
		'published_at' => '2026-12-15T11:00:00Z',
		'image_url'    => 'https://hollywoodreporter.com/img/two.jpg',
	),
), '2026-12-15 11:30:00' );
cc_assert( 2 === $added, 'add_items() must store two pending pitches.' );

$all = Lunara_Dispatch_Pitches::all();
cc_assert( 2 === count( $all ), 'all() must return both stored pitches.' );
$id1 = (string) $all[0]['id'];
$id2 = (string) $all[1]['id'];
cc_assert( 1 === preg_match( '/^p_[0-9a-f]{16}$/', $id1 ), 'Pitch ID must match p_[0-9a-f]{16}.' );

$presented = Lunara_Dispatch_Pitches::present( $all[0] );
$expected_keys = array( 'id', 'status', 'title', 'url', 'source', 'summary', 'image_url', 'published_at', 'angle', 'created_at', 'decided_at', 'post_ids', 'note' );
cc_assert( $expected_keys === array_keys( $presented ), 'present() must return exact 13 LUNARA-HUB / MCP display keys.' );

// --- 4. LUNARA-HUB & MCP End-to-End REST Payloads ---
// Toggle pitch mode ON via POST /dispatch/pitches/mode.
$mode_resp = Lunara_Dispatch_Pitches::rest_mode( new WP_REST_Request( 'POST', array( 'enabled' => true ) ) );
cc_assert( array( 'pitch_mode' => true ) === $mode_resp && true === Lunara_Dispatch_Pitches::enabled(), 'POST /dispatch/pitches/mode must enable pitch mode.' );

// List pitches via GET /dispatch/pitches (newest first, HUB payload shape).
$list_resp = Lunara_Dispatch_Pitches::rest_list();
cc_assert( true === ( $list_resp['pitch_mode'] ?? null ), 'GET /dispatch/pitches must expose pitch_mode.' );
cc_assert( 2 === ( $list_resp['counts']['pending'] ?? 0 ), 'GET /dispatch/pitches must report pending count.' );
cc_assert( $id2 === ( $list_resp['pitches'][0]['id'] ?? '' ) && $id1 === ( $list_resp['pitches'][1]['id'] ?? '' ), 'GET /dispatch/pitches must order newest first.' );

// MCP strict decide (pending_only: true) approves id1 and triggers writer queue.
$mcp_decide = Lunara_Dispatch_Pitches::rest_decide( new WP_REST_Request( 'POST', array(
	'pending_only' => true,
	'write'        => array( $id1 ),
	'pass'         => array(),
	'angles'       => array( $id1 => 'Lead with theatrical window stakes.' ),
) ) );
cc_assert( ! is_wp_error( $mcp_decide ), 'MCP strict decide must succeed for pending pitch.' );
cc_assert( true === ( $mcp_decide['success'] ?? null ) && 1 === ( $mcp_decide['approved'] ?? -1 ) && 0 === ( $mcp_decide['passed'] ?? -1 ), 'MCP decide response must report approved=1, passed=0.' );
cc_assert( is_array( $mcp_decide['writer'] ?? null ), 'Approving a pitch must invoke embedded Lunara_Dispatch_Plugin::queue_manual_run().' );

// MCP strict decide conflict on already-approved id1 must return 409 lunara_pitch_conflict.
$mcp_conflict = Lunara_Dispatch_Pitches::rest_decide( new WP_REST_Request( 'POST', array(
	'pending_only' => true,
	'write'        => array( $id1 ),
	'pass'         => array(),
	'angles'       => array(),
) ) );
cc_assert( is_wp_error( $mcp_conflict ) && 'lunara_pitch_conflict' === $mcp_conflict->get_error_code() && 409 === ( $mcp_conflict->get_error_data()['status'] ?? 0 ), 'Re-deciding an already-decided pitch with pending_only=true must return 409 lunara_pitch_conflict.' );

// LUNARA-HUB decide (pending_only omitted) passes id2 without queuing writer.
$hub_decide = Lunara_Dispatch_Pitches::rest_decide( new WP_REST_Request( 'POST', array(
	'write'  => array(),
	'pass'   => array( $id2 ),
	'angles' => array(),
) ) );
cc_assert( ! is_wp_error( $hub_decide ), 'HUB decide without pending_only must succeed.' );
cc_assert( true === ( $hub_decide['success'] ?? null ) && 0 === ( $hub_decide['approved'] ?? -1 ) && 1 === ( $hub_decide['passed'] ?? -1 ) && array_key_exists( 'writer', $hub_decide ) && null === $hub_decide['writer'], 'Passing a pitch must return passed=1 and writer=null.' );

fwrite( STDOUT, "Dispatch consumer contracts runtime passed: {$GLOBALS['cc_checks']} checks.\n" );
