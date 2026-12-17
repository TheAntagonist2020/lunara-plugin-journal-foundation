<?php
/** An explicitly approved reserve and timed delivery for the private Journal Desk. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Lunara_Journal_Publishing {
    const META = '_lunara_journal_delivery';
    const HOOK = 'lunara_journal_delivery_tick';
    const DUE_HOOK = 'lunara_journal_delivery_due';
    const DAILY_TARGET = 3;
    const RESERVE_TARGET = 9;
    const DELIVERY_SLOTS = array(
        array( 8, 30 ),
        array( 13, 0 ),
        array( 18, 0 ),
    );

    public static function bootstrap() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
        add_action( self::HOOK, array( __CLASS__, 'tick' ) );
        add_action( self::DUE_HOOK, array( __CLASS__, 'tick' ) );
    }

    public static function register_routes() {
        register_rest_route( 'lunara/v1', '/journal/app/publishing', array(
            'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_status' ),
            'permission_callback' => array( 'Lunara_Journal_Desk_API', 'settings_permissions_check' ),
        ) );
        register_rest_route( 'lunara/v1', '/journal/app/cadence-hold', array(
            'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_cadence_hold' ),
            'permission_callback' => array( 'Lunara_Journal_Desk_API', 'settings_permissions_check' ),
        ) );
        foreach ( array( 'reserve', 'schedule' ) as $action ) {
            register_rest_route( 'lunara/v1', '/journal/app/drafts/(?P<id>\d+)/' . $action, array(
                'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_' . $action ),
                'permission_callback' => array( 'Lunara_Journal_Desk_API', 'publish_permissions_check' ),
                'args' => array( 'id' => array( 'sanitize_callback' => 'absint', 'validate_callback' => array( 'Lunara_Journal_Foundation', 'rest_validate_positive_id' ) ) ),
            ) );
        }
    }

    /** Install a worker only after an administrator has approved delivery content. */
    public static function ensure_schedule() {
        if ( get_option( 'lunara_journal_delivery_active', false ) && ! wp_next_scheduled( self::HOOK ) ) {
            return wp_schedule_event( time() + 60, 'hourly', self::HOOK );
        }
        return true;
    }

    public static function rest_status( WP_REST_Request $request ) {
        $allowed = Lunara_Journal_Desk_API::settings_permissions_check( $request );
        return is_wp_error( $allowed ) ? $allowed : self::response( self::status() );
    }

    public static function rest_cadence_hold( WP_REST_Request $request ) {
        $allowed = Lunara_Journal_Desk_API::settings_permissions_check( $request );
        if ( is_wp_error( $allowed ) ) { return $allowed; }
        $body = $request->get_json_params();
        if ( ! is_array( $body ) || ! array_key_exists( 'hold', $body ) || ! is_bool( $body['hold'] ) || array_diff( array_keys( $body ), array( 'hold' ) ) ) {
            return self::error( 'lunara_cadence_hold_body', 'Choose whether the cadence hold is on or off.', 400 );
        }
        $option = class_exists( 'Lunara_Journal_Cadence' ) ? Lunara_Journal_Cadence::OPTION_HOLD : 'lunara_journal_cadence_hold';
        update_option( $option, $body['hold'] ? '1' : '0', false );
        return self::response( array( 'hold' => $body['hold'] ) );
    }

    /** Count how many of today's staggered delivery slots have opened. */
    public static function due_daily_slots( DateTimeImmutable $now ) {
        $due = 0;
        foreach ( self::DELIVERY_SLOTS as $slot ) {
            if ( $now >= $now->setTime( (int) $slot[0], (int) $slot[1], 0 ) ) {
                $due++;
            }
        }
        return min( self::DAILY_TARGET, $due );
    }

    public static function status() {
        $now = new DateTimeImmutable( 'now', wp_timezone() );
        $today = $now->format( 'Y-m-d' );
        $published = get_posts( array( 'post_type' => 'journal', 'post_status' => 'publish', 'posts_per_page' => 8, 'orderby' => 'date', 'order' => 'DESC' ) );
        $today_query = new WP_Query( array( 'post_type' => 'journal', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'date_query' => array( array( 'after' => $today . ' 00:00:00', 'before' => $today . ' 23:59:59', 'inclusive' => true ) ) ) );
        $scheduled = array(); $reserve = array(); $attention = array();
        foreach ( self::approved_posts() as $post ) {
            $approval = get_post_meta( $post->ID, self::META, true );
            $problem = self::approval_problem( $post, $approval );
            $media = self::post_media_summary( (int) $post->ID );
            $item = array(
                'id'             => $post->ID,
                'title'          => self::post_title( $post ),
                'status'         => $post->post_status,
                'url'            => function_exists( 'get_edit_post_link' ) ? get_edit_post_link( $post->ID, 'raw' ) : '',
                'revision'       => Lunara_Journal_Desk_API::revision_for_post( $post->ID ),
                'expires_at'     => gmdate( 'c', $approval['expires'] ?? time() ),
                'evergreen'      => ! empty( $approval['evergreen'] ),
                'featured_media' => $media['featured_media'],
                'image_url'      => $media['image_url'],
                'thumbnail'      => $media['thumbnail'],
                'image_width'    => $media['image_width'],
                'image_height'   => $media['image_height'],
                'framing'        => $media['framing'],
            );
            if ( $problem ) { $item['message'] = $problem; $attention[] = $item; continue; }
            if ( ! empty( $approval['publish_at'] ) ) { $item['publish_at'] = gmdate( 'c', $approval['publish_at'] ); $scheduled[] = $item; }
            else { $reserve[] = $item; }
        }
        usort( $scheduled, static function ( $a, $b ) { return strcmp( $a['publish_at'], $b['publish_at'] ); } );
        $last = ! empty( $published ) ? $published[0] : null;
        $last_payload = null;
        if ( is_object( $last ) && ! empty( $last->ID ) ) {
            $last_date    = self::iso_timestamp( $last, 'date' );
            $last_media   = self::post_media_summary( (int) $last->ID );
            $last_payload = array(
                'id'             => (int) $last->ID,
                'title'          => self::post_title( $last ),
                'date'           => $last_date,
                'published_at'   => $last_date,
                'url'            => function_exists( 'get_permalink' ) ? (string) get_permalink( $last ) : '',
                'featured_media' => $last_media['featured_media'],
                'image_url'      => $last_media['image_url'],
                'thumbnail'      => $last_media['thumbnail'],
                'image_width'    => $last_media['image_width'],
                'image_height'   => $last_media['image_height'],
                'image_alt'      => $last_media['image_alt'],
                'framing'        => $last_media['framing'],
                'crops'          => $last_media['crops'],
            );
        }
        $recent_published = array();
        foreach ( (array) $published as $live_post ) {
            if ( ! is_object( $live_post ) || empty( $live_post->ID ) ) { continue; }
            $pub_date = self::iso_timestamp( $live_post, 'date' );
            $mod_date = self::iso_timestamp( $live_post, 'modified' );
            $media    = self::post_media_summary( (int) $live_post->ID );
            $recent_published[] = array(
                'id'             => (int) $live_post->ID,
                'title'          => self::post_title( $live_post ),
                'date'           => $pub_date,
                'published_at'   => $pub_date,
                'modified'       => $mod_date,
                'url'            => function_exists( 'get_permalink' ) ? (string) get_permalink( $live_post ) : '',
                'edit_url'       => function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $live_post->ID, 'raw' ) : '',
                'featured_media' => $media['featured_media'],
                'image_url'      => $media['image_url'],
                'thumbnail'      => $media['thumbnail'],
                'image_width'    => $media['image_width'],
                'image_height'   => $media['image_height'],
                'image_alt'      => $media['image_alt'],
                'framing'        => $media['framing'],
                'crops'          => $media['crops'],
            );
        }
        $config = Lunara_Journal_Control_Plane::get_active_config();
        return array(
            'timezone' => wp_timezone()->getName(), 'today' => $today, 'published_today' => (int) $today_query->found_posts,
            'last_published' => $last_payload,
            'recent_published' => $recent_published,
            'delivery_slots' => array( '08:30', '13:00', '18:00' ),
            'scheduled' => $scheduled, 'reserve' => $reserve, 'attention' => $attention,
            'target_per_day' => self::DAILY_TARGET, 'reserve_target' => self::RESERVE_TARGET, 'ready_count' => count( $reserve ), 'coverage_days' => self::coverage_days( $now, (int) $today_query->found_posts, $reserve, $scheduled ),
            'cadence' => class_exists( 'Lunara_Journal_Cadence' ) ? array( 'daily_min' => Lunara_Journal_Cadence::DAILY_MIN, 'daily_max' => Lunara_Journal_Cadence::DAILY_MAX, 'hold' => Lunara_Journal_Cadence::hold_is_on(), 'release_note' => Lunara_Journal_Cadence::release_note() ) : array( 'daily_min' => self::DAILY_TARGET, 'daily_max' => self::DAILY_TARGET, 'hold' => true, 'release_note' => '' ),
            'cron' => array( 'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, 'next_event' => wp_next_scheduled( self::HOOK ), 'requires_server_trigger' => true ),
            'publication' => array( 'enabled' => ! empty( $config['chatgpt']['may_publish'] ), 'can_publish' => current_user_can( 'publish_posts' ) ),
            'last_delivery' => get_option( 'lunara_journal_delivery_result', null ),
        );
    }

    public static function rest_reserve( WP_REST_Request $request ) { return self::approve( $request, false ); }
    public static function rest_schedule( WP_REST_Request $request ) { return self::approve( $request, true ); }

    private static function approve( WP_REST_Request $request, $scheduled ) {
        $allowed = Lunara_Journal_Desk_API::publish_permissions_check( $request );
        if ( is_wp_error( $allowed ) ) { return $allowed; }
        $body = $request->get_json_params();
        $keys = $scheduled ? array( 'expected_revision', 'publish_at', 'evergreen' ) : array( 'expected_revision', 'approved', 'evergreen' );
        if ( ! is_array( $body ) || array_diff( array_keys( $body ), $keys ) || ( isset( $body['evergreen'] ) && ! is_bool( $body['evergreen'] ) ) ) {
            return self::error( 'lunara_delivery_body', 'Use the current draft revision and the delivery controls shown in Journal Desk.', 400 );
        }
        if ( ! $scheduled && ( ! isset( $body['approved'] ) || ! is_bool( $body['approved'] ) ) ) {
            return self::error( 'lunara_delivery_approval', 'Explicitly approve this exact article before adding it to the publication reserve.', 400 );
        }
        return Lunara_Journal_Desk_API::with_post_lock( absint( $request['id'] ), static function () use ( $request, $body, $scheduled ) {
            $post = Lunara_Journal_Desk_API::check_draft_revision( $request );
            if ( is_wp_error( $post ) ) { return $post; }
            if ( ! $scheduled && false === $body['approved'] ) {
                delete_post_meta( $post->ID, self::META );
                return self::response( array( 'id' => $post->ID, 'reserved' => false, 'revision' => Lunara_Journal_Desk_API::revision_for_post( $post->ID ) ) );
            }
            $config = Lunara_Journal_Control_Plane::get_active_config();
            if ( empty( $config['chatgpt']['may_publish'] ) ) { return self::error( 'lunara_publish_disabled', 'Enable publishing in the Journal Control Plane before approving automatic delivery.', 403 ); }
            $validation = Lunara_Journal_Validator::validate_post( $post->ID, $config );
            if ( empty( $validation['valid'] ) ) { return self::error( 'lunara_delivery_invalid', 'Resolve the article and image checks before approving delivery.', 409, array( 'validation' => $validation ) ); }
            $evergreen = ! empty( $body['evergreen'] );
            $expires = time() + ( $evergreen ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS );
            $publish_at = 0;
            if ( $scheduled ) {
                $publish_at = self::parse_publish_at( $body['publish_at'] ?? null );
                if ( is_wp_error( $publish_at ) ) { return $publish_at; }
                if ( $publish_at > $expires ) { return self::error( 'lunara_delivery_stale', 'Time-sensitive stories can be scheduled within 24 hours. Mark a reviewed evergreen article for a later date.', 400 ); }
            }
            $previous = get_post_meta( $post->ID, self::META, true );
            $revision = Lunara_Journal_Desk_API::revision_for_post( $post->ID );
            if ( $scheduled && is_array( $previous ) && ( $previous['revision'] ?? '' ) === $revision && (int) ( $previous['publish_at'] ?? 0 ) === $publish_at && (bool) ( $previous['evergreen'] ?? false ) === $evergreen && empty( self::approval_problem( $post, $previous ) ) ) {
                return self::response( array( 'id' => $post->ID, 'reserved' => false, 'scheduled' => true, 'publish_at' => gmdate( 'c', $publish_at ), 'expires_at' => gmdate( 'c', $previous['expires'] ), 'revision' => $revision ) );
            }
            $approval = array( 'revision' => $revision, 'approved_by' => get_current_user_id(), 'approved_at' => time(), 'expires' => $expires, 'publish_at' => $publish_at, 'evergreen' => $evergreen );
            update_post_meta( $post->ID, self::META, $approval );
            if ( get_post_meta( $post->ID, self::META, true ) !== $approval ) { return self::error( 'lunara_delivery_save', 'Delivery approval could not be confirmed. Reload the saved article before trying again.', 409 ); }
            update_option( 'lunara_journal_delivery_active', true, false );
            $worker = self::ensure_schedule();
            if ( is_wp_error( $worker ) || false === $worker ) {
                self::restore_approval( $post->ID, $previous );
                return self::error( 'lunara_delivery_worker_failed', 'WordPress could not start the delivery worker. The article remains an unpublished draft.', 503 );
            }
            if ( $scheduled ) {
                $queued = wp_schedule_single_event( $publish_at, self::DUE_HOOK, array( $post->ID ), true );
                if ( is_wp_error( $queued ) || false === $queued ) {
                    self::restore_approval( $post->ID, $previous );
                    return self::error( 'lunara_delivery_schedule_failed', 'WordPress could not queue the delivery. The article remains an unpublished draft.', 503 );
                }
            }
            Lunara_Journal_Foundation::record_bridge_log_entry( $post->ID, $scheduled ? 'schedule_approved' : 'reserve_approved', array( 'approved_by' => $approval['approved_by'], 'publish_at' => $publish_at, 'expires' => $expires ) );
            return self::response( array( 'id' => $post->ID, 'reserved' => ! $scheduled, 'scheduled' => $scheduled, 'publish_at' => $publish_at ? gmdate( 'c', $publish_at ) : null, 'expires_at' => gmdate( 'c', $expires ), 'revision' => $approval['revision'] ) );
        } );
    }

    public static function parse_publish_at( $value ) {
        if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/D', $value ) ) {
            return self::error( 'lunara_delivery_date', 'Choose a future date and time with its timezone.', 400 );
        }
        try { $parsed = new DateTimeImmutable( $value ); } catch ( Exception $error ) { return self::error( 'lunara_delivery_date', 'Choose a valid publication date.', 400 ); }
        $errors = DateTimeImmutable::getLastErrors();
        if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) { return self::error( 'lunara_delivery_date', 'Choose a valid publication date.', 400 ); }
        $timestamp = $parsed->getTimestamp();
        return $timestamp > time() + 60 && $timestamp <= time() + 30 * DAY_IN_SECONDS ? $timestamp : self::error( 'lunara_delivery_date', 'Schedule between one minute and 30 days from now.', 400 );
    }

    private static function restore_approval( $post_id, $previous ) {
        if ( is_array( $previous ) && $previous ) { update_post_meta( $post_id, self::META, $previous ); }
        else { delete_post_meta( $post_id, self::META ); }
    }

    /** Count consecutive covered calendar days at the daily target, respecting every approval's expiry. */
    public static function coverage_days( DateTimeImmutable $now, $published_today, array $reserve, array $scheduled, $target_per_day = self::DAILY_TARGET ) {
        $target = max( 1, (int) $target_per_day );
        $count = 0;
        for ( $offset = 0; $offset < 30; $offset++ ) {
            $day = $now->setTime( 18, 0 )->modify( '+' . $offset . ' days' );
            $day_key = $day->format( 'Y-m-d' );
            $have = ( 0 === $offset ) ? max( 0, (int) $published_today ) : 0;
            foreach ( $scheduled as $item ) {
                $due = ( new DateTimeImmutable( $item['publish_at'] ) )->setTimezone( $now->getTimezone() );
                if ( $due->format( 'Y-m-d' ) === $day_key ) { $have++; }
            }
            if ( $have < $target ) {
                $needed = $target - $have;
                foreach ( $reserve as $index => $item ) {
                    if ( $needed <= 0 ) { break; }
                    if ( strtotime( $item['expires_at'] ) >= max( $now->getTimestamp(), $day->getTimestamp() ) ) {
                        unset( $reserve[$index] );
                        $have++;
                        $needed--;
                    }
                }
            }
            if ( $have < $target ) { break; }
            $count++;
        }
        return $count;
    }

    /** Never select an unapproved draft. Approval expires and is invalidated by any article edit. */
    public static function approval_problem( $post, $approval ) {
        if ( ! is_array( $approval ) || empty( $approval['approved_by'] ) || empty( $approval['revision'] ) ) { return 'Review and approve this article for delivery.'; }
        if ( ! in_array( $post->post_status, array( 'draft', 'pending', 'private' ), true ) ) { return 'This article is no longer an unpublished draft.'; }
        if ( empty( $approval['expires'] ) || $approval['expires'] < time() ) { return 'Publication approval expired. Check the story and approve it again.'; }
        if ( ! hash_equals( $approval['revision'], Lunara_Journal_Desk_API::revision_for_post( $post->ID ) ) ) { return 'The article changed after approval. Review the saved version again.'; }
        if ( ! user_can( (int) $approval['approved_by'], 'publish_posts' ) || ! user_can( (int) $approval['approved_by'], 'edit_post', $post->ID ) ) { return 'The approving editor no longer has publication access.'; }
        if ( in_array( get_post_meta( $post->ID, 'journal_bridge_locked', true ), array( true, 1, '1', 'true', 'yes', 'on' ), true ) ) { return 'This article is locked against publication.'; }
        return '';
    }

    private static function approved_posts() {
        return get_posts( array( 'post_type' => 'journal', 'post_status' => array( 'draft', 'pending', 'private' ), 'posts_per_page' => 100, 'meta_key' => self::META, 'orderby' => 'modified', 'order' => 'ASC' ) );
    }

    public static function tick() {
        return Lunara_Journal_Desk_API::with_delivery_lock( static function () {
            $now = new DateTimeImmutable( 'now', wp_timezone() );
            if ( function_exists( 'apply_filters' ) ) {
                $filtered_now = apply_filters( 'lunara_journal_delivery_now', $now );
                if ( $filtered_now instanceof DateTimeImmutable ) {
                    $now = $filtered_now;
                }
            }
            $posts = self::approved_posts();
            usort( $posts, static function ( $a, $b ) {
                $left = get_post_meta( $a->ID, self::META, true ); $right = get_post_meta( $b->ID, self::META, true );
                return ( (int) ( $left['publish_at'] ?? PHP_INT_MAX ) ?: PHP_INT_MAX ) <=> ( (int) ( $right['publish_at'] ?? PHP_INT_MAX ) ?: PHP_INT_MAX );
            } );
            $due_slots = self::due_daily_slots( $now );
            foreach ( $posts as $post ) {
                $approval = get_post_meta( $post->ID, self::META, true );
                if ( self::approval_problem( $post, $approval ) ) { continue; }
                if ( class_exists( 'Lunara_Journal_Cadence' ) && Lunara_Journal_Cadence::blocks_delivery( $post->ID ) ) { continue; }
                if ( ! empty( $approval['publish_at'] ) ) {
                    if ( $approval['publish_at'] > time() ) { continue; }
                } elseif ( $due_slots <= 0 || self::published_today_count( $now ) >= $due_slots ) { continue; }
                $result = self::deliver( $post->ID );
                update_option( 'lunara_journal_delivery_result', array( 'at' => gmdate( 'c' ), 'id' => $post->ID, 'published' => ! is_wp_error( $result ), 'message' => is_wp_error( $result ) ? $result->get_error_message() : 'Publication confirmed by WordPress.' ), false );
                if ( empty( $approval['publish_at'] ) && ! is_wp_error( $result ) ) {
                    if ( self::published_today_count( $now ) < $due_slots ) { continue; }
                    break;
                }
            }
        } );
    }

    /** Published Journal entries for the local day, capped at the daily target. */
    private static function published_today_count( DateTimeImmutable $now ) {
        $posts = get_posts( array( 'post_type' => 'journal', 'post_status' => 'publish', 'posts_per_page' => self::DAILY_TARGET, 'fields' => 'ids', 'date_query' => array( array( 'after' => $now->format( 'Y-m-d' ) . ' 00:00:00', 'before' => $now->format( 'Y-m-d' ) . ' 23:59:59', 'inclusive' => true ) ) ) );
        return is_array( $posts ) ? count( $posts ) : 0;
    }

    private static function deliver( $post_id ) {
        return Lunara_Journal_Desk_API::with_post_lock( $post_id, static function () use ( $post_id ) {
            clean_post_cache( $post_id ); $post = get_post( $post_id );
            if ( ! $post || 'journal' !== $post->post_type ) { return self::error( 'lunara_delivery_missing', 'Journal draft could not be found.', 404 ); }
            $approval = get_post_meta( $post_id, self::META, true );
            $problem = self::approval_problem( $post, $approval );
            if ( $problem ) { return self::error( 'lunara_delivery_changed', $problem, 409 ); }
            $request = new WP_REST_Request( 'POST', '/lunara/v1/journal/desk/drafts/' . $post_id . '/publish' );
            $request->set_param( 'id', $post_id ); $request->set_header( 'Content-Type', 'application/json' );
            $request->set_body( wp_json_encode( array( 'confirm_publish_now' => true ) ) );
            $result = Lunara_Journal_Fast_Desk::rest_publish_draft( $request );
            if ( is_wp_error( $result ) ) { return $result; }
            $data = rest_ensure_response( $result )->get_data();
            if ( empty( $data['published'] ) || 'publish' !== get_post_status( $post_id ) ) { return self::error( 'lunara_delivery_unconfirmed', 'Publication could not be confirmed. Inspect the article before retrying.', 409 ); }
            delete_post_meta( $post_id, self::META );
            update_post_meta( $post_id, '_lunara_journal_delivery_approved_by', $approval['approved_by'] );
            return $result;
        } );
    }

    private static function post_title( $post ) {
        if ( function_exists( 'get_the_title' ) ) {
            return (string) get_the_title( $post );
        }
        return is_object( $post ) && isset( $post->post_title ) ? (string) $post->post_title : '';
    }

    private static function iso_timestamp( $post, $which = 'date' ) {
        if ( ! is_object( $post ) ) {
            return '';
        }
        $gmt_prop   = 'modified' === $which ? 'post_modified_gmt' : 'post_date_gmt';
        $local_prop = 'modified' === $which ? 'post_modified' : 'post_date';
        $raw_gmt    = isset( $post->$gmt_prop ) ? trim( (string) $post->$gmt_prop ) : '';
        if ( '' !== $raw_gmt && 0 !== strpos( $raw_gmt, '0000-00-00' ) ) {
            try {
                $dt = new DateTimeImmutable( $raw_gmt, new DateTimeZone( 'UTC' ) );
                return gmdate( 'c', $dt->getTimestamp() );
            } catch ( Exception $error ) {
                // Fall through to local/WP helpers.
            }
        }
        $raw_local = isset( $post->$local_prop ) ? trim( (string) $post->$local_prop ) : '';
        if ( '' !== $raw_local && 0 !== strpos( $raw_local, '0000-00-00' ) ) {
            try {
                $tz = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
                $dt = new DateTimeImmutable( $raw_local, $tz );
                return gmdate( 'c', $dt->getTimestamp() );
            } catch ( Exception $error ) {
                // Fall through to WP time functions.
            }
        }
        $wp_value = 'modified' === $which
            ? ( function_exists( 'get_post_modified_time' ) ? get_post_modified_time( 'c', true, $post ) : '' )
            : ( function_exists( 'get_post_time' ) ? get_post_time( 'c', true, $post ) : '' );
        if ( ! is_string( $wp_value ) || '' === trim( $wp_value ) || 0 === strpos( trim( $wp_value ), '0000-00-00' ) ) {
            return '';
        }
        $ts = strtotime( $wp_value );
        return false === $ts ? '' : gmdate( 'c', $ts );
    }

    private static function post_media_summary( $post_id ) {
        $post_id       = absint( $post_id );
        $attachment_id = ( $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) ? absint( get_post_thumbnail_id( $post_id ) ) : 0;
        $image_url     = '';
        $thumbnail     = '';
        $width         = 0;
        $height        = 0;
        $alt           = '';

        if ( $attachment_id > 0 ) {
            if ( function_exists( 'wp_get_attachment_image_src' ) ) {
                $full = wp_get_attachment_image_src( $attachment_id, 'full' );
                if ( is_array( $full ) && ! empty( $full[0] ) ) {
                    $image_url = (string) $full[0];
                    $width     = isset( $full[1] ) ? absint( $full[1] ) : 0;
                    $height    = isset( $full[2] ) ? absint( $full[2] ) : 0;
                }
                $med = wp_get_attachment_image_src( $attachment_id, 'medium_large' );
                if ( ! is_array( $med ) || empty( $med[0] ) ) {
                    $med = wp_get_attachment_image_src( $attachment_id, 'medium' );
                }
                if ( is_array( $med ) && ! empty( $med[0] ) ) {
                    $thumbnail = (string) $med[0];
                }
            }
            if ( '' === $image_url && function_exists( 'wp_get_attachment_url' ) ) {
                $raw_url = wp_get_attachment_url( $attachment_id );
                if ( is_string( $raw_url ) ) {
                    $image_url = $raw_url;
                }
            }
            if ( ( $width < 1 || $height < 1 ) && function_exists( 'wp_get_attachment_metadata' ) ) {
                $meta = wp_get_attachment_metadata( $attachment_id );
                if ( is_array( $meta ) ) {
                    $width  = isset( $meta['width'] ) ? absint( $meta['width'] ) : $width;
                    $height = isset( $meta['height'] ) ? absint( $meta['height'] ) : $height;
                }
            }
            if ( function_exists( 'get_post_meta' ) ) {
                $alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
            }
            if ( '' === $thumbnail ) {
                $thumbnail = $image_url;
            }
            if ( function_exists( 'esc_url_raw' ) ) {
                $image_url = '' !== $image_url ? (string) esc_url_raw( $image_url ) : '';
                $thumbnail = '' !== $thumbnail ? (string) esc_url_raw( $thumbnail ) : '';
            }
        }

        if ( class_exists( 'Lunara_Journal_Image_Framing' ) ) {
            $framing = Lunara_Journal_Image_Framing::get_framing( $post_id, 'card', $attachment_id );
            $crops   = $attachment_id > 0 ? Lunara_Journal_Image_Framing::get_attachment_crops( $attachment_id ) : array();
        } elseif ( class_exists( 'Lunara_Image_Framing' ) && method_exists( 'Lunara_Image_Framing', 'get_framing' ) ) {
            try {
                $ref     = new ReflectionMethod( 'Lunara_Image_Framing', 'get_framing' );
                $framing = $ref->getNumberOfParameters() >= 2
                    ? Lunara_Image_Framing::get_framing( $post_id, 'card', $attachment_id )
                    : Lunara_Image_Framing::get_framing( $post_id );
            } catch ( Throwable $error ) {
                $framing = null;
            }
            $crops = ( $attachment_id > 0 && function_exists( 'get_post_meta' ) ) ? get_post_meta( $attachment_id, '_lunara_image_crops', true ) : array();
            if ( ! is_array( $crops ) ) {
                $crops = array();
            }
        } else {
            $raw_x    = function_exists( 'get_post_meta' ) ? get_post_meta( $post_id, '_lunara_focal_x', true ) : '';
            $raw_y    = function_exists( 'get_post_meta' ) ? get_post_meta( $post_id, '_lunara_focal_y', true ) : '';
            $raw_zoom = function_exists( 'get_post_meta' ) ? get_post_meta( $post_id, '_lunara_image_zoom', true ) : '';
            $raw_fit  = function_exists( 'get_post_meta' ) ? strtolower( trim( (string) get_post_meta( $post_id, '_lunara_image_fit', true ) ) ) : '';
            $fx       = is_numeric( $raw_x ) ? max( 0, min( 100, (int) round( (float) $raw_x ) ) ) : 50;
            $fy       = is_numeric( $raw_y ) ? max( 0, min( 100, (int) round( (float) $raw_y ) ) ) : 30;
            $fz       = is_numeric( $raw_zoom ) ? max( 100, min( 160, (int) round( (float) $raw_zoom ) ) ) : 100;
            $ff       = in_array( $raw_fit, array( 'contain', 'full' ), true ) ? 'contain' : 'cover';
            $framing  = array(
                'focal_x'         => $fx,
                'focal_y'         => $fy,
                'zoom'            => $fz,
                'fit'             => $ff,
                'object_position' => $fx . '% ' . $fy . '%',
                'has_custom'      => '' !== $raw_x || '' !== $raw_y || '' !== $raw_zoom || '' !== $raw_fit,
            );
            $crops = ( $attachment_id > 0 && function_exists( 'get_post_meta' ) ) ? get_post_meta( $attachment_id, '_lunara_image_crops', true ) : array();
            if ( ! is_array( $crops ) ) {
                $crops = array();
            }
        }

        if ( ! is_array( $framing ) ) {
            $framing = array(
                'focal_x'         => 50,
                'focal_y'         => 30,
                'zoom'            => 100,
                'fit'             => 'cover',
                'object_position' => '50% 30%',
                'img_style'       => '--lunara-focal-x:50%;--lunara-focal-y:30%;--lunara-image-zoom:100;--lunara-image-fit:cover;object-position:50% 30%;object-fit:cover;',
                'has_custom'      => false,
            );
        } elseif ( ! isset( $framing['img_style'] ) ) {
            $fx = isset( $framing['focal_x'] ) ? (int) $framing['focal_x'] : 50;
            $fy = isset( $framing['focal_y'] ) ? (int) $framing['focal_y'] : 30;
            $fz = isset( $framing['zoom'] ) ? (int) $framing['zoom'] : 100;
            $ff = ( isset( $framing['fit'] ) && in_array( $framing['fit'], array( 'contain', 'full' ), true ) ) ? 'contain' : 'cover';
            $style = '--lunara-focal-x:' . $fx . '%;--lunara-focal-y:' . $fy . '%;--lunara-image-zoom:' . $fz . ';--lunara-image-fit:' . $ff . ';object-position:' . $fx . '% ' . $fy . '%;object-fit:' . $ff . ';';
            if ( 'cover' === $ff && $fz > 100 ) {
                $style .= 'transform-origin:' . $fx . '% ' . $fy . '%;transform:scale(' . number_format( $fz / 100, 2, '.', '' ) . ');';
            }
            $framing['img_style'] = $style;
        }

        return array(
            'featured_media' => $attachment_id,
            'image_url'      => $image_url,
            'thumbnail'      => $thumbnail,
            'image_width'    => $width,
            'image_height'   => $height,
            'image_alt'      => $alt,
            'framing'        => $framing,
            'crops'          => $crops,
        );
    }

    private static function response( array $data ) { $result = rest_ensure_response( $data ); $result->header( 'Cache-Control', 'private, no-store, max-age=0' ); return $result; }
    private static function error( $code, $message, $status, array $extra = array() ) { return new WP_Error( $code, $message, array_merge( array( 'status' => $status ), $extra ) ); }
}
