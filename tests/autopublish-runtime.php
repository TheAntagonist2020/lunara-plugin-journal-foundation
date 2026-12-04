<?php
/**
 * Automatic publication lane: what publishes, what never does, and what the
 * owner and the public pulse are told.
 *
 * The harness boots the real plugin. The delivery tick, the final publish
 * path, the validator, the image guard and the native fields all run as
 * shipped. The clock is injected. The theme's publish guard is a stand-in
 * with the same contract: a reason function, and a revert that leaves a
 * reason on the post. No network and no production writes.
 *
 * Run: php tests/autopublish-runtime.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['wp_filters']   = array();
$GLOBALS['wp_posts']     = array();
$GLOBALS['wp_meta']      = array();
$GLOBALS['wp_options']   = array();
$GLOBALS['wp_autoload']  = array();
$GLOBALS['wp_transient'] = array();
$GLOBALS['wp_ttl']       = array();
$GLOBALS['wp_events']    = array();
$GLOBALS['wp_single_events'] = array();
$GLOBALS['wp_routes']    = array();
$GLOBALS['wp_redirect']  = '';
$GLOBALS['wp_is_admin']  = false;
$GLOBALS['wp_is_cron']   = false;
$GLOBALS['wp_can']       = true;
$GLOBALS['wp_publishers'] = array( 7 );
$GLOBALS['wp_user_id']   = 7;
$GLOBALS['wp_logged_in'] = false;
$GLOBALS['theme_guard']  = array();
$GLOBALS['revert_publish'] = array();
$GLOBALS['may_publish']  = false;
$GLOBALS['clock']        = new DateTimeImmutable( '2026-12-01 09:00:00', new DateTimeZone( 'America/Chicago' ) );

function control_plane_options() {
    return array(
        'lunara_journal_control_plane_active_version' => 1,
        'lunara_journal_control_plane_versions'       => array(
            array(
                'id'     => 1,
                'config' => array(
                    'config_version' => '1.0.0',
                    'dispatch'       => array(
                        'enabled'          => true,
                        'schedule'         => 'daily',
                        'target_post_type' => 'journal',
                        'post_status'      => 'draft',
                        'provider'         => 'claude',
                        'max_tokens'       => 2200,
                        'models'           => array( 'openai' => '', 'claude' => 'test-model', 'gemini' => '', 'grok' => '' ),
                    ),
                    // The bridge flag stays off unless a check turns it on.
                    'chatgpt'        => array( 'may_publish' => $GLOBALS['may_publish'] ),
                ),
            ),
        ),
    );
}

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_Post {
    public $ID = 0;
    public $post_type = 'post';
    public $post_status = 'draft';
    public $post_title = '';
    public $post_content = '';
    public $post_excerpt = '';
    public $post_name = '';
    public $post_author = 0;
    public $post_parent = 0;
    public $post_date = '2026-11-30 12:00:00';
    public $post_date_gmt = '0000-00-00 00:00:00';
    public $post_modified = '2026-11-30 12:00:00';
    public $post_modified_gmt = '2026-11-30 18:00:00';
    public $post_mime_type = '';
    public $edit_date = false;
    public function __construct( array $data = array() ) {
        foreach ( $data as $key => $value ) { $this->$key = $value; }
    }
}

class WP_REST_Request implements ArrayAccess {
    private $params = array();
    private $json   = array();
    private $headers = array();
    private $method;
    private $route;
    public function __construct( $method = 'GET', $route = '' ) {
        $this->method = strtoupper( (string) $method );
        $this->route  = (string) $route;
    }
    public function get_json_params() { return $this->json; }
    public function set_body( $body ) { $decoded = json_decode( (string) $body, true ); $this->json = is_array( $decoded ) ? $decoded : array(); }
    public function get_param( $key ) { return isset( $this->params[ $key ] ) ? $this->params[ $key ] : null; }
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
    public function set_header( $key, $value ) { $this->headers[ strtolower( (string) $key ) ] = $value; }
    public function get_header( $key ) { return isset( $this->headers[ strtolower( (string) $key ) ] ) ? $this->headers[ strtolower( (string) $key ) ] : ''; }
    public function get_route() { return $this->route; }
    public function get_method() { return $this->method; }
    public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ); }
    #[\ReturnTypeWillChange]
    public function offsetGet( $offset ) { return isset( $this->params[ $offset ] ) ? $this->params[ $offset ] : null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

class WP_REST_Response {
    private $data;
    private $headers = array();
    public function __construct( $data = null ) { $this->data = $data; }
    public function get_data() { return $this->data; }
    public function header( $key, $value ) { $this->headers[ $key ] = $value; }
    public function get_headers() { return $this->headers; }
}

class WP_REST_Server {
    const READABLE   = 'GET';
    const CREATABLE  = 'POST';
    const EDITABLE   = 'POST, PUT, PATCH';
    const DELETABLE  = 'DELETE';
    const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
}

class WP_Query {
    public $found_posts = 0;
    public $posts = array();
    public function __construct( $args = array() ) {
        $this->posts       = get_posts( array_merge( $args, array( 'posts_per_page' => 500 ) ) );
        $this->found_posts = count( $this->posts );
    }
}

/** Raised where WordPress would stop the request. */
class Harness_Stop extends RuntimeException {}

// Hooks. apply_filters() and do_action() both run the registered callbacks.
function did_action( $tag ) { return 'plugins_loaded' === $tag ? 1 : 0; }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $tag, $callback, $priority, $accepted_args ); }
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['wp_filters'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
    return true;
}
function remove_all_filters( $tag ) { unset( $GLOBALS['wp_filters'][ $tag ] ); return true; }
function apply_filters( $tag, $value ) {
    $args = func_get_args();
    array_shift( $args );
    if ( empty( $GLOBALS['wp_filters'][ $tag ] ) ) { return $value; }
    ksort( $GLOBALS['wp_filters'][ $tag ] );
    foreach ( $GLOBALS['wp_filters'][ $tag ] as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            $args[0] = call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
        }
    }
    return $args[0];
}
function do_action( $tag ) {
    $args = func_get_args();
    array_shift( $args );
    if ( empty( $GLOBALS['wp_filters'][ $tag ] ) ) { return; }
    ksort( $GLOBALS['wp_filters'][ $tag ] );
    foreach ( $GLOBALS['wp_filters'][ $tag ] as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
        }
    }
}
/** Run the callbacks that the named classes hooked to an action, as WordPress would. */
function fire_for( $tag, array $classes ) {
    $ran = 0;
    foreach ( isset( $GLOBALS['wp_filters'][ $tag ] ) ? $GLOBALS['wp_filters'][ $tag ] : array() as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            if ( is_array( $entry[0] ) && in_array( $entry[0][0], $classes, true ) ) {
                // do_action() with no argument hands each callback one empty string.
                call_user_func_array( $entry[0], array_slice( array( '' ), 0, $entry[1] ) );
                $ran++;
            }
        }
    }
    return $ran;
}
function hooked( $tag, $callback ) {
    foreach ( isset( $GLOBALS['wp_filters'][ $tag ] ) ? $GLOBALS['wp_filters'][ $tag ] : array() as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            if ( $entry[0] === $callback ) { return true; }
        }
    }
    return false;
}

$GLOBALS['activation_hooks'] = array();
function register_activation_hook( $file, $callback ) { $GLOBALS['activation_hooks'][] = $callback; }
function register_deactivation_hook() {}
function plugin_dir_path( $file ) { return dirname( $file ) . DIRECTORY_SEPARATOR; }
// The plugin carries Dispatch; its block assets need the plugin URL.
function plugin_dir_url( $file ) { return 'https://example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/'; }
function plugins_url( $path = '' ) { return 'https://example.com/wp-content/plugins/journal/' . ltrim( $path, '/' ); }
function flush_rewrite_rules() {}
function is_admin() { return $GLOBALS['wp_is_admin']; }
function wp_doing_cron() { return $GLOBALS['wp_is_cron']; }

function wp_next_scheduled( $hook ) { return isset( $GLOBALS['wp_events'][ $hook ] ) ? $GLOBALS['wp_events'][ $hook ]['at'] : false; }
function wp_schedule_event( $at, $recurrence, $hook ) { $GLOBALS['wp_events'][ $hook ] = array( 'at' => $at, 'recurrence' => $recurrence ); return true; }
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['wp_single_events'][] = array( 'hook' => $hook, 'args' => $args ); return true; }
function wp_unschedule_hook( $hook ) { unset( $GLOBALS['wp_events'][ $hook ] ); return 0; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['wp_events'][ $hook ] ); return 0; }

function wp_cache_delete() { return true; }
function wp_generate_uuid4() { static $n = 0; return 'uuid-' . ( ++$n ); }

function get_option( $key, $default = false ) {
    $control = control_plane_options();
    if ( isset( $control[ $key ] ) ) { return $control[ $key ]; }
    return array_key_exists( $key, $GLOBALS['wp_options'] ) ? $GLOBALS['wp_options'][ $key ] : $default;
}
function update_option( $key, $value, $autoload = null ) {
    $GLOBALS['wp_options'][ $key ] = $value;
    if ( null !== $autoload ) { $GLOBALS['wp_autoload'][ $key ] = $autoload; }
    return true;
}
function add_option( $key, $value, $deprecated = '', $autoload = true ) {
    if ( array_key_exists( $key, $GLOBALS['wp_options'] ) ) { return false; }
    $GLOBALS['wp_options'][ $key ]  = $value;
    $GLOBALS['wp_autoload'][ $key ] = $autoload;
    return true;
}
function delete_option( $key ) { unset( $GLOBALS['wp_options'][ $key ] ); return true; }
function get_transient( $key ) { return array_key_exists( $key, $GLOBALS['wp_transient'] ) ? $GLOBALS['wp_transient'][ $key ] : false; }
function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['wp_transient'][ $key ] = $value; $GLOBALS['wp_ttl'][ $key ] = $ttl; return true; }
function delete_transient( $key ) { unset( $GLOBALS['wp_transient'][ $key ], $GLOBALS['wp_ttl'][ $key ] ); return true; }

function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_kses_allowed_html() { return array(); }
function wp_kses( $value ) { return (string) $value; }
function esc_url_raw( $value ) { return filter_var( (string) $value, FILTER_SANITIZE_URL ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_slash( $value ) { return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_bloginfo() { return 'UTF-8'; }
function wp_hash( $value ) { return hash( 'sha256', (string) $value ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function wp_timezone_string() { return 'America/Chicago'; }
function number_format_i18n( $number ) { return number_format( (float) $number ); }
function current_time( $type, $gmt = false ) {
    $moment = $gmt ? $GLOBALS['clock']->setTimezone( new DateTimeZone( 'UTC' ) ) : $GLOBALS['clock'];
    return 'mysql' === $type ? $moment->format( 'Y-m-d H:i:s' ) : $moment->format( $type );
}

function is_user_logged_in() { return $GLOBALS['wp_logged_in']; }
// A signed-in Journal Desk session: a session token, a valid cookie and the REST nonce.
function wp_get_session_token() { return $GLOBALS['wp_logged_in'] ? 'session-token' : ''; }
function wp_validate_auth_cookie() { return $GLOBALS['wp_logged_in'] ? $GLOBALS['wp_user_id'] : false; }
// A bridge key matches its stored hash when the two are the same text.
function wp_check_password( $password, $hash ) { return (string) $password === (string) $hash; }
function wp_verify_nonce( $nonce, $action ) { return 'nonce-for-' . $action === $nonce ? 1 : false; }
function wp_attachment_is_image( $post_id ) { $post = get_post( $post_id ); return $post && 'attachment' === $post->post_type; }
function current_user_can() { return $GLOBALS['wp_can']; }
function user_can( $user, $capability ) { return in_array( (int) $user, $GLOBALS['wp_publishers'], true ); }
function get_current_user_id() { return $GLOBALS['wp_user_id']; }
function wp_get_current_user() { return (object) array( 'ID' => $GLOBALS['wp_user_id'], 'display_name' => 'Owner', 'user_login' => 'owner' ); }
function wp_nonce_field( $action ) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( 'nonce-for-' . $action ) . '" />'; }
function check_admin_referer( $action ) {
    if ( ! isset( $_POST['_wpnonce'] ) || 'nonce-for-' . $action !== $_POST['_wpnonce'] ) { throw new Harness_Stop( 'bad nonce' ); }
    return 1;
}
function wp_die( $message = '' ) { throw new Harness_Stop( 'wp_die: ' . $message ); }
function wp_safe_redirect( $url ) { $GLOBALS['wp_redirect'] = $url; throw new Harness_Stop( 'redirect' ); }
function submit_button( $text ) { echo '<button type="submit">' . esc_html( $text ) . '</button>'; }
function checked( $current, $value ) { if ( (string) $current === (string) $value ) { echo 'checked="checked"'; } }
function wp_dropdown_users( $args ) { echo '<select name="' . esc_attr( $args['name'] ) . '" data-capability="' . esc_attr( implode( ',', (array) $args['capability'] ) ) . '"><option value="' . esc_attr( (string) $args['selected'] ) . '" selected>user</option></select>'; }

/** Save a post the way WordPress does: guard filter, status transition, save hooks. */
function wp_update_post( $data, $return_error = false ) {
    $id = (int) $data['ID'];
    if ( empty( $GLOBALS['wp_posts'][ $id ] ) ) { return new WP_Error( 'missing_post', 'Missing post.' ); }
    $post = $GLOBALS['wp_posts'][ $id ];
    $old  = $post->post_status;
    $data = wp_unslash( $data );
    // Stand-in for the theme's publish guard: keep the post a draft and say why.
    if ( isset( $data['post_status'] ) && 'publish' === $data['post_status'] && isset( $GLOBALS['revert_publish'][ $id ] ) ) {
        $data['post_status'] = 'draft';
        update_post_meta( $id, '_lunara_publish_guard_reason', array( 'reason' => $GLOBALS['revert_publish'][ $id ], 'attachment_id' => get_post_thumbnail_id( $id ), 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ) );
    }
    foreach ( $data as $key => $value ) {
        if ( 'ID' !== $key ) { $post->$key = $value; }
    }
    $post->post_modified     = current_time( 'mysql' );
    $post->post_modified_gmt = current_time( 'mysql', true );
    do_action( 'transition_post_status', $post->post_status, $old, $post );
    do_action( 'save_post_' . $post->post_type, $id, $post, true );
    return $id;
}
function get_post( $post ) { $id = $post instanceof WP_Post ? $post->ID : (int) $post; return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ] : null; }
function get_post_status( $post ) { $post = get_post( $post ); return $post ? $post->post_status : false; }
function get_post_type( $post ) { $post = get_post( $post ); return $post ? $post->post_type : false; }
function clean_post_cache() {}
function get_posts( $args ) {
    $found = array();
    foreach ( $GLOBALS['wp_posts'] as $id => $post ) {
        if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) { continue; }
        if ( isset( $args['post_status'] ) && 'any' !== $args['post_status'] && ! in_array( $post->post_status, (array) $args['post_status'], true ) ) { continue; }
        if ( isset( $args['post_parent'] ) && (int) $post->post_parent !== (int) $args['post_parent'] ) { continue; }
        if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) { continue; }
        if ( isset( $args['meta_key'] ) ) {
            if ( ! isset( $GLOBALS['wp_meta'][ $id ][ $args['meta_key'] ] ) ) { continue; }
            if ( isset( $args['meta_value'] ) && get_post_meta( $id, $args['meta_key'], true ) !== $args['meta_value'] ) { continue; }
        }
        if ( ! empty( $args['date_query'][0] ) ) {
            $range = $args['date_query'][0];
            if ( isset( $range['after'] ) && $post->post_date < $range['after'] ) { continue; }
            if ( isset( $range['before'] ) && $post->post_date > $range['before'] ) { continue; }
        }
        $found[] = $post;
    }
    $orderby = isset( $args['orderby'] ) ? $args['orderby'] : 'date';
    $field   = 'ID' === $orderby ? 'ID' : ( 'modified' === $orderby ? 'post_modified_gmt' : 'post_date' );
    usort( $found, static function ( $left, $right ) use ( $field ) { return $left->$field <=> $right->$field; } );
    if ( ! isset( $args['order'] ) || 'DESC' === strtoupper( $args['order'] ) ) { $found = array_reverse( $found ); }
    $found = array_slice( $found, 0, isset( $args['posts_per_page'] ) && $args['posts_per_page'] > 0 ? $args['posts_per_page'] : 5 );
    if ( isset( $args['fields'] ) && 'ids' === $args['fields'] ) {
        return array_map( static function ( $post ) { return $post->ID; }, $found );
    }
    return $found;
}

// Post meta, shaped like WordPress: key => list of values, unslashed on write.
// The meta actions fire as in WordPress: no action when the stored value is unchanged or the row is absent.
function update_post_meta( $post_id, $key, $value ) {
    $value  = wp_unslash( $value );
    $exists = isset( $GLOBALS['wp_meta'][ $post_id ][ $key ] );
    if ( $exists && array( $value ) === $GLOBALS['wp_meta'][ $post_id ][ $key ] ) { return false; }
    $GLOBALS['wp_meta'][ $post_id ][ $key ] = array( $value );
    do_action( $exists ? 'updated_post_meta' : 'added_post_meta', 1, $post_id, $key, $value );
    return true;
}
function add_post_meta( $post_id, $key, $value ) {
    $GLOBALS['wp_meta'][ $post_id ][ $key ][] = wp_unslash( $value );
    do_action( 'added_post_meta', 1, $post_id, $key, wp_unslash( $value ) );
    return true;
}
function get_post_meta( $post_id, $key = '', $single = false ) {
    $all = isset( $GLOBALS['wp_meta'][ $post_id ] ) ? $GLOBALS['wp_meta'][ $post_id ] : array();
    if ( '' === $key ) { return $all; }
    if ( ! isset( $all[ $key ] ) ) { return $single ? '' : array(); }
    return $single ? $all[ $key ][0] : $all[ $key ];
}
function delete_post_meta( $post_id, $key ) {
    $exists = isset( $GLOBALS['wp_meta'][ $post_id ][ $key ] );
    unset( $GLOBALS['wp_meta'][ $post_id ][ $key ] );
    if ( $exists ) { do_action( 'deleted_post_meta', array( 1 ), $post_id, $key, '' ); }
    return $exists;
}
function seed_meta( $post_id, array $meta ) {
    foreach ( $meta as $key => $value ) { $GLOBALS['wp_meta'][ $post_id ][ $key ] = array( $value ); }
}

function taxonomy_exists() { return true; }
function wp_get_post_terms() { return array(); }
function wp_get_object_terms() { return array(); }
function post_type_exists() { return true; }
function register_post_type() {}
function register_taxonomy() {}
function register_taxonomy_for_object_type() { return true; }
function register_post_meta() { return true; }
function register_rest_route( $namespace, $route, $args ) { $GLOBALS['wp_routes'][ $namespace . $route ] = $args; return true; }

function set_post_thumbnail( $post_id, $attachment_id ) { return update_post_meta( $post_id, '_thumbnail_id', (int) $attachment_id ); }
function get_post_thumbnail_id( $post_id ) { return (int) get_post_meta( $post_id, '_thumbnail_id', true ); }
function get_post_mime_type( $post_id ) { $post = get_post( $post_id ); return $post ? $post->post_mime_type : ''; }
function wp_get_attachment_url( $post_id ) { return get_post( $post_id ) ? 'https://example.com/uploads/' . (int) $post_id . '.jpg' : false; }
function wp_get_attachment_metadata( $post_id ) { return isset( $GLOBALS['attachment_size'][ $post_id ] ) ? $GLOBALS['attachment_size'][ $post_id ] : array( 'width' => 1920, 'height' => 1080 ); }
function wp_get_attachment_image_src( $post_id ) { $size = wp_get_attachment_metadata( $post_id ); return array( 'https://example.com/image.jpg', $size['width'], $size['height'] ); }

function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . ltrim( $path, '/' ); }
function rest_url( $path = '' ) { return 'https://example.com/wp-json/' . ltrim( $path, '/' ); }
function get_the_title( $post ) { $post = get_post( $post ); return $post ? $post->post_title : ''; }
function get_permalink( $post ) { $post = get_post( $post ); return $post ? 'https://example.com/journal/' . $post->ID : ''; }
function get_preview_post_link( $post ) { return get_permalink( $post ) . '?preview=true'; }
function get_edit_post_link( $post ) { return 'https://example.com/wp-admin/post.php?post=' . (int) ( is_object( $post ) ? $post->ID : $post ); }
function get_post_time( $format, $gmt, $post ) { $post = get_post( $post ); return $post ? $post->post_date : ''; }
function get_post_modified_time( $format, $gmt, $post ) { $post = get_post( $post ); return $post ? ( $gmt ? $post->post_modified_gmt : $post->post_modified ) : ''; }

/** The theme contract: '' when the featured image passes, or a short reason. */
function lunara_featured_image_guard_reason( $post_id ) {
    return isset( $GLOBALS['theme_guard'][ $post_id ] ) ? $GLOBALS['theme_guard'][ $post_id ] : '';
}

$GLOBALS['lane_checks'] = 0;
function lane_assert( $condition, $message ) {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    $GLOBALS['lane_checks']++;
}

require dirname( __DIR__ ) . '/lunara-journal-foundation.php';

// The worker reads its clock through this filter.
add_filter( 'lunara_journal_delivery_now', static function () { return $GLOBALS['clock']; } );

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------
function set_clock( $local ) {
    $GLOBALS['clock'] = new DateTimeImmutable( $local, new DateTimeZone( 'America/Chicago' ) );
}
function gmt_clock( $offset_seconds = 0 ) {
    return gmdate( 'Y-m-d H:i:s', $GLOBALS['clock']->getTimestamp() + $offset_seconds );
}
function passing_gate() {
    return array(
        'passed'           => true,
        'checks'           => array( 'ai_written' => array( 'ok' => true, 'note' => '' ), 'source_age' => array( 'ok' => true, 'note' => '' ) ),
        'checked_at'       => gmdate( 'c', $GLOBALS['clock']->getTimestamp() ),
        'dispatch_version' => '3.5.0',
    );
}
/** A Dispatch draft that passes every rule, generated one hour before the clock. */
function dispatch_draft( $id, array $meta = array(), array $post = array() ) {
    $GLOBALS['wp_posts'][ $id ] = new WP_Post( array_merge( array(
        'ID'                => $id,
        'post_type'         => 'journal',
        'post_status'       => 'draft',
        'post_title'        => 'Studio dates its next feature ' . $id,
        'post_excerpt'      => 'A short summary.',
        'post_content'      => '<p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph with context.</p><p>Source: Variety.</p>',
        'post_date'         => $GLOBALS['clock']->modify( '-1 hour' )->format( 'Y-m-d H:i:s' ),
        // WordPress stores no modified time for a draft that was filed and never saved.
        'post_modified_gmt' => '0000-00-00 00:00:00',
    ), $post ) );
    // Seeded with no meta action, as rows that were stored before this request.
    $GLOBALS['wp_meta'][ $id ] = array( '_thumbnail_id' => array( 99 ) );
    seed_meta( $id, array_merge( array(
        'journal_deck'                      => 'A deck.',
        'journal_seo_description'           => 'A search description.',
        'journal_status'                    => 'needs_chatgpt_review',
        'journal_ready_for_review'          => 1,
        'journal_source_items'              => array( array( 'source_url' => 'https://variety.com/story', 'source_publication' => 'Variety' ) ),
        '_lunara_dispatch_run_id'           => 'run-' . $id,
        '_lunara_dispatch_publish_gate'     => passing_gate(),
        '_lunara_journal_initial_provider'  => 'claude',
        '_lunara_journal_generated_at_gmt'  => gmt_clock( -3600 ),
    ), $meta ) );
    foreach ( $meta as $key => $value ) {
        if ( null === $value ) { unset( $GLOBALS['wp_meta'][ $id ][ $key ] ); }
    }
    return $id;
}
function published_entry( $id, $local, $author = 0 ) {
    $moment = new DateTimeImmutable( $local, new DateTimeZone( 'America/Chicago' ) );
    $GLOBALS['wp_posts'][ $id ] = new WP_Post( array(
        'ID' => $id, 'post_type' => 'journal', 'post_status' => 'publish', 'post_title' => 'Published by hand ' . $id, 'post_author' => $author,
        'post_date' => $moment->format( 'Y-m-d H:i:s' ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $moment->getTimestamp() ),
    ) );
}
/** A request to the bridge routes, as the ChatGPT action or the Journal Desk proxy sends it. */
function bridge_request( $id, array $body = array() ) {
    $request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/' . $id );
    $request->set_param( 'id', $id );
    $request->set_body( wp_json_encode( $body ) );
    return $request;
}
/** Open the bridge workspace of one draft with an access key, through the real permission check. */
function bridge_open( $id, $key ) {
    $request = new WP_REST_Request( 'GET', '/lunara/v1/journal/desk/drafts/' . $id );
    $request->set_param( 'id', $id );
    $request->set_header( 'x-lunara-bridge-token', $key );
    $allowed = Lunara_Journal_Foundation::rest_permissions_check( $request );
    return true === $allowed ? Lunara_Journal_Fast_Desk::rest_open_workspace( $request ) : $allowed;
}
/** The autosave WordPress keeps when a person who is not the author types in the editor and does not save. */
function editor_autosave( $id, $revision_id, $title ) {
    $GLOBALS['wp_posts'][ $revision_id ] = new WP_Post( array(
        'ID' => $revision_id, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $id, 'post_name' => $id . '-autosave-v1',
        'post_title' => $title, 'post_author' => 7, 'post_modified' => current_time( 'mysql' ), 'post_modified_gmt' => current_time( 'mysql', true ),
    ) );
}
/** Call a Journal Desk app route as the signed-in owner. */
function desk_call( $operation, $id, array $body = array(), $method = 'POST' ) {
    $request = new WP_REST_Request( $method, '/lunara/v1/journal/app/drafts/' . $id );
    $request->set_param( 'id', $id );
    $request->set_header( 'X-WP-Nonce', 'nonce-for-wp_rest' );
    $request->set_body( wp_json_encode( $body ) );
    $GLOBALS['wp_logged_in'] = true;
    try {
        return call_user_func( array( 'Lunara_Journal_Desk_API', $operation ), $request );
    } finally {
        $GLOBALS['wp_logged_in'] = false;
    }
}
/** The reasons the lane gives for one draft right now. An empty list means it would publish. */
function lane_reasons( $id ) {
    $verdict = Lunara_Journal_Autopublish::evaluate( get_post( $id ), $GLOBALS['clock'], Lunara_Journal_Autopublish::policy() );
    return $verdict['reasons'];
}
function tick_at( $local ) {
    set_clock( $local );
    Lunara_Journal_Publishing::tick();
}
function lane_log() { return Lunara_Journal_Autopublish::log_rows(); }
function last_row() { $rows = lane_log(); return $rows ? $rows[ count( $rows ) - 1 ] : null; }
function status_of( $id ) { return get_post_status( $id ); }
/** Set the Control Plane flag that governs the ChatGPT bridge actor. */
function bridge_flag( $on ) {
    $GLOBALS['may_publish'] = (bool) $on;
    Lunara_Journal_Control_Plane::flush_active_config_cache();
}
/** A clean site: one usable image, no entries, no log, a floor of zero. */
function reset_site( $mode = 'on' ) {
    $GLOBALS['wp_posts']       = array( 99 => new WP_Post( array( 'ID' => 99, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) ) );
    $GLOBALS['wp_meta']        = array( 99 => array( '_wp_attachment_image_alt' => array( 'A film still' ) ) );
    $GLOBALS['wp_options']     = array( 'lunara_journal_autopublish_floor_id' => 0 );
    $GLOBALS['wp_transient']   = array();
    $GLOBALS['attachment_size'] = array();
    $GLOBALS['theme_guard']    = array();
    $GLOBALS['revert_publish'] = array();
    bridge_flag( false );
    if ( null !== $mode ) { $GLOBALS['wp_options']['lunara_journal_autopublish_mode'] = $mode; }
    set_clock( '2026-12-01 09:00:00' );
    Lunara_Journal_Image_Guard::clear_cache();
}
/** One draft alone on a clean site, mode on, inside the window: does a tick publish it? */
function lone_draft_outcome( array $meta = array(), array $post = array() ) {
    reset_site( 'on' );
    dispatch_draft( 500, $meta, $post );
    tick_at( '2026-12-01 09:00:00' );
    $row = last_row();
    return array( 'status' => status_of( 500 ), 'reasons' => $row ? $row['reasons'] : array(), 'decision' => $row ? $row['decision'] : '', 'row' => $row );
}

// ---------------------------------------------------------------------------
// 1. The default is a dry run. It publishes nothing and says what it would do.
// ---------------------------------------------------------------------------
reset_site( null );
unset( $GLOBALS['wp_options']['lunara_journal_autopublish_floor_id'] );
lane_assert( 'dry-run' === Lunara_Journal_Autopublish::mode(), 'With no stored mode the lane must be a dry run.' );
update_option( 'lunara_journal_autopublish_mode', 'publish-everything' );
lane_assert( 'dry-run' === Lunara_Journal_Autopublish::mode(), 'An unreadable stored mode must count as a dry run, never as On.' );
delete_option( 'lunara_journal_autopublish_mode' );
lane_assert( null === Lunara_Journal_Autopublish::floor(), 'A floor that was never set must read as unset.' );

// Drafts that exist before the lane first runs. Each would pass every other rule.
dispatch_draft( 100 );
dispatch_draft( 101 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 101 === Lunara_Journal_Autopublish::floor(), 'The first run must set the floor to the highest Journal ID that exists.' );
lane_assert( array() === lane_log(), 'Drafts at or below the floor are not candidates and must not be logged.' );

dispatch_draft( 110 );
tick_at( '2026-12-01 09:05:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 110 ) && '' === get_post_meta( 110, '_lunara_journal_published_at_gmt', true ), 'A dry run must publish nothing.' );
lane_assert( 1 === count( lane_log() ) && 'would-publish' === $row['decision'] && 110 === $row['post_id'] && 'dry-run' === $row['mode'], 'A dry run must log the draft it would publish.' );
lane_assert( 99 === get_post_thumbnail_id( 110 ) && 1 === (int) get_post_meta( 110, 'journal_ready_for_review', true ), 'A dry run must leave the draft as it found it.' );

// The owner reads the screen during the dry run. The draft the dry run logged
// is what On would publish, so it still counts, and the screen names it.
$rehearsed_view = Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] );
lane_assert( 1 === $rehearsed_view['eligible_now'] && array( 110 ) === $rehearsed_view['rehearsed'], 'A draft the dry run logged must still count as eligible, and the payload must name it. Got: ' . wp_json_encode( array( $rehearsed_view['eligible_now'], $rehearsed_view['rehearsed'] ) ) );
$rehearsed_why = implode( ' ', $rehearsed_view['why'] );
wp_update_post( array( 'ID' => 110, 'post_status' => 'trash' ) );
$empty_why = implode( ' ', Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] )['why'] );
$GLOBALS['wp_posts'][110]->post_status       = 'draft';
$GLOBALS['wp_posts'][110]->post_modified_gmt = '0000-00-00 00:00:00';
unset( $GLOBALS['wp_meta'][110]['_lunara_journal_autopublish_withdrawn'] );
lane_assert( false !== strpos( $rehearsed_why, '#110' ) && false === strpos( $empty_why, '#110' ) && $rehearsed_why !== $empty_why, 'The screen must not read the same with a logged draft waiting as with no draft at all. Got: ' . $rehearsed_why );
lane_assert( array() === lane_reasons( 110 ), 'Fixture: the draft is back as it was.' );

dispatch_draft( 111 );
tick_at( '2026-12-01 10:05:00' );
$row = last_row();
lane_assert( 'skipped' === $row['decision'] && 111 === $row['post_id'] && array( 'spacing_wait' ) === $row['reasons'], 'A dry run must apply the spacing to what it would have published.' );
tick_at( '2026-12-01 11:05:00' );
lane_assert( 2 === count( lane_log() ), 'A skip that repeats the newest row must not be written again.' );
tick_at( '2026-12-01 12:05:00' );
$row = last_row();
lane_assert( 'would-publish' === $row['decision'] && 111 === $row['post_id'] && 'draft' === status_of( 111 ), 'After 180 minutes the dry run must log the second draft and still publish nothing.' );

// ---------------------------------------------------------------------------
// 2. Mode off does nothing at all.
// ---------------------------------------------------------------------------
reset_site( 'off' );
dispatch_draft( 200 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 200 ) && array() === lane_log(), 'With the mode off the lane must publish nothing and log nothing.' );

// ---------------------------------------------------------------------------
// 3. Mode on: one eligible draft publishes, and a second waits for the spacing.
// ---------------------------------------------------------------------------
reset_site( 'on' );
update_option( 'lunara_journal_autopublish_author', 7 );
dispatch_draft( 300, array( '_lunara_journal_generated_at_gmt' => gmt_clock( -7200 ) ) );
dispatch_draft( 301 );
lane_assert( false === $GLOBALS['may_publish'], 'Fixture: the bridge flag chatgpt.may_publish is off.' );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 301 ) && 'draft' === status_of( 300 ), 'One tick must publish exactly one entry, the newest eligible draft, with the bridge flag off.' );
$row = last_row();
lane_assert( 'published' === $row['decision'] && 301 === $row['post_id'] && 'on' === $row['mode'] && 1 === $row['counts']['published_today'] && 3 === $row['counts']['daily_cap'], 'The log row must name the entry, the decision, the mode and the day count.' );
lane_assert( 'published' === Lunara_Journal_Fields::get( 301, 'journal_status' ) && ! in_array( get_post_meta( 301, 'journal_ready_for_review', true ), array( 1, '1', true ), true ), 'A published entry must read published, with the ready-for-review flag cleared.' );
lane_assert( 'Lunara Film Journal Autopublisher' === get_post_meta( 301, '_lunara_journal_published_by_actor', true ), 'The published record must name the autopublisher as the actor.' );
lane_assert( '' === (string) get_post_meta( 301, 'journal_human_reviewer', true ), 'The autopublisher must not be written as the human reviewer.' );
$bridge_log = get_post_meta( 301, '_lunara_journal_bridge_log', false );
$publish_row = end( $bridge_log );
lane_assert( is_array( $publish_row ) && 'publish' === $publish_row['action'] && 'Lunara Film Journal Autopublisher' === $publish_row['actor'] && 'automatic' === $publish_row['context']['lane'], 'The entry must carry a bridge log row for the automatic publish.' );
lane_assert( 1 === (int) get_post_meta( 301, '_jetpack_dont_email_post_to_subs', true ) && '0' === (string) get_post_meta( 301, 'jetpack_publicize_feature_enabled', true ), 'Email and social sharing must be switched off again just before the publish.' );
lane_assert( 7 === (int) get_post( 301 )->post_author, 'An entry with no author must get the chosen author.' );
lane_assert( '2026-12-01 09:00:00' === get_post( 301 )->post_date, 'The entry must be dated at the moment it was published.' );

tick_at( '2026-12-01 10:00:00' );
lane_assert( 'draft' === status_of( 300 ), 'One hour after a publication the next draft must wait.' );
$row = last_row();
lane_assert( 'skipped' === $row['decision'] && 300 === $row['post_id'] && array( 'spacing_wait' ) === $row['reasons'], 'The wait must be logged once, with the spacing as the reason.' );
tick_at( '2026-12-01 11:59:00' );
lane_assert( 'draft' === status_of( 300 ), 'At 179 minutes the next draft must still wait.' );
tick_at( '2026-12-01 12:00:00' );
lane_assert( 'publish' === status_of( 300 ), 'At 180 minutes the next draft must publish.' );

// One tick delivers one entry, whatever the lane. A timed item that a person
// approved is due in the same tick as an automatic draft. The timed item goes
// first. Its approval ends within the hour, so it cannot wait for the next tick.
function approve_delivery( $id, $publish_at, $expires ) {
    seed_meta( $id, array( Lunara_Journal_Publishing::META => array( 'revision' => Lunara_Journal_Desk_API::revision_for_post( $id ), 'approved_by' => 7, 'approved_at' => time() - 60, 'expires' => $expires, 'publish_at' => $publish_at, 'evergreen' => false ) ) );
}
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 320 );
dispatch_draft( 321, array( '_lunara_dispatch_run_id' => null ) );
approve_delivery( 321, time() - 10, time() + 600 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 321 ), 'A timed item that a person approved must go out in the tick of its due time, also when an automatic draft is eligible.' );
lane_assert( 'draft' === status_of( 320 ), 'When the timed item takes the tick, the same tick must deliver nothing else.' );
lane_assert( 'Lunara Film Journal Autopublisher' !== get_post_meta( 321, '_lunara_journal_published_by_actor', true ), 'A delivery a person approved must not be credited to the autopublisher.' );
tick_at( '2026-12-01 10:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 320 ) && 'skipped' === $row['decision'] && array( 'spacing_wait' ) === $row['reasons'], 'The spacing counts the timed delivery: one hour after it the lane waits.' );
tick_at( '2026-12-01 11:59:00' );
lane_assert( 'draft' === status_of( 320 ), 'At 179 minutes after the timed delivery the lane still waits.' );
tick_at( '2026-12-01 12:00:00' );
lane_assert( 'publish' === status_of( 320 ), 'At 180 minutes after the timed delivery the automatic draft publishes.' );

// A timed item that cannot be delivered must not hold up the automatic lane.
reset_site( 'on' );
dispatch_draft( 323 );
dispatch_draft( 324, array( '_lunara_dispatch_run_id' => null ) );
approve_delivery( 324, time() - 10, time() + DAY_IN_SECONDS );
lane_assert( false === $GLOBALS['may_publish'], 'Fixture: the bridge flag is off, so the timed delivery is refused.' );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 324 ) && 'publish' === status_of( 323 ), 'When the due timed item is refused, the automatic lane still gets the tick.' );

// A timed item that is not due yet leaves the tick to the automatic lane.
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 325 );
dispatch_draft( 326, array( '_lunara_dispatch_run_id' => null ) );
approve_delivery( 326, time() + 6 * HOUR_IN_SECONDS, time() + DAY_IN_SECONDS );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 325 ) && 'draft' === status_of( 326 ), 'A timed item that is not due must wait, and the automatic lane publishes.' );

// A reserve item is an article a person read and approved, and its approval
// ends within the day. It must go out on a day the lane publishes too, ahead
// of the drafts nobody read, inside the shared cap and spacing.
reset_site( 'on' );
bridge_flag( true );
set_clock( '2026-12-01 07:30:00' );
dispatch_draft( 327 );
dispatch_draft( 328 );
dispatch_draft( 329, array( '_lunara_dispatch_run_id' => null ) );
dispatch_draft( 331, array( '_lunara_dispatch_run_id' => null ) );
approve_delivery( 329, 0, time() + DAY_IN_SECONDS );
tick_at( '2026-12-01 08:00:00' );
lane_assert( 'publish' === status_of( 328 ) && 'draft' === status_of( 329 ), 'Before 10:00 the reserve waits, and the automatic lane publishes.' );
tick_at( '2026-12-01 10:00:00' );
lane_assert( 'draft' === status_of( 329 ) && 'draft' === status_of( 327 ), 'Two hours after the automatic entry, nothing goes out: the reserve shares the spacing.' );
tick_at( '2026-12-01 11:00:00' );
lane_assert( 'publish' === status_of( 329 ), 'A reserve item a person approved must go out on a day the automatic lane already published.' );
lane_assert( 'draft' === status_of( 327 ) && 'Lunara Film Journal Autopublisher' !== get_post_meta( 329, '_lunara_journal_published_by_actor', true ), 'The reserve item takes the tick ahead of the unread draft, and is not credited to the autopublisher.' );
// A second reserve item waits for another day. The reserve still gives one entry a day.
approve_delivery( 331, 0, time() + DAY_IN_SECONDS );
tick_at( '2026-12-01 14:00:00' );
lane_assert( 'draft' === status_of( 331 ) && 'publish' === status_of( 327 ), 'After a reserve delivery, the next slot of the day goes to the automatic lane, not to a second reserve item.' );
tick_at( '2026-12-01 17:00:00' );
lane_assert( 'draft' === status_of( 331 ) && 3 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ), 'The reserve delivery counts toward the shared daily cap.' );

// With the lane off, the reserve behaves as before: one entry on a day with nothing.
reset_site( 'off' );
bridge_flag( true );
set_clock( '2026-12-01 07:30:00' );
dispatch_draft( 332, array( '_lunara_dispatch_run_id' => null ) );
dispatch_draft( 333, array( '_lunara_dispatch_run_id' => null ) );
approve_delivery( 332, 0, time() + DAY_IN_SECONDS );
approve_delivery( 333, 0, time() + DAY_IN_SECONDS );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 332 ) && 'draft' === status_of( 333 ), 'The reserve never delivers before 10:00.' );
tick_at( '2026-12-01 10:00:00' );
tick_at( '2026-12-01 14:00:00' );
tick_at( '2026-12-01 18:00:00' );
lane_assert( 1 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ), 'With the lane off, the reserve delivers one entry a day and no more.' );

// A person scheduled a Dispatch draft for later. The lane must not publish it early.
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 330 );
approve_delivery( 330, time() + 9 * HOUR_IN_SECONDS, time() + DAY_IN_SECONDS );
lane_assert( '' === Lunara_Journal_Publishing::approval_problem( get_post( 330 ), get_post_meta( 330, Lunara_Journal_Publishing::META, true ) ), 'Fixture: the approval is valid.' );
tick_at( '2026-12-01 09:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 330 ), 'A draft that a person scheduled for later must not be published by the lane.' );
lane_assert( 'skipped' === $row['decision'] && 330 === $row['post_id'] && array( 'human_delivery_pending' ) === $row['reasons'], 'The skip row must say that a person scheduled the draft.' );
// The person removes the approval. The draft is the lane's again.
delete_post_meta( 330, Lunara_Journal_Publishing::META );
tick_at( '2026-12-01 10:00:00' );
lane_assert( 'publish' === status_of( 330 ) && 'Lunara Film Journal Autopublisher' === get_post_meta( 330, '_lunara_journal_published_by_actor', true ), 'Without an approval the draft goes back to the automatic lane.' );

// ---------------------------------------------------------------------------
// 3b. An entry the owner pulled back to draft is never published again.
// ---------------------------------------------------------------------------
reset_site( 'on' );
dispatch_draft( 340 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 340 ), 'Fixture: the lane published the entry at 09:00.' );
set_clock( '2026-12-01 09:20:00' );
wp_update_post( array( 'ID' => 340, 'post_status' => 'draft' ) );
lane_assert( 'draft' === status_of( 340 ) && 1 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ), 'An entry the lane put out must still count toward the day after the owner pulls it back.' );
tick_at( '2026-12-01 10:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 340 ), 'An entry the owner pulled back to draft must stay a draft.' );
lane_assert( 'skipped' === $row['decision'] && 340 === $row['post_id'] && in_array( 'published_before', $row['reasons'], true ), 'The skip row must say the entry was public before. Got: ' . implode( ', ', $row['reasons'] ) );
tick_at( '2026-12-01 13:00:00' );
tick_at( '2026-12-02 09:00:00' );
$times_published = count( array_filter( lane_log(), static function ( $logged ) { return 340 === $logged['post_id'] && 'published' === $logged['decision']; } ) );
lane_assert( 'draft' === status_of( 340 ) && 1 === $times_published, 'The lane must publish an entry once at most. Got ' . $times_published . ' publications.' );

// A withdrawal is a stop signal. It must not make room for the next draft.
reset_site( 'on' );
dispatch_draft( 342 );
dispatch_draft( 343 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 343 ) && 'draft' === status_of( 342 ), 'Fixture: the lane published the newer draft at 09:00.' );
set_clock( '2026-12-01 09:10:00' );
wp_update_post( array( 'ID' => 343, 'post_status' => 'draft' ) );
tick_at( '2026-12-01 10:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 342 ) && 'skipped' === $row['decision'] && 342 === $row['post_id'] && array( 'spacing_wait' ) === $row['reasons'], 'One hour after an entry the owner pulled back, the next draft must wait for the spacing. Got: ' . $row['decision'] . ' ' . implode( ', ', $row['reasons'] ) );
tick_at( '2026-12-01 11:59:00' );
lane_assert( 'draft' === status_of( 342 ), 'The spacing counts from the entry that was pulled back: 179 minutes is too soon.' );
tick_at( '2026-12-01 12:00:00' );
lane_assert( 'publish' === status_of( 342 ), 'After the full spacing the next draft may go out.' );

// The owner pulls back every entry the lane puts out. The day still ends at the cap.
reset_site( 'on' );
set_clock( '2026-12-01 07:30:00' );
foreach ( array( 344, 345, 346, 347, 348, 349 ) as $id ) { dispatch_draft( $id ); }
foreach ( range( 8, 21 ) as $hour ) {
    tick_at( sprintf( '2026-12-01 %02d:00:00', $hour ) );
    foreach ( array( 344, 345, 346, 347, 348, 349 ) as $id ) {
        if ( 'publish' === status_of( $id ) ) { wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); }
    }
}
$put_out = array_values( array_filter( lane_log(), static function ( $logged ) { return 'published' === $logged['decision']; } ) );
lane_assert( 3 === count( $put_out ), 'With every entry pulled back, the lane must still put out no more than the daily cap. Got ' . count( $put_out ) . '.' );
lane_assert( 3 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ) && in_array( 'daily_cap_reached', Lunara_Journal_Autopublish::decide( $GLOBALS['clock'] )['limits'], true ), 'The day count and the cap must both include the entries that were pulled back.' );
tick_at( '2026-12-02 08:00:00' );
lane_assert( 4 === count( array_filter( lane_log(), static function ( $logged ) { return 'published' === $logged['decision']; } ) ), 'A new day starts a new count.' );

// The same holds for an entry a person published from the editor and then
// pulled back, also after every other mark of the publication is gone.
reset_site( 'on' );
dispatch_draft( 341 );
set_clock( '2026-12-01 08:30:00' );
wp_update_post( array( 'ID' => 341, 'post_status' => 'publish', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ) ) );
wp_update_post( array( 'ID' => 341, 'post_status' => 'trash' ) );
wp_update_post( array( 'ID' => 341, 'post_status' => 'draft' ) );
set_clock( '2026-12-01 09:00:00' );
seed_meta( 341, array( 'journal_status' => 'needs_chatgpt_review', '_lunara_dispatch_publish_gate' => passing_gate() ) );
$withdrawn = Lunara_Journal_Autopublish::evaluate( get_post( 341 ), $GLOBALS['clock'], Lunara_Journal_Autopublish::policy() );
lane_assert( array( 'published_before' ) === $withdrawn['reasons'], 'An entry that was public, then trashed and restored, must be held back for that reason alone. Got: ' . implode( ', ', $withdrawn['reasons'] ) );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 341 ), 'A restored entry that was public before must stay a draft.' );

// ---------------------------------------------------------------------------
// 3c. The gate verdict covers the text Dispatch filed, not a later edit.
// ---------------------------------------------------------------------------
reset_site( 'on' );
dispatch_draft( 350 );
set_clock( '2026-12-01 09:40:00' );
wp_update_post( array( 'ID' => 350, 'post_content' => '<p>UNFINISHED REWRITE notes to self. ' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph.</p>' ) );
tick_at( '2026-12-01 10:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 350 ), 'A draft that was saved after the gate check must not be published by the lane.' );
lane_assert( 'skipped' === $row['decision'] && array( 'edited_after_gate' ) === $row['reasons'], 'The skip row must say the draft was edited after the gate check. Got: ' . implode( ', ', $row['reasons'] ) );
// Dispatch files the text again and checks it in that run. The new verdict covers it.
seed_meta( 350, array( '_lunara_dispatch_publish_gate' => passing_gate(), '_lunara_journal_generated_at_gmt' => gmt_clock() ) );
tick_at( '2026-12-01 11:00:00' );
lane_assert( 'publish' === status_of( 350 ), 'A new filing whose gate verdict is newer than the last save covers the draft again.' );

// The bridge route still obeys its own flag. The lane does not lift it.
bridge_flag( false );
dispatch_draft( 302 );
$request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/302/publish' );
$request->set_param( 'id', 302 );
$request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
$refused = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
lane_assert( is_wp_error( $refused ) && 'lunara_publish_disabled' === $refused->get_error_code() && 'draft' === status_of( 302 ), 'The bridge publish route must stay closed while chatgpt.may_publish is off.' );

// Author fallbacks.
reset_site( 'on' );
update_option( 'lunara_journal_autopublish_author', 55 ); // Not a publisher.
published_entry( 310, '2026-11-30 10:00:00', 12 );
dispatch_draft( 311 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 311 ) && 12 === (int) get_post( 311 )->post_author, 'When the chosen user cannot publish, the author of the newest published entry is used.' );
reset_site( 'on' );
update_option( 'lunara_journal_autopublish_author', 7 );
dispatch_draft( 312, array(), array( 'post_author' => 3 ) );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 312 ) && 3 === (int) get_post( 312 )->post_author, 'An entry that has an author must keep it.' );

// An announcement is possible only through the filter.
reset_site( 'on' );
add_filter( 'lunara_journal_autopublish_announce', static function () { return true; } );
dispatch_draft( 313, array( '_jetpack_dont_email_post_to_subs' => 0 ) );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 313 ) && 0 === (int) get_post_meta( 313, '_jetpack_dont_email_post_to_subs', true ), 'With the announce filter on, the email switch must be left as stored.' );
remove_all_filters( 'lunara_journal_autopublish_announce' );

// ---------------------------------------------------------------------------
// 4. The cap of three holds across manual and automatic publications.
// ---------------------------------------------------------------------------
reset_site( 'on' );
dispatch_draft( 400 );
tick_at( '2026-12-01 08:00:00' );
lane_assert( 'publish' === status_of( 400 ), 'Fixture: the first automatic entry of the day publishes at 08:00.' );

// A person publishes one from the editor. No plugin route is involved.
set_clock( '2026-12-01 11:00:00' );
dispatch_draft( 401, array( '_lunara_dispatch_run_id' => null ) );
wp_update_post( array( 'ID' => 401, 'post_status' => 'publish', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ) ) );
lane_assert( 'published' === Lunara_Journal_Fields::get( 401, 'journal_status' ), 'An entry published from the editor must read published, not needs_chatgpt_review.' );
lane_assert( ! in_array( get_post_meta( 401, 'journal_ready_for_review', true ), array( 1, '1', true ), true ), 'An entry published from the editor must have the ready-for-review flag cleared.' );

dispatch_draft( 402 );
tick_at( '2026-12-01 13:00:00' );
lane_assert( 'draft' === status_of( 402 ), 'The spacing counts a manual publication: 120 minutes after it nothing goes out.' );
tick_at( '2026-12-01 14:00:00' );
lane_assert( 'publish' === status_of( 402 ), 'The third entry of the day publishes 180 minutes after the manual one.' );

dispatch_draft( 403 );
tick_at( '2026-12-01 18:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 403 ) && 'skipped' === $row['decision'] && array( 'daily_cap_reached' ) === $row['reasons'], 'With one manual and two automatic entries published, a fourth must not publish that day.' );
lane_assert( 3 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ), 'The day count must include the manual publication.' );
tick_at( '2026-12-01 21:30:00' );
lane_assert( 'draft' === status_of( 403 ), 'The cap must hold for the rest of the day.' );
tick_at( '2026-12-02 08:00:00' );
lane_assert( 'publish' === status_of( 403 ), 'The next site-local day opens a new count.' );

// The cap is filterable and clamped to 1..6.
add_filter( 'lunara_journal_autopublish_daily_cap', static function () { return 40; } );
lane_assert( 6 === Lunara_Journal_Publishing::daily_cap(), 'The daily cap must never exceed six.' );
remove_all_filters( 'lunara_journal_autopublish_daily_cap' );
add_filter( 'lunara_journal_autopublish_daily_cap', static function () { return 0; } );
lane_assert( 1 === Lunara_Journal_Publishing::daily_cap(), 'The daily cap must never fall below one.' );
remove_all_filters( 'lunara_journal_autopublish_daily_cap' );
add_filter( 'lunara_journal_autopublish_daily_cap', static function () { return 1; } );
reset_site( 'on' );
published_entry( 410, '2026-12-01 08:10:00' );
dispatch_draft( 411 );
tick_at( '2026-12-01 15:00:00' );
lane_assert( 'draft' === status_of( 411 ), 'A cap filtered down to one must stop the lane after one entry.' );
remove_all_filters( 'lunara_journal_autopublish_daily_cap' );

// Spacing and freshness are filterable too.
add_filter( 'lunara_journal_autopublish_spacing_minutes', static function () { return 30; } );
reset_site( 'on' );
published_entry( 420, '2026-12-01 09:00:00' );
dispatch_draft( 421 );
tick_at( '2026-12-01 09:31:00' );
lane_assert( 'publish' === status_of( 421 ), 'A spacing filtered to 30 minutes must let the next entry out after 31.' );
remove_all_filters( 'lunara_journal_autopublish_spacing_minutes' );
add_filter( 'lunara_journal_autopublish_freshness_hours', static function () { return 2; } );
$stale = lone_draft_outcome( array( '_lunara_journal_generated_at_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 3 * HOUR_IN_SECONDS ) ) );
lane_assert( 'draft' === $stale['status'] && in_array( 'stale', $stale['reasons'], true ), 'A freshness limit filtered to two hours must hold back a three-hour-old draft.' );
remove_all_filters( 'lunara_journal_autopublish_freshness_hours' );

// ---------------------------------------------------------------------------
// 5. Nothing publishes outside 08:00 to 22:00 site time.
// ---------------------------------------------------------------------------
foreach ( array( '2026-12-01 07:59:00', '2026-12-01 22:00:00', '2026-12-01 23:30:00', '2026-12-01 03:00:00' ) as $outside ) {
    reset_site( 'on' );
    set_clock( $outside );
    dispatch_draft( 450 );
    tick_at( $outside );
    $row = last_row();
    lane_assert( 'draft' === status_of( 450 ) && 'skipped' === $row['decision'] && array( 'outside_window' ) === $row['reasons'], 'Nothing may publish at ' . $outside . '.' );
}
reset_site( 'on' );
set_clock( '2026-12-01 21:59:00' );
dispatch_draft( 451 );
tick_at( '2026-12-01 21:59:00' );
lane_assert( 'publish' === status_of( 451 ), 'The last minute of the window is still inside it.' );
add_filter( 'lunara_journal_autopublish_window_start', static function () { return 6; } );
reset_site( 'on' );
set_clock( '2026-12-01 06:30:00' );
dispatch_draft( 452 );
tick_at( '2026-12-01 06:30:00' );
lane_assert( 'publish' === status_of( 452 ), 'The window start is filterable.' );
remove_all_filters( 'lunara_journal_autopublish_window_start' );

// ---------------------------------------------------------------------------
// 6. A draft at or below the floor never publishes.
// ---------------------------------------------------------------------------
reset_site( 'on' );
update_option( 'lunara_journal_autopublish_floor_id', 600 );
dispatch_draft( 599 );
dispatch_draft( 600 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 599 ) && 'draft' === status_of( 600 ) && array() === lane_log(), 'Drafts at or below the floor must never publish and must not be logged.' );
dispatch_draft( 601 );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 601 ), 'The first draft above the floor is eligible.' );

reset_site( 'on' );
dispatch_draft( 610 );
lane_assert( 610 === Lunara_Journal_Autopublish::move_floor(), 'Moving the floor must set it to the highest Journal ID.' );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 610 ), 'After the floor moves, every draft that existed stays out of the lane.' );

reset_site( 'on' );
unset( $GLOBALS['wp_options']['lunara_journal_autopublish_floor_id'] );
dispatch_draft( 620 );
$unset_floor = Lunara_Journal_Autopublish::decide( $GLOBALS['clock'] );
lane_assert( array() === $unset_floor['eligible'] && null === $unset_floor['candidate'], 'While the floor is unset no draft is eligible.' );

// ---------------------------------------------------------------------------
// 7. Drafts that must never publish, one rule at a time.
// ---------------------------------------------------------------------------
$never = array(
    'a source packet (Dispatch flag)'     => array( array( '_lunara_dispatch_source_packet' => '1' ), array(), 'source_packet' ),
    'a source packet (provider)'          => array( array( '_lunara_journal_initial_provider' => 'source_packet' ), array(), 'source_packet' ),
    'a source packet (marker in the body)' => array( array(), array( 'post_content' => '<!-- lunara-source-packet --><p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph.</p>' ), 'source_packet' ),
    'a gate-failed draft'                 => array( array( '_lunara_dispatch_publish_gate' => array( 'passed' => false, 'checks' => array( 'source_age' => array( 'ok' => false, 'note' => 'Too old.' ), 'ai_written' => array( 'ok' => true, 'note' => '' ) ) ) ), array(), 'gate_failed' ),
    'a draft with no gate verdict'        => array( array( '_lunara_dispatch_publish_gate' => null ), array(), 'gate_missing' ),
    'a gate verdict that is not true'     => array( array( '_lunara_dispatch_publish_gate' => array( 'passed' => '1', 'checks' => array() ) ), array(), 'gate_failed' ),
    'a draft older than 36 hours'         => array( array( '_lunara_journal_generated_at_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 36 * HOUR_IN_SECONDS - 60 ) ), array(), 'stale' ),
    'a locked draft'                      => array( array( 'journal_bridge_locked' => 1 ), array(), 'locked' ),
    'a rejected draft'                    => array( array( 'journal_status' => 'rejected' ), array(), 'status_rejected' ),
    'a held draft'                        => array( array( 'journal_status' => 'held' ), array(), 'status_held' ),
    'a quarantined draft'                 => array( array( '_lunara_journal_ingest_quarantined' => array( 'reason' => 'Fields did not save.' ) ), array(), 'quarantined' ),
    'a local-composer draft'              => array( array( '_lunara_journal_initial_provider' => 'local-composer' ), array(), 'cadence_draft' ),
    'a cadence draft'                     => array( array( '_lunara_journal_cadence' => array( 'pillar' => 'news', 'hold' => true ) ), array(), 'cadence_draft' ),
    'a draft with no source link'         => array( array( 'journal_source_items' => array() ), array(), 'validator_errors' ),
    'a draft with damaged characters'     => array( array(), array( 'post_content' => '<p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . ' itâ€™s here</p><p>Second paragraph.</p>' ), 'validator_warnings' ),
    'a draft that opens with model notes' => array( array(), array( 'post_content' => '<p>Here are the three entries. ' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph.</p>' ), 'copy_needs_cleanup' ),
    'a pending entry'                     => array( array(), array( 'post_status' => 'pending' ), null ),
    'a draft saved six minutes after the gate check' => array( array(), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) + 360 ) ), 'edited_after_gate' ),
    // Dispatch does not save a draft after it files it, so no save is too small to count.
    'a draft saved four minutes after the gate check' => array( array(), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) + 240 ) ), 'edited_after_gate' ),
    // The gate time is one day ahead of the clock, and a person saved the draft after it was filed.
    'a saved draft whose gate time is in the future' => array( array( '_lunara_dispatch_publish_gate' => array_merge( passing_gate(), array( 'checked_at' => gmdate( 'c', strtotime( '2026-12-02 09:00:00 America/Chicago' ) ) ) ) ), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 08:30:00 America/Chicago' ) ) ), 'edited_after_gate' ),
    // The gate time is two hours after the draft was generated, and a person saved the draft in between.
    'a saved draft whose gate time is long after it was generated' => array( array( '_lunara_journal_generated_at_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 06:00:00 America/Chicago' ) ), '_lunara_dispatch_publish_gate' => array_merge( passing_gate(), array( 'checked_at' => gmdate( 'c', strtotime( '2026-12-01 08:00:00 America/Chicago' ) ) ) ) ), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 07:00:00 America/Chicago' ) ) ), 'edited_after_gate' ),
    'a draft that is open in the editor'  => array( array( '_edit_lock' => ( strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 300 ) . ':7' ), array(), 'being_edited' ),
    'a draft that was public before'      => array( array( '_lunara_journal_published_at_gmt' => '2026-11-30 15:00:00' ), array(), 'published_before' ),
    'a draft whose status reads published' => array( array( 'journal_status' => 'published' ), array(), 'published_before' ),
);
foreach ( $never as $label => $case ) {
    $outcome = lone_draft_outcome( $case[0], $case[1] );
    lane_assert( 'publish' !== $outcome['status'], 'The lane must never publish ' . $label . '.' );
    if ( null !== $case[2] ) {
        lane_assert( 'skipped' === $outcome['decision'] && in_array( $case[2], $outcome['reasons'], true ), 'The skip row for ' . $label . ' must carry the reason ' . $case[2] . '. Got: ' . implode( ', ', $outcome['reasons'] ) );
    }
}
$gate_failed = lone_draft_outcome( $never['a gate-failed draft'][0] );
lane_assert( in_array( 'gate_source_age', $gate_failed['reasons'], true ) && ! in_array( 'gate_ai_written', $gate_failed['reasons'], true ), 'A failed gate must name the checks that failed, and only those.' );
$exact = lone_draft_outcome( array( '_lunara_journal_generated_at_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 36 * HOUR_IN_SECONDS ) ) );
lane_assert( 'publish' === $exact['status'], 'A draft exactly 36 hours old is still fresh.' );
$no_run = lone_draft_outcome( array( '_lunara_dispatch_run_id' => null ) );
lane_assert( 'draft' === $no_run['status'] && null === $no_run['row'], 'A draft Dispatch did not file is not a candidate and is not logged.' );

// A save from before the gate check does not void the verdict, and an old editor lock does not block.
$saved_before = lone_draft_outcome( array(), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 600 ) ) );
lane_assert( 'publish' === $saved_before['status'], 'A save from before the gate check must not block.' );
$edit_before = lone_draft_outcome( array( '_lunara_journal_last_edit_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 600 ) ) );
lane_assert( 'publish' === $edit_before['status'], 'A bridge or Desk save from before the gate check must not block.' );
$old_lock = lone_draft_outcome( array( '_edit_lock' => ( strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 1200 ) . ':7' ) );
lane_assert( 'publish' === $old_lock['status'], 'An editor lock that is 20 minutes old must not block.' );
add_filter( 'lunara_journal_autopublish_edit_grace_minutes', static function () { return 10; } );
$wider = lone_draft_outcome( array(), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) + 360 ) ) );
lane_assert( 'publish' === $wider['status'], 'The allowance after the gate check is filterable.' );
remove_all_filters( 'lunara_journal_autopublish_edit_grace_minutes' );

// A save of fields or of the picture alone does not move the post's modified
// time. It must void the verdict all the same, through the real routes.
reset_site( 'on' );
dispatch_draft( 520 );
set_clock( '2026-12-01 11:00:00' );
$desk_fields = Lunara_Journal_Fast_Desk::rest_save_validate( bridge_request( 520, array( 'fields' => array( 'journal_deck' => 'A deck a person rewrote two hours after the gate.', 'journal_source_items' => array( array( 'source_url' => 'https://some-blog.example/rumour', 'source_publication' => 'Some Blog' ) ) ) ) ) );
lane_assert( ! is_wp_error( $desk_fields ) && 'A deck a person rewrote two hours after the gate.' === Lunara_Journal_Fields::get( 520, 'journal_deck' ), 'Fixture: the save of fields alone went through.' );
lane_assert( '0000-00-00 00:00:00' === get_post( 520 )->post_modified_gmt && 'validate' === Lunara_Journal_Fields::get( 520, 'journal_last_bridge_action' ), 'Fixture: the post was not saved, and the validate call is the last bridge action.' );
lane_assert( array( 'edited_after_gate' ) === lane_reasons( 520 ), 'A save of fields alone, followed by a validate call, must void the gate verdict. Got: ' . implode( ', ', lane_reasons( 520 ) ) );
tick_at( '2026-12-01 12:00:00' );
lane_assert( 'draft' === status_of( 520 ), 'The lane must not publish a draft whose sources and deck a person changed after the gate.' );

reset_site( 'on' );
dispatch_draft( 521 );
set_clock( '2026-12-01 11:00:00' );
$bridge_update = bridge_request( 521, array( 'acf' => array( 'journal_kicker' => 'Rewritten' ) ) );
$bridge_update->set_param( '_compact', 1 );
Lunara_Journal_Foundation::rest_update_draft( $bridge_update );
$marked_ready = Lunara_Journal_Foundation::rest_mark_ready( bridge_request( 521 ) );
lane_assert( ! is_wp_error( $marked_ready ) && 'mark-ready' === Lunara_Journal_Fields::get( 521, 'journal_last_bridge_action' ), 'Fixture: the bridge updated a field and then marked the draft ready.' );
tick_at( '2026-12-01 12:00:00' );
lane_assert( 'draft' === status_of( 521 ) && array( 'edited_after_gate' ) === last_row()['reasons'], 'A bridge update followed by mark-ready must void the gate verdict.' );

// A save through the bridge or the Desk in the very second of the gate check is still an edit.
reset_site( 'on' );
dispatch_draft( 526 );
Lunara_Journal_Fast_Desk::rest_save_validate( bridge_request( 526, array( 'content' => '<p>NOTE TO SELF: rewrite this. ' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph.</p><p>Source: Variety.</p>' ) ) );
lane_assert( gmdate( 'c', $GLOBALS['clock']->getTimestamp() ) === get_post_meta( 526, '_lunara_dispatch_publish_gate', true )['checked_at'] && gmt_clock() === get_post( 526 )->post_modified_gmt, 'Fixture: the save and the gate check carry the same second.' );
set_clock( '2026-12-01 09:40:00' );
lane_assert( array( 'edited_after_gate' ) === lane_reasons( 526 ), 'A bridge or Desk save in the same second as the gate check must void the verdict. Got: ' . implode( ', ', lane_reasons( 526 ) ) );

// A validate or mark-ready call alone changes no copy, so the verdict stands.
reset_site( 'on' );
dispatch_draft( 522 );
set_clock( '2026-12-01 11:00:00' );
Lunara_Journal_Foundation::rest_validate_draft( bridge_request( 522 ) );
Lunara_Journal_Foundation::rest_mark_ready( bridge_request( 522 ) );
lane_assert( array() === lane_reasons( 522 ), 'A validate and a mark-ready call with no update must not void the gate verdict. Got: ' . implode( ', ', lane_reasons( 522 ) ) );

// The Journal Desk: a new picture alone is an edit too.
reset_site( 'on' );
$GLOBALS['wp_posts'][98] = new WP_Post( array( 'ID' => 98, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
dispatch_draft( 523 );
set_clock( '2026-12-01 11:00:00' );
$desk_image = desk_call( 'rest_save', 523, array( 'expected_revision' => Lunara_Journal_Desk_API::revision_for_post( 523 ), 'featured_media' => 98 ) );
lane_assert( ! is_wp_error( $desk_image ) && 98 === get_post_thumbnail_id( 523 ) && '0000-00-00 00:00:00' === get_post( 523 )->post_modified_gmt, 'Fixture: the Desk changed the picture and nothing else.' );
set_clock( '2026-12-01 11:20:00' );
lane_assert( array( 'edited_after_gate' ) === lane_reasons( 523 ), 'A picture a person changed in the Journal Desk must void the gate verdict. Got: ' . implode( ', ', lane_reasons( 523 ) ) );

// A person opened the draft in the Journal Desk and has not saved yet. The
// Desk cannot say when it is closed, and a phone stops the timers of a page
// in the background. So the draft stays with the person, however long it takes.
reset_site( 'on' );
dispatch_draft( 524 );
$opened = desk_call( 'rest_workspace', 524, array(), 'GET' );
lane_assert( ! is_wp_error( $opened ), 'Fixture: the owner opened the draft in the Journal Desk.' );
set_clock( '2026-12-01 09:10:00' );
lane_assert( array( 'opened_by_person' ) === lane_reasons( 524 ), 'A draft that was opened in the Journal Desk ten minutes ago must be left alone. Got: ' . implode( ', ', lane_reasons( 524 ) ) );
tick_at( '2026-12-01 11:05:00' );
lane_assert( 'draft' === status_of( 524 ) && array( 'opened_by_person' ) === last_row()['reasons'], 'Two hours after the Desk opened the draft, with no save yet, the lane must not publish it under the person.' );
$late_save = desk_call( 'rest_save', 524, array( 'expected_revision' => Lunara_Journal_Desk_API::revision_for_post( 524 ), 'title' => 'Rewritten by a person over two hours' ) );
lane_assert( ! is_wp_error( $late_save ) && 'Rewritten by a person over two hours' === get_post( 524 )->post_title, 'The save the person makes after two hours must go through.' );
tick_at( '2026-12-02 09:05:00' );
lane_assert( 'draft' === status_of( 524 ), 'A draft a person opened and saved stays with the person on the next day too.' );

// The bridge workspace: a key that can save opens a draft to revise it, and
// the conversation that follows has no time limit. A key that can only read
// must not be able to keep a draft out of the lane, or write anything.
reset_site( 'on' );
$GLOBALS['wp_options']['lunara_journal_bridge_access_profiles'] = array(
    'chatgpt_editor' => array( 'token_hash' => 'editor-key', 'active' => true ),
    'reader'         => array( 'id' => 'reader', 'label' => 'Read-only key', 'actor' => 'Reader', 'client' => 'Reader', 'scopes' => array( 'read' ), 'active' => true, 'token_hash' => 'reader-key' ),
);
dispatch_draft( 527 );
dispatch_draft( 528 );
$meta_before = $GLOBALS['wp_meta'][528];
$read_only   = bridge_open( 528, 'reader-key' );
lane_assert( ! is_wp_error( $read_only ) && 528 === $read_only->get_data()['workspace']['id'], 'Fixture: the read-only key read the workspace of the draft.' );
lane_assert( $meta_before === $GLOBALS['wp_meta'][528] && array() === lane_reasons( 528 ), 'A key that can only read must write no post meta and must not take a draft out of the lane.' );
$revising = bridge_open( 527, 'editor-key' );
lane_assert( ! is_wp_error( $revising ), 'Fixture: the editorial bridge key opened the workspace of the other draft.' );
set_clock( '2026-12-01 13:00:00' );
lane_assert( array( 'opened_by_person' ) === lane_reasons( 527 ), 'A draft the editorial bridge opened four hours ago, with no save yet, must be left alone. Got: ' . implode( ', ', lane_reasons( 527 ) ) );

// The WordPress editor. Dispatch files drafts with no author, so WordPress
// keeps what a person types there in an autosave and leaves the draft as it
// was. The tab closes with no save. The typed text is still an edit.
reset_site( 'on' );
dispatch_draft( 529 );
set_clock( '2026-12-01 10:40:00' );
seed_meta( 529, array( '_edit_lock' => $GLOBALS['clock']->getTimestamp() . ':7' ) );
editor_autosave( 529, 5290, 'Rewritten in the editor and never saved' );
lane_assert( '0000-00-00 00:00:00' === get_post( 529 )->post_modified_gmt && '' === get_post_meta( 529, '_lunara_journal_last_edit_gmt', true ), 'Fixture: the autosave left the draft and its edit time as they were.' );
tick_at( '2026-12-01 11:05:00' );
lane_assert( 'draft' === status_of( 529 ) && array( 'edited_after_gate' ) === last_row()['reasons'], 'Text a person typed in the editor and did not save must keep the draft out of the lane after the tab is closed. Got: ' . implode( ', ', last_row()['reasons'] ) );
// An autosave of another draft, or one older than the gate check, is no edit of this text.
reset_site( 'on' );
dispatch_draft( 536 );
dispatch_draft( 537 );
editor_autosave( 537, 5370, 'Typed into the other draft' );
$GLOBALS['wp_posts'][5360] = new WP_Post( array( 'ID' => 5360, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 536, 'post_name' => '536-autosave-v1', 'post_modified_gmt' => gmt_clock( -1800 ) ) );
lane_assert( array() === lane_reasons( 536 ) && array( 'edited_after_gate' ) === lane_reasons( 537 ), 'Only an autosave of this draft that is newer than the gate check counts as an edit.' );
// A later autosave of a third draft must not hide the one of this draft.
set_clock( '2026-12-01 09:05:00' );
dispatch_draft( 538 );
editor_autosave( 538, 5380, 'Typed later into a third draft' );
lane_assert( array( 'edited_after_gate' ) === lane_reasons( 537 ) && array( 'edited_after_gate' ) === lane_reasons( 538 ) && array() === lane_reasons( 536 ), 'Each draft is judged by its own autosave, whatever other drafts were typed in later.' );

// A copy of a filed draft carries the meta rows of the original, gate verdict
// included. The verdict is not its own, so the story must not go out twice.
reset_site( 'on' );
dispatch_draft( 530, array( '_lunara_dispatch_idempotency_key' => 'lunara-dispatch-v1-story' ) );
dispatch_draft( 531, array( '_lunara_dispatch_idempotency_key' => 'lunara-dispatch-v1-story' ) );
dispatch_draft( 532, array( '_lunara_dispatch_idempotency_key' => 'lunara-dispatch-v1-another' ) );
lane_assert( array( 'copy_of_filed_draft' ) === lane_reasons( 531 ) && array() === lane_reasons( 530 ) && array() === lane_reasons( 532 ), 'A draft that carries the filing key of an older draft is a copy. The original and other stories stay eligible.' );
set_clock( '2026-12-01 09:00:00' );
wp_update_post( array( 'ID' => 532, 'post_status' => 'pending' ) );
tick_at( '2026-12-01 09:00:00' );
tick_at( '2026-12-01 12:00:00' );
tick_at( '2026-12-01 15:00:00' );
lane_assert( 'publish' === status_of( 530 ) && 'draft' === status_of( 531 ), 'The original goes out once and its copy never does.' );

// A person trashed the first draft of a story and Dispatch filed the story
// again. The new draft has its own verdict, so it is not called a copy. The
// person said no to this story, so the lane still leaves it to a person.
reset_site( 'on' );
dispatch_draft( 534, array( '_lunara_dispatch_idempotency_key' => 'lunara-dispatch-v1-trashed-story' ), array( 'post_status' => 'trash' ) );
dispatch_draft( 535, array( '_lunara_dispatch_idempotency_key' => 'lunara-dispatch-v1-trashed-story' ) );
lane_assert( array( 'earlier_draft_trashed' ) === lane_reasons( 535 ), 'A story filed again after a person trashed its first draft must be held with its own reason. Got: ' . implode( ', ', lane_reasons( 535 ) ) );
lane_assert( false === stripos( Lunara_Journal_Autopublish::reason_label( 'earlier_draft_trashed' ), 'copy' ) && false !== stripos( Lunara_Journal_Autopublish::reason_label( 'earlier_draft_trashed' ), 'trash' ), 'The reason shown for it must name the trash and must not call the draft a copy.' );

// With no generated-at meta, the draft's own dates decide.
$fallback_fresh = lone_draft_outcome( array( '_lunara_journal_generated_at_gmt' => null ), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 2 * HOUR_IN_SECONDS ) ) );
lane_assert( 'publish' === $fallback_fresh['status'], 'With no generated-at meta, a recent modified time keeps the draft fresh.' );
$fallback_stale = lone_draft_outcome( array( '_lunara_journal_generated_at_gmt' => null ), array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-01 09:00:00 America/Chicago' ) - 40 * HOUR_IN_SECONDS ) ) );
lane_assert( 'draft' === $fallback_stale['status'] && in_array( 'stale', $fallback_stale['reasons'], true ), 'With no generated-at meta, an old modified time makes the draft stale.' );
$no_time = lone_draft_outcome( array( '_lunara_journal_generated_at_gmt' => null ), array( 'post_modified_gmt' => '0000-00-00 00:00:00' ) );
lane_assert( 'draft' === $no_time['status'] && in_array( 'generated_time_unknown', $no_time['reasons'], true ), 'A draft with no readable time must not publish.' );

// ---------------------------------------------------------------------------
// 8. The image rule. A rejected picture is unlinked and the entry still goes out.
// ---------------------------------------------------------------------------
reset_site( 'on' );
dispatch_draft( 700 );
$GLOBALS['theme_guard'][700] = 'The featured image does not match the story.';
tick_at( '2026-12-01 09:00:00' );
$row = last_row();
lane_assert( 'publish' === status_of( 700 ), 'An entry whose image the theme guard rejects must still publish.' );
lane_assert( 0 === get_post_thumbnail_id( 700 ), 'The rejected image must be unlinked from the entry before it publishes.' );
lane_assert( get_post( 99 ) instanceof WP_Post && 'attachment' === get_post( 99 )->post_type, 'The attachment itself must be kept.' );
lane_assert( 'published' === $row['decision'] && in_array( 'image_detached_theme_guard', $row['reasons'], true ) && false !== strpos( $row['note'], 'does not match the story' ), 'The log row must record that the image was unlinked, and why.' );
$detached = get_post_meta( 700, '_lunara_journal_autopublish_detached_image', true );
lane_assert( is_array( $detached ) && 99 === $detached['attachment_id'], 'The entry must remember which image was unlinked.' );

// The unlink must not start a draft validation. The entry is public a moment
// later, so a "failed" verdict and a "needs attention" alarm would both be false.
putenv( 'LUNARA_IFTTT_WEBHOOK_KEY=runtime-test-key' );
function attention_alarms() {
    $alarms = array();
    foreach ( $GLOBALS['wp_single_events'] as $event ) {
        if ( isset( $event['args'][0] ) && 'lunara_needs_attention' === $event['args'][0] ) { $alarms[] = (int) $event['args'][1]['context']['post_id']; }
    }
    return $alarms;
}
function end_request() { fire_for( 'shutdown', array( 'Lunara_Journal_Automation' ) ); }
reset_site( 'on' );
$GLOBALS['wp_single_events'] = array();
dispatch_draft( 706, array( 'journal_validation_status' => 'passed' ) );
$GLOBALS['theme_guard'][706] = 'Blocked placeholder filename.';
tick_at( '2026-12-01 09:00:00' );
end_request();
lane_assert( 'publish' === status_of( 706 ) && 0 === get_post_thumbnail_id( 706 ), 'Fixture: the lane unlinked the rejected picture and published the entry.' );
lane_assert( 'passed' === Lunara_Journal_Fields::get( 706, 'journal_validation_status' ), 'An entry the lane published without its rejected picture must not be stamped as failed. Got: ' . Lunara_Journal_Fields::get( 706, 'journal_validation_status' ) );
lane_assert( array() === attention_alarms(), 'A public entry needs no attention. The lane must not queue an alarm for it.' );

// When the publish does not hold, the draft is left with no picture. Then the verdict and the alarm are true.
reset_site( 'on' );
$GLOBALS['wp_single_events'] = array();
dispatch_draft( 707, array( 'journal_validation_status' => 'passed' ) );
$GLOBALS['theme_guard'][707]    = 'Blocked placeholder filename.';
$GLOBALS['revert_publish'][707] = 'A second guard turned the entry back.';
tick_at( '2026-12-01 09:00:00' );
end_request();
lane_assert( 'draft' === status_of( 707 ) && 0 === get_post_thumbnail_id( 707 ), 'Fixture: the picture was unlinked and a guard turned the publish back.' );
lane_assert( 'failed' === Lunara_Journal_Fields::get( 707, 'journal_validation_status' ) && array( 707 ) === attention_alarms(), 'A draft that lost its picture and did not go out must read as failed and raise one alarm.' );

// The validator checks whether a draft is ready. A public entry is not judged by it.
reset_site( 'on' );
$GLOBALS['wp_single_events'] = array();
$GLOBALS['wp_posts'][98] = new WP_Post( array( 'ID' => 98, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
dispatch_draft( 708, array( 'journal_validation_status' => 'passed' ), array( 'post_status' => 'publish' ) );
dispatch_draft( 709, array( 'journal_validation_status' => 'passed' ), array( 'post_status' => 'publish' ) );
set_post_thumbnail( 708, 98 );
update_post_meta( 709, 'journal_validation_status', 'failed' );
end_request();
lane_assert( 'passed' === Lunara_Journal_Fields::get( 708, 'journal_validation_status' ), 'A new picture on a public entry must not rewrite its verdict as a failed draft.' );
lane_assert( array() === attention_alarms(), 'A public entry never raises a draft alarm.' );

reset_site( 'on' );
dispatch_draft( 701 );
$GLOBALS['attachment_size'][99] = array( 'width' => 400, 'height' => 300 );
tick_at( '2026-12-01 09:00:00' );
$row = last_row();
lane_assert( 'publish' === status_of( 701 ) && 0 === get_post_thumbnail_id( 701 ) && in_array( 'image_detached_foundation_guard', $row['reasons'], true ), 'An image that fails the plugin image guard must be unlinked, and the entry still publishes.' );

reset_site( 'on' );
dispatch_draft( 702, array( '_thumbnail_id' => null ) );
tick_at( '2026-12-01 09:00:00' );
$row = last_row();
lane_assert( 'publish' === status_of( 702 ) && in_array( 'no_image', $row['reasons'], true ), 'A draft with no picture publishes without one.' );

reset_site( 'on' );
dispatch_draft( 703 );
$GLOBALS['attachment_size'][99] = array( 'width' => 1000, 'height' => 600 ); // Usable, below the preferred size.
unset( $GLOBALS['wp_meta'][99]['_wp_attachment_image_alt'] );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'publish' === status_of( 703 ) && 99 === get_post_thumbnail_id( 703 ), 'A warning about the image must not block and must not unlink a usable picture.' );

// The manual route keeps its rule: a picture is required there.
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 704, array( '_thumbnail_id' => null ) );
$request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/704/publish' );
$request->set_param( 'id', 704 );
$request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
$manual = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
lane_assert( is_wp_error( $manual ) && 'lunara_publish_validation_failed' === $manual->get_error_code() && 'draft' === status_of( 704 ), 'The manual publish route must still require a featured image.' );

// The final path itself refuses a rejected picture, whoever calls it.
reset_site( 'on' );
dispatch_draft( 705 );
$GLOBALS['theme_guard'][705] = 'Placeholder artwork.';
$direct = Lunara_Journal_Fast_Desk::publish_automatic( 705 );
lane_assert( is_wp_error( $direct ) && 'lunara_publish_image_rejected' === $direct->get_error_code() && 'draft' === status_of( 705 ), 'The automatic publish entry must never publish with an image a guard rejects.' );

// ---------------------------------------------------------------------------
// 9. A publish that a guard turns back is logged as reverted and not counted.
// ---------------------------------------------------------------------------
reset_site( 'on' );
dispatch_draft( 800 );
$GLOBALS['revert_publish'][800] = 'The publish guard kept this entry as a draft.';
tick_at( '2026-12-01 09:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 800 ), 'Fixture: the guard turned the publish back to draft.' );
lane_assert( 'reverted' === $row['decision'] && in_array( 'publish_guard_reverted', $row['reasons'], true ) && false !== strpos( $row['note'], 'kept this entry as a draft' ), 'A reverted publish must be logged as reverted, with the guard reason.' );
lane_assert( 0 === $row['counts']['published_today'] && 0 === Lunara_Journal_Publishing::published_today_count( $GLOBALS['clock'] ), 'A reverted publish must not count toward the day.' );
lane_assert( '' === get_post_meta( 800, '_lunara_journal_published_at_gmt', true ) && 'published' !== Lunara_Journal_Fields::get( 800, 'journal_status' ), 'A reverted publish must leave no published record.' );

// The spacing is not consumed, so another eligible draft can go out in the next tick.
dispatch_draft( 801, array( '_lunara_journal_generated_at_gmt' => gmt_clock( -7200 ) ) );
tick_at( '2026-12-01 10:00:00' );
lane_assert( 'publish' === status_of( 801 ) && 'draft' === status_of( 800 ), 'After a revert the lane must move on to the next eligible draft, and must not retry the reverted one.' );

reset_site( 'on' );
dispatch_draft( 810 );
$GLOBALS['revert_publish'][810] = 'Kept as a draft.';
tick_at( '2026-12-01 09:00:00' );
$rows_after_revert = count( lane_log() );
tick_at( '2026-12-01 10:00:00' );
$row = last_row();
lane_assert( 'skipped' === $row['decision'] && in_array( 'earlier_attempt_reverted', $row['reasons'], true ) && $rows_after_revert + 1 === count( lane_log() ), 'A reverted draft must not be attempted again on the next tick.' );
tick_at( '2026-12-01 11:00:00' );
lane_assert( $rows_after_revert + 1 === count( lane_log() ), 'The repeated skip must not fill the log.' );
// A person edits the draft and the guard now passes. The edit voids the gate
// verdict, so the lane still waits. A verdict with a later time does not
// cover the edit by itself. A new filing, with its own generation time, does.
unset( $GLOBALS['revert_publish'][810] );
set_clock( '2026-12-01 11:30:00' );
wp_update_post( array( 'ID' => 810, 'post_title' => 'Studio dates its next feature, edited' ) );
tick_at( '2026-12-01 12:00:00' );
$row = last_row();
lane_assert( 'draft' === status_of( 810 ) && array( 'edited_after_gate' ) === $row['reasons'], 'After a person edits the draft, the earlier attempt no longer blocks it, and the edit does.' );
seed_meta( 810, array( '_lunara_dispatch_publish_gate' => passing_gate() ) );
tick_at( '2026-12-01 13:00:00' );
lane_assert( 'draft' === status_of( 810 ), 'A gate time long after the draft was generated must not cover an edit made in between.' );
seed_meta( 810, array( '_lunara_dispatch_publish_gate' => passing_gate(), '_lunara_journal_generated_at_gmt' => gmt_clock() ) );
tick_at( '2026-12-01 14:00:00' );
lane_assert( 'publish' === status_of( 810 ), 'After the edit, a new filing with a new verdict lets the lane try the draft again.' );

// ---------------------------------------------------------------------------
// 10. The delivery log is bounded at 200 rows and is never autoloaded.
// ---------------------------------------------------------------------------
reset_site( 'on' );
for ( $n = 1; $n <= 260; $n++ ) {
    Lunara_Journal_Autopublish::record( array( 'at' => gmdate( 'c', 1800000000 + $n ), 'post_id' => $n, 'title' => 'Row ' . $n, 'decision' => 'published', 'reasons' => array(), 'mode' => 'on', 'counts' => array( 'published_today' => 1, 'daily_cap' => 3 ) ) );
}
$rows = lane_log();
lane_assert( 200 === count( $rows ) && 61 === $rows[0]['post_id'] && 260 === $rows[199]['post_id'], 'The log must keep the newest 200 rows and drop the oldest.' );
lane_assert( false === $GLOBALS['wp_autoload']['lunara_journal_delivery_log'], 'The log option must not be autoloaded.' );
Lunara_Journal_Autopublish::record( array( 'post_id' => 5, 'title' => '<b>Bold</b> title', 'decision' => 'made-up', 'reasons' => array( 'Not A Code!', 'spacing_wait' ), 'mode' => 'weird', 'note' => str_repeat( 'x', 900 ) ) );
$row = last_row();
lane_assert( 'skipped' === $row['decision'] && 'dry-run' === $row['mode'] && array( 'not_a_code', 'spacing_wait' ) === $row['reasons'] && 'Bold title' === $row['title'] && 300 === strlen( $row['note'] ), 'A log row must be cleaned: known decision and mode, code-shaped reasons, plain bounded text.' );

// ---------------------------------------------------------------------------
// 11. The final gate refuses states that must not publish, with a clear message.
// ---------------------------------------------------------------------------
$refusals = array(
    'lunara_publish_rejected'      => array( array( 'journal_status' => 'rejected' ), array() ),
    'lunara_publish_held'          => array( array( 'journal_status' => 'held' ), array() ),
    'lunara_publish_quarantined'   => array( array( '_lunara_journal_ingest_quarantined' => array( 'reason' => 'x' ) ), array() ),
    'lunara_publish_source_packet' => array( array( '_lunara_dispatch_source_packet' => '1' ), array( 'post_content' => '<p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p><strong>Editorial brief:</strong> this is a source packet, not publishable copy.</p>' ) ),
);
foreach ( $refusals as $code => $case ) {
    reset_site( 'on' );
    bridge_flag( true );
    dispatch_draft( 900, $case[0], $case[1] );
    $request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/900/publish' );
    $request->set_param( 'id', 900 );
    $request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
    $result = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
    lane_assert( is_wp_error( $result ) && $code === $result->get_error_code() && 'draft' === status_of( 900 ), 'The manual publish route must refuse with ' . $code . '.' );
    $data = $result->get_error_data();
    lane_assert( 409 === $data['status'] && strlen( $result->get_error_message() ) > 40, 'The refusal ' . $code . ' must be a 409 with a message that says what to do.' );
}
// A packet that a person rewrote is theirs to publish.
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 901, array( '_lunara_dispatch_source_packet' => '1' ) );
$request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/901/publish' );
$request->set_param( 'id', 901 );
$request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
$result = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
lane_assert( ! is_wp_error( $result ) && 'publish' === status_of( 901 ), 'A person may publish a packet they rewrote. Only the lane refuses it for good.' );
lane_assert( 'published' === Lunara_Journal_Fields::get( 901, 'journal_status' ), 'A manual publish through the plugin route must read published.' );

// A manual revert carries the guard reason, not only a readback code.
reset_site( 'on' );
bridge_flag( true );
dispatch_draft( 902 );
$GLOBALS['revert_publish'][902] = 'Placeholder artwork is not allowed.';
$request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/902/publish' );
$request->set_param( 'id', 902 );
$request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
$result = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
lane_assert( is_wp_error( $result ) && 'lunara_publish_readback_failed' === $result->get_error_code() && false !== strpos( $result->get_error_message(), 'Placeholder artwork is not allowed.' ), 'A manual publish that a guard turns back must say why.' );

// ---------------------------------------------------------------------------
// 12. The public pulse: allowed keys only, cached for 60 seconds.
// ---------------------------------------------------------------------------
reset_site( 'on' );
$GLOBALS['wp_routes'] = array();
do_action( 'rest_api_init' );
$route = isset( $GLOBALS['wp_routes']['lunara/v1/journal/pulse'] ) ? $GLOBALS['wp_routes']['lunara/v1/journal/pulse'] : null;
lane_assert( is_array( $route ) && 'GET' === $route['methods'] && '__return_true' === $route['permission_callback'], 'The pulse must be a public GET route.' );

published_entry( 950, '2026-12-01 08:30:00' );
dispatch_draft( 951, array(), array( 'post_title' => 'SECRET-TITLE about Jane Doe' ) );
dispatch_draft( 952, array( 'journal_status' => 'rejected' ), array( 'post_title' => 'ANOTHER-SECRET' ) );
$GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] = array( 'at' => strtotime( '2026-12-01 16:00:00 UTC' ), 'recurrence' => 'hourly' );
tick_at( '2026-12-01 09:00:00' ); // Logs a spacing skip that names draft 951.
add_filter( 'lunara_journal_pulse', static function ( $pulse ) {
    $pulse['dispatch'] = array(
        'version'         => '3.5.0',
        'enabled'         => true,
        'last_run_at'     => '2026-12-01T14:00:00+00:00',
        'last_run_status' => 'ai_failed',
        'last_error_code' => 'ai_billing_error',
        'drafts_today'    => 2,
        'api_key'         => 'sk-should-never-leave',
        'message'         => 'Your credit balance is too low at https://example.com/billing',
    );
    $pulse['owner_email'] = 'owner@example.com';
    $pulse['floor_id']    = 'https://example.com/overwritten';
    return $pulse;
} );
$response = call_user_func( $route['callback'], new WP_REST_Request( 'GET', '/lunara/v1/journal/pulse' ) );
$pulse    = $response->get_data();
$headers  = $response->get_headers();
$allowed  = array( 'foundation_version', 'fields_native', 'acf_loaded', 'autopublish_mode', 'floor_id', 'cadence_hold', 'published_today', 'daily_cap', 'last_published_at', 'newest_draft_at', 'drafts_last_24h', 'filed_last_24h', 'eligible_now', 'next_allowed_at', 'last_decision', 'delivery_next_run_at', 'dispatch' );
lane_assert( $allowed === array_keys( $pulse ), 'The pulse must hold the allowed keys and no others. Got: ' . implode( ', ', array_keys( $pulse ) ) );
lane_assert( array( 'decision', 'reasons' ) === array_keys( $pulse['last_decision'] ) && 'skipped' === $pulse['last_decision']['decision'] && array( 'spacing_wait' ) === $pulse['last_decision']['reasons'], 'The last decision must be a decision and reason codes only.' );
lane_assert( array( 'version', 'enabled', 'last_run_at', 'last_run_status', 'last_error_code', 'drafts_today' ) === array_keys( $pulse['dispatch'] ) && 'ai_billing_error' === $pulse['dispatch']['last_error_code'], 'The Dispatch part must be cut back to its six contracted keys.' );
$wire = wp_json_encode( $pulse );
foreach ( array( 'SECRET-TITLE', 'ANOTHER-SECRET', 'Jane', 'sk-should-never-leave', 'credit balance', 'owner@example.com', 'http', 'Studio' ) as $leak ) {
    lane_assert( false === stripos( $wire, $leak ), 'The pulse must not carry "' . $leak . '".' );
}
lane_assert( LUNARA_JOURNAL_FOUNDATION_VERSION === $pulse['foundation_version'] && true === $pulse['fields_native'] && false === $pulse['acf_loaded'], 'The pulse must report the version, native fields, and that no field plugin is loaded.' );
lane_assert( 'on' === $pulse['autopublish_mode'] && 0 === $pulse['floor_id'] && true === $pulse['cadence_hold'], 'The pulse must report the mode, the floor and the cadence hold. A filter must not overwrite them.' );
lane_assert( 1 === $pulse['published_today'] && 3 === $pulse['daily_cap'] && 1 === $pulse['eligible_now'] && 2 === $pulse['drafts_last_24h'], 'The pulse must report the day count, the cap, the eligible drafts and the drafts of the last 24 hours.' );
lane_assert( '2026-12-01T14:30:00+00:00' === $pulse['last_published_at'] && '2026-12-01T17:30:00+00:00' === $pulse['next_allowed_at'], 'The pulse must report the last publication and the next allowed time in GMT.' );
lane_assert( '2026-12-01T14:00:00+00:00' === $pulse['newest_draft_at'] && '2026-12-01T16:00:00+00:00' === $pulse['delivery_next_run_at'], 'The pulse must report the newest draft time and the next delivery tick in GMT.' );
lane_assert( 'public, max-age=60' === $headers['Cache-Control'], 'The pulse must be sent with Cache-Control: public, max-age=60.' );
lane_assert( 60 === $GLOBALS['wp_ttl'][ Lunara_Journal_Autopublish::PULSE_TRANSIENT ], 'The pulse must be cached for 60 seconds.' );
dispatch_draft( 953 );
$cached = call_user_func( $route['callback'], new WP_REST_Request( 'GET', '/lunara/v1/journal/pulse' ) )->get_data();
lane_assert( $pulse === $cached, 'Inside the 60 seconds the cached pulse must be served.' );
delete_transient( Lunara_Journal_Autopublish::PULSE_TRANSIENT );
$fresh = call_user_func( $route['callback'], new WP_REST_Request( 'GET', '/lunara/v1/journal/pulse' ) )->get_data();
lane_assert( 2 === $fresh['eligible_now'], 'After the cache expires the pulse must be rebuilt.' );
remove_all_filters( 'lunara_journal_pulse' );
delete_transient( Lunara_Journal_Autopublish::PULSE_TRANSIENT );
$alone = call_user_func( $route['callback'], new WP_REST_Request( 'GET', '/lunara/v1/journal/pulse' ) )->get_data();
lane_assert( ! isset( $alone['dispatch'] ) && array_slice( $allowed, 0, -1 ) === array_keys( $alone ), 'With Dispatch inactive the pulse must hold only the base keys.' );

// On a day the pipeline works, each filed draft is public within hours and is
// no draft any more. The pulse must still show that Dispatch filed it.
reset_site( 'on' );
dispatch_draft( 960 );
dispatch_draft( 961, array( '_lunara_journal_generated_at_gmt' => gmt_clock( -30 * HOUR_IN_SECONDS ) ), array( 'post_status' => 'publish', 'post_date' => '2026-11-30 03:00:00', 'post_date_gmt' => '2026-11-30 09:00:00' ) );
published_entry( 962, '2026-12-01 08:10:00' );
tick_at( '2026-12-01 11:30:00' );
$working = Lunara_Journal_Autopublish::pulse( $GLOBALS['clock'] );
lane_assert( 'publish' === status_of( 960 ) && 0 === $working['drafts_last_24h'], 'Fixture: the one draft Dispatch filed today is public, so no draft is waiting.' );
lane_assert( 1 === $working['filed_last_24h'], 'The pulse must count the entry Dispatch filed in the last 24 hours after it went public, and nothing older or filed by hand. Got: ' . $working['filed_last_24h'] );

// With the mode off there is no next allowed time.
reset_site( 'off' );
$off_pulse = Lunara_Journal_Autopublish::pulse( $GLOBALS['clock'] );
lane_assert( 'off' === $off_pulse['autopublish_mode'] && '' === $off_pulse['next_allowed_at'] && '' === $off_pulse['last_published_at'], 'With the mode off and nothing published, the times must be empty strings.' );

// ---------------------------------------------------------------------------
// 13. What the owner sees: the payload, the screen and its two forms.
// ---------------------------------------------------------------------------
reset_site( 'dry-run' );
update_option( 'lunara_journal_autopublish_floor_id', 1000 );
dispatch_draft( 1001, array( '_lunara_dispatch_publish_gate' => array( 'passed' => false, 'checks' => array( 'source_age' => array( 'ok' => false, 'note' => 'Too old.' ) ) ) ), array( 'post_title' => 'Draft <script>alert(1)</script> title' ) );
add_filter( 'lunara_journal_pulse', static function ( $pulse ) {
    $pulse['dispatch'] = array( 'version' => '3.5.0', 'enabled' => true, 'last_run_at' => '', 'last_run_status' => 'ai_failed', 'last_error_code' => 'ai_billing_error', 'drafts_today' => 0 );
    return $pulse;
} );
tick_at( '2026-12-01 23:10:00' );
$status = Lunara_Journal_Publishing::status();
$lane   = $status['autopublish'];
lane_assert( 'dry-run' === $lane['mode'] && 1000 === $lane['floor_id'] && 0 === $lane['published_today'] && 3 === $lane['daily_cap'] && null === $lane['minutes_since_last'], 'The publishing payload must carry the mode, the floor, the day count and the cap.' );
lane_assert( 1 === count( $lane['log'] ) && 'skipped' === $lane['log'][0]['decision'] && count( $lane['log'] ) <= 25, 'The publishing payload must carry the newest log rows.' );
$why = implode( "\n", $lane['why'] );
lane_assert( false !== strpos( $why, 'Mode is Dry run' ), 'The owner must be told the mode is a dry run.' );
lane_assert( false !== strpos( $why, 'Last Dispatch run failed: ai_billing_error.' ), 'The owner must be told the last Dispatch error code.' );
lane_assert( false !== strpos( $why, 'the Dispatch publish gate did not pass' ) && false !== strpos( $why, 'gate check failed: source age' ) && false !== strpos( $why, '#1001' ), 'The owner must be told which draft is closest and what blocks it.' );
lane_assert( false !== strpos( $why, 'It is 23:10 site time. Publication is allowed from 08:00 to 22:00.' ), 'The owner must be told the publication hours when the clock is outside them.' );
remove_all_filters( 'lunara_journal_pulse' );

reset_site( 'on' );
update_option( 'lunara_journal_autopublish_floor_id', 77 );
set_clock( '2026-12-01 09:00:00' );
$empty = Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] );
$why   = implode( "\n", $empty['why'] );
lane_assert( false !== strpos( $why, 'Dispatch has filed no eligible draft since the floor was set.' ) && false !== strpos( $why, 'No Dispatch draft is above the floor (ID 77).' ) && false !== strpos( $why, 'Lunara Film Dispatch reports no status' ), 'With no draft above the floor and no Dispatch status, the owner must be told both.' );
Lunara_Journal_Autopublish::record( array( 'at' => '2026-11-30T20:15:00+00:00', 'post_id' => 70, 'title' => 'Earlier entry', 'decision' => 'published', 'reasons' => array(), 'mode' => 'on' ) );
$since = implode( "\n", Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] )['why'] );
lane_assert( false !== strpos( $since, 'Dispatch has filed no eligible draft since 2026-11-30 14:15 site time.' ), 'The owner must be told since when no eligible draft arrived, in site time.' );
published_entry( 1100, '2026-12-01 08:20:00' );
$waiting = Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] );
lane_assert( 40 === $waiting['minutes_since_last'] && '2026-12-01T17:20:00+00:00' === $waiting['next_allowed_at'], 'The payload must give the minutes since the last publication and the next allowed time.' );
published_entry( 1101, '2026-12-01 08:25:00' );
published_entry( 1102, '2026-12-01 08:30:00' );
$capped = Lunara_Journal_Autopublish::status_payload( $GLOBALS['clock'] );
lane_assert( '2026-12-02T14:00:00+00:00' === $capped['next_allowed_at'], 'With the cap reached, the next allowed time is 08:00 the next site-local day.' );

// The screen. Only an administrator sees it. Everything printed is escaped.
reset_site( 'dry-run' );
update_option( 'lunara_journal_autopublish_floor_id', 1000 );
dispatch_draft( 1001, array( 'journal_status' => 'held' ), array( 'post_title' => 'Draft <script>alert(1)</script> title' ) );
tick_at( '2026-12-01 09:00:00' );
$GLOBALS['wp_can'] = false;
ob_start();
Lunara_Journal_Autopublish::render_admin_section();
lane_assert( '' === ob_get_clean(), 'A user without manage_options must see nothing.' );
$GLOBALS['wp_can'] = true;
ob_start();
Lunara_Journal_Autopublish::render_admin_section();
$screen = ob_get_clean();
lane_assert( false !== strpos( $screen, 'Automatic publication' ) && 3 === substr_count( $screen, 'type="radio" name="lunara_autopublish_mode"' ), 'The screen must show the mode as three radio buttons.' );
lane_assert( 1 === preg_match( '/value="dry-run"\s+checked="checked"/', $screen ) && 1 === substr_count( $screen, 'checked="checked"' ), 'The stored mode must be the one checked.' );
lane_assert( false !== strpos( $screen, 'nonce-for-lunara_journal_autopublish_save' ) && false !== strpos( $screen, 'nonce-for-lunara_journal_autopublish_floor' ), 'Each form must carry its own nonce.' );
lane_assert( false !== strpos( $screen, 'Move the floor to now' ) && false !== strpos( $screen, 'Journal ID <strong>1000</strong>' ), 'The screen must show the floor and the button that moves it.' );
lane_assert( false !== strpos( $screen, 'Why nothing published' ) && false !== strpos( $screen, 'it is on hold' ), 'The screen must list why nothing published.' );
lane_assert( false === strpos( $screen, '<script>alert(1)</script>' ) && false !== strpos( $screen, 'Draft alert(1) title' ), 'A draft title must be printed as plain text.' );
lane_assert( false !== strpos( $screen, 'data-capability="publish_posts"' ), 'The author choice must offer only users who can publish.' );

// Saving the mode.
function post_form( $callback, array $fields ) {
    $_POST = $fields;
    $GLOBALS['wp_redirect'] = '';
    try {
        call_user_func( $callback );
    } catch ( Harness_Stop $stop ) {
        $_POST = array();
        return $stop->getMessage();
    }
    $_POST = array();
    return 'returned';
}
lane_assert( hooked( 'admin_post_lunara_journal_autopublish_save', array( 'Lunara_Journal_Autopublish', 'admin_save' ) ) && hooked( 'admin_post_lunara_journal_autopublish_floor', array( 'Lunara_Journal_Autopublish', 'admin_move_floor' ) ), 'Both forms must have a handler.' );

reset_site( null );
unset( $GLOBALS['wp_options']['lunara_journal_autopublish_floor_id'] );
dispatch_draft( 1200 );
$GLOBALS['wp_events'] = array();
$GLOBALS['wp_can'] = false;
$denied = post_form( array( 'Lunara_Journal_Autopublish', 'admin_save' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_save', 'lunara_autopublish_mode' => 'on' ) );
lane_assert( 0 === strpos( $denied, 'wp_die' ) && 'dry-run' === Lunara_Journal_Autopublish::mode(), 'A user without manage_options must not change the mode.' );
$GLOBALS['wp_can'] = true;
$forged = post_form( array( 'Lunara_Journal_Autopublish', 'admin_save' ), array( '_wpnonce' => 'wrong', 'lunara_autopublish_mode' => 'on' ) );
lane_assert( 'bad nonce' === $forged && 'dry-run' === Lunara_Journal_Autopublish::mode(), 'A request without the right nonce must not change the mode.' );
$junk = post_form( array( 'Lunara_Journal_Autopublish', 'admin_save' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_save', 'lunara_autopublish_mode' => 'always', 'lunara_autopublish_author' => '55' ) );
lane_assert( 'redirect' === $junk && ! isset( $GLOBALS['wp_options']['lunara_journal_autopublish_mode'] ) && 0 === get_option( 'lunara_journal_autopublish_author' ), 'An unknown mode must not be stored, and a user who cannot publish must not be stored as the author.' );
$saved = post_form( array( 'Lunara_Journal_Autopublish', 'admin_save' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_save', 'lunara_autopublish_mode' => 'on', 'lunara_autopublish_author' => '7' ) );
lane_assert( 'redirect' === $saved && 'on' === Lunara_Journal_Autopublish::mode() && 7 === get_option( 'lunara_journal_autopublish_author' ), 'An administrator with the nonce must be able to switch the lane on and choose the author.' );
lane_assert( 1200 === Lunara_Journal_Autopublish::floor(), 'Switching the lane on with no floor must set the floor to the highest Journal ID.' );
lane_assert( isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ) && 'hourly' === $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ]['recurrence'], 'Switching the lane on must put the hourly worker on the clock.' );
lane_assert( false !== strpos( $GLOBALS['wp_redirect'], 'page=lunara-control-tower' ), 'After a save the owner returns to the Control Tower.' );
tick_at( '2026-12-01 09:00:00' );
lane_assert( 'draft' === status_of( 1200 ), 'A draft that existed when the lane was switched on must never publish.' );

dispatch_draft( 1201 );
post_form( array( 'Lunara_Journal_Autopublish', 'admin_save' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_save', 'lunara_autopublish_mode' => 'dry-run' ) );
lane_assert( 1200 === Lunara_Journal_Autopublish::floor(), 'Saving the mode again must not move a floor that is already set.' );
$GLOBALS['wp_can'] = false;
post_form( array( 'Lunara_Journal_Autopublish', 'admin_move_floor' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_floor' ) );
lane_assert( 1200 === Lunara_Journal_Autopublish::floor(), 'A user without manage_options must not move the floor.' );
$GLOBALS['wp_can'] = true;
post_form( array( 'Lunara_Journal_Autopublish', 'admin_move_floor' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_save' ) );
lane_assert( 1200 === Lunara_Journal_Autopublish::floor(), 'The floor form must refuse the nonce of the other form.' );
post_form( array( 'Lunara_Journal_Autopublish', 'admin_move_floor' ), array( '_wpnonce' => 'nonce-for-lunara_journal_autopublish_floor' ) );
lane_assert( 1201 === Lunara_Journal_Autopublish::floor(), 'The button must move the floor to the newest Journal entry.' );

// ---------------------------------------------------------------------------
// 14. The delivery worker is scheduled on activation and comes back by itself.
// ---------------------------------------------------------------------------
lane_assert( in_array( array( 'Lunara_Journal_Autopublish', 'activate' ), $GLOBALS['activation_hooks'], true ), 'Activation must run the lane setup.' );
reset_site( null );
unset( $GLOBALS['wp_options']['lunara_journal_autopublish_floor_id'] );
dispatch_draft( 1300 );
$GLOBALS['wp_events'] = array();
Lunara_Journal_Autopublish::activate();
lane_assert( isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ) && 'hourly' === $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ]['recurrence'], 'Activation must schedule the hourly delivery tick.' );
lane_assert( 1300 === Lunara_Journal_Autopublish::floor(), 'Activation must set the floor.' );

$GLOBALS['wp_events'] = array();
$GLOBALS['wp_is_admin'] = false;
$GLOBALS['wp_is_cron']  = false;
$delivery_classes = array( 'Lunara_Journal_Publishing', 'Lunara_Journal_Autopublish' );
lane_assert( 2 === fire_for( 'init', $delivery_classes ), 'The worker and the lane must each hook init once.' );
lane_assert( ! isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ), 'A front-end request with nothing approved must not write to the cron table.' );
$GLOBALS['wp_is_admin'] = true;
fire_for( 'init', $delivery_classes );
lane_assert( isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ), 'A missing delivery tick must come back when the plugin loads in the admin.' );
$GLOBALS['wp_events'] = array();
$GLOBALS['wp_is_admin'] = false;
$GLOBALS['wp_is_cron']  = true;
unset( $GLOBALS['wp_options']['lunara_journal_autopublish_floor_id'] );
fire_for( 'init', $delivery_classes );
lane_assert( isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ) && 1300 === Lunara_Journal_Autopublish::floor(), 'A missing delivery tick and a missing floor must come back when the plugin loads in cron.' );
$GLOBALS['wp_is_cron'] = false;
$first_at = $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ]['at'];
$GLOBALS['wp_is_admin'] = true;
fire_for( 'init', $delivery_classes );
lane_assert( $first_at === $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ]['at'], 'A tick that is already scheduled must be left alone.' );
$GLOBALS['wp_is_admin'] = false;
Lunara_Journal_Foundation::deactivate();
lane_assert( ! isset( $GLOBALS['wp_events'][ Lunara_Journal_Publishing::HOOK ] ), 'Deactivation must clear the delivery tick.' );

echo 'Journal automatic publication runtime passed: ' . $GLOBALS['lane_checks'] . " checks.\n";
