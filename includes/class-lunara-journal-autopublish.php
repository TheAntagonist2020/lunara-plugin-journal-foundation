<?php
/**
 * Automatic publication lane for Dispatch drafts.
 *
 * Dispatch files drafts and stores a publish-gate verdict on each. It never
 * publishes. This class decides. It runs at the start of the hourly delivery
 * tick, inside the delivery lock, and handles at most one entry per tick.
 *
 * The mode option has three values. "off" does nothing. "dry-run" is the
 * default: it decides and logs, and publishes nothing. "on" publishes.
 *
 * A draft at or below the floor ID is never eligible, so no draft that
 * existed before the lane was set up can go out. Every decision that changes
 * state is written to a bounded log.
 *
 * A person always comes first. The lane leaves a draft alone when a person
 * approved or scheduled it, when it was saved after Dispatch checked it, when
 * a person typed in it without saving, when it is open in the editor, when a
 * person opened it in the Journal Desk or through the bridge, and for good
 * once it has been public. An entry the lane put out still counts toward the
 * day after a person pulls it back.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-lunara-journal-fields.php';
require_once __DIR__ . '/class-lunara-journal-image-revalidate.php';

final class Lunara_Journal_Autopublish {
    const OPTION_MODE   = 'lunara_journal_autopublish_mode';
    const OPTION_FLOOR  = 'lunara_journal_autopublish_floor_id';
    const OPTION_AUTHOR = 'lunara_journal_autopublish_author';
    const OPTION_LOG    = 'lunara_journal_delivery_log';

    const MODE_OFF     = 'off';
    const MODE_DRY_RUN = 'dry-run';
    const MODE_ON      = 'on';

    const LOG_LIMIT       = 200;
    const LOG_SHOWN       = 25;
    const CANDIDATE_LIMIT = 40;
    const WINDOW_START    = 8;
    const WINDOW_END      = 22;
    const FRESHNESS_HOURS = 36;

    /**
     * Minutes a save may follow the gate check and still count as part of
     * the filing. Dispatch does not save a draft after it files it, so the
     * default is none. A filter can widen it.
     */
    const EDIT_GRACE_MINUTES = 0;

    /** An editor lock younger than this means a person has the draft open. */
    const EDIT_LOCK_SECONDS = 900;

    /** The gate is checked in the run that files the draft, so its time is near the generation time. */
    const GATE_TIME_ALLOWANCE = 3600;

    const META_GATE      = '_lunara_dispatch_publish_gate';
    const META_RUN_ID    = '_lunara_dispatch_run_id';
    const META_ATTEMPT   = '_lunara_journal_autopublish_attempt';
    const META_DETACHED  = '_lunara_journal_autopublish_detached_image';
    const META_GUARD     = '_lunara_publish_guard_reason';
    const META_WITHDRAWN = '_lunara_journal_autopublish_withdrawn';
    const META_PUBLISHED = '_lunara_journal_published_at_gmt';
    const META_EDITED    = '_lunara_journal_last_edit_gmt';
    const META_OPENED    = '_lunara_journal_desk_opened';
    const META_FILING    = '_lunara_dispatch_idempotency_key';

    const ACTOR  = 'Lunara Film Journal Autopublisher';
    const CLIENT = 'Journal Foundation delivery worker';

    const PULSE_TRANSIENT = 'lunara_journal_pulse_v1';
    const PULSE_TTL       = 60;

    const ACTION_SAVE  = 'lunara_journal_autopublish_save';
    const ACTION_FLOOR = 'lunara_journal_autopublish_floor';

    /** @var array<int,bool> Entries that went public in this request. */
    private static $published_now = array();

    public static function bootstrap() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
        add_action( 'init', array( __CLASS__, 'ensure_runtime' ), 20 );
        add_action( 'transition_post_status', array( __CLASS__, 'mark_published' ), 10, 3 );
        // The editor box saves at priority 10. The publish state is set again after it.
        add_action( 'save_post_journal', array( __CLASS__, 'reassert_published' ), 20, 1 );
        add_action( 'admin_post_' . self::ACTION_SAVE, array( __CLASS__, 'admin_save' ) );
        add_action( 'admin_post_' . self::ACTION_FLOOR, array( __CLASS__, 'admin_move_floor' ) );
    }

    /** On activation: set the floor and put the delivery worker on the clock. */
    public static function activate() {
        self::ensure_floor();
        Lunara_Journal_Publishing::ensure_schedule( true );
    }

    /** In the admin and in cron: make sure the floor exists. */
    public static function ensure_runtime() {
        if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
            self::ensure_floor();
        }
    }

    /* ------------------------------------------------------------------ */
    /* Settings                                                            */
    /* ------------------------------------------------------------------ */

    /** @return string[] */
    public static function modes() {
        return array( self::MODE_OFF, self::MODE_DRY_RUN, self::MODE_ON );
    }

    /** The stored mode. Anything unreadable counts as a dry run. */
    public static function mode() {
        $mode = get_option( self::OPTION_MODE, self::MODE_DRY_RUN );
        $mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';
        return in_array( $mode, self::modes(), true ) ? $mode : self::MODE_DRY_RUN;
    }

    /**
     * The high-water mark. A draft with this ID or a lower one is never
     * eligible. Null means the floor was never set, and then no draft is.
     *
     * @return int|null
     */
    public static function floor() {
        $stored = get_option( self::OPTION_FLOOR, false );
        if ( false === $stored || null === $stored || '' === $stored || ! is_scalar( $stored ) ) {
            return null;
        }
        return max( 0, (int) $stored );
    }

    /** Set the floor once, to the highest Journal post ID that exists now. */
    public static function ensure_floor() {
        $floor = self::floor();
        return null === $floor ? self::move_floor() : $floor;
    }

    /** Move the floor to the highest Journal post ID that exists now. */
    public static function move_floor() {
        $floor = self::highest_journal_id();
        update_option( self::OPTION_FLOOR, $floor, false );
        delete_transient( self::PULSE_TRANSIENT );
        return $floor;
    }

    private static function highest_journal_id() {
        $posts = get_posts( array(
            'post_type'        => 'journal',
            'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft' ),
            'posts_per_page'   => 1,
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'fields'           => 'ids',
            'suppress_filters' => true,
        ) );
        $first = is_array( $posts ) && ! empty( $posts ) ? reset( $posts ) : 0;
        return max( 0, (int) ( is_object( $first ) ? $first->ID : $first ) );
    }

    /**
     * The limits and the freshness rule. Each one has a filter.
     *
     * @return array{daily_cap:int,spacing_minutes:int,window_start:int,window_end:int,freshness_hours:int,edit_grace_minutes:int}
     */
    public static function policy() {
        $start = (int) apply_filters( 'lunara_journal_autopublish_window_start', self::WINDOW_START );
        $end   = (int) apply_filters( 'lunara_journal_autopublish_window_end', self::WINDOW_END );
        if ( $start < 0 || $end > 24 || $start >= $end ) {
            $start = self::WINDOW_START;
            $end   = self::WINDOW_END;
        }
        return array(
            'daily_cap'          => Lunara_Journal_Publishing::daily_cap(),
            'spacing_minutes'    => (int) ( Lunara_Journal_Publishing::spacing_seconds() / 60 ),
            'window_start'       => $start,
            'window_end'         => $end,
            'freshness_hours'    => max( 1, min( 168, (int) apply_filters( 'lunara_journal_autopublish_freshness_hours', self::FRESHNESS_HOURS ) ) ),
            'edit_grace_minutes' => max( 0, min( 120, (int) apply_filters( 'lunara_journal_autopublish_edit_grace_minutes', self::EDIT_GRACE_MINUTES ) ) ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* Decision                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * Why one draft is not eligible. An empty list means it is.
     *
     * Cheap checks come first. The validator runs only for a draft that
     * passed them all.
     *
     * @param object            $post   Journal draft above the floor.
     * @param DateTimeImmutable $now    Worker clock.
     * @param array             $policy See policy().
     * @return array{reasons:string[],note:string}
     */
    public static function evaluate( $post, DateTimeImmutable $now, array $policy ) {
        $id      = (int) $post->ID;
        $reasons = array();
        $note    = '';

        if ( 'journal' !== $post->post_type || 'draft' !== $post->post_status ) {
            return array( 'reasons' => array( 'not_a_journal_draft' ), 'note' => '' );
        }

        $gate = get_post_meta( $id, self::META_GATE, true );
        if ( ! is_array( $gate ) ) {
            $reasons[] = 'gate_missing';
        } elseif ( ! isset( $gate['passed'] ) || true !== $gate['passed'] ) {
            $reasons[] = 'gate_failed';
            foreach ( isset( $gate['checks'] ) && is_array( $gate['checks'] ) ? $gate['checks'] : array() as $name => $check ) {
                if ( is_array( $check ) && empty( $check['ok'] ) ) {
                    $reasons[] = self::code( 'gate_' . $name );
                }
            }
        }

        if ( Lunara_Journal_Publishing::is_source_packet( $post ) ) {
            $reasons[] = 'source_packet';
        }
        $provider = str_replace( '-', '_', strtolower( trim( (string) get_post_meta( $id, '_lunara_journal_initial_provider', true ) ) ) );
        if ( 'local_composer' === $provider || ( class_exists( 'Lunara_Journal_Cadence' ) && Lunara_Journal_Cadence::is_cadence_post( $id ) ) ) {
            $reasons[] = 'cadence_draft';
        }
        if ( get_post_meta( $id, '_lunara_journal_ingest_quarantined', true ) ) {
            $reasons[] = 'quarantined';
        }
        $status = strtolower( trim( (string) Lunara_Journal_Fields::get( $id, 'journal_status' ) ) );
        if ( 'rejected' === $status || 'held' === $status ) {
            $reasons[] = 'status_' . $status;
        }
        if ( self::truthy( Lunara_Journal_Fields::get( $id, 'journal_bridge_locked' ) ) ) {
            $reasons[] = 'locked';
        }

        // An entry that was public once is never published again by the lane.
        // A person pulled it back, and only a person may put it out again.
        $published_at = get_post_meta( $id, self::META_PUBLISHED, true );
        if ( 'published' === $status || get_post_meta( $id, self::META_WITHDRAWN, true ) || ( is_scalar( $published_at ) && '' !== trim( (string) $published_at ) ) ) {
            $reasons[] = 'published_before';
        }

        // A person approved or scheduled this draft in the Journal Desk. That
        // delivery decides, also when the approval now needs attention.
        $approval = get_post_meta( $id, Lunara_Journal_Publishing::META, true );
        if ( is_array( $approval ) && ! empty( $approval['approved_by'] ) ) {
            $reasons[] = 'human_delivery_pending';
        }

        // The gate verdict is about the text Dispatch filed. A later save
        // means a person or the bridge changed it, so the verdict is void.
        // WordPress moves the modified time when the post is saved. A save
        // of fields or the picture through the bridge or the Journal Desk
        // does not, so those routes leave their own time. See note_edit().
        if ( is_array( $gate ) ) {
            $checked = self::gate_timestamp( $gate, $post, $now );
            $saved   = Lunara_Journal_Publishing::gmt_timestamp( isset( $post->post_modified_gmt ) ? $post->post_modified_gmt : '' );
            $edited  = Lunara_Journal_Publishing::gmt_timestamp( get_post_meta( $id, self::META_EDITED, true ) );
            $grace   = 60 * ( isset( $policy['edit_grace_minutes'] ) ? (int) $policy['edit_grace_minutes'] : self::EDIT_GRACE_MINUTES );
            // The filing never writes the edit time, so one in the same second as the gate check counts too.
            if ( $checked && ( $saved - $checked > $grace || ( $edited && $edited - $checked >= $grace ) ) ) {
                $reasons[] = 'edited_after_gate';
            } elseif ( $checked ) {
                // Text a person typed in the WordPress editor and did not
                // save. Dispatch files drafts with no author, so WordPress
                // keeps that text in an autosave and leaves the draft as it
                // was. Preview from the editor writes the same autosave.
                $typed = self::autosave_timestamp( $id );
                if ( $typed && $typed - $checked >= $grace ) {
                    $reasons[] = 'edited_after_gate';
                }
            }
        }

        // WordPress renews the editor lock while the edit screen is open.
        // The value is "time:user".
        $lock = get_post_meta( $id, '_edit_lock', true );
        $lock = is_scalar( $lock ) ? (int) $lock : 0;
        if ( $lock && $now->getTimestamp() - $lock < self::EDIT_LOCK_SECONDS ) {
            $reasons[] = 'being_edited';
        }

        // A person opened the draft in the Journal Desk, or the bridge opened
        // it to revise it. Neither can say when the work ends, and unsaved
        // work lives only in that browser or that conversation. So the draft
        // stays with the person: publish it, reserve it or reject it there.
        $opened = get_post_meta( $id, self::META_OPENED, true );
        if ( is_scalar( $opened ) && (int) $opened > 0 ) {
            $reasons[] = 'opened_by_person';
        }

        $generated = self::draft_timestamp( $post );
        $age       = $now->getTimestamp() - $generated;
        if ( ! $generated || $age < -HOUR_IN_SECONDS ) {
            $reasons[] = 'generated_time_unknown';
        } elseif ( $age > $policy['freshness_hours'] * HOUR_IN_SECONDS ) {
            $reasons[] = 'stale';
        }

        // An attempt that did not publish is not repeated until a person edits the draft.
        $attempt = get_post_meta( $id, self::META_ATTEMPT, true );
        if ( is_array( $attempt ) && ! empty( $attempt['outcome'] ) && isset( $attempt['modified'] ) && (string) $attempt['modified'] === (string) $post->post_modified_gmt ) {
            $reasons[] = self::code( 'earlier_attempt_' . $attempt['outcome'] );
        }

        if ( $reasons ) {
            return array( 'reasons' => array_values( array_unique( $reasons ) ), 'note' => '' );
        }

        // Dispatch files one draft per story. A second draft that carries the
        // same filing key is a copy, and its gate verdict is the original's.
        // When the first draft is in the trash, Dispatch filed the story
        // again. A person said no to it once, so a person decides again.
        $twin = self::earlier_filing( $id );
        if ( '' !== $twin ) {
            return array( 'reasons' => array( $twin ), 'note' => '' );
        }

        if ( class_exists( 'Lunara_Journal_Control_Tower' ) && Lunara_Journal_Control_Tower::copy_needs_cleanup( $post->post_content ) ) {
            $reasons[] = 'copy_needs_cleanup';
        }

        Lunara_Journal_Image_Guard::clear_cache( $id );
        $validation = Lunara_Journal_Validator::validate_post( $id, array(), array( 'image_optional' => true ) );
        $errors     = isset( $validation['errors'] ) && is_array( $validation['errors'] ) ? $validation['errors'] : array();
        if ( $errors || empty( $validation['valid'] ) ) {
            $reasons[] = 'validator_errors';
            $note      = implode( ' ', array_map( 'strval', $errors ) );
        }
        // A warning about the picture does not block. Any other warning does.
        $image    = isset( $validation['image'] ) && is_array( $validation['image'] ) ? $validation['image'] : array();
        $pictures = array_merge(
            isset( $image['errors'] ) && is_array( $image['errors'] ) ? $image['errors'] : array(),
            isset( $image['warnings'] ) && is_array( $image['warnings'] ) ? $image['warnings'] : array()
        );
        $warnings = array_values( array_diff(
            isset( $validation['warnings'] ) && is_array( $validation['warnings'] ) ? array_map( 'strval', $validation['warnings'] ) : array(),
            array_map( 'strval', $pictures )
        ) );
        if ( $warnings ) {
            $reasons[] = 'validator_warnings';
            $note      = trim( $note . ' ' . implode( ' ', $warnings ) );
        }

        return array( 'reasons' => array_values( array_unique( $reasons ) ), 'note' => self::text( $note, 300 ) );
    }

    /**
     * Everything the lane knows right now. It writes nothing.
     *
     * The admin screen, the publishing payload, the pulse and the worker all
     * read this one function, so they cannot disagree.
     *
     * @param DateTimeImmutable|null $now Worker clock.
     * @return array<string,mixed>
     */
    public static function decide( $now = null ) {
        $now    = $now instanceof DateTimeImmutable ? $now : Lunara_Journal_Publishing::now();
        $mode   = self::mode();
        $policy = self::policy();
        $floor  = self::floor();
        $stamp  = $now->getTimestamp();

        $published_today = Lunara_Journal_Publishing::published_today_count( $now );
        $last_published  = Lunara_Journal_Publishing::last_published_timestamp();
        // A dry run counts what it would have published, so its log reads like a real day.
        $rehearsal = self::MODE_DRY_RUN === $mode ? self::rehearsal_state( $now ) : array( 'today' => 0, 'last' => 0, 'ids' => array() );
        $count     = $published_today + $rehearsal['today'];
        $last      = max( $last_published, $rehearsal['last'] );
        $spacing   = $policy['spacing_minutes'] * 60;

        $limits = array();
        $hour   = (int) $now->format( 'G' );
        if ( $hour < $policy['window_start'] || $hour >= $policy['window_end'] ) {
            $limits[] = 'outside_window';
        }
        if ( $count >= $policy['daily_cap'] ) {
            $limits[] = 'daily_cap_reached';
        }
        if ( $last && $stamp - $last < $spacing ) {
            $limits[] = 'spacing_wait';
        }

        $evaluated = array();
        $eligible  = array();
        $rehearsed = array();
        foreach ( self::candidate_posts( $floor ) as $post ) {
            $verdict = self::evaluate( $post, $now, $policy );
            // The dry run logged this draft once and does not offer it again.
            // While it stays eligible it is what On would publish, so it is
            // counted and named.
            if ( in_array( (int) $post->ID, $rehearsal['ids'], true ) ) {
                if ( ! $verdict['reasons'] ) {
                    $rehearsed[] = (int) $post->ID;
                }
                continue;
            }
            $evaluated[] = array(
                'id'      => (int) $post->ID,
                'title'   => self::text( get_the_title( $post ), 160 ),
                'reasons' => $verdict['reasons'],
                'note'    => $verdict['note'],
            );
            if ( ! $verdict['reasons'] ) {
                $eligible[] = (int) $post->ID;
            }
        }

        return array(
            'mode'              => $mode,
            'floor'             => $floor,
            'policy'            => $policy,
            'now'               => $stamp,
            'published_today'   => $published_today,
            'rehearsed_today'   => $rehearsal['today'],
            'last_published_at' => $last_published,
            'next_allowed_at'   => self::MODE_OFF === $mode ? 0 : self::next_allowed( $now, $policy, $count, $last ),
            'limits'            => $limits,
            'eligible'          => $eligible,
            'rehearsed'         => $rehearsed,
            'candidate'         => self::best_candidate( $evaluated ),
            'candidates'        => count( $evaluated ),
        );
    }

    /** Dispatch drafts above the floor, newest first. */
    private static function candidate_posts( $floor ) {
        if ( null === $floor ) {
            return array();
        }
        $posts = get_posts( array(
            'post_type'        => 'journal',
            'post_status'      => 'draft',
            'posts_per_page'   => self::CANDIDATE_LIMIT,
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'meta_key'         => self::META_RUN_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded to the newest drafts.
            'suppress_filters' => true,
        ) );
        $found = array();
        foreach ( is_array( $posts ) ? $posts : array() as $post ) {
            // The query is not trusted. Every rule is checked again here.
            if ( ! is_object( $post ) || (int) $post->ID <= (int) $floor || 'journal' !== $post->post_type || 'draft' !== $post->post_status ) {
                continue;
            }
            if ( '' === trim( (string) get_post_meta( $post->ID, self::META_RUN_ID, true ) ) ) {
                continue;
            }
            $found[] = $post;
        }
        usort( $found, static function ( $left, $right ) {
            $order = self::draft_timestamp( $right ) <=> self::draft_timestamp( $left );
            return 0 !== $order ? $order : ( (int) $right->ID <=> (int) $left->ID );
        } );
        return $found;
    }

    /** The eligible draft, or else the draft closest to eligible. */
    private static function best_candidate( array $evaluated ) {
        $best = null;
        foreach ( $evaluated as $item ) {
            if ( ! $item['reasons'] ) {
                return $item;
            }
            $stale = in_array( 'stale', $item['reasons'], true ) ? 1 : 0;
            $score = array( $stale, count( $item['reasons'] ) );
            if ( null === $best || $score < $best['score'] ) {
                $best = array( 'score' => $score, 'item' => $item );
            }
        }
        return null === $best ? null : $best['item'];
    }

    /** When Dispatch generated the draft, as Unix time. 0 when unknown. */
    private static function draft_timestamp( $post ) {
        foreach ( array(
            get_post_meta( $post->ID, '_lunara_journal_generated_at_gmt', true ),
            isset( $post->post_date_gmt ) ? $post->post_date_gmt : '',
            isset( $post->post_modified_gmt ) ? $post->post_modified_gmt : '',
        ) as $value ) {
            $stamp = Lunara_Journal_Publishing::gmt_timestamp( $value );
            if ( $stamp ) {
                return $stamp;
            }
        }
        return 0;
    }

    /**
     * The moment the gate verdict stands for, as Unix time. 0 when unknown.
     *
     * Dispatch checks a draft in the run that files it. A gate time that is
     * missing, ahead of the clock, or more than an hour after the draft was
     * generated is not that moment. Then the generation time is used, so a
     * wrong gate time cannot hide a later save.
     */
    private static function gate_timestamp( array $gate, $post, DateTimeImmutable $now ) {
        $checked   = Lunara_Journal_Publishing::gmt_timestamp( isset( $gate['checked_at'] ) ? $gate['checked_at'] : '' );
        $generated = self::draft_timestamp( $post );
        if ( ! $checked || $checked > $now->getTimestamp() || ( $generated && $checked - $generated > self::GATE_TIME_ALLOWANCE ) ) {
            return $generated;
        }
        return $checked;
    }

    /**
     * Record that a person or the bridge saved this draft through a plugin
     * route. The lane reads the time and treats the gate verdict as void.
     *
     * @param int $post_id Journal post ID.
     */
    public static function note_edit( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, self::META_EDITED, current_time( 'mysql', true ) );
        }
    }

    /**
     * The newest autosave of a draft, as Unix time. 0 when there is none.
     *
     * WordPress writes what a person types to the draft itself only when
     * that person is its author. For every other person it keeps the text
     * in a revision named "{ID}-autosave-v1", one per user.
     *
     * @param int $post_id Journal post ID.
     * @return int
     */
    private static function autosave_timestamp( $post_id ) {
        $post_id   = (int) $post_id;
        $autosaves = get_posts( array(
            'post_type'        => 'revision',
            'post_status'      => 'inherit',
            'post_parent'      => $post_id,
            'name'             => $post_id . '-autosave-v1',
            'posts_per_page'   => 1,
            'orderby'          => 'modified',
            'order'            => 'DESC',
            'suppress_filters' => true,
        ) );
        $newest = is_array( $autosaves ) && ! empty( $autosaves ) ? reset( $autosaves ) : null;
        // The query is not trusted. The revision must belong to this draft.
        if ( ! is_object( $newest ) || 'revision' !== $newest->post_type || (int) $newest->post_parent !== $post_id ) {
            return 0;
        }
        return Lunara_Journal_Publishing::gmt_timestamp( isset( $newest->post_modified_gmt ) ? $newest->post_modified_gmt : '' );
    }

    /**
     * Record that a person or the bridge opened this draft to work on it.
     * The lane then leaves the draft to that person for good, as it does
     * after a save. Only a caller that can also save the draft may leave
     * the mark. See Lunara_Journal_Foundation::caller_may_save_draft().
     *
     * @param int $post_id Journal post ID.
     */
    public static function note_open( $post_id ) {
        $post_id = (int) $post_id;
        if ( $post_id > 0 ) {
            update_post_meta( $post_id, self::META_OPENED, Lunara_Journal_Publishing::now()->getTimestamp() . ':' . (int) get_current_user_id() );
        }
    }

    /**
     * Whether an older Journal post carries the filing key of this draft.
     *
     * @param int $post_id Journal draft ID.
     * @return string '' for none, 'copy_of_filed_draft', or 'earlier_draft_trashed' when every older one is in the trash.
     */
    private static function earlier_filing( $post_id ) {
        $key = get_post_meta( $post_id, self::META_FILING, true );
        $key = is_scalar( $key ) ? trim( (string) $key ) : '';
        if ( '' === $key ) {
            return '';
        }
        $twins = get_posts( array(
            'post_type'        => 'journal',
            'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
            'posts_per_page'   => 5,
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'fields'           => 'ids',
            'meta_key'         => self::META_FILING, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one bounded lookup for a draft that passed every cheap check.
            'meta_value'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'suppress_filters' => true,
        ) );
        $found = '';
        foreach ( is_array( $twins ) ? $twins : array() as $twin ) {
            $twin_id = (int) ( is_object( $twin ) ? $twin->ID : $twin );
            if ( $twin_id <= 0 || $twin_id >= (int) $post_id ) {
                continue;
            }
            if ( 'trash' !== get_post_status( $twin_id ) ) {
                return 'copy_of_filed_draft';
            }
            $found = 'earlier_draft_trashed';
        }
        return $found;
    }

    /**
     * What the lane itself put out, read from its log. A person may have
     * pulled an entry back since. It still counts toward the day and the
     * spacing, so a withdrawal never makes room for another automatic entry.
     *
     * @param DateTimeImmutable|null $now Worker clock.
     * @return array{today:int[],last:int} Post IDs published in the site-local day, and the newest publication as Unix time.
     */
    public static function own_output( $now = null ) {
        $now   = $now instanceof DateTimeImmutable ? $now : Lunara_Journal_Publishing::now();
        $today = $now->format( 'Y-m-d' );
        $out   = array( 'today' => array(), 'last' => 0 );
        foreach ( self::log_rows() as $row ) {
            if ( 'published' !== $row['decision'] ) {
                continue;
            }
            $stamp = Lunara_Journal_Publishing::gmt_timestamp( $row['at'] );
            if ( ! $stamp ) {
                continue;
            }
            $out['last'] = max( $out['last'], $stamp );
            if ( $now->setTimestamp( $stamp )->format( 'Y-m-d' ) === $today ) {
                $out['today'][] = (int) $row['post_id'];
            }
        }
        $out['today'] = array_values( array_unique( $out['today'] ) );
        return $out;
    }

    /** The first moment the limits allow a publication, as Unix time. */
    private static function next_allowed( DateTimeImmutable $now, array $policy, $count, $last ) {
        $earliest = max( $now->getTimestamp(), $last ? $last + $policy['spacing_minutes'] * 60 : 0 );
        $moment   = $now->setTimestamp( $earliest );
        if ( $count >= $policy['daily_cap'] && $moment->format( 'Y-m-d' ) === $now->format( 'Y-m-d' ) ) {
            $moment = $now->modify( '+1 day' )->setTime( $policy['window_start'], 0, 0 );
            if ( $moment->getTimestamp() < $earliest ) {
                $moment = $now->setTimestamp( $earliest );
            }
        }
        $hour = (int) $moment->format( 'G' );
        if ( $hour < $policy['window_start'] ) {
            $moment = $moment->setTime( $policy['window_start'], 0, 0 );
        } elseif ( $hour >= $policy['window_end'] ) {
            $moment = $moment->modify( '+1 day' )->setTime( $policy['window_start'], 0, 0 );
        }
        return $moment->getTimestamp();
    }

    /** What the dry run has already logged as "would publish". */
    private static function rehearsal_state( DateTimeImmutable $now ) {
        $state = array( 'today' => 0, 'last' => 0, 'ids' => array() );
        $today = $now->format( 'Y-m-d' );
        foreach ( self::log_rows() as $row ) {
            if ( 'would-publish' !== $row['decision'] ) {
                continue;
            }
            $state['ids'][] = (int) $row['post_id'];
            $stamp          = Lunara_Journal_Publishing::gmt_timestamp( $row['at'] );
            if ( ! $stamp ) {
                continue;
            }
            $state['last'] = max( $state['last'], $stamp );
            if ( $now->setTimestamp( $stamp )->format( 'Y-m-d' ) === $today ) {
                $state['today']++;
            }
        }
        return $state;
    }

    /* ------------------------------------------------------------------ */
    /* Worker                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * One pass of the lane. Called by the delivery tick, inside its lock.
     *
     * @param DateTimeImmutable|null $now Worker clock.
     * @return array{decision:string,published:bool,post_id:int}
     */
    public static function run( $now = null ) {
        $now  = $now instanceof DateTimeImmutable ? $now : Lunara_Journal_Publishing::now();
        $mode = self::mode();
        if ( self::MODE_OFF === $mode ) {
            return array( 'decision' => 'off', 'published' => false, 'post_id' => 0 );
        }
        self::ensure_floor();

        $state     = self::decide( $now );
        $candidate = $state['candidate'];
        if ( null === $candidate ) {
            return array( 'decision' => 'none', 'published' => false, 'post_id' => 0 );
        }

        $blocked = $candidate['reasons'] ? $candidate['reasons'] : $state['limits'];
        if ( $blocked ) {
            self::record( self::row( $state, $candidate['id'], $candidate['title'], 'skipped', $blocked, $candidate['note'] ) );
            return array( 'decision' => 'skipped', 'published' => false, 'post_id' => $candidate['id'] );
        }

        if ( self::MODE_DRY_RUN === $mode ) {
            $picture = self::image_verdict( $candidate['id'] );
            self::record( self::row( $state, $candidate['id'], $candidate['title'], 'would-publish', $picture['reject'] ? array( 'would_detach_image' ) : array(), $picture['note'] ) );
            return array( 'decision' => 'would-publish', 'published' => false, 'post_id' => $candidate['id'] );
        }

        $outcome = self::publish_one( $candidate['id'], $now, $state['policy'] );
        // Count the entry that just went out.
        $state['published_today'] = Lunara_Journal_Publishing::published_today_count( $now );
        self::record( self::row( $state, $candidate['id'], $candidate['title'], $outcome['decision'], $outcome['reasons'], $outcome['note'] ) );
        delete_transient( self::PULSE_TRANSIENT );
        return array( 'decision' => $outcome['decision'], 'published' => 'published' === $outcome['decision'], 'post_id' => $candidate['id'] );
    }

    /**
     * Publish one eligible draft through the plugin's final publish path.
     *
     * @return array{decision:string,reasons:string[],note:string}
     */
    private static function publish_one( $post_id, DateTimeImmutable $now, array $policy ) {
        $post_id = (int) $post_id;
        // The lane answers for a picture it unlinks. See Lunara_Journal_Image_Revalidate::hold().
        $picture_before = absint( get_post_thumbnail_id( $post_id ) );
        Lunara_Journal_Image_Revalidate::hold( $post_id );
        try {
            $result = self::publish_locked( $post_id, $now, $policy );
        } finally {
            clean_post_cache( $post_id );
            // A draft that lost its picture and did not go out is validated as any other draft.
            Lunara_Journal_Image_Revalidate::release( $post_id, 'publish' !== get_post_status( $post_id ) && absint( get_post_thumbnail_id( $post_id ) ) !== $picture_before );
        }

        if ( is_wp_error( $result ) ) {
            return array( 'decision' => 'skipped', 'reasons' => array( 'draft_busy' ), 'note' => '' );
        }
        return $result;
    }

    /** @return array{decision:string,reasons:string[],note:string}|WP_Error */
    private static function publish_locked( $post_id, DateTimeImmutable $now, array $policy ) {
        return Lunara_Journal_Desk_API::with_post_lock( $post_id, static function () use ( $post_id, $now, $policy ) {
            clean_post_cache( $post_id );
            $post = get_post( $post_id );
            if ( ! $post ) {
                return array( 'decision' => 'skipped', 'reasons' => array( 'post_missing' ), 'note' => '' );
            }
            // The draft may have changed since the decision. Check it again under its lock.
            $verdict = self::evaluate( $post, $now, $policy );
            if ( $verdict['reasons'] ) {
                return array( 'decision' => 'skipped', 'reasons' => $verdict['reasons'], 'note' => $verdict['note'] );
            }

            $picture = self::apply_image_rule( $post_id );
            if ( $picture['reject'] ) {
                return self::attempt_failed( $post_id, 'failed', array( 'image_detach_failed' ), $picture['note'] );
            }

            $published = Lunara_Journal_Fast_Desk::publish_automatic( $post_id, array(
                'actor'       => self::ACTOR,
                'client'      => self::CLIENT,
                'post_author' => self::author_for( $post ),
                'announce'    => true === apply_filters( 'lunara_journal_autopublish_announce', false, $post_id ),
            ) );

            clean_post_cache( $post_id );
            $after = get_post( $post_id );
            if ( $after && 'publish' === $after->post_status ) {
                delete_post_meta( $post_id, self::META_ATTEMPT );
                return array( 'decision' => 'published', 'reasons' => $picture['codes'], 'note' => $picture['note'] );
            }

            if ( is_wp_error( $published ) && 'lunara_publish_readback_failed' !== $published->get_error_code() ) {
                return self::attempt_failed( $post_id, 'failed', array_merge( array( self::code( $published->get_error_code() ) ), $picture['codes'] ), $published->get_error_message() );
            }

            // WordPress took the update and the entry is still not public. A publish guard turned it back.
            $guard  = get_post_meta( $post_id, self::META_GUARD, true );
            $reason = is_array( $guard ) && ! empty( $guard['reason'] ) ? self::text( $guard['reason'], 300 ) : '';
            return self::attempt_failed( $post_id, 'reverted', array_merge( array( '' !== $reason ? 'publish_guard_reverted' : 'publish_not_confirmed' ), $picture['codes'] ), $reason );
        } );
    }

    /** Remember an attempt that did not publish, so the next tick does not repeat it. */
    private static function attempt_failed( $post_id, $decision, array $reasons, $note ) {
        clean_post_cache( $post_id );
        $post = get_post( $post_id );
        update_post_meta( $post_id, self::META_ATTEMPT, array(
            'outcome'  => $decision,
            'reasons'  => array_values( $reasons ),
            'at'       => gmdate( 'c' ),
            'modified' => $post ? (string) $post->post_modified_gmt : '',
        ) );
        return array( 'decision' => $decision, 'reasons' => array_values( $reasons ), 'note' => self::text( $note, 300 ) );
    }

    /**
     * Would a guard reject the featured image? This writes nothing.
     *
     * @return array{reject:bool,codes:string[],note:string}
     */
    private static function image_verdict( $post_id ) {
        if ( ! absint( get_post_thumbnail_id( $post_id ) ) ) {
            return array( 'reject' => false, 'codes' => array( 'no_image' ), 'note' => '' );
        }
        Lunara_Journal_Image_Guard::clear_cache( $post_id );
        $image = Lunara_Journal_Image_Guard::inspect( $post_id );
        if ( ! empty( $image['errors'] ) && is_array( $image['errors'] ) ) {
            return array( 'reject' => true, 'codes' => array( 'image_detached_foundation_guard' ), 'note' => self::text( reset( $image['errors'] ), 300 ) );
        }
        if ( function_exists( 'lunara_featured_image_guard_reason' ) ) {
            $reason = self::text( lunara_featured_image_guard_reason( $post_id ), 300 );
            if ( '' !== $reason ) {
                return array( 'reject' => true, 'codes' => array( 'image_detached_theme_guard' ), 'note' => $reason );
            }
        }
        return array( 'reject' => false, 'codes' => array(), 'note' => '' );
    }

    /**
     * The image rule. A picture that a guard rejects is unlinked from the
     * entry and stays in the media library. The entry goes out without it.
     *
     * @return array{reject:bool,codes:string[],note:string} reject stays true only when the unlink failed.
     */
    private static function apply_image_rule( $post_id ) {
        $picture = self::image_verdict( $post_id );
        if ( ! $picture['reject'] ) {
            return $picture;
        }
        $attachment_id = absint( get_post_thumbnail_id( $post_id ) );
        delete_post_meta( $post_id, '_thumbnail_id' );
        Lunara_Journal_Image_Guard::clear_cache( $post_id );
        if ( absint( get_post_thumbnail_id( $post_id ) ) ) {
            $picture['note'] = 'The rejected featured image could not be unlinked.';
            return $picture;
        }
        update_post_meta( $post_id, self::META_DETACHED, array(
            'attachment_id' => $attachment_id,
            'reason'        => $picture['note'],
            'at'            => gmdate( 'c' ),
        ) );
        $picture['reject'] = false;
        return $picture;
    }

    /**
     * The author to set when the draft has none. 0 leaves the draft as it is.
     * First the chosen user, when that user may publish. Then the author of
     * the newest published Journal entry that has one.
     */
    private static function author_for( $post ) {
        if ( (int) $post->post_author > 0 ) {
            return 0;
        }
        $chosen = absint( get_option( self::OPTION_AUTHOR, 0 ) );
        if ( $chosen && user_can( $chosen, 'publish_posts' ) ) {
            return $chosen;
        }
        $recent = get_posts( array( 'post_type' => 'journal', 'post_status' => 'publish', 'posts_per_page' => 10, 'orderby' => 'date', 'order' => 'DESC' ) );
        foreach ( is_array( $recent ) ? $recent : array() as $entry ) {
            if ( is_object( $entry ) && (int) $entry->post_author > 0 ) {
                return (int) $entry->post_author;
            }
        }
        return 0;
    }

    /**
     * Any publish of a Journal entry, by any path, sets the workflow status.
     * Before this, an entry published from the editor kept its review status.
     *
     * An entry that leaves the published state is marked as withdrawn. The
     * lane reads that mark and never publishes the entry again.
     */
    public static function mark_published( $new_status, $old_status, $post ) {
        if ( ! is_object( $post ) || 'journal' !== $post->post_type || $new_status === $old_status ) {
            return;
        }
        $post_id = (int) $post->ID;
        if ( 'publish' === $old_status ) {
            update_post_meta( $post_id, self::META_WITHDRAWN, array( 'at' => gmdate( 'c' ), 'to' => self::code( $new_status ) ) );
            unset( self::$published_now[ $post_id ] );
            delete_transient( self::PULSE_TRANSIENT );
            return;
        }
        if ( 'publish' !== $new_status ) {
            return;
        }
        self::$published_now[ $post_id ] = true;
        self::write_published_state( $post_id );
        delete_transient( self::PULSE_TRANSIENT );
    }

    /**
     * WordPress fires the status change before save_post. The editor box then
     * saves the form, which may still carry the status the draft had when
     * the page loaded. This runs after the box, so the publish wins.
     */
    public static function reassert_published( $post_id ) {
        $post_id = (int) $post_id;
        if ( empty( self::$published_now[ $post_id ] ) ) {
            return;
        }
        unset( self::$published_now[ $post_id ] );
        if ( 'publish' === get_post_status( $post_id ) ) {
            self::write_published_state( $post_id );
        }
    }

    private static function write_published_state( $post_id ) {
        if ( 'published' !== (string) Lunara_Journal_Fields::get( $post_id, 'journal_status' ) ) {
            Lunara_Journal_Fields::set( $post_id, 'journal_status', 'published' );
        }
        if ( self::truthy( Lunara_Journal_Fields::get( $post_id, 'journal_ready_for_review' ) ) ) {
            Lunara_Journal_Fields::set( $post_id, 'journal_ready_for_review', 0 );
        }
    }

    /* ------------------------------------------------------------------ */
    /* Delivery log                                                        */
    /* ------------------------------------------------------------------ */

    /** @return array<int,array<string,mixed>> Oldest first. */
    public static function log_rows() {
        $stored = get_option( self::OPTION_LOG, array() );
        $rows   = array();
        foreach ( is_array( $stored ) ? $stored : array() as $row ) {
            if ( is_array( $row ) ) {
                $rows[] = self::clean_row( $row );
            }
        }
        return $rows;
    }

    /**
     * Add one row. The log keeps the newest 200 rows and is never autoloaded.
     * A skip that repeats the newest row is not written again.
     *
     * @param array $row See clean_row().
     * @return bool Whether a row was written.
     */
    public static function record( array $row ) {
        $row  = self::clean_row( $row );
        $rows = self::log_rows();
        $last = $rows ? $rows[ count( $rows ) - 1 ] : null;
        if ( 'skipped' === $row['decision'] && is_array( $last ) && 'skipped' === $last['decision'] && $last['post_id'] === $row['post_id'] && $last['reasons'] === $row['reasons'] && $last['mode'] === $row['mode'] ) {
            return false;
        }
        $rows[] = $row;
        update_option( self::OPTION_LOG, array_slice( $rows, -self::LOG_LIMIT ), false );
        return true;
    }

    private static function row( array $state, $post_id, $title, $decision, array $reasons, $note = '' ) {
        return array(
            'at'       => gmdate( 'c', (int) $state['now'] ),
            'post_id'  => (int) $post_id,
            'title'    => $title,
            'decision' => $decision,
            'reasons'  => $reasons,
            'mode'     => $state['mode'],
            'counts'   => array(
                'published_today' => (int) $state['published_today'],
                'rehearsed_today' => (int) $state['rehearsed_today'],
                'daily_cap'       => (int) $state['policy']['daily_cap'],
            ),
            'note'     => $note,
        );
    }

    private static function clean_row( array $row ) {
        $decision = isset( $row['decision'] ) ? (string) $row['decision'] : '';
        $counts   = isset( $row['counts'] ) && is_array( $row['counts'] ) ? $row['counts'] : array();
        return array(
            'at'       => self::text( isset( $row['at'] ) ? $row['at'] : gmdate( 'c' ), 40 ),
            'post_id'  => isset( $row['post_id'] ) ? max( 0, (int) $row['post_id'] ) : 0,
            'title'    => self::text( isset( $row['title'] ) ? $row['title'] : '', 160 ),
            'decision' => in_array( $decision, array( 'published', 'would-publish', 'skipped', 'reverted', 'failed' ), true ) ? $decision : 'skipped',
            'reasons'  => self::codes( isset( $row['reasons'] ) ? $row['reasons'] : array() ),
            'mode'     => isset( $row['mode'] ) && in_array( $row['mode'], self::modes(), true ) ? $row['mode'] : self::MODE_DRY_RUN,
            'counts'   => array(
                'published_today' => isset( $counts['published_today'] ) ? max( 0, (int) $counts['published_today'] ) : 0,
                'rehearsed_today' => isset( $counts['rehearsed_today'] ) ? max( 0, (int) $counts['rehearsed_today'] ) : 0,
                'daily_cap'       => isset( $counts['daily_cap'] ) ? max( 0, (int) $counts['daily_cap'] ) : 0,
            ),
            'note'     => self::text( isset( $row['note'] ) ? $row['note'] : '', 300 ),
        );
    }

    /* ------------------------------------------------------------------ */
    /* What the owner sees                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * The lane as the admin screen and GET /journal/app/publishing show it.
     *
     * @param DateTimeImmutable|null $now Worker clock.
     * @return array<string,mixed>
     */
    public static function status_payload( $now = null ) {
        $now   = $now instanceof DateTimeImmutable ? $now : Lunara_Journal_Publishing::now();
        $state = self::decide( $now );
        $next  = wp_next_scheduled( Lunara_Journal_Publishing::HOOK );
        $last  = (int) $state['last_published_at'];
        return array(
            'mode'               => $state['mode'],
            'floor_id'           => null === $state['floor'] ? null : (int) $state['floor'],
            'published_today'    => (int) $state['published_today'],
            'rehearsed_today'    => (int) $state['rehearsed_today'],
            'daily_cap'          => (int) $state['policy']['daily_cap'],
            'spacing_minutes'    => (int) $state['policy']['spacing_minutes'],
            'window'             => sprintf( '%02d:00-%02d:00', $state['policy']['window_start'], $state['policy']['window_end'] ),
            'freshness_hours'    => (int) $state['policy']['freshness_hours'],
            'last_published_at'  => $last ? gmdate( 'c', $last ) : '',
            'minutes_since_last' => $last ? max( 0, (int) floor( ( $state['now'] - $last ) / 60 ) ) : null,
            'next_allowed_at'    => $state['next_allowed_at'] ? gmdate( 'c', (int) $state['next_allowed_at'] ) : '',
            'eligible_now'       => count( $state['eligible'] ) + count( $state['rehearsed'] ),
            'rehearsed'          => $state['rehearsed'],
            'candidate'          => $state['candidate'],
            'why'                => self::why_nothing( $state, $now ),
            'worker_next_run_at' => $next ? gmdate( 'c', (int) $next ) : '',
            'log'                => array_slice( array_reverse( self::log_rows() ), 0, self::LOG_SHOWN ),
        );
    }

    /**
     * Plain sentences that say why nothing is being published now.
     *
     * @param array             $state From decide().
     * @param DateTimeImmutable $now   Worker clock.
     * @return string[]
     */
    public static function why_nothing( array $state, DateTimeImmutable $now ) {
        $why    = array();
        $policy = $state['policy'];
        if ( self::MODE_OFF === $state['mode'] ) {
            $why[] = 'Mode is Off. The automatic lane does nothing.';
        } elseif ( self::MODE_DRY_RUN === $state['mode'] ) {
            $why[] = 'Mode is Dry run. Nothing is published. The log shows what would have been published.';
        }
        if ( null === $state['floor'] ) {
            $why[] = 'The floor is not set yet. No draft is eligible until it is.';
        }
        if ( ! wp_next_scheduled( Lunara_Journal_Publishing::HOOK ) ) {
            $why[] = 'The delivery worker is not scheduled. Open any admin page once to schedule it.';
        }

        $dispatch = self::dispatch_pulse();
        if ( null === $dispatch ) {
            $why[] = 'Lunara Film Dispatch reports no status. It may be inactive, so no draft is being filed.';
        } else {
            if ( ! $dispatch['enabled'] ) {
                $why[] = 'Dispatch automation is switched off, so no draft is being filed.';
            }
            if ( '' !== $dispatch['last_error_code'] ) {
                $why[] = 'Last Dispatch run failed: ' . $dispatch['last_error_code'] . '.';
            }
        }

        // Drafts the dry run logged and that are still eligible. See decide().
        $rehearsed = isset( $state['rehearsed'] ) && is_array( $state['rehearsed'] ) ? $state['rehearsed'] : array();
        $other     = $rehearsed ? 'other ' : '';
        if ( $rehearsed ) {
            $names = implode( ', ', array_map( static function ( $id ) { return '#' . (int) $id; }, $rehearsed ) );
            $why[] = 'The dry run already logged ' . $names . ' as would-publish. With the mode On the lane would publish ' . ( 1 === count( $rehearsed ) ? 'it' : 'them, one per tick' ) . '.';
        }

        $candidate = $state['candidate'];
        if ( null === $candidate || $candidate['reasons'] ) {
            $since = 0;
            foreach ( self::log_rows() as $row ) {
                if ( 'published' === $row['decision'] || 'would-publish' === $row['decision'] ) {
                    $since = max( $since, Lunara_Journal_Publishing::gmt_timestamp( $row['at'] ) );
                }
            }
            $why[] = 'Dispatch has filed no ' . $other . 'eligible draft since ' . ( $since ? self::local_time( $since, $now ) . ' site time' : 'the floor was set' ) . '.';
        }
        if ( null === $candidate ) {
            $newest = self::newest_draft_timestamp();
            $why[]  = 'No ' . $other . 'Dispatch draft is above the floor' . ( null !== $state['floor'] ? ' (ID ' . (int) $state['floor'] . ')' : '' ) . '.'
                . ( $newest ? ' The newest Journal draft is from ' . self::local_time( $newest, $now ) . ' site time.' : '' );
        } elseif ( $candidate['reasons'] ) {
            $labels = array_map( array( __CLASS__, 'reason_label' ), $candidate['reasons'] );
            $why[]  = 'The closest draft is #' . (int) $candidate['id'] . ' "' . $candidate['title'] . '": ' . implode( '; ', $labels ) . '.';
            if ( '' !== $candidate['note'] ) {
                $why[] = 'Details: ' . $candidate['note'];
            }
        }

        foreach ( $state['limits'] as $limit ) {
            if ( 'outside_window' === $limit ) {
                $why[] = sprintf( 'It is %s site time. Publication is allowed from %02d:00 to %02d:00.', $now->format( 'H:i' ), $policy['window_start'], $policy['window_end'] );
            } elseif ( 'daily_cap_reached' === $limit ) {
                $why[] = sprintf( 'The daily cap is reached: %d counted today, and the cap is %d.', $state['published_today'] + $state['rehearsed_today'], $policy['daily_cap'] );
            } elseif ( 'spacing_wait' === $limit ) {
                $why[] = sprintf( 'Entries are at least %d minutes apart. The next one is allowed at %s site time.', $policy['spacing_minutes'], self::local_time( (int) $state['next_allowed_at'], $now ) );
            }
        }

        if ( self::MODE_ON === $state['mode'] && null !== $candidate && ! $candidate['reasons'] && ! $state['limits'] ) {
            $why[] = 'Nothing is blocking. The next delivery tick publishes #' . (int) $candidate['id'] . '.';
        }
        return $why;
    }

    /** A reason code in plain words, for the admin screen. */
    public static function reason_label( $code ) {
        $labels = array(
            'gate_missing'                    => 'Dispatch stored no publish-gate verdict',
            'gate_failed'                     => 'the Dispatch publish gate did not pass',
            'source_packet'                   => 'it is a source packet, not written copy',
            'cadence_draft'                   => 'it is a cadence scaffold, not a news draft',
            'quarantined'                     => 'it was quarantined when it was filed',
            'status_rejected'                 => 'it was rejected',
            'status_held'                     => 'it is on hold',
            'locked'                          => 'it is locked',
            'published_before'                => 'it was public before and a person pulled it back, so only a person may publish it again',
            'human_delivery_pending'          => 'a person approved or scheduled it in the Journal Desk, so that delivery decides',
            'edited_after_gate'               => 'it was edited after Dispatch checked it, or a person typed in it or previewed it in the editor without saving, so a person must publish it',
            'being_edited'                    => 'it is open in the WordPress editor',
            'opened_by_person'                => 'a person opened it in the Journal Desk or through the bridge, so that person decides: publish it, reserve it or reject it there',
            'copy_of_filed_draft'             => 'it is a copy of a draft Dispatch filed, so the gate verdict is not its own',
            'earlier_draft_trashed'           => 'an earlier draft of this story is in the trash, so a person must publish this one',
            'stale'                           => 'it is older than the freshness limit',
            'generated_time_unknown'          => 'its generation time is unknown',
            'copy_needs_cleanup'              => 'the copy still holds model working notes',
            'validator_errors'                => 'the validator reports errors',
            'validator_warnings'              => 'the validator reports warnings about the copy',
            'earlier_attempt_reverted'        => 'an earlier attempt was turned back to draft, and the draft has not been edited since',
            'earlier_attempt_failed'          => 'an earlier attempt failed, and the draft has not been edited since',
            'outside_window'                  => 'it is outside the publication hours',
            'daily_cap_reached'               => 'the daily cap is reached',
            'spacing_wait'                    => 'the last entry is too recent',
            'draft_busy'                      => 'the draft was being saved',
            'no_image'                        => 'no featured image',
            'would_detach_image'              => 'the featured image would be unlinked',
            'image_detached_foundation_guard' => 'featured image unlinked: too small or unusable',
            'image_detached_theme_guard'      => 'featured image unlinked: the theme publish guard rejects it',
            'image_detach_failed'             => 'the rejected featured image could not be unlinked',
            'publish_guard_reverted'          => 'a publish guard turned the entry back to draft',
            'publish_not_confirmed'           => 'WordPress did not keep the entry published',
        );
        $code = self::code( $code );
        if ( isset( $labels[ $code ] ) ) {
            return $labels[ $code ];
        }
        return 0 === strpos( $code, 'gate_' ) ? 'gate check failed: ' . str_replace( '_', ' ', substr( $code, 5 ) ) : str_replace( '_', ' ', $code );
    }

    /** Render the "Automatic publication" section. Administrators only. */
    public static function render_admin_section() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $now     = Lunara_Journal_Publishing::now();
        $view    = self::status_payload( $now );
        $action  = admin_url( 'admin-post.php' );
        $stored  = get_option( self::OPTION_AUTHOR, false );
        $author  = false === $stored ? get_current_user_id() : absint( $stored );
        $labels  = array( self::MODE_OFF => 'Off', self::MODE_DRY_RUN => 'Dry run', self::MODE_ON => 'On' );
        $helps   = array(
            self::MODE_OFF     => 'The lane does nothing.',
            self::MODE_DRY_RUN => 'The lane decides and logs. It publishes nothing.',
            self::MODE_ON      => 'The lane publishes eligible Dispatch drafts.',
        );
        $notice  = isset( $_GET['autopublish'] ) ? sanitize_key( wp_unslash( $_GET['autopublish'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
        $notices = array( 'saved' => 'Automatic publication settings saved.', 'floor' => 'The floor was moved to the newest Journal entry.' );
        ?>
        <div class="card" style="max-width:1100px;margin:12px 0 16px;padding:8px 20px 16px;">
            <h2>Automatic publication</h2>
            <?php if ( isset( $notices[ $notice ] ) ) : ?>
                <div class="notice notice-success inline"><p><?php echo esc_html( $notices[ $notice ] ); ?></p></div>
            <?php endif; ?>
            <p>Dispatch files drafts. This lane publishes the ones that pass every check: at most <?php echo esc_html( (string) $view['daily_cap'] ); ?> a day, at least <?php echo esc_html( (string) $view['spacing_minutes'] ); ?> minutes apart, between <?php echo esc_html( str_replace( '-', ' and ', $view['window'] ) ); ?> site time, and only drafts younger than <?php echo esc_html( (string) $view['freshness_hours'] ); ?> hours.</p>

            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <?php wp_nonce_field( self::ACTION_SAVE ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_SAVE ); ?>" />
                <fieldset>
                    <legend class="screen-reader-text">Mode</legend>
                    <?php foreach ( $labels as $value => $label ) : ?>
                        <p><label><input type="radio" name="lunara_autopublish_mode" value="<?php echo esc_attr( $value ); ?>" <?php checked( $view['mode'], $value ); ?> /> <strong><?php echo esc_html( $label ); ?></strong> &mdash; <?php echo esc_html( $helps[ $value ] ); ?></label></p>
                    <?php endforeach; ?>
                </fieldset>
                <p>
                    <label for="lunara-autopublish-author">Author for entries that have none</label><br />
                    <?php
                    wp_dropdown_users( array(
                        'name'              => 'lunara_autopublish_author',
                        'id'                => 'lunara-autopublish-author',
                        'capability'        => array( 'publish_posts' ),
                        'selected'          => $author,
                        'show_option_none'  => 'Use the author of the newest published entry',
                        'option_none_value' => '0',
                    ) );
                    ?>
                </p>
                <?php submit_button( 'Save', 'primary', 'submit', false ); ?>
            </form>

            <h3>Floor</h3>
            <p>
                <?php if ( null === $view['floor_id'] ) : ?>
                    The floor is not set. No draft is eligible until it is.
                <?php else : ?>
                    The floor is Journal ID <strong><?php echo esc_html( (string) $view['floor_id'] ); ?></strong>. A draft with this ID or a lower one is never published automatically.
                <?php endif; ?>
            </p>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <?php wp_nonce_field( self::ACTION_FLOOR ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION_FLOOR ); ?>" />
                <?php submit_button( 'Move the floor to now', 'secondary', 'submit', false ); ?>
                <span class="description">Every draft that exists now stays out of the lane for good.</span>
            </form>

            <h3>Today</h3>
            <table class="widefat striped" style="max-width:700px;">
                <tbody>
                    <tr><th scope="row">Published today</th><td><?php echo esc_html( $view['published_today'] . ' of ' . $view['daily_cap'] ); ?><?php echo self::MODE_DRY_RUN === $view['mode'] ? esc_html( ' (dry run would have published ' . $view['rehearsed_today'] . ')' ) : ''; ?></td></tr>
                    <tr><th scope="row">Minutes since the last publication</th><td><?php echo esc_html( null === $view['minutes_since_last'] ? 'No Journal entry is published yet.' : (string) $view['minutes_since_last'] ); ?></td></tr>
                    <tr><th scope="row">Next publication allowed</th><td><?php echo esc_html( '' === $view['next_allowed_at'] ? 'Never, while the mode is Off.' : self::local_time( strtotime( $view['next_allowed_at'] ), $now ) ); ?></td></tr>
                    <tr><th scope="row">Eligible drafts now</th><td><?php echo esc_html( (string) $view['eligible_now'] ); ?><?php echo $view['rehearsed'] ? esc_html( ' (' . count( $view['rehearsed'] ) . ' already logged by the dry run)' ) : ''; ?></td></tr>
                    <tr><th scope="row">Next delivery tick</th><td><?php echo esc_html( '' === $view['worker_next_run_at'] ? 'Not scheduled.' : self::local_time( strtotime( $view['worker_next_run_at'] ), $now ) ); ?></td></tr>
                </tbody>
            </table>

            <h3>Why nothing published</h3>
            <ul class="ul-disc">
                <?php foreach ( $view['why'] as $line ) : ?>
                    <li><?php echo esc_html( $line ); ?></li>
                <?php endforeach; ?>
            </ul>

            <h3>Last <?php echo esc_html( (string) self::LOG_SHOWN ); ?> decisions</h3>
            <?php if ( empty( $view['log'] ) ) : ?>
                <p>No decision is logged yet.</p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr><th>Time</th><th>Entry</th><th>Decision</th><th>Reasons</th><th>Mode</th><th>Day count</th></tr></thead>
                    <tbody>
                        <?php foreach ( $view['log'] as $row ) : ?>
                            <tr>
                                <td><?php echo esc_html( self::local_time( strtotime( $row['at'] ), $now ) ); ?></td>
                                <td><a href="<?php echo esc_url( admin_url( 'post.php?post=' . absint( $row['post_id'] ) . '&action=edit' ) ); ?>">#<?php echo esc_html( (string) $row['post_id'] ); ?></a> <?php echo esc_html( $row['title'] ); ?></td>
                                <td><?php echo esc_html( $row['decision'] ); ?></td>
                                <td><?php echo esc_html( implode( '; ', array_map( array( __CLASS__, 'reason_label' ), $row['reasons'] ) ) ); ?><?php echo '' !== $row['note'] ? '<br /><span class="description">' . esc_html( $row['note'] ) . '</span>' : ''; ?></td>
                                <td><?php echo esc_html( isset( $labels[ $row['mode'] ] ) ? $labels[ $row['mode'] ] : $row['mode'] ); ?></td>
                                <td><?php echo esc_html( $row['counts']['published_today'] . ' of ' . $row['counts']['daily_cap'] ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /** Save the mode and the author. */
    public static function admin_save() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'You do not have permission to change automatic publication.', 'Forbidden', array( 'response' => 403 ) );
        }
        check_admin_referer( self::ACTION_SAVE );

        $mode = isset( $_POST['lunara_autopublish_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['lunara_autopublish_mode'] ) ) : '';
        if ( in_array( $mode, self::modes(), true ) ) {
            update_option( self::OPTION_MODE, $mode, false );
            if ( self::MODE_OFF !== $mode ) {
                // The floor is set once, on activation or here when it is
                // missing. A change of mode does not move it, so a fresh draft
                // filed during the dry run is eligible when the mode is On.
                self::ensure_floor();
                Lunara_Journal_Publishing::ensure_schedule( true );
            }
        }

        $author = isset( $_POST['lunara_autopublish_author'] ) ? absint( wp_unslash( $_POST['lunara_autopublish_author'] ) ) : 0;
        update_option( self::OPTION_AUTHOR, $author && user_can( $author, 'publish_posts' ) ? $author : 0, false );

        delete_transient( self::PULSE_TRANSIENT );
        wp_safe_redirect( self::admin_page_url( 'saved' ) );
        exit;
    }

    /** Move the floor to the newest Journal entry. */
    public static function admin_move_floor() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'You do not have permission to change automatic publication.', 'Forbidden', array( 'response' => 403 ) );
        }
        check_admin_referer( self::ACTION_FLOOR );
        self::move_floor();
        wp_safe_redirect( self::admin_page_url( 'floor' ) );
        exit;
    }

    private static function admin_page_url( $notice ) {
        $page = class_exists( 'Lunara_Journal_Control_Tower' ) ? Lunara_Journal_Control_Tower::PAGE : 'lunara-control-tower';
        return admin_url( 'admin.php?page=' . $page . '&autopublish=' . sanitize_key( $notice ) );
    }

    /* ------------------------------------------------------------------ */
    /* Public pulse                                                        */
    /* ------------------------------------------------------------------ */

    public static function register_routes() {
        register_rest_route( 'lunara/v1', '/journal/pulse', array(
            'methods'             => 'GET',
            'callback'            => array( __CLASS__, 'rest_pulse' ),
            'permission_callback' => '__return_true',
        ) );
    }

    /** Public and read-only. Numbers, times and codes. Nothing else. */
    public static function rest_pulse() {
        $data = get_transient( self::PULSE_TRANSIENT );
        if ( ! is_array( $data ) ) {
            $data = self::pulse();
            set_transient( self::PULSE_TRANSIENT, $data, self::PULSE_TTL );
        }
        $response = rest_ensure_response( $data );
        $response->header( 'Cache-Control', 'public, max-age=' . self::PULSE_TTL );
        return $response;
    }

    /**
     * Build the pulse. Other plugins add their part through the
     * `lunara_journal_pulse` filter. What leaves here is cut back to the
     * known keys, so a filter cannot leak a title, a name, a link or a message.
     *
     * @param DateTimeImmutable|null $now Worker clock.
     * @return array<string,mixed>
     */
    public static function pulse( $now = null ) {
        $now   = $now instanceof DateTimeImmutable ? $now : Lunara_Journal_Publishing::now();
        $state = self::decide( $now );
        $rows  = self::log_rows();
        $last  = $rows ? $rows[ count( $rows ) - 1 ] : null;
        $next  = wp_next_scheduled( Lunara_Journal_Publishing::HOOK );
        $day   = $now->modify( '-24 hours' );

        $recent = get_posts( array(
            'post_type'      => 'journal',
            'post_status'    => 'draft',
            'posts_per_page' => 50,
            'fields'         => 'ids',
            'date_query'     => array( array( 'column' => 'post_date', 'after' => $day->format( 'Y-m-d H:i:s' ), 'inclusive' => true ) ),
        ) );
        $newest = self::newest_draft_timestamp();

        $data = array(
            'foundation_version'    => self::version_code( defined( 'LUNARA_JOURNAL_FOUNDATION_VERSION' ) ? LUNARA_JOURNAL_FOUNDATION_VERSION : '' ),
            'fields_native'         => true,
            'acf_loaded'            => class_exists( 'ACF', false ) || defined( 'ACF_VERSION' ),
            'autopublish_mode'      => $state['mode'],
            'floor_id'              => null === $state['floor'] ? 0 : (int) $state['floor'],
            'cadence_hold'          => class_exists( 'Lunara_Journal_Cadence' ) ? Lunara_Journal_Cadence::hold_is_on() : true,
            'published_today'       => (int) $state['published_today'],
            'daily_cap'             => (int) $state['policy']['daily_cap'],
            'last_published_at'     => $state['last_published_at'] ? gmdate( 'c', (int) $state['last_published_at'] ) : '',
            'newest_draft_at'       => $newest ? gmdate( 'c', $newest ) : '',
            'drafts_last_24h'       => is_array( $recent ) ? count( $recent ) : 0,
            'filed_last_24h'        => self::filed_since( $day->getTimestamp() ),
            'eligible_now'          => count( $state['eligible'] ) + count( $state['rehearsed'] ),
            'next_allowed_at'       => $state['next_allowed_at'] ? gmdate( 'c', (int) $state['next_allowed_at'] ) : '',
            'last_decision'         => array(
                'decision' => is_array( $last ) ? $last['decision'] : '',
                'reasons'  => is_array( $last ) ? $last['reasons'] : array(),
            ),
            'delivery_next_run_at'  => $next ? gmdate( 'c', (int) $next ) : '',
        );

        return self::public_pulse( $data, apply_filters( 'lunara_journal_pulse', $data ) );
    }

    /** Keep Foundation's own values and the one contracted `dispatch` part. */
    private static function public_pulse( array $data, $filtered ) {
        $dispatch = self::dispatch_part( is_array( $filtered ) && isset( $filtered['dispatch'] ) ? $filtered['dispatch'] : null );
        if ( null !== $dispatch ) {
            $data['dispatch'] = $dispatch;
        }
        return $data;
    }

    /** Dispatch's part of the pulse, read through the filter. Null when Dispatch adds none. */
    private static function dispatch_pulse() {
        $filtered = apply_filters( 'lunara_journal_pulse', array() );
        return self::dispatch_part( is_array( $filtered ) && isset( $filtered['dispatch'] ) ? $filtered['dispatch'] : null );
    }

    private static function dispatch_part( $part ) {
        if ( ! is_array( $part ) ) {
            return null;
        }
        $last_run = Lunara_Journal_Publishing::gmt_timestamp( isset( $part['last_run_at'] ) ? $part['last_run_at'] : '' );
        return array(
            'version'         => self::version_code( isset( $part['version'] ) ? $part['version'] : '' ),
            'enabled'         => ! empty( $part['enabled'] ),
            'last_run_at'     => $last_run ? gmdate( 'c', $last_run ) : '',
            'last_run_status' => self::code( isset( $part['last_run_status'] ) ? $part['last_run_status'] : '' ),
            'last_error_code' => self::code( isset( $part['last_error_code'] ) ? $part['last_error_code'] : '' ),
            'drafts_today'    => isset( $part['drafts_today'] ) ? max( 0, (int) $part['drafts_today'] ) : 0,
        );
    }

    /**
     * Journal entries Dispatch filed since a moment, in any status. A filed
     * draft that is public by now still counts, so a working day does not
     * read as a day with no draft.
     *
     * @param int $cutoff Unix time.
     * @return int
     */
    private static function filed_since( $cutoff ) {
        $posts = get_posts( array(
            'post_type'        => 'journal',
            'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
            'posts_per_page'   => 50,
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'meta_key'         => self::META_RUN_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded to the newest entries, and the pulse is cached.
            'suppress_filters' => true,
        ) );
        $count = 0;
        foreach ( is_array( $posts ) ? $posts : array() as $post ) {
            if ( is_object( $post ) && Lunara_Journal_Publishing::gmt_timestamp( get_post_meta( $post->ID, '_lunara_journal_generated_at_gmt', true ) ) >= (int) $cutoff ) {
                $count++;
            }
        }
        return $count;
    }

    private static function newest_draft_timestamp() {
        $posts = get_posts( array( 'post_type' => 'journal', 'post_status' => 'draft', 'posts_per_page' => 1, 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true ) );
        $post  = is_array( $posts ) && ! empty( $posts ) ? reset( $posts ) : null;
        return is_object( $post ) ? self::draft_timestamp( $post ) : 0;
    }

    /* ------------------------------------------------------------------ */
    /* Small helpers                                                       */
    /* ------------------------------------------------------------------ */

    private static function truthy( $value ) {
        return in_array( $value, array( true, 1, '1', 'true', 'yes', 'on' ), true );
    }

    /** A short machine code: lower-case letters, digits and underscores. */
    private static function code( $value ) {
        $value = is_scalar( $value ) ? strtolower( (string) $value ) : '';
        return substr( trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $value ), '_' ), 0, 60 );
    }

    /** @return string[] */
    private static function codes( $values ) {
        $codes = array();
        foreach ( is_array( $values ) ? $values : array() as $value ) {
            $code = self::code( $value );
            if ( '' !== $code ) {
                $codes[] = $code;
            }
        }
        return array_values( array_unique( $codes ) );
    }

    private static function version_code( $value ) {
        return substr( (string) preg_replace( '/[^0-9A-Za-z.\-]/', '', is_scalar( $value ) ? (string) $value : '' ), 0, 20 );
    }

    private static function text( $value, $limit ) {
        $text = sanitize_text_field( is_scalar( $value ) ? (string) $value : '' );
        if ( function_exists( 'mb_substr' ) ) {
            return (string) mb_substr( $text, 0, (int) $limit );
        }
        return substr( $text, 0, (int) $limit );
    }

    private static function local_time( $timestamp, DateTimeImmutable $now ) {
        return $now->setTimestamp( (int) $timestamp )->format( 'Y-m-d H:i' );
    }
}
