<?php
/**
 * Native Journal fields: the plugin runs with no field plugin at all.
 *
 * The harness boots the real plugin. Its meta store works like WordPress:
 * values are unslashed on write and one key can hold several values. Every
 * field-plugin function is a tripwire that throws, so one call fails the run.
 *
 * Run: php tests/fields-native-runtime.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['wp_filters'] = array();
$GLOBALS['wp_options'] = array(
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
                    'provider'         => 'openai',
                    'max_tokens'       => 2200,
                    'models'           => array( 'openai' => 'test-model', 'claude' => '', 'gemini' => '', 'grok' => '' ),
                ),
                'chatgpt'        => array( 'may_publish' => true ),
            ),
        ),
    ),
);
$GLOBALS['wp_posts']           = array();
$GLOBALS['wp_meta']            = array();
$GLOBALS['wp_meta_writes']     = array();
$GLOBALS['wp_meta_refuse']     = array();
$GLOBALS['wp_terms']           = array( 'journal_section' => array( 3 => 'News', 5 => 'Awards Season' ) );
$GLOBALS['wp_object_terms']    = array();
$GLOBALS['wp_next_post_id']    = 1000;
$GLOBALS['wp_registered']      = array( 'post_types' => array(), 'taxonomies' => array(), 'meta' => array(), 'object_taxonomies' => array() );
$GLOBALS['wp_meta_boxes_added'] = array();
$GLOBALS['wp_meta_boxes_removed'] = array();
$GLOBALS['wp_enqueued']        = array();
$GLOBALS['wp_unscheduled']     = array();
$GLOBALS['wp_screen_post_type'] = 'journal';
$GLOBALS['wp_can']             = true;
$GLOBALS['wp_is_autosave']     = false;
$GLOBALS['field_plugin_calls'] = array();

// Tripwires. The plugin must never reach any of these.
function lunara_tripwire( $name ) {
    $GLOBALS['field_plugin_calls'][] = $name;
    throw new LogicException( $name . '() was called. Journal fields must use post meta only.' );
}
function get_field() { lunara_tripwire( 'get_field' ); }
function update_field() { lunara_tripwire( 'update_field' ); }
function delete_field() { lunara_tripwire( 'delete_field' ); }
function get_field_object() { lunara_tripwire( 'get_field_object' ); }
function have_rows() { lunara_tripwire( 'have_rows' ); }
function get_sub_field() { lunara_tripwire( 'get_sub_field' ); }
function the_row() { lunara_tripwire( 'the_row' ); }
function acf_add_local_field_group() { lunara_tripwire( 'acf_add_local_field_group' ); }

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
    public $post_date = '2026-07-12 00:00:00';
    public $post_date_gmt = '2026-07-12 00:00:00';
    public $edit_date = false;
    public $post_modified = '2026-07-12 00:00:00';
    public $post_mime_type = '';
    public function __construct( array $data = array() ) {
        foreach ( $data as $key => $value ) { $this->$key = $value; }
    }
}

class WP_REST_Request implements ArrayAccess {
    private $params;
    private $json;
    private $headers = array();
    private $route;
    private $method;
    public function __construct( array $params = array(), array $json = array(), $route = '', $method = 'POST' ) {
        $this->params = $params;
        $this->json   = $json;
        $this->route  = (string) $route;
        $this->method = strtoupper( (string) $method );
    }
    public function get_json_params() { return $this->json; }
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

class WPDB_Stub {
    public $options = 'wp_options';
    public function update( $table, $data, $where ) {
        $name = $where['option_name'];
        if ( ! array_key_exists( $name, $GLOBALS['wp_options'] ) || maybe_serialize( $GLOBALS['wp_options'][ $name ] ) !== $where['option_value'] ) {
            return 0;
        }
        $GLOBALS['wp_options'][ $name ] = maybe_unserialize( $data['option_value'] );
        return 1;
    }
    public function delete( $table, $where ) {
        $name = $where['option_name'];
        if ( ! array_key_exists( $name, $GLOBALS['wp_options'] ) || maybe_serialize( $GLOBALS['wp_options'][ $name ] ) !== $where['option_value'] ) {
            return 0;
        }
        unset( $GLOBALS['wp_options'][ $name ] );
        return 1;
    }
}
$GLOBALS['wpdb'] = new WPDB_Stub();

// Hooks. do_action() stays inert, as in the other harnesses. fire_hook() runs
// the callbacks the plugin registered, for the hooks this test is about.
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $tag, $callback, $priority, $accepted_args ); }
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['wp_filters'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
    return true;
}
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
function do_action() {}
function fire_hook( $tag ) {
    $args = func_get_args();
    array_shift( $args );
    if ( empty( $GLOBALS['wp_filters'][ $tag ] ) ) { return 0; }
    ksort( $GLOBALS['wp_filters'][ $tag ] );
    $ran = 0;
    foreach ( $GLOBALS['wp_filters'][ $tag ] as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
            $ran++;
        }
    }
    return $ran;
}
function hook_has_callback( $tag, $callback ) {
    foreach ( isset( $GLOBALS['wp_filters'][ $tag ] ) ? $GLOBALS['wp_filters'][ $tag ] : array() as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            if ( $entry[0] === $callback ) { return true; }
        }
    }
    return false;
}
function register_activation_hook() {}
function register_deactivation_hook() {}
function plugin_dir_path( $file ) { return dirname( $file ) . DIRECTORY_SEPARATOR; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
// Like WordPress: read a named header from the comment at the top of a file.
function get_file_data( $file, array $headers ) {
    $text = (string) file_get_contents( $file, false, null, 0, 8192 );
    $data = array();
    foreach ( $headers as $key => $name ) {
        $data[ $key ] = 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $name, '/' ) . ':(.*)$/mi', $text, $match ) ? trim( $match[1] ) : '';
    }
    return $data;
}
function wp_nonce_url( $url, $action ) { return $url . '&_wpnonce=' . rawurlencode( wp_create_nonce( $action ) ); }
function plugins_url( $path = '', $plugin = '' ) { return 'https://example.com/wp-content/plugins/' . basename( dirname( $plugin ) ) . '/' . ltrim( $path, '/' ); }
function flush_rewrite_rules() {}
function wp_unschedule_hook( $hook ) { $GLOBALS['wp_unscheduled'][] = $hook; return 0; }
function wp_clear_scheduled_hook( $hook ) { return 0; }
function wp_next_scheduled() { return false; }

function maybe_serialize( $value ) { return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value; }
function maybe_unserialize( $value ) { $decoded = @unserialize( $value ); return false === $decoded && 'b:0;' !== $value ? $value : $decoded; }
function wp_cache_delete() { return true; }

function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['wp_options'] ) ? $GLOBALS['wp_options'][ $key ] : $default; }
function update_option( $key, $value ) { $GLOBALS['wp_options'][ $key ] = $value; return true; }
function add_option( $key, $value ) { if ( array_key_exists( $key, $GLOBALS['wp_options'] ) ) { return false; } $GLOBALS['wp_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['wp_options'][ $key ] ); return true; }
$GLOBALS['wp_transients'] = array();
function get_transient( $key ) { return array_key_exists( $key, $GLOBALS['wp_transients'] ) ? $GLOBALS['wp_transients'][ $key ] : false; }
function set_transient( $key, $value ) { $GLOBALS['wp_transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['wp_transients'][ $key ] ); return true; }

function sanitize_text_field( $value ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_kses_allowed_html() { return array(); }
function wp_kses( $value ) { return (string) $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
// Like WordPress: a scheme that is not allowed empties the address.
function esc_url_raw( $value ) {
    $value = (string) filter_var( trim( (string) $value ), FILTER_SANITIZE_URL );
    if ( 1 === preg_match( '/^([a-z][a-z0-9+.\-]*):/i', $value, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https', 'ftp', 'mailto' ), true ) ) { return ''; }
    return $value;
}
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
// Like WordPress: esc_attr() leaves an existing entity as it is, esc_textarea() encodes it again.
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8', false ); }
function esc_textarea( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_slash( $value ) { return is_array( $value ) ? array_map( 'wp_slash', $value ) : ( is_string( $value ) ? addslashes( $value ) : $value ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function absint( $value ) { return abs( (int) $value ); }
function current_time( $type, $gmt = false ) { return '2026-07-12 12:00:00'; }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_bloginfo() { return 'UTF-8'; }
function wp_hash( $value ) { return hash( 'sha256', (string) $value ); }
function wp_generate_password( $length = 12 ) { return str_repeat( 'x', $length ); }
function wp_hash_password( $value ) { return password_hash( $value, PASSWORD_DEFAULT ); }
function wp_check_password( $value, $hash ) { return password_verify( $value, $hash ); }
function is_user_logged_in() { return false; }
function current_user_can() { return $GLOBALS['wp_can']; }
function user_can() { return $GLOBALS['wp_can']; }
function wp_get_current_user() { return (object) array( 'ID' => 1, 'display_name' => 'Tester', 'user_login' => 'tester' ); }
function get_current_user_id() { return 1; }
// A nonce is good for one nonce period. A test moves the period on to let every older nonce expire.
$GLOBALS['wp_nonce_period'] = '';
function wp_create_nonce( $action ) { return 'nonce-' . $GLOBALS['wp_nonce_period'] . 'for-' . $action; }
// WordPress gives the field an id equal to its name. Its heartbeat script finds the field by that id.
function wp_nonce_field( $action, $name ) { echo '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />'; }
function wp_verify_nonce( $nonce, $action ) { return wp_create_nonce( $action ) === $nonce ? 1 : false; }
function wp_is_post_autosave() { return $GLOBALS['wp_is_autosave']; }
function wp_is_post_revision() { return false; }

function wp_insert_post( $data, $return_error = false ) {
    $id         = ++$GLOBALS['wp_next_post_id'];
    $data['ID'] = $id;
    $GLOBALS['wp_posts'][ $id ] = new WP_Post( wp_unslash( $data ) );
    return $id;
}
// Like WordPress, a programmatic update fires the save hooks with no form.
function wp_update_post( $data, $return_error = false ) {
    $id = (int) $data['ID'];
    if ( empty( $GLOBALS['wp_posts'][ $id ] ) ) { return new WP_Error( 'missing_post', 'Missing post.' ); }
    foreach ( wp_unslash( $data ) as $key => $value ) {
        if ( 'ID' !== $key ) { $GLOBALS['wp_posts'][ $id ]->$key = $value; }
    }
    fire_hook( 'save_post_' . $GLOBALS['wp_posts'][ $id ]->post_type, $id, $GLOBALS['wp_posts'][ $id ], true );
    return $id;
}
function get_post( $post ) { $id = $post instanceof WP_Post ? $post->ID : (int) $post; return isset( $GLOBALS['wp_posts'][ $id ] ) ? $GLOBALS['wp_posts'][ $id ] : null; }
function get_post_status( $post ) { $post = get_post( $post ); return $post ? $post->post_status : false; }
function get_post_type( $post ) { $post = get_post( $post ); return $post ? $post->post_type : false; }
function clean_post_cache() {}
function get_posts( $args ) {
    $ids = array();
    foreach ( $GLOBALS['wp_posts'] as $id => $post ) {
        if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) { continue; }
        if ( isset( $args['post_status'] ) && 'any' !== $args['post_status'] && ! in_array( $post->post_status, (array) $args['post_status'], true ) ) { continue; }
        if ( isset( $args['meta_key'] ) && get_post_meta( $id, $args['meta_key'], true ) !== $args['meta_value'] ) { continue; }
        $ids[] = $id;
    }
    return array_slice( $ids, 0, isset( $args['posts_per_page'] ) ? $args['posts_per_page'] : count( $ids ) );
}

// Post meta, shaped like WordPress: key => list of values, unslashed on write.
function update_post_meta( $post_id, $key, $value ) {
    // A write the database refuses. WordPress returns false and stores nothing.
    if ( in_array( $post_id . ':' . $key, $GLOBALS['wp_meta_refuse'], true ) ) { return false; }
    $value = wp_unslash( $value );
    if ( isset( $GLOBALS['wp_meta'][ $post_id ][ $key ] ) && 1 === count( $GLOBALS['wp_meta'][ $post_id ][ $key ] ) && $GLOBALS['wp_meta'][ $post_id ][ $key ][0] === $value ) {
        return false;
    }
    $GLOBALS['wp_meta'][ $post_id ][ $key ] = array( $value );
    $GLOBALS['wp_meta_writes'][]            = $post_id . ':' . $key;
    return true;
}
function add_post_meta( $post_id, $key, $value ) { $GLOBALS['wp_meta'][ $post_id ][ $key ][] = wp_unslash( $value ); return true; }
function get_post_meta( $post_id, $key = '', $single = false ) {
    $all = isset( $GLOBALS['wp_meta'][ $post_id ] ) ? $GLOBALS['wp_meta'][ $post_id ] : array();
    if ( '' === $key ) { return $all; }
    if ( ! isset( $all[ $key ] ) ) { return $single ? '' : array(); }
    return $single ? $all[ $key ][0] : $all[ $key ];
}
function delete_post_meta( $post_id, $key ) {
    unset( $GLOBALS['wp_meta'][ $post_id ][ $key ] );
    $GLOBALS['wp_meta_writes'][] = $post_id . ':' . $key;
    return true;
}
function seed_meta( $post_id, array $meta ) {
    foreach ( $meta as $key => $value ) { $GLOBALS['wp_meta'][ $post_id ][ $key ] = array( $value ); }
}
function meta_keys( $post_id ) { return array_keys( isset( $GLOBALS['wp_meta'][ $post_id ] ) ? $GLOBALS['wp_meta'][ $post_id ] : array() ); }

function taxonomy_exists( $taxonomy ) { return in_array( $taxonomy, array( 'journal_section', 'journal_topic', 'journal_type', 'post_tag' ), true ); }
function get_taxonomy( $taxonomy ) { return (object) array( 'name' => $taxonomy, 'cap' => (object) array( 'assign_terms' => 'edit_posts' ) ); }
function term_exists( $term, $taxonomy ) {
    $terms = isset( $GLOBALS['wp_terms'][ $taxonomy ] ) ? $GLOBALS['wp_terms'][ $taxonomy ] : array();
    if ( is_int( $term ) ) { return isset( $terms[ $term ] ) ? $term : 0; }
    foreach ( $terms as $id => $name ) { if ( $name === $term ) { return $id; } }
    return 0;
}
function get_terms( $args ) {
    $out = array();
    foreach ( isset( $GLOBALS['wp_terms'][ $args['taxonomy'] ] ) ? $GLOBALS['wp_terms'][ $args['taxonomy'] ] : array() as $id => $name ) {
        $out[] = (object) array( 'term_id' => $id, 'name' => $name );
    }
    return $out;
}
function wp_insert_term( $name, $taxonomy ) {
    $existing = isset( $GLOBALS['wp_terms'][ $taxonomy ] ) ? $GLOBALS['wp_terms'][ $taxonomy ] : array();
    $id       = $existing ? max( array_keys( $existing ) ) + 1 : 1;
    $GLOBALS['wp_terms'][ $taxonomy ][ $id ] = $name;
    return array( 'term_id' => $id );
}
function wp_set_object_terms( $post_id, $term_ids, $taxonomy, $append = false ) {
    $GLOBALS['wp_object_terms'][ $post_id ][ $taxonomy ] = array_map( 'intval', (array) $term_ids );
    return $term_ids;
}
function wp_get_object_terms( $post_id, $taxonomy, $args = array() ) { return isset( $GLOBALS['wp_object_terms'][ $post_id ][ $taxonomy ] ) ? $GLOBALS['wp_object_terms'][ $post_id ][ $taxonomy ] : array(); }
function wp_get_post_terms( $post_id, $taxonomy, $args = array() ) { return wp_get_object_terms( $post_id, $taxonomy, $args ); }
function get_the_category() { return array(); }
function wp_list_pluck( $items, $field ) { return array_map( function ( $item ) use ( $field ) { return is_object( $item ) ? $item->$field : $item[ $field ]; }, $items ); }

function register_post_type( $name, $args ) { $GLOBALS['wp_registered']['post_types'][ $name ] = $args; }
function post_type_exists( $name ) { return isset( $GLOBALS['wp_registered']['post_types'][ $name ] ); }
function register_taxonomy( $name, $object_types, $args ) { $GLOBALS['wp_registered']['taxonomies'][ $name ] = $args; }
function register_taxonomy_for_object_type( $taxonomy, $object_type ) { $GLOBALS['wp_registered']['object_taxonomies'][ $object_type ][] = $taxonomy; return true; }
function register_post_meta( $post_type, $key, $args ) { $GLOBALS['wp_registered']['meta'][ $post_type ][ $key ] = $args; return true; }
function add_meta_box( $id, $title, $callback, $screen, $context = 'advanced', $priority = 'default' ) { $GLOBALS['wp_meta_boxes_added'][ $id ] = compact( 'title', 'callback', 'screen', 'context', 'priority' ); }
function remove_meta_box( $id, $screen, $context ) { $GLOBALS['wp_meta_boxes_removed'][] = $id . '|' . $screen . '|' . $context; }
function get_current_screen() { return (object) array( 'post_type' => $GLOBALS['wp_screen_post_type'] ); }
function wp_enqueue_style( $handle, $src ) { $GLOBALS['wp_enqueued'][] = $src; }
function wp_enqueue_script( $handle, $src ) { $GLOBALS['wp_enqueued'][] = $src; }

function set_post_thumbnail( $post_id, $attachment_id ) { $GLOBALS['wp_meta'][ $post_id ]['_thumbnail_id'] = array( (int) $attachment_id ); return true; }
function get_post_thumbnail_id( $post_id ) { return (int) get_post_meta( $post_id, '_thumbnail_id', true ); }
function has_post_thumbnail( $post_id ) { return get_post_thumbnail_id( $post_id ) > 0; }
function get_post_mime_type( $post_id ) { $post = get_post( $post_id ); return $post ? $post->post_mime_type : ''; }
function wp_get_attachment_url( $post_id ) { return get_post( $post_id ) ? 'https://example.com/image.jpg' : false; }
function wp_get_attachment_metadata( $post_id ) { return array( 'width' => 1920, 'height' => 1080 ); }
function wp_get_attachment_image_src( $post_id ) { return array( 'https://example.com/image.jpg', 1920, 1080 ); }

function rest_ensure_response( $value ) { return $value; }
function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . ltrim( $path, '/' ); }
function rest_url( $path = '' ) { return 'https://example.com/wp-json/' . ltrim( $path, '/' ); }
function get_the_title( $post ) { $post = get_post( $post ); return $post ? $post->post_title : ''; }
function get_permalink( $post ) { $post = get_post( $post ); return $post ? 'https://example.com/journal/' . $post->ID : ''; }
function get_preview_post_link( $post ) { return get_permalink( $post ) . '?preview=1'; }

$GLOBALS['native_checks'] = 0;
function native_assert( $condition, $message ) {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    $GLOBALS['native_checks']++;
}

function journal_draft( $id, array $meta = array() ) {
    $GLOBALS['wp_posts'][ $id ] = new WP_Post( array(
        'ID'           => $id,
        'post_type'    => 'journal',
        'post_status'  => 'draft',
        'post_title'   => 'A Sourced Journal Entry',
        'post_excerpt' => 'A short summary.',
        'post_content' => '<p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Second paragraph with context.</p>',
    ) );
    set_post_thumbnail( $id, 99 );
    seed_meta( $id, array_merge( array( 'journal_deck' => 'A deck.', 'journal_seo_description' => 'A search description.' ), $meta ) );
    return $id;
}

/** The layout a repeater leaves behind: a count, one row per sub-field, and reference rows. */
function row_shaped_sources( array $rows ) {
    $meta = array( 'journal_source_items' => (string) count( $rows ), '_journal_source_items' => 'field_lunara_journal_source_items' );
    foreach ( array_values( $rows ) as $index => $row ) {
        foreach ( $row as $sub_field => $value ) {
            $meta[ 'journal_source_items_' . $index . '_' . $sub_field ]  = $value;
            $meta[ '_journal_source_items_' . $index . '_' . $sub_field ] = 'field_lunara_journal_' . $sub_field;
        }
    }
    return $meta;
}

$GLOBALS['wp_posts'][99] = new WP_Post( array( 'ID' => 99, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg' ) );
seed_meta( 99, array( '_wp_attachment_image_alt' => 'A film still' ) );

$plugin_file = dirname( __DIR__ ) . '/lunara-journal-foundation.php';
require $plugin_file;

// ---------------------------------------------------------------------------
// 1. Boot: no field plugin is hooked, and the schema is complete.
// ---------------------------------------------------------------------------
native_assert( class_exists( 'Lunara_Journal_Fields' ) && class_exists( 'Lunara_Journal_Meta_Box' ), 'The native field layer and editor box must load with the plugin.' );
foreach ( array_keys( $GLOBALS['wp_filters'] ) as $hooked_tag ) {
    native_assert( 0 !== strpos( $hooked_tag, 'acf/' ), 'The plugin must not hook a field-plugin action or filter: ' . $hooked_tag );
}
$schema = Lunara_Journal_Fields::schema();
native_assert( 40 === count( $schema ), 'The schema must hold the 40 Journal fields.' );
native_assert(
    array( 'Editorial', 'Sources', 'Film Context', 'Dispatch / ChatGPT', 'SEO / Social', 'Image', 'Validation' ) === array_values( Lunara_Journal_Fields::tabs() ),
    'The editor must keep the seven field groups in their order.'
);
foreach ( $schema as $field_name => $field ) {
    native_assert( isset( Lunara_Journal_Fields::tabs()[ $field['tab'] ] ), 'Every field must belong to a known tab: ' . $field_name );
}
$source_keys = array( 'source_headline', 'source_publication', 'source_author', 'source_url', 'source_published_at', 'source_reliability', 'source_excerpt' );
native_assert( $source_keys === array_keys( Lunara_Journal_Fields::source_sub_fields() ), 'A source row must hold the seven sub-fields.' );
native_assert( Lunara_Journal_Fields::is_boolean( 'journal_bridge_locked' ) && ! Lunara_Journal_Fields::is_boolean( 'journal_primary_year' ), 'Yes/no fields must be known by name.' );

// ---------------------------------------------------------------------------
// 2. Source items read back as rows from both stored shapes.
// ---------------------------------------------------------------------------
$variety = array(
    'source_headline'     => 'Studio Dates Its Next Feature',
    'source_publication'  => 'Variety',
    'source_author'       => 'A. Reporter',
    'source_url'          => 'https://variety.com/story',
    'source_published_at' => '2026-11-12 09:30:00',
    'source_reliability'  => 'trade',
    'source_excerpt'      => 'The studio confirmed the date.',
);
$deadline = array(
    'source_headline'     => 'Second Report',
    'source_publication'  => 'Deadline',
    'source_author'       => '',
    'source_url'          => 'https://deadline.com/second',
    'source_published_at' => '',
    'source_reliability'  => 'unknown',
    'source_excerpt'      => '',
);

$row_post = journal_draft( 201, array_merge( row_shaped_sources( array( $variety, $deadline ) ), array( '_journal_deck' => 'field_lunara_journal_deck' ) ) );
native_assert( '2' === get_post_meta( $row_post, 'journal_source_items', true ), 'Fixture: the row-shaped entry stores a count, not an array.' );
$rows = Lunara_Journal_Fields::get( $row_post, 'journal_source_items' );
native_assert( array( $variety, $deadline ) === $rows, 'Row-shaped source items must read back as a list of rows with the seven keys.' );

$array_post = journal_draft( 202, array( 'journal_source_items' => array( array( 'source_url' => 'https://variety.com/story', 'source_headline' => 'Studio Dates Its Next Feature' ) ) ) );
$rows = Lunara_Journal_Fields::get( $array_post, 'journal_source_items' );
native_assert( 1 === count( $rows ) && $source_keys === array_keys( $rows[0] ), 'Array-shaped source items must read back as rows with all seven keys.' );
native_assert( 'https://variety.com/story' === $rows[0]['source_url'] && '' === $rows[0]['source_author'], 'Array-shaped rows must keep their values and fill missing keys with an empty string.' );

$bare_row_post = journal_draft( 205, array( 'journal_source_items' => array( 'source_url' => 'https://example.com/one', 'source_headline' => 'One row, not a list' ) ) );
native_assert( 1 === count( Lunara_Journal_Fields::get( $bare_row_post, 'journal_source_items' ) ), 'One bare stored row must read back as a list of one row.' );
native_assert( array() === Lunara_Journal_Fields::get( journal_draft( 206 ), 'journal_source_items' ), 'An entry with no stored sources must read back as an empty list.' );
native_assert( array() === Lunara_Journal_Fields::get( 0, 'journal_source_items' ), 'A missing post must read back as an empty list.' );

// ---------------------------------------------------------------------------
// 3. Validation, the rewrite ledger, mark-ready and publish work for both shapes.
// ---------------------------------------------------------------------------
foreach ( array( 'row-shaped' => $row_post, 'array-shaped' => $array_post ) as $shape => $post_id ) {
    $report = Lunara_Journal_Validator::validate_post( $post_id );
    native_assert( true === $report['valid'] && array() === $report['errors'], 'The validator must pass a sourced ' . $shape . ' entry. Errors: ' . implode( ' | ', $report['errors'] ) );
}
$unsourced = journal_draft( 203, row_shaped_sources( array( array_merge( $variety, array( 'source_url' => '' ) ) ) ) );
$report    = Lunara_Journal_Validator::validate_post( $unsourced );
native_assert( false === $report['valid'] && in_array( 'At least one source URL is required.', $report['errors'], true ), 'An entry whose only source has no URL must still fail validation.' );

$ledger = new ReflectionMethod( 'Lunara_Journal_Desk_Rewriter', 'source_ledger' );
$ledger->setAccessible( true );
$row_ledger   = $ledger->invoke( null, $row_post );
$array_ledger = $ledger->invoke( null, $array_post );
native_assert( is_array( $row_ledger ) && 2 === count( $row_ledger ) && 'https://variety.com/story' === $row_ledger[0]['url'] && 'Variety' === $row_ledger[0]['publication'], 'The rewrite ledger must read row-shaped sources.' );
native_assert( is_array( $array_ledger ) && 1 === count( $array_ledger ) && 'https://variety.com/story' === $array_ledger[0]['url'], 'The rewrite ledger must read array-shaped sources as one real row, not an empty one.' );

$ready = Lunara_Journal_Foundation::rest_mark_ready( new WP_REST_Request( array( 'id' => $row_post ) ) );
native_assert( ! is_wp_error( $ready ) && true === $ready['ready'], 'A row-shaped entry must pass mark-ready.' );
native_assert( 'ready_for_editor' === Lunara_Journal_Fields::get( $row_post, 'journal_status' ) && 'passed' === Lunara_Journal_Fields::get( $row_post, 'journal_validation_status' ), 'Mark-ready must store its workflow and validation state as post meta.' );
native_assert( '2' === get_post_meta( $row_post, 'journal_source_items', true ), 'Reading and validating must not rewrite the stored sources.' );

$publishable = journal_draft( 207, row_shaped_sources( array( $variety ) ) );
$published   = Lunara_Journal_Fast_Desk::rest_publish_draft( new WP_REST_Request( array( 'id' => $publishable ), array( 'confirm_publish_now' => true ) ) );
native_assert( ! is_wp_error( $published ) && 'publish' === get_post_status( $publishable ), 'A row-shaped entry must publish through the confirmed publish route.' );
native_assert( 'published' === Lunara_Journal_Fields::get( $publishable, 'journal_status' ) && '' !== Lunara_Journal_Fields::get( $publishable, 'journal_human_reviewer' ), 'Publishing must record the workflow status and the reviewer without a field plugin.' );

// ---------------------------------------------------------------------------
// 4. set() writes one array and removes the old rows.
// ---------------------------------------------------------------------------
$untouched = journal_draft( 204, row_shaped_sources( array( $deadline ) ) );
$untouched_before = $GLOBALS['wp_meta'][ $untouched ];
native_assert( false === Lunara_Journal_Fields::set( $row_post, 'journal_source_items', '3' ) && '2' === get_post_meta( $row_post, 'journal_source_items', true ), 'A count or a string is not a source list and must not replace the stored rows.' );

Lunara_Journal_Fields::set( $row_post, 'journal_source_items', array( $variety ) );
native_assert( array( $variety ) === get_post_meta( $row_post, 'journal_source_items', true ), 'set() must store source items as one plain array.' );
foreach ( meta_keys( $row_post ) as $key ) {
    native_assert( 1 !== preg_match( '/^_?journal_source_items_\d+_/', $key ) && '_journal_source_items' !== $key, 'set() must remove the stale source row: ' . $key );
}
native_assert( 'field_lunara_journal_deck' === get_post_meta( $row_post, '_journal_deck', true ) && 'A deck.' === get_post_meta( $row_post, 'journal_deck', true ), 'set() must leave other fields and their reference rows alone.' );
native_assert( $untouched_before === $GLOBALS['wp_meta'][ $untouched ], 'set() must not touch the rows of another entry.' );
native_assert( array( $variety ) === Lunara_Journal_Fields::get( $row_post, 'journal_source_items' ), 'Converted source items must read back unchanged.' );
native_assert( true === Lunara_Journal_Validator::validate_post( $row_post )['valid'] || 'draft' !== get_post_status( $row_post ), 'A converted entry must still validate.' );

Lunara_Journal_Fields::set( $row_post, 'journal_source_items', array( array( 'source_url' => 'https://example.com/partial', 'unknown_key' => 'dropped' ) ) );
$partial = get_post_meta( $row_post, 'journal_source_items', true );
native_assert( $source_keys === array_keys( $partial[0] ) && 'https://example.com/partial' === $partial[0]['source_url'], 'set() must store every row with exactly the seven sub-field keys.' );

// A write that the database refuses must not cost the entry its sources.
$fragile        = journal_draft( 213, row_shaped_sources( array( $variety ) ) );
$fragile_before = $GLOBALS['wp_meta'][ $fragile ];
$GLOBALS['wp_meta_refuse'] = array( $fragile . ':journal_source_items' );
$refused_write  = Lunara_Journal_Fields::set( $fragile, 'journal_source_items', array( $deadline ) );
$GLOBALS['wp_meta_refuse'] = array();
native_assert( false === $refused_write && $fragile_before === $GLOBALS['wp_meta'][ $fragile ], 'When the array write fails, set() must keep every old source row.' );
native_assert( array( $variety ) === Lunara_Journal_Fields::get( $fragile, 'journal_source_items' ) && true === Lunara_Journal_Validator::validate_post( $fragile )['valid'], 'After a failed write the entry must still read and validate with its old sources.' );

// ---------------------------------------------------------------------------
// 5. Scalar and list fields round trip as plain post meta.
// ---------------------------------------------------------------------------
$scalar_post = journal_draft( 208 );
$tricky      = 'O\'Brien said "cut" \\ twice';
Lunara_Journal_Fields::set( $scalar_post, 'journal_kicker', wp_slash( $tricky ) );
native_assert( $tricky === Lunara_Journal_Fields::get( $scalar_post, 'journal_kicker' ) && $tricky === get_post_meta( $scalar_post, 'journal_kicker', true ), 'A text field must round trip under its own meta key, quotes and backslashes included.' );
Lunara_Journal_Fields::set( $scalar_post, 'journal_primary_year', 2026 );
native_assert( 2026 === Lunara_Journal_Fields::get( $scalar_post, 'journal_primary_year' ), 'A number field must round trip.' );
Lunara_Journal_Fields::set( $scalar_post, 'journal_bridge_locked', 1 );
native_assert( 1 === Lunara_Journal_Fields::get( $scalar_post, 'journal_bridge_locked' ), 'A yes/no field must round trip.' );
Lunara_Journal_Fields::set( $scalar_post, 'journal_people', array( 'Greta Gerwig', 'Rodrigo Prieto' ) );
native_assert( array( 'Greta Gerwig', 'Rodrigo Prieto' ) === Lunara_Journal_Fields::get( $scalar_post, 'journal_people' ), 'A field stored as a list must keep its shape.' );
native_assert( '' === Lunara_Journal_Fields::get( $scalar_post, 'journal_seo_title' ), 'An unset field must read back as an empty string.' );
native_assert( false === Lunara_Journal_Fields::set( 0, 'journal_kicker', 'x' ), 'set() must refuse a missing post.' );
$odd_row = Lunara_Journal_Fields::sanitize( 'journal_source_items', array( array( 'source_url' => array( 'https://example.com/nested' ), 'source_headline' => 'Kept <i>headline</i>' ), 'not a row' ) );
native_assert( 1 === count( $odd_row ) && '' === $odd_row[0]['source_url'] && 'Kept headline' === $odd_row[0]['source_headline'] && 'unknown' === $odd_row[0]['source_reliability'], 'A source sub-field that is not text must count as not supplied.' );

// ---------------------------------------------------------------------------
// 6. The bridge and ingest accept the field map as "fields" and as "acf".
// ---------------------------------------------------------------------------
$bridge_post = journal_draft( 209, row_shaped_sources( array( $deadline ) ) );
$updated     = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $bridge_post, '_compact' => 1 ), array( 'fields' => array( 'journal_kicker' => 'Trailer Watch', 'journal_source_items' => array( $variety ) ) ) ) );
native_assert( ! is_wp_error( $updated ) && 'Trailer Watch' === Lunara_Journal_Fields::get( $bridge_post, 'journal_kicker' ), 'The bridge must accept the field map under "fields".' );
native_assert( is_array( get_post_meta( $bridge_post, 'journal_source_items', true ) ) && ! in_array( 'journal_source_items_0_source_url', meta_keys( $bridge_post ), true ), 'A bridge write of source items must convert the entry to the array shape.' );
$updated = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $bridge_post, '_compact' => 1 ), array( 'acf' => array( 'journal_kicker' => 'Awards Season' ) ) ) );
native_assert( ! is_wp_error( $updated ) && 'Awards Season' === Lunara_Journal_Fields::get( $bridge_post, 'journal_kicker' ), 'The bridge must still accept the field map under the older "acf" key.' );
native_assert( 2 === Lunara_Journal_Fields::get( $bridge_post, 'journal_bridge_update_count' ), 'Each bridge update must count once.' );
$literal_text = 'Keep the \\ and "quotes".';
$updated = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $bridge_post, '_compact' => 1 ), array( 'fields' => array( 'journal_deck' => $literal_text, 'journal_source_items' => array( array_merge( $variety, array( 'source_excerpt' => $literal_text ) ) ) ) ) ) );
native_assert( ! is_wp_error( $updated ) && $literal_text === Lunara_Journal_Fields::get( $bridge_post, 'journal_deck' ) && $literal_text === Lunara_Journal_Fields::get( $bridge_post, 'journal_source_items' )[0]['source_excerpt'], 'Bridge storage must preserve literal backslashes in scalar text and source rows.' );

$ingest_payload = array(
    'idempotency_key' => 'native-fields-ingest-1',
    'title'           => 'A Native Ingest Draft',
    'content'         => '<p>' . implode( ' ', array_fill( 0, 90, 'cinema' ) ) . '</p><p>Source context and analysis.</p>',
    'deck'            => $literal_text,
    'source_items'    => array( array( 'url' => 'https://example.com/source', 'headline' => 'Source headline' ) ),
    'classification'  => array( 'section' => 'News' ),
    'acf'             => array( 'journal_kicker' => 'From the older key', 'journal_editorial_angle' => 'Only the older key carries this.' ),
    'fields'          => array( 'journal_kicker' => 'From the current key', 'journal_image_source_url' => 'https://example.com/still.jpg', 'journal_image_alt' => 'A still from the film' ),
);
$ingested = Lunara_Journal_Ingest::ingest( $ingest_payload, true );
native_assert( is_array( $ingested ) && true === $ingested['created'] && 'draft' === get_post_status( $ingested['post_id'] ), 'Ingest must file a draft with no field plugin present.' );
native_assert( $literal_text === Lunara_Journal_Fields::get( $ingested['post_id'], 'journal_deck' ), 'Dispatch ingest must preserve literal backslashes in field text.' );
native_assert( 'From the current key' === Lunara_Journal_Fields::get( $ingested['post_id'], 'journal_kicker' ), 'Ingest must read the field map under "fields", and "fields" wins over "acf".' );
native_assert( 'Only the older key carries this.' === Lunara_Journal_Fields::get( $ingested['post_id'], 'journal_editorial_angle' ), 'Ingest must still read the field map under "acf".' );
native_assert( is_array( get_post_meta( $ingested['post_id'], 'journal_source_items', true ) ) && 'https://example.com/source' === Lunara_Journal_Fields::get( $ingested['post_id'], 'journal_source_items' )[0]['source_url'], 'Ingest must store source items as one plain array.' );
native_assert( 'https://example.com/still.jpg' === get_post_meta( $ingested['post_id'], Lunara_Journal_Image_Sideload::TRIGGER_URL, true ), 'A source image URL in the field map must queue the guarded image attach.' );
native_assert( 'A still from the film' === get_post_meta( $ingested['post_id'], Lunara_Journal_Image_Sideload::TRIGGER_ALT, true ), 'The queued image attach must carry the supplied description.' );
native_assert( (int) term_exists( 'News', 'journal_section' ) === (int) Lunara_Journal_Fields::get( $ingested['post_id'], 'journal_primary_section' ), 'Ingest must store the primary section as post meta.' );

// A write of the primary section also sets the Journal Section term.
$section_post = journal_draft( 214, array( 'journal_primary_section' => '3', 'journal_kicker' => 'Stored Kicker', 'journal_source_items' => array( $variety ) ) );
wp_set_object_terms( $section_post, array( 3 ), 'journal_section' );
$updated = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $section_post, '_compact' => 1 ), array( 'fields' => array( 'journal_primary_section' => 5 ) ) ) );
native_assert( ! is_wp_error( $updated ) && 5 === (int) Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ), 'The bridge must be able to change the primary section.' );
native_assert( array( 5 ) === wp_get_object_terms( $section_post, 'journal_section' ), 'A bridge write of the primary section must move the Journal Section term with it.' );
$title_before = get_post( $section_post )->post_title;
$refused      = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $section_post, '_compact' => 1 ), array( 'title' => 'Must not be saved', 'fields' => array( 'journal_kicker' => 'Must not be saved', 'journal_primary_section' => 404 ) ) ) );
native_assert( is_wp_error( $refused ) && 'lunara_bridge_unknown_section' === $refused->get_error_code(), 'The bridge must refuse a primary section that is not a Journal Section.' );
native_assert( $title_before === get_post( $section_post )->post_title && 'Stored Kicker' === Lunara_Journal_Fields::get( $section_post, 'journal_kicker' ) && array( 5 ) === wp_get_object_terms( $section_post, 'journal_section' ), 'A refused bridge update must save nothing.' );
// One update that carries both maps is one write per field, and "fields" wins.
$GLOBALS['wp_meta_writes'] = array();
$updated = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $section_post, '_compact' => 1 ), array( 'acf' => array( 'journal_kicker' => 'From the older key', 'journal_primary_section' => 404 ), 'fields' => array( 'journal_kicker' => 'From the current key', 'journal_primary_section' => 5 ) ) ) );
native_assert( ! is_wp_error( $updated ) && 'From the current key' === Lunara_Journal_Fields::get( $section_post, 'journal_kicker' ) && 5 === (int) Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ), 'When both maps name a field, the bridge must store the value under "fields" and judge the section by it.' );
native_assert( 1 === count( array_keys( $GLOBALS['wp_meta_writes'], $section_post . ':journal_kicker', true ) ), 'A field named in both maps must be written once.' );
$refused = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $section_post, '_compact' => 1 ), array( 'acf' => array( 'journal_primary_section' => 3 ), 'fields' => array( 'journal_kicker' => 'Must not be saved', 'journal_primary_section' => array( 3 ) ) ) ) );
native_assert( is_wp_error( $refused ) && 'lunara_bridge_unknown_section' === $refused->get_error_code() && 'From the current key' === Lunara_Journal_Fields::get( $section_post, 'journal_kicker' ), 'A section under "fields" that is not a term ID must be refused, whatever the older map says.' );
$updated = Lunara_Journal_Foundation::rest_update_draft( new WP_REST_Request( array( 'id' => $section_post, '_compact' => 1 ), array( 'fields' => array( 'journal_kicker' => 'Stored Kicker', 'journal_primary_section' => ' ' ) ) ) );
native_assert( ! is_wp_error( $updated ) && '' === (string) Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ) && array( 5 ) === wp_get_object_terms( $section_post, 'journal_section' ), 'An empty section selection must clear the field and leave the term alone.' );
Lunara_Journal_Fields::set( $section_post, 'journal_primary_section', 5 );
native_assert( false === Lunara_Journal_Fields::set( $section_post, 'journal_primary_section', 404 ) && false === Lunara_Journal_Fields::set( $section_post, 'journal_primary_section', 'Awards Season' ) && 5 === (int) Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ), 'The field layer must refuse a primary section that is not a term ID of the taxonomy.' );
wp_set_object_terms( $section_post, array( 3, 5 ), 'journal_section' );
Lunara_Journal_Fields::set( $section_post, 'journal_primary_section', 3 );
native_assert( array( 3, 5 ) === wp_get_object_terms( $section_post, 'journal_section' ) && 3 === (int) Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ), 'An entry that already has the section must keep its other sections.' );
Lunara_Journal_Fields::set( $section_post, 'journal_primary_section', '' );
native_assert( '' === Lunara_Journal_Fields::get( $section_post, 'journal_primary_section' ) && array( 3, 5 ) === wp_get_object_terms( $section_post, 'journal_section' ), 'Clearing the primary section through the field layer must leave the terms alone.' );

// ---------------------------------------------------------------------------
// 7. The editor box saves only its own form.
// ---------------------------------------------------------------------------
native_assert( hook_has_callback( 'save_post_journal', array( 'Lunara_Journal_Meta_Box', 'save' ) ), 'The editor box must save on save_post_journal.' );
native_assert( hook_has_callback( 'add_meta_boxes_journal', array( 'Lunara_Journal_Meta_Box', 'register' ) ), 'The editor box must register on the Journal edit screen.' );

$box_post = journal_draft( 210, array_merge(
    row_shaped_sources( array( $variety ) ),
    array(
        'journal_kicker'              => 'Stored Kicker',
        'journal_status'              => 'needs_chatgpt_review',
        'journal_people'              => array( 'Greta Gerwig' ),
        'journal_validation_report'   => '{"valid":true}',
        'journal_validation_status'   => 'failed',
        'journal_bridge_update_count' => '4',
        'journal_primary_section'     => '3',
    )
) );
wp_set_object_terms( $box_post, array( 3 ), 'journal_section' );
$nonce_action = Lunara_Journal_Meta_Box::NONCE_ACTION . '_' . $box_post;

function box_form( array $fields ) {
    return wp_slash( array( Lunara_Journal_Meta_Box::FIELD_KEY => $fields ) );
}
function save_box( $post_id ) {
    $GLOBALS['wp_meta_writes'] = array();
    return fire_hook( 'save_post_journal', $post_id, get_post( $post_id ), true );
}

// 7a. A programmatic update carries no form. Nothing may change.
$before = $GLOBALS['wp_meta'][ $box_post ];
$_POST  = array();
$GLOBALS['wp_meta_writes'] = array();
wp_update_post( array( 'ID' => $box_post, 'post_title' => 'Retitled by the delivery worker' ) );
native_assert( 'Retitled by the delivery worker' === get_post( $box_post )->post_title, 'Fixture: the programmatic update ran and fired the save hook.' );
native_assert( $before === $GLOBALS['wp_meta'][ $box_post ] && array() === $GLOBALS['wp_meta_writes'], 'A save with no form must leave every stored value intact.' );

// 7b. Field data with no nonce, a wrong nonce, no capability, or an autosave.
$hostile = array( 'journal_kicker' => 'Overwritten', 'journal_status' => 'published', Lunara_Journal_Meta_Box::SOURCES_MARKER => '1', 'journal_primary_section' => '5' );
$_POST   = box_form( $hostile );
native_assert( save_box( $box_post ) >= 1 && $before === $GLOBALS['wp_meta'][ $box_post ] && array() === $GLOBALS['wp_meta_writes'], 'Posted fields with no nonce must be ignored and stored values left intact.' );
$_POST = array_merge( box_form( $hostile ), array( Lunara_Journal_Meta_Box::NONCE_NAME => 'nonce-for-another-action' ) );
save_box( $box_post );
native_assert( $before === $GLOBALS['wp_meta'][ $box_post ] && array() === $GLOBALS['wp_meta_writes'], 'Posted fields with a wrong nonce must be ignored.' );
$_POST = array_merge( box_form( $hostile ), array( Lunara_Journal_Meta_Box::NONCE_NAME => 'nonce-for-' . Lunara_Journal_Meta_Box::NONCE_ACTION . '_' . $untouched ) );
save_box( $box_post );
native_assert( $before === $GLOBALS['wp_meta'][ $box_post ], 'A nonce issued for another entry must be ignored.' );
$valid_nonce = array( Lunara_Journal_Meta_Box::NONCE_NAME => 'nonce-for-' . $nonce_action );
$_POST = array_merge( box_form( $hostile ), $valid_nonce );
$GLOBALS['wp_can'] = false;
save_box( $box_post );
$GLOBALS['wp_can'] = true;
native_assert( $before === $GLOBALS['wp_meta'][ $box_post ], 'A user who may not edit the entry must not save its fields.' );
$GLOBALS['wp_is_autosave'] = true;
save_box( $box_post );
$GLOBALS['wp_is_autosave'] = false;
native_assert( $before === $GLOBALS['wp_meta'][ $box_post ], 'An autosave must not save the fields.' );
native_assert( array( 3 ) === wp_get_object_terms( $box_post, 'journal_section' ), 'A refused save must not change the Journal Section either.' );

// 7c. A real save, as the browser posts it.
$form_sources = array();
for ( $i = 0; $i < 8; $i++ ) {
    $form_sources[ 'new' . $i ] = array( 'source_headline' => 'Headline <b>' . $i . '</b>', 'source_url' => 'https://example.com/source-' . $i, 'source_reliability' => 0 === $i ? 'primary' : 'not-a-choice' );
}
$form_sources['empty'] = array( 'source_headline' => '', 'source_url' => '', 'source_reliability' => 'unknown', 'source_excerpt' => '   ' );
$kicker_typed          = 'Dalton\'s "Signal" \\ note';
$form                  = array(
    'journal_kicker'                    => $kicker_typed,
    'journal_deck'                      => "Line one.\nLine <script>two</script>.",
    'journal_status'                    => 'editor_approved',
    'journal_priority'                  => 'not-a-priority',
    'journal_item_type'                 => '',
    'journal_primary_year'              => '2026',
    'journal_people'                    => "Greta Gerwig\nRodrigo Prieto\n",
    'journal_trailer_url'               => 'https://example.com/trailer',
    'journal_last_ai_reviewed_at'       => '2026-11-30 08:15',
    'journal_ready_for_review'          => '1',
    'journal_bridge_locked'             => '0',
    'journal_validation_report'         => 'forged report',
    'journal_validation_status'         => 'passed',
    'journal_bridge_update_count'       => '999',
    'journal_dispatch_actor'            => 'forged actor',
    'journal_primary_section'           => '3',
    Lunara_Journal_Meta_Box::SECTION_SHOWN  => '3',
    Lunara_Journal_Meta_Box::SOURCES_MARKER => '1',
    'journal_source_items'              => $form_sources,
);
$_POST = array_merge( box_form( $form ), $valid_nonce );
save_box( $box_post );
native_assert( $kicker_typed === get_post_meta( $box_post, 'journal_kicker', true ), 'A typed value must be stored exactly once unslashed, quotes and backslashes included.' );
native_assert( "Line one.\nLine two." === get_post_meta( $box_post, 'journal_deck', true ), 'A textarea must be sanitized and keep its line breaks.' );
native_assert( 'editor_approved' === get_post_meta( $box_post, 'journal_status', true ), 'A select must store a listed choice.' );
native_assert( '' === get_post_meta( $box_post, 'journal_priority', true ), 'A select must ignore a value that is not a listed choice.' );
native_assert( '2026' === get_post_meta( $box_post, 'journal_primary_year', true ), 'A number in range must be stored.' );
native_assert( array( 'Greta Gerwig', 'Rodrigo Prieto' ) === get_post_meta( $box_post, 'journal_people', true ), 'A field that held a list must stay a list after an edit.' );
native_assert( '2026-11-30 08:15:00' === get_post_meta( $box_post, 'journal_last_ai_reviewed_at', true ), 'A date and time must be stored in the database format.' );
native_assert( '1' === (string) get_post_meta( $box_post, 'journal_ready_for_review', true ), 'A ticked box must be stored as yes.' );
native_assert( '{"valid":true}' === get_post_meta( $box_post, 'journal_validation_report', true ) && 'failed' === get_post_meta( $box_post, 'journal_validation_status', true ) && '4' === get_post_meta( $box_post, 'journal_bridge_update_count', true ) && '' === get_post_meta( $box_post, 'journal_dispatch_actor', true ), 'Server-owned fields must never be written from the form.' );
$saved_sources = get_post_meta( $box_post, 'journal_source_items', true );
native_assert( is_array( $saved_sources ) && Lunara_Journal_Fields::MAX_SOURCE_ROWS === count( $saved_sources ), 'The form must store at most six source rows and drop empty ones.' );
native_assert( 'Headline 0' === $saved_sources[0]['source_headline'] && 'primary' === $saved_sources[0]['source_reliability'] && 'unknown' === $saved_sources[1]['source_reliability'], 'Source rows must be sanitized, and an unknown reliability falls back to Unknown.' );
foreach ( meta_keys( $box_post ) as $key ) {
    native_assert( 1 !== preg_match( '/^_?journal_source_items_\d+_/', $key ), 'Saving sources from the form must remove the stale row: ' . $key );
}

// 7d. Out-of-range and malformed values leave the stored value alone.
$_POST = array_merge( box_form( array( 'journal_primary_year' => '1700', 'journal_last_ai_reviewed_at' => 'yesterday', 'journal_status' => '' ) ), $valid_nonce );
save_box( $box_post );
native_assert( '2026' === get_post_meta( $box_post, 'journal_primary_year', true ) && '2026-11-30 08:15:00' === get_post_meta( $box_post, 'journal_last_ai_reviewed_at', true ) && 'editor_approved' === get_post_meta( $box_post, 'journal_status', true ), 'A value the field cannot hold must leave the stored value alone.' );
native_assert( 6 === count( get_post_meta( $box_post, 'journal_source_items', true ) ), 'A form without the Sources tab must not clear the stored sources.' );

// 7e. Saving the same form again writes nothing.
$unchanged                         = $form;
$unchanged['journal_source_items'] = get_post_meta( $box_post, 'journal_source_items', true );
$unchanged['journal_priority']     = '';
$_POST = array_merge( box_form( $unchanged ), $valid_nonce );
save_box( $box_post );
native_assert( array() === $GLOBALS['wp_meta_writes'], 'Saving an unchanged form must write no meta: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );

// 7f. A stored list stays a list when the editor clears nothing and changes nothing.
$list_post = journal_draft( 211, array( 'journal_people' => array(), 'journal_studios_platforms' => array( 'A24', 'Neon' ) ) );
$_POST     = array_merge( box_form( array( 'journal_people' => '', 'journal_studios_platforms' => "A24\r\nNeon" ) ), array( Lunara_Journal_Meta_Box::NONCE_NAME => 'nonce-for-' . Lunara_Journal_Meta_Box::NONCE_ACTION . '_' . $list_post ) );
save_box( $list_post );
native_assert( array() === get_post_meta( $list_post, 'journal_people', true ) && array( 'A24', 'Neon' ) === get_post_meta( $list_post, 'journal_studios_platforms', true ) && array() === $GLOBALS['wp_meta_writes'], 'Fields stored as lists must keep their shape through an unchanged save.' );

// 7g. The section term and the primary section meta stay equal.
$_POST = array_merge( box_form( array( 'journal_primary_section' => '5', Lunara_Journal_Meta_Box::SECTION_SHOWN => '3' ) ), $valid_nonce );
save_box( $box_post );
native_assert( array( 5 ) === wp_get_object_terms( $box_post, 'journal_section' ) && '5' === get_post_meta( $box_post, 'journal_primary_section', true ), 'Choosing a new primary section must set the section term and the meta to it.' );
wp_set_object_terms( $box_post, array( 3 ), 'journal_section' ); // The editor ticked another section in the Journal Sections box.
$_POST = array_merge( box_form( array( 'journal_primary_section' => '5', Lunara_Journal_Meta_Box::SECTION_SHOWN => '5' ) ), $valid_nonce );
save_box( $box_post );
native_assert( array( 3 ) === wp_get_object_terms( $box_post, 'journal_section' ) && '3' === get_post_meta( $box_post, 'journal_primary_section', true ), 'When the select was left alone, the meta must follow the section the editor ticked.' );
$_POST = array_merge( box_form( array( 'journal_primary_section' => '404', Lunara_Journal_Meta_Box::SECTION_SHOWN => '3' ) ), $valid_nonce );
save_box( $box_post );
native_assert( array( 3 ) === wp_get_object_terms( $box_post, 'journal_section' ) && '3' === get_post_meta( $box_post, 'journal_primary_section', true ), 'A section that does not exist must change nothing.' );
$_POST = array_merge( box_form( array( 'journal_primary_section' => '', Lunara_Journal_Meta_Box::SECTION_SHOWN => '3' ) ), $valid_nonce );
save_box( $box_post );
native_assert( array() === wp_get_object_terms( $box_post, 'journal_section' ) && '' === get_post_meta( $box_post, 'journal_primary_section', true ), 'Clearing the primary section must clear the term and the meta together.' );
$_POST = array();

// 7h. What the box draws.
// The HTML parser drops one line break right after a textarea start tag.
// DOMDocument keeps it, so the harness drops it, as a browser does.
function textarea_value( $control ) {
    $text = str_replace( array( "\r\n", "\r" ), "\n", $control->textContent );
    return 0 === strpos( $text, "\n" ) ? substr( $text, 1 ) : $text;
}
$render_post = journal_draft( 212, array_merge(
    row_shaped_sources( array( $variety ) ),
    array(
        'journal_kicker'            => 'A "quoted" <kicker>',
        'journal_people'            => array( 'Greta Gerwig', 'Rodrigo Prieto' ),
        'journal_validation_report' => '{"valid":false,"errors":["<b>x</b>"]}',
        'journal_validation_status' => 'failed',
        'journal_status'            => 'held',
        'journal_bridge_locked'     => '1',
    )
) );
wp_set_object_terms( $render_post, array( 5 ), 'journal_section' );
ob_start();
Lunara_Journal_Meta_Box::render( get_post( $render_post ) );
$html = ob_get_clean();
$document = new DOMDocument();
libxml_use_internal_errors( true );
$document->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
libxml_clear_errors();
$xpath = new DOMXPath( $document );
$named = function ( $name ) use ( $xpath ) { return $xpath->query( '//*[@name="lunara_journal_fields[' . $name . ']"]' ); };

native_assert( 1 === $xpath->query( '//input[@type="hidden"][@name="' . Lunara_Journal_Meta_Box::NONCE_NAME . '"]' )->length, 'The box must carry its own nonce field.' );
$tab_labels = array();
foreach ( $xpath->query( '//button[@role="tab"]' ) as $tab ) { $tab_labels[] = trim( $tab->textContent ); }
native_assert( array_values( Lunara_Journal_Fields::tabs() ) === $tab_labels && 7 === $xpath->query( '//section[@role="tabpanel"]' )->length, 'The box must draw the seven tabs and one panel for each.' );
native_assert( 1 === $named( 'journal_kicker' )->length && 'A "quoted" <kicker>' === $named( 'journal_kicker' )->item( 0 )->getAttribute( 'value' ), 'A text field must be drawn with its stored value, escaped.' );
native_assert( "Greta Gerwig\nRodrigo Prieto" === textarea_value( $named( 'journal_people' )->item( 0 ) ), 'A field stored as a list must be drawn joined, never as "Array".' );
native_assert( 'held' === $xpath->query( '//select[@name="lunara_journal_fields[journal_status]"]/option[@selected]' )->item( 0 )->getAttribute( 'value' ), 'A select must show the stored choice.' );
native_assert( '5' === $xpath->query( '//select[@name="lunara_journal_fields[journal_primary_section]"]/option[@selected]' )->item( 0 )->getAttribute( 'value' ), 'The primary section select must show the assigned section.' );
native_assert( 1 === $xpath->query( '//input[@type="checkbox"][@name="lunara_journal_fields[journal_bridge_locked]"][@checked]' )->length, 'A stored yes must draw a ticked box.' );
foreach ( $schema as $field_name => $field ) {
    if ( 'sources' === $field['type'] ) { continue; }
    native_assert( ( $field['readonly'] ? 0 : 1 ) <= $named( $field_name )->length && ( $field['readonly'] ? 0 === $named( $field_name )->length : true ), ( $field['readonly'] ? 'A server-owned field must be drawn as text, with no input: ' : 'An editable field must have an input: ' ) . $field_name );
}
native_assert( false !== strpos( $document->textContent, '{"valid":false,"errors":["<b>x</b>"]}' ) && 0 === $xpath->query( '//pre//b' )->length, 'A server-owned report must be shown as escaped text.' );
native_assert( 1 === $xpath->query( '//div[@data-lunara-jmb-source-rows]/fieldset' )->length && 'https://variety.com/story' === $named( 'journal_source_items][0][source_url' )->item( 0 )->getAttribute( 'value' ), 'Row-shaped sources must be drawn as editable rows.' );
// A stored value that a url, number, required or length-limited control rejects
// would make the browser refuse the whole post form, silently when the field
// sits in a hidden tab. Text that Dispatch or the bridge stored can be longer
// than the recommended length.
native_assert( 0 === $xpath->query( '//input[@type="url" or @type="number" or @type="email" or @required or @pattern or @min or @max]' )->length && 0 === $xpath->query( '//*[self::select or self::textarea][@required]' )->length, 'No control in the box may let the browser block the post form.' );
native_assert( 0 === $xpath->query( '//*[self::input or self::textarea][@maxlength or @minlength]' )->length, 'No control in the box may carry a length the browser enforces.' );
$length_hints = array();
foreach ( $xpath->query( '//*[@data-lunara-jmb-length]' ) as $hint ) {
    $for = $xpath->query( '//*[@id="' . $hint->getAttribute( 'data-lunara-jmb-length-for' ) . '"]' );
    native_assert( 1 === $for->length && in_array( strtolower( $for->item( 0 )->nodeName ), array( 'input', 'textarea' ), true ), 'A length hint must point at its control.' );
    $length_hints[ preg_replace( '/^lunara_journal_fields\[(.+)\]$/', '$1', $for->item( 0 )->getAttribute( 'name' ) ) ] = (int) $hint->getAttribute( 'data-lunara-jmb-length' );
}
$length_fields = array();
foreach ( $schema as $field_name => $field ) {
    if ( isset( $field['maxlength'] ) ) { $length_fields[ $field_name ] = (int) $field['maxlength']; }
}
native_assert( $length_fields && $length_fields === $length_hints, 'Every field with a recommended length must say so next to its control, as advice.' );
native_assert( 1 === $xpath->query( '//template[@data-lunara-jmb-source-template]' )->length && 1 === $xpath->query( '//button[@data-lunara-jmb-add-source]' )->length, 'The Sources tab must offer a row template and an add button.' );

// 7i. Registration and assets.
Lunara_Journal_Meta_Box::register();
native_assert( isset( $GLOBALS['wp_meta_boxes_added'][ Lunara_Journal_Meta_Box::BOX_ID ] ) && 'journal' === $GLOBALS['wp_meta_boxes_added'][ Lunara_Journal_Meta_Box::BOX_ID ]['screen'] && 'normal' === $GLOBALS['wp_meta_boxes_added'][ Lunara_Journal_Meta_Box::BOX_ID ]['context'], 'The editorial box must be added to the Journal edit screen.' );
native_assert( in_array( 'postcustom|journal|normal', $GLOBALS['wp_meta_boxes_removed'], true ), 'The raw custom fields box must be hidden for Journal entries.' );
Lunara_Journal_Meta_Box::enqueue_assets( 'edit.php' );
$GLOBALS['wp_screen_post_type'] = 'post';
Lunara_Journal_Meta_Box::enqueue_assets( 'post.php' );
native_assert( array() === $GLOBALS['wp_enqueued'], 'The box assets must not load on the list screen or on another post type.' );
$GLOBALS['wp_screen_post_type'] = 'journal';
Lunara_Journal_Meta_Box::enqueue_assets( 'post.php' );
native_assert( 2 === count( $GLOBALS['wp_enqueued'] ), 'The box stylesheet and script must load on the Journal edit screen.' );
foreach ( $GLOBALS['wp_enqueued'] as $asset_url ) {
    native_assert( is_file( dirname( __DIR__ ) . '/assets/admin/' . basename( $asset_url ) ), 'An enqueued box asset must exist in the plugin: ' . $asset_url );
}

// 7j. The edit screen, end to end: the form as a browser posts it, saved in
// the order WordPress uses. The status change fires first, then the save hooks.
function rendered_box_form( $post_id ) {
    ob_start();
    Lunara_Journal_Meta_Box::render( get_post( $post_id ) );
    $html     = ob_get_clean();
    $document = new DOMDocument();
    libxml_use_internal_errors( true );
    $document->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
    libxml_clear_errors();
    $xpath = new DOMXPath( $document );
    $pairs = array();
    // A browser does not submit the content of a template.
    foreach ( $xpath->query( '//*[@name][not(ancestor::template)]' ) as $control ) {
        $tag = strtolower( $control->nodeName );
        if ( 'select' === $tag ) {
            $selected = $xpath->query( './option[@selected]', $control );
            $option   = $selected->length ? $selected->item( 0 ) : $xpath->query( './option', $control )->item( 0 );
            $value    = $option ? $option->getAttribute( 'value' ) : '';
        } elseif ( 'textarea' === $tag ) {
            // A browser posts every line break of a textarea as CR LF.
            $value = str_replace( "\n", "\r\n", textarea_value( $control ) );
        } elseif ( 'checkbox' === $control->getAttribute( 'type' ) ) {
            if ( ! $control->hasAttribute( 'checked' ) ) { continue; }
            $value = $control->getAttribute( 'value' );
        } else {
            $value = $control->getAttribute( 'value' );
        }
        $pairs[] = rawurlencode( $control->getAttribute( 'name' ) ) . '=' . rawurlencode( $value );
    }
    parse_str( implode( '&', $pairs ), $form );
    return $form;
}
function editor_save( $post_id, array $form, $new_status = null ) {
    $_POST = wp_slash( $form );
    $GLOBALS['wp_meta_writes'] = array();
    $post = get_post( $post_id );
    $old  = $post->post_status;
    if ( null !== $new_status ) { $post->post_status = $new_status; }
    fire_hook( 'transition_post_status', $post->post_status, $old, $post );
    fire_hook( 'save_post_journal', $post_id, $post, true );
    $_POST = array();
}
$fields_key = Lunara_Journal_Meta_Box::FIELD_KEY;
$live_meta  = array(
    'journal_status'           => 'needs_chatgpt_review',
    'journal_ready_for_review' => 1,
    'journal_priority'         => 'normal',
    'journal_writer_source'    => 'dispatch',
    'journal_primary_section'  => '3',
);

// An Update with no edit writes nothing at all.
$noop_post = journal_draft( 220, array_merge(
    row_shaped_sources( array( array_merge( $variety, array( 'source_excerpt' => "First line.\nSecond line." ) ), $deadline ) ),
    $live_meta,
    array(
        'journal_kicker'                 => 'Tom &amp; Jerry &#8217;26',
        'journal_deck'                   => "Line one.\nLine two.",
        'journal_original_dispatch_copy' => "Paragraph one.\n\nParagraph two.",
        'journal_studios_platforms'      => array( 'Warner Bros., Discovery', 'A24' ),
        'journal_people'                 => array( 'Greta Gerwig', 'Rodrigo Prieto' ),
        'journal_primary_year'           => '2026',
        'journal_trailer_url'            => 'https://example.com/trailer?a=1&b=2',
    )
) );
wp_set_object_terms( $noop_post, array( 3 ), 'journal_section' );
$noop_before = $GLOBALS['wp_meta'][ $noop_post ];
$noop_form   = rendered_box_form( $noop_post );
native_assert( isset( $noop_form[ Lunara_Journal_Meta_Box::NONCE_NAME ] ) && "Line one.\r\nLine two." === $noop_form[ $fields_key ]['journal_deck'], 'Fixture: the form carries the nonce, and its line breaks arrive as CR LF.' );
native_assert( 'Tom &amp; Jerry &#8217;26' === $noop_form[ $fields_key ]['journal_kicker'], 'A text input must hand back the stored text exactly, entities included.' );
native_assert( "Warner Bros., Discovery\r\nA24" === $noop_form[ $fields_key ]['journal_studios_platforms'], 'A stored list must be drawn one entry per line.' );
editor_save( $noop_post, $noop_form );
native_assert( array() === $GLOBALS['wp_meta_writes'], 'An Update with no edit must write no meta. Wrote: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );
native_assert( $noop_before === $GLOBALS['wp_meta'][ $noop_post ], 'An Update with no edit must leave multi-line text, entities, lists and row-shaped sources as stored.' );

// A real edit still saves, with one kind of line break, and a comma stays inside its entry.
$edited_form = $noop_form;
$edited_form[ $fields_key ]['journal_deck']              = "Line one.\r\nLine three.";
$edited_form[ $fields_key ]['journal_studios_platforms'] = "Warner Bros., Discovery\r\nA24\r\nNeon";
$edited_form[ $fields_key ]['journal_source_items'][1]['source_author'] = 'B. Reporter';
editor_save( $noop_post, $edited_form );
native_assert( "Line one.\nLine three." === get_post_meta( $noop_post, 'journal_deck', true ), 'An edited textarea must be stored with plain line breaks.' );
native_assert( array( 'Warner Bros., Discovery', 'A24', 'Neon' ) === get_post_meta( $noop_post, 'journal_studios_platforms', true ), 'A list entry that holds a comma must stay one entry.' );
$edited_sources = get_post_meta( $noop_post, 'journal_source_items', true );
native_assert( is_array( $edited_sources ) && 'B. Reporter' === $edited_sources[1]['source_author'] && "First line.\nSecond line." === $edited_sources[0]['source_excerpt'], 'An edited source list must be stored as one array, with plain line breaks.' );
native_assert( 'Tom &amp; Jerry &#8217;26' === get_post_meta( $noop_post, 'journal_kicker', true ) && "Paragraph one.\n\nParagraph two." === get_post_meta( $noop_post, 'journal_original_dispatch_copy', true ), 'Fields the editor did not touch must stay as stored when another field is edited.' );

// Publish from the edit screen. The form still shows the status of the draft.
$click_post = journal_draft( 221, array_merge( $live_meta, array( 'journal_source_items' => array( $variety ) ) ) );
wp_set_object_terms( $click_post, array( 3 ), 'journal_section' );
$click_form = rendered_box_form( $click_post );
native_assert( 'needs_chatgpt_review' === $click_form[ $fields_key ]['journal_status'] && '1' === $click_form[ $fields_key ]['journal_ready_for_review'], 'Fixture: the posted form carries the review status and the ready flag.' );
editor_save( $click_post, $click_form, 'publish' );
native_assert( 'published' === Lunara_Journal_Fields::get( $click_post, 'journal_status' ), 'An entry published from the edit screen must read published. The posted form must not put the review status back.' );
native_assert( ! in_array( Lunara_Journal_Fields::get( $click_post, 'journal_ready_for_review' ), array( 1, '1', true ), true ), 'An entry published from the edit screen must have the ready-for-review flag cleared.' );

// The editor changed the status select and clicked Publish in one go. The publish wins.
$both_post = journal_draft( 222, array_merge( $live_meta, array( 'journal_source_items' => array( $variety ) ) ) );
$both_form = rendered_box_form( $both_post );
$both_form[ $fields_key ]['journal_status'] = 'editor_approved';
editor_save( $both_post, $both_form, 'publish' );
native_assert( 'published' === Lunara_Journal_Fields::get( $both_post, 'journal_status' ), 'A publish must set the status after the box has saved the form.' );

// The block editor publishes first and posts the box in a later request.
$late_post = journal_draft( 223, array_merge( $live_meta, array( 'journal_source_items' => array( $variety ) ) ) );
$late_form = rendered_box_form( $late_post );
editor_save( $late_post, array(), 'publish' );
editor_save( $late_post, $late_form );
native_assert( 'published' === Lunara_Journal_Fields::get( $late_post, 'journal_status' ) && ! in_array( Lunara_Journal_Fields::get( $late_post, 'journal_ready_for_review' ), array( 1, '1', true ), true ), 'A form drawn before the publish and posted after it must not undo the published state.' );
// A person may still set a status on purpose.
$held_form = rendered_box_form( $late_post );
native_assert( 'published' === $held_form[ $fields_key ]['journal_status'], 'Fixture: the form of the live entry shows Published.' );
$held_form[ $fields_key ]['journal_status'] = 'held';
editor_save( $late_post, $held_form );
native_assert( 'held' === Lunara_Journal_Fields::get( $late_post, 'journal_status' ), 'A status the editor chose on purpose must be saved.' );

// An older live entry with no stored status. An Update must not stamp it as waiting for review.
$old_post = journal_draft( 224, array( 'journal_source_items' => array( $variety ) ) );
get_post( $old_post )->post_status = 'publish';
$old_form = rendered_box_form( $old_post );
native_assert( 'published' === $old_form[ $fields_key ]['journal_status'], 'A live entry with no stored status must show Published.' );
$old_before = $GLOBALS['wp_meta'][ $old_post ];
editor_save( $old_post, $old_form );
native_assert( 'needs_chatgpt_review' !== Lunara_Journal_Fields::get( $old_post, 'journal_status' ) && 'publish' === get_post_status( $old_post ), 'An Update of a live entry with no stored status must not mark it as needing review.' );
native_assert( $old_before === $GLOBALS['wp_meta'][ $old_post ] && array() === $GLOBALS['wp_meta_writes'], 'An Update with no edit must not write the defaults that the selects only showed.' );

// 7k. One page saves more than once: Preview in the Classic Editor stores the
// form and leaves the page open, and the block editor posts the box on every
// save and never draws it again. The script marks each control the editor
// changed, so a value that is back to what the page first showed is saved.
function touch_controls( array $form, array $names ) {
    foreach ( $names as $name ) {
        $form[ Lunara_Journal_Meta_Box::FIELD_KEY ][ Lunara_Journal_Meta_Box::TOUCHED_KEY ][ $name ] = '1';
    }
    return $form;
}
$twice_post = journal_draft( 230, array_merge( $live_meta, array(
    'journal_kicker'        => 'Trailer Watch',
    'journal_priority'      => 'normal',
    'journal_bridge_locked' => 0,
    'journal_source_items'  => array( $variety ),
) ) );
wp_set_object_terms( $twice_post, array( 3 ), 'journal_section' );
$page_form    = rendered_box_form( $twice_post );
$twice_before = $GLOBALS['wp_meta'][ $twice_post ];
$twice_names  = array( 'journal_kicker', 'journal_priority', 'journal_bridge_locked', 'journal_source_items', 'journal_primary_section' );
native_assert( 'Trailer Watch' === $page_form[ $fields_key ]['journal_kicker'] && '0' === $page_form[ $fields_key ]['journal_bridge_locked'] && 1 === count( $page_form[ $fields_key ]['journal_source_items'] ) && '3' === $page_form[ $fields_key ]['journal_primary_section'], 'Fixture: the page shows the stored kicker, an unticked lock, one source and the section.' );
$preview_form = touch_controls( $page_form, $twice_names );
$preview_form[ $fields_key ]['journal_kicker']          = 'Box Office';
$preview_form[ $fields_key ]['journal_priority']        = 'high';
$preview_form[ $fields_key ]['journal_bridge_locked']   = '1';
$preview_form[ $fields_key ]['journal_primary_section'] = '5';
$preview_form[ $fields_key ]['journal_source_items']['new1'] = array_merge( $page_form[ $fields_key ]['journal_source_items'][0], array( 'source_url' => 'https://deadline.com/added', 'source_headline' => 'Added for the preview' ) );
editor_save( $twice_post, $preview_form );
native_assert( 'Box Office' === get_post_meta( $twice_post, 'journal_kicker', true ) && 'high' === get_post_meta( $twice_post, 'journal_priority', true ) && '1' === (string) get_post_meta( $twice_post, 'journal_bridge_locked', true ) && 2 === count( get_post_meta( $twice_post, 'journal_source_items', true ) ) && array( 5 ) === wp_get_object_terms( $twice_post, 'journal_section' ), 'Fixture: the first save from the page stored what the editor previewed.' );
// The editor puts every control back and saves again from the same page.
editor_save( $twice_post, touch_controls( $page_form, $twice_names ) );
native_assert( 'Trailer Watch' === get_post_meta( $twice_post, 'journal_kicker', true ), 'A text control set back to its first value must be saved on the second save from one page.' );
native_assert( 'normal' === get_post_meta( $twice_post, 'journal_priority', true ), 'A select set back to its first value must be saved on the second save from one page.' );
native_assert( ! in_array( get_post_meta( $twice_post, 'journal_bridge_locked', true ), array( 1, '1', true ), true ), 'A box unticked again must be saved on the second save from one page.' );
native_assert( 1 === count( get_post_meta( $twice_post, 'journal_source_items', true ) ), 'A source row removed again must be gone after the second save from one page.' );
native_assert( array( 3 ) === wp_get_object_terms( $twice_post, 'journal_section' ) && '3' === (string) get_post_meta( $twice_post, 'journal_primary_section', true ), 'A section select set back to its first value must set the term and the meta back.' );
// A third save from the same page, with nothing to change, writes nothing.
editor_save( $twice_post, touch_controls( $page_form, $twice_names ) );
native_assert( array() === $GLOBALS['wp_meta_writes'], 'A touched control that already matches the stored value must write nothing. Wrote: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );
// A touched select that is back on a section the entry has keeps the entry's other sections.
wp_set_object_terms( $twice_post, array( 3, 5 ), 'journal_section' );
editor_save( $twice_post, touch_controls( $page_form, array( 'journal_primary_section' ) ) );
native_assert( array( 3, 5 ) === wp_get_object_terms( $twice_post, 'journal_section' ) && '3' === (string) get_post_meta( $twice_post, 'journal_primary_section', true ), 'A select back on a section the entry already has must not remove its other sections.' );
// A control nobody touched still yields to a value the server changed after the page loaded.
update_post_meta( $twice_post, 'journal_kicker', 'Set by the bridge' );
editor_save( $twice_post, $page_form );
native_assert( 'Set by the bridge' === get_post_meta( $twice_post, 'journal_kicker', true ), 'An untouched control must not undo a value the server changed after the page loaded.' );

// 7l. A stored value longer than the recommended length can be edited and saved.
$long_post = journal_draft( 231, array( 'journal_seo_description' => str_repeat( 'x', 200 ) ) );
$long_form = touch_controls( rendered_box_form( $long_post ), array( 'journal_seo_description' ) );
native_assert( str_repeat( 'x', 200 ) === $long_form[ $fields_key ]['journal_seo_description'], 'Fixture: the control shows all 200 stored characters.' );
$long_form[ $fields_key ]['journal_seo_description'] = str_repeat( 'x', 199 );
editor_save( $long_post, $long_form );
native_assert( str_repeat( 'x', 199 ) === get_post_meta( $long_post, 'journal_seo_description', true ), 'An edit that leaves the text longer than the recommended length must still be saved.' );

// 7m. Text that starts with a line break, and a select value that holds an
// entity, come back from the browser as stored. An Update with no edit must
// not rewrite them, and must not convert the row-shaped sources.
$break_post = journal_draft( 232, array_merge(
    row_shaped_sources( array( array_merge( $variety, array( 'source_excerpt' => "\nFirst <i>line</i>.\nSecond line.", 'source_reliability' => 'R&amp;D' ) ) ) ),
    array( 'journal_deck' => "\nA <em>Dune</em> deck: up 40%, R&D.", 'journal_editorial_angle' => "\n\nTwo breaks first." )
) );
$break_before = $GLOBALS['wp_meta'][ $break_post ];
$break_form   = rendered_box_form( $break_post );
native_assert( "\r\nA <em>Dune</em> deck: up 40%, R&D." === $break_form[ $fields_key ]['journal_deck'] && "\r\nFirst <i>line</i>.\r\nSecond line." === $break_form[ $fields_key ]['journal_source_items'][0]['source_excerpt'], 'A textarea must hand back a stored leading line break.' );
native_assert( 'R&amp;D' === $break_form[ $fields_key ]['journal_source_items'][0]['source_reliability'], 'A select must hand back a stored value exactly, entities included.' );
editor_save( $break_post, $break_form );
native_assert( array() === $GLOBALS['wp_meta_writes'] && $break_before === $GLOBALS['wp_meta'][ $break_post ], 'An Update with no edit must not rewrite text that starts with a line break, or the sources next to it. Wrote: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );

// 7n. The block editor publishes in one request and posts the box in the next.
// The editor changed the status select and ticked the ready flag before Publish.
$stale_post = journal_draft( 233, array_merge( $live_meta, array( 'journal_ready_for_review' => 0, 'journal_kicker' => 'Before', 'journal_source_items' => array( $variety ) ) ) );
$stale_form = touch_controls( rendered_box_form( $stale_post ), array( 'journal_status', 'journal_ready_for_review', 'journal_kicker' ) );
$stale_form[ $fields_key ]['journal_status']           = 'editor_approved';
$stale_form[ $fields_key ]['journal_ready_for_review'] = '1';
$stale_form[ $fields_key ]['journal_kicker']           = 'After';
editor_save( $stale_post, array(), 'publish' );
editor_save( $stale_post, $stale_form );
native_assert( 'published' === Lunara_Journal_Fields::get( $stale_post, 'journal_status' ) && ! in_array( Lunara_Journal_Fields::get( $stale_post, 'journal_ready_for_review' ), array( 1, '1', true ), true ), 'A box form drawn before the publish must not put a review status or the ready flag on the live entry, also when the editor changed both controls.' );
native_assert( 'After' === get_post_meta( $stale_post, 'journal_kicker', true ), 'The other controls of that form must still be saved.' );
// Every later save from that page still shows the draft status.
editor_save( $stale_post, $stale_form );
native_assert( 'published' === Lunara_Journal_Fields::get( $stale_post, 'journal_status' ), 'A later save from the page that saw the publish must not undo the published state either.' );
// The entry goes back to draft. The same form may set the status again.
get_post( $stale_post )->post_status = 'draft';
editor_save( $stale_post, $stale_form );
native_assert( 'editor_approved' === Lunara_Journal_Fields::get( $stale_post, 'journal_status' ), 'Once the entry is a draft again, the status control must be saved as before.' );

// 7o. An older entry has the section meta and no Journal Section term. An
// Update with no edit must not erase the meta.
$orphan_post = journal_draft( 234, array( 'journal_primary_section' => '76612390', 'journal_source_items' => array( $variety ) ) );
$orphan_form = rendered_box_form( $orphan_post );
native_assert( '' === $orphan_form[ $fields_key ]['journal_primary_section'] && array() === wp_get_object_terms( $orphan_post, 'journal_section' ), 'Fixture: the entry has no section term, so the select shows None.' );
editor_save( $orphan_post, $orphan_form );
native_assert( '76612390' === (string) get_post_meta( $orphan_post, 'journal_primary_section', true ) && array() === $GLOBALS['wp_meta_writes'], 'An Update with no edit must keep a section meta that has no term. Wrote: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );
// When the editor removes the only section in the Journal Sections box, the meta still follows.
$emptied_post = journal_draft( 235, array( 'journal_primary_section' => '3', 'journal_source_items' => array( $variety ) ) );
wp_set_object_terms( $emptied_post, array( 3 ), 'journal_section' );
$emptied_form = rendered_box_form( $emptied_post );
wp_set_object_terms( $emptied_post, array(), 'journal_section' );
editor_save( $emptied_post, $emptied_form );
native_assert( '' === (string) get_post_meta( $emptied_post, 'journal_primary_section', true ), 'When the editor removes the last section in the Journal Sections box, the meta must follow.' );

// 7p. The edit screen stays open overnight, or the editor signs in again. The
// post form still saves, because WordPress renews its own nonce over the
// heartbeat. The box nonce must be renewed the same way.
function box_notice( $post_id ) {
    $_GET['post'] = (string) $post_id;
    ob_start();
    // Only the notices of the editor box. Other classes print theirs on other screens.
    foreach ( isset( $GLOBALS['wp_filters']['admin_notices'] ) ? $GLOBALS['wp_filters']['admin_notices'] : array() as $callbacks ) {
        foreach ( $callbacks as $entry ) {
            if ( is_array( $entry[0] ) && 'Lunara_Journal_Meta_Box' === $entry[0][0] ) { call_user_func( $entry[0] ); }
        }
    }
    unset( $_GET['post'] );
    return trim( html_entity_decode( strip_tags( (string) ob_get_clean() ), ENT_QUOTES, 'UTF-8' ) );
}
function heartbeat_nonces( $post_id, $core_allows = true ) {
    $response = array( 'wp-refresh-post-nonces' => $core_allows ? array( 'replace' => array( '_wpnonce' => wp_create_nonce( 'update-post_' . $post_id ) ) ) : array( 'check' => 1 ) );
    $response = apply_filters( 'wp_refresh_nonces', $response, array( 'wp-refresh-post-nonces' => array( 'post_id' => (string) $post_id ) ), 'journal' );
    return isset( $response['wp-refresh-post-nonces']['replace'] ) ? $response['wp-refresh-post-nonces']['replace'] : array();
}
$GLOBALS['wp_screen_post_type'] = 'journal';
$open_post = journal_draft( 236, array_merge( $live_meta, array( 'journal_kicker' => 'Trailer Watch', 'journal_deck' => 'Original deck.', 'journal_bridge_locked' => 0, 'journal_source_items' => array( $variety ) ) ) );
ob_start();
Lunara_Journal_Meta_Box::render( get_post( $open_post ) );
$open_html = ob_get_clean();
$open_form = touch_controls( rendered_box_form( $open_post ), array( 'journal_kicker', 'journal_bridge_locked' ) );
$open_form[ $fields_key ]['journal_kicker']        = 'Edited after a long open';
$open_form[ $fields_key ]['journal_bridge_locked'] = '1';
native_assert( '' === box_notice( $open_post ), 'Fixture: the screen shows no box message before any save.' );
// A day passes. Every nonce of the page is too old now.
$GLOBALS['wp_nonce_period'] = 'next-day-';
$renewed = heartbeat_nonces( $open_post );
native_assert( isset( $renewed[ Lunara_Journal_Meta_Box::NONCE_NAME ] ) && 1 === wp_verify_nonce( $renewed[ Lunara_Journal_Meta_Box::NONCE_NAME ], Lunara_Journal_Meta_Box::NONCE_ACTION . '_' . $open_post ), 'When WordPress renews the nonces of the edit screen, the box nonce must be renewed with them.' );
native_assert( 1 === preg_match( '/<input[^>]*\sid="' . preg_quote( Lunara_Journal_Meta_Box::NONCE_NAME, '/' ) . '"[^>]*\sname="' . preg_quote( Lunara_Journal_Meta_Box::NONCE_NAME, '/' ) . '"/', $open_html ), 'The renewed nonce is written into the field with that id, so the box must draw its nonce field under it.' );
$GLOBALS['wp_posts'][237] = new WP_Post( array( 'ID' => 237, 'post_type' => 'post', 'post_status' => 'draft' ) );
native_assert( ! isset( heartbeat_nonces( 237 )[ Lunara_Journal_Meta_Box::NONCE_NAME ] ), 'A post of another type gets no box nonce.' );
native_assert( ! isset( heartbeat_nonces( $open_post, false )[ Lunara_Journal_Meta_Box::NONCE_NAME ] ), 'When WordPress renews nothing for this user and post, the box nonce is not handed out either.' );
$GLOBALS['wp_can'] = false;
native_assert( ! isset( heartbeat_nonces( $open_post )[ Lunara_Journal_Meta_Box::NONCE_NAME ] ), 'A user who may not edit the entry gets no box nonce.' );
$GLOBALS['wp_can'] = true;

// The heartbeat did not get through. The stale nonce saves nothing, as before, and the editor is told.
editor_save( $open_post, $open_form );
native_assert( 'Trailer Watch' === get_post_meta( $open_post, 'journal_kicker', true ) && array() === $GLOBALS['wp_meta_writes'], 'Fixture: a form with an expired box nonce saves no field.' );
$expired_notice = box_notice( $open_post );
native_assert( false !== strpos( $expired_notice, $schema['journal_kicker']['label'] ) && false !== strpos( $expired_notice, $schema['journal_bridge_locked']['label'] ) && false === strpos( $expired_notice, $schema['journal_deck']['label'] ), 'After a save that dropped the box, the screen must name the fields whose changes were lost, and only those. Got: ' . $expired_notice );
native_assert( '' === box_notice( $open_post ), 'The message is shown once.' );
// With the renewed nonce in the field, the same edits are saved and nothing is reported.
$open_form[ Lunara_Journal_Meta_Box::NONCE_NAME ] = $renewed[ Lunara_Journal_Meta_Box::NONCE_NAME ];
editor_save( $open_post, $open_form );
native_assert( 'Edited after a long open' === get_post_meta( $open_post, 'journal_kicker', true ) && '1' === (string) get_post_meta( $open_post, 'journal_bridge_locked', true ) && '' === box_notice( $open_post ), 'With the renewed nonce the edits made on a long-open page must be saved, with no message.' );

// 7q. A value the box cannot store is left out, and the editor is told which.
// A mistyped address must not blank the stored one.
$refuse_post = journal_draft( 238, array_merge( $live_meta, array( 'journal_primary_year' => '2026', 'journal_last_ai_reviewed_at' => '2026-11-30 10:00:00', 'journal_trailer_url' => 'https://www.youtube.com/watch?v=abc', 'journal_kicker' => 'Kept' ) ) );
$refuse_form = touch_controls( rendered_box_form( $refuse_post ), array( 'journal_primary_year', 'journal_last_ai_reviewed_at', 'journal_trailer_url', 'journal_kicker' ) );
$refuse_form[ $fields_key ]['journal_primary_year']        = '20224';
$refuse_form[ $fields_key ]['journal_last_ai_reviewed_at'] = '12/02/2026 10:00';
$refuse_form[ $fields_key ]['journal_trailer_url']         = 'htps://www.youtube.com/watch?v=xyz';
$refuse_form[ $fields_key ]['journal_kicker']              = 'Changed';
editor_save( $refuse_post, $refuse_form );
native_assert( '2026' === get_post_meta( $refuse_post, 'journal_primary_year', true ) && '2026-11-30 10:00:00' === get_post_meta( $refuse_post, 'journal_last_ai_reviewed_at', true ), 'Fixture: a year out of range and a date in another format leave the stored values alone.' );
native_assert( 'https://www.youtube.com/watch?v=abc' === get_post_meta( $refuse_post, 'journal_trailer_url', true ), 'An address with a mistyped scheme must not blank the stored address. Got: ' . get_post_meta( $refuse_post, 'journal_trailer_url', true ) );
native_assert( 'Changed' === get_post_meta( $refuse_post, 'journal_kicker', true ), 'The valid controls of the same form are still saved.' );
$refused_notice = box_notice( $refuse_post );
foreach ( array( 'journal_primary_year', 'journal_last_ai_reviewed_at', 'journal_trailer_url' ) as $refused_name ) {
    native_assert( false !== strpos( $refused_notice, $schema[ $refused_name ]['label'] ), 'The screen must name the field whose value was refused: ' . $schema[ $refused_name ]['label'] . '. Got: ' . $refused_notice );
}
native_assert( false === strpos( $refused_notice, $schema['journal_kicker']['label'] ), 'A field that was saved must not be named as refused.' );
// Preview saves the form and leaves the page open. The editor corrects the year on that page and saves again.
$refuse_form[ $fields_key ]['journal_trailer_url']         = 'https://www.youtube.com/watch?v=xyz';
$refuse_form[ $fields_key ]['journal_last_ai_reviewed_at'] = '2026-12-02 10:00';
editor_save( $refuse_post, $refuse_form );
$refuse_form[ $fields_key ]['journal_primary_year'] = '2027';
editor_save( $refuse_post, $refuse_form );
native_assert( '2027' === get_post_meta( $refuse_post, 'journal_primary_year', true ) && '' === box_notice( $refuse_post ), 'A value the editor corrected before the page was drawn again must not be reported as refused. Got: ' . box_notice( $refuse_post ) );
// An emptied address is a real edit, and a form with no edit reports nothing.
$clear_form = touch_controls( rendered_box_form( $refuse_post ), array( 'journal_trailer_url' ) );
$clear_form[ $fields_key ]['journal_trailer_url'] = '';
editor_save( $refuse_post, $clear_form );
native_assert( '' === get_post_meta( $refuse_post, 'journal_trailer_url', true ) && '' === box_notice( $refuse_post ), 'An address the editor emptied must be cleared, with no message.' );

// 7r. One edited source cell must not rewrite the rows next to it. Older rows
// hold values the form would not write today: an unlisted reliability, markup, a trailing space.
$legacy_rows = array(
    array_merge( $variety, array( 'source_author' => 'First Author' ) ),
    array_merge( $deadline, array( 'source_headline' => 'Studio says <em>Dune</em> is "done"  & dusted', 'source_reliability' => 'official' ) ),
    array( 'source_headline' => 'Third', 'source_publication' => 'Trade', 'source_author' => 'Jane Doe ', 'source_url' => 'https://example.com/third', 'source_published_at' => '2026-07-01', 'source_reliability' => 'trade', 'source_excerpt' => "Budget talk.\r\nSecond <b>line</b>. " ),
);
$rows_post   = journal_draft( 239, row_shaped_sources( $legacy_rows ) );
$rows_stored = Lunara_Journal_Fields::get( $rows_post, 'journal_source_items' );
$rows_form   = touch_controls( rendered_box_form( $rows_post ), array( 'journal_source_items' ) );
// Add Source and then Remove: the list is marked and comes back as it was drawn.
editor_save( $rows_post, $rows_form );
native_assert( $rows_stored === Lunara_Journal_Fields::get( $rows_post, 'journal_source_items' ) && array() === $GLOBALS['wp_meta_writes'], 'A source list that comes back as it was drawn must not be rewritten, also when the editor added a row and removed it. Wrote: ' . implode( ', ', $GLOBALS['wp_meta_writes'] ) );
// The editor corrects the author of the first row only.
$rows_form[ $fields_key ]['journal_source_items'][0]['source_author'] = 'Corrected Author';
editor_save( $rows_post, $rows_form );
$rows_after = Lunara_Journal_Fields::get( $rows_post, 'journal_source_items' );
native_assert( 'Corrected Author' === $rows_after[0]['source_author'], 'Fixture: the edited cell was saved.' );
native_assert( $rows_stored[1] === $rows_after[1] && $rows_stored[2] === $rows_after[2], 'The rows the editor did not change must keep every stored cell. Got: ' . wp_json_encode( array_slice( $rows_after, 1 ) ) );
// The editor edits the second row and leaves its reliability select alone. The stored value stays.
$rows_form = touch_controls( rendered_box_form( $rows_post ), array( 'journal_source_items' ) );
$rows_form[ $fields_key ]['journal_source_items'][1]['source_publication'] = 'Deadline Hollywood';
$rows_form[ $fields_key ]['journal_source_items']['new1']                   = array( 'source_headline' => 'Added', 'source_url' => 'https://example.com/added', 'source_reliability' => 'made-up' );
editor_save( $rows_post, $rows_form );
$rows_after = Lunara_Journal_Fields::get( $rows_post, 'journal_source_items' );
native_assert( 'Deadline Hollywood' === $rows_after[1]['source_publication'] && 'official' === $rows_after[1]['source_reliability'], 'An edited row must keep a stored reliability the list does not name, while its select still posts it.' );
native_assert( $rows_stored[2] === $rows_after[2] && 'unknown' === $rows_after[3]['source_reliability'], 'A reliability that is neither listed nor stored falls back to Unknown, and the untouched row is still as stored.' );
// The editor removes the first row. The others move up and keep their cells.
$rows_form = touch_controls( rendered_box_form( $rows_post ), array( 'journal_source_items' ) );
unset( $rows_form[ $fields_key ]['journal_source_items'][0] );
editor_save( $rows_post, $rows_form );
$rows_after = Lunara_Journal_Fields::get( $rows_post, 'journal_source_items' );
native_assert( 3 === count( $rows_after ) && $rows_stored[2] === $rows_after[1], 'After a row is removed, the rows below it must keep every stored cell.' );

// ---------------------------------------------------------------------------
// 8. Content model, post meta registration, health and deactivation.
// ---------------------------------------------------------------------------
Lunara_Journal_Foundation::register_content_model();
$journal_type = $GLOBALS['wp_registered']['post_types']['journal'];
native_assert( in_array( 'post_tag', $journal_type['taxonomies'], true ) && in_array( 'journal_section', $journal_type['taxonomies'], true ) && in_array( 'journal_topic', $journal_type['taxonomies'], true ) && in_array( 'journal_type', $journal_type['taxonomies'], true ), 'Journal must keep tags and gain sections and topics.' );
native_assert( true === $journal_type['rewrite']['feeds'] && 'journal' === $journal_type['rewrite']['slug'] && 'journal' === $journal_type['has_archive'], 'The Journal archive and /journal/feed/ must keep routing.' );
// The theme's own registration, which served the site while the plugin was off.
$theme_supports = array( 'title', 'editor', 'thumbnail', 'excerpt', 'author', 'comments', 'revisions' );
$plugin_supports = $journal_type['supports'];
sort( $theme_supports );
sort( $plugin_supports );
native_assert( $theme_supports === $plugin_supports, 'Journal must support exactly what the theme registration supports.' );
$registered_meta = $GLOBALS['wp_registered']['meta']['journal'];
native_assert( array_keys( $schema ) === array_keys( $registered_meta ), 'Every schema field must be registered as Journal post meta.' );
foreach ( $registered_meta as $meta_key => $meta_args ) {
    native_assert( false === $meta_args['show_in_rest'] && true === $meta_args['single'], 'Journal fields must not be added to the core REST meta object: ' . $meta_key );
}
$auth = $registered_meta['journal_kicker']['auth_callback'];
native_assert( true === call_user_func( $auth, false, 'journal_kicker', $box_post, 1 ), 'A user who may edit the entry may edit its fields.' );
$GLOBALS['wp_can'] = false;
native_assert( false === call_user_func( $auth, true, 'journal_kicker', $box_post, 1 ), 'A user who may not edit the entry may not edit its fields.' );
$GLOBALS['wp_can'] = true;

$health = Lunara_Journal_Foundation::rest_health( new WP_REST_Request() );
native_assert( true === $health['fields_native'], 'Health must report native fields.' );
native_assert( function_exists( 'get_field' ) === $health['acf_available'], 'Health must report truthfully whether get_field() exists.' );

Lunara_Journal_Foundation::deactivate();
foreach ( array( 'lunara_journal_dispatch_scan', 'lunara_journal_cadence_tick', 'lunara_journal_delivery_tick', 'lunara_journal_delivery_due', 'lunara_journal_notion_sync', 'lunara_journal_automation_send_event' ) as $cron_hook ) {
    native_assert( in_array( $cron_hook, $GLOBALS['wp_unscheduled'], true ), 'Deactivation must clear the cron hook ' . $cron_hook . '.' );
}

// ---------------------------------------------------------------------------
// 9. A second copy of the plugin does not load.
// ---------------------------------------------------------------------------
$copy_root = sys_get_temp_dir() . '/lunara-jf-duplicate-' . getmypid();
$copy_dir  = $copy_root . '/lunara-plugin-journal-foundation-main';
if ( ! is_dir( $copy_dir ) ) { mkdir( $copy_dir, 0777, true ); }
$copy_file = $copy_dir . '/lunara-journal-foundation.php';
copy( $plugin_file, $copy_file );
// Remove the copy when the run ends, also when a check above or below fails.
register_shutdown_function( function () use ( $copy_root ) {
    if ( ! is_dir( $copy_root ) ) { return; }
    $entries = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $copy_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
    foreach ( $entries as $entry ) {
        $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() );
    }
    rmdir( $copy_root );
} );

$running_file    = LUNARA_JOURNAL_FOUNDATION_FILE;
$init_callbacks  = count( $GLOBALS['wp_filters']['init'], COUNT_RECURSIVE );
$notices_before  = isset( $GLOBALS['wp_filters']['admin_notices'][10] ) ? count( $GLOBALS['wp_filters']['admin_notices'][10] ) : 0;
$returned        = include $copy_file; // A redeclared class or constant would stop the run here.
native_assert( $running_file === LUNARA_JOURNAL_FOUNDATION_FILE && $init_callbacks === count( $GLOBALS['wp_filters']['init'], COUNT_RECURSIVE ), 'A second copy must not redefine anything or hook the plugin twice.' );
native_assert( $notices_before + 1 === count( $GLOBALS['wp_filters']['admin_notices'][10] ), 'A second copy must register one admin notice.' );
$notice_callback = end( $GLOBALS['wp_filters']['admin_notices'][10] )[0];
ob_start();
call_user_func( $notice_callback );
$notice = ob_get_clean();
native_assert( false !== strpos( $notice, basename( dirname( $plugin_file ) ) ) && false !== strpos( $notice, 'lunara-plugin-journal-foundation-main' ), 'The duplicate notice must name both plugin folders.' );
$GLOBALS['wp_can'] = false;
ob_start();
call_user_func( $notice_callback );
native_assert( '' === ob_get_clean(), 'The duplicate notice is for users who manage plugins only.' );
$GLOBALS['wp_can'] = true;

// WordPress loads plugin folders in sorted order, so an old copy can be the
// one that runs. The notice must say which copy is older, and offer to
// switch the old running copy off. The copy below reads as a newer release.
$newer_dir = $copy_root . '/lunara-plugin-journal-foundation-newer';
mkdir( $newer_dir, 0777, true );
$newer_file    = $newer_dir . '/lunara-journal-foundation.php';
$newer_version = ( (int) LUNARA_JOURNAL_FOUNDATION_VERSION + 1 ) . '.0.0';
file_put_contents( $newer_file, preg_replace( '/^( \* Version:\s*).+$/m', '${1}' . $newer_version, file_get_contents( $plugin_file ), 1 ) );
include $newer_file;
$newer_callback = end( $GLOBALS['wp_filters']['admin_notices'][10] )[0];
ob_start();
call_user_func( $newer_callback );
$older_runs = ob_get_clean();
native_assert( false !== strpos( $older_runs, LUNARA_JOURNAL_FOUNDATION_VERSION ) && false !== strpos( $older_runs, $newer_version ), 'The duplicate notice must give the version of each copy. Got: ' . strip_tags( $older_runs ) );
$deactivate = 'action=deactivate&plugin=' . rawurlencode( plugin_basename( $plugin_file ) );
native_assert( false !== strpos( html_entity_decode( $older_runs ), $deactivate ), 'When the running copy is the older one, the notice must offer to deactivate that copy. Got: ' . $older_runs );
native_assert( false === strpos( html_entity_decode( $notice ), 'action=deactivate' ) && strip_tags( $notice ) !== strip_tags( $older_runs ), 'When both copies have one version, no copy is called the older one.' );

// OPcache declares a plain top-level class when it loads a cached file, before
// any line of the file runs. So the guard must also hold for a copy that
// OPcache compiled on its own earlier. Cache the copy alone, then load both.
$opcache_note = 'OPcache is not available here, so the cached-copy check did not run.';
if ( extension_loaded( 'Zend OPcache' ) && function_exists( 'exec' ) ) {
    $cache_dir = $copy_root . '/opcache';
    mkdir( $cache_dir, 0777, true );
    $probe = $copy_root . '/probe.php';
    file_put_contents( $probe, '<?php
define( "ABSPATH", __DIR__ . "/" );
function add_action() {} function add_filter() {} function do_action() {} function apply_filters( $tag, $value ) { return $value; }
function register_activation_hook() {} function register_deactivation_hook() {}
function plugin_dir_path( $file ) { return dirname( $file ) . DIRECTORY_SEPARATOR; }
for ( $i = 1; $i < count( $argv ); $i++ ) { include_once $argv[ $i ]; }
echo "included-" . ( count( $argv ) - 1 );
' );
    $php = escapeshellarg( PHP_BINARY ) . ' -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.file_cache_only=1 -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 -d opcache.file_cache=' . escapeshellarg( $cache_dir ) . ' ' . escapeshellarg( $probe );

    // The copy has no includes folder, so this run stops early. It still
    // leaves the copy's main file in the cache, compiled on its own.
    $ignored = array();
    exec( $php . ' ' . escapeshellarg( $copy_file ) . ' 2>&1', $ignored );
    $cached_copy = false;
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $cache_dir, FilesystemIterator::SKIP_DOTS ) ) as $cached ) {
        if ( 'lunara-journal-foundation.php.bin' === $cached->getFilename() && false !== strpos( $cached->getPathname(), 'lunara-plugin-journal-foundation-main' ) ) {
            $cached_copy = true;
        }
    }
    if ( $cached_copy ) {
        $both = array();
        exec( $php . ' ' . escapeshellarg( $plugin_file ) . ' ' . escapeshellarg( $copy_file ) . ' 2>&1', $both );
        native_assert( 'included-2' === trim( implode( "\n", $both ) ), 'A second copy that OPcache cached on its own must not stop the site: ' . implode( ' ', $both ) );
        $opcache_note = 'The cached-copy check ran under OPcache.';
    } else {
        $opcache_note = 'OPcache did not keep a file cache here, so the cached-copy check did not run.';
    }
}

// ---------------------------------------------------------------------------
// 10. No field-plugin function was reached at any point.
// ---------------------------------------------------------------------------
native_assert( array() === $GLOBALS['field_plugin_calls'], 'A field-plugin function was called: ' . implode( ', ', $GLOBALS['field_plugin_calls'] ) );

echo 'Native Journal fields runtime passed: ' . $GLOBALS['native_checks'] . ' checks. ' . $opcache_note . "\n";
