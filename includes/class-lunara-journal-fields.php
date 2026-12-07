<?php
/**
 * Native Journal field layer.
 *
 * Every Journal field is plain post meta. This class is the only reader and
 * writer. It never calls a field plugin.
 *
 * Source items have two stored shapes. Older entries hold a row count in
 * journal_source_items plus one meta row per sub-field, named
 * journal_source_items_{i}_{sub}. Newer entries hold one array. get() reads
 * both shapes. set() writes the array shape and removes the old rows.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Lunara_Journal_Fields {
    const POST_TYPE       = 'journal';
    const SOURCES         = 'journal_source_items';
    const TAX_SECTION     = 'journal_section';
    const PRIMARY_SECTION = 'journal_primary_section';

    /** The editor offers this many source rows. */
    const MAX_SOURCE_ROWS = 6;

    /** Upper bound when old rows are assembled from a stored count. */
    const MAX_STORED_ROWS = 50;

    /**
     * Editor tabs, in display order.
     *
     * @return array<string,string> Tab id => label.
     */
    public static function tabs() {
        return array(
            'editorial'    => 'Editorial',
            'sources'      => 'Sources',
            'film_context' => 'Film Context',
            'dispatch'     => 'Dispatch / ChatGPT',
            'seo_social'   => 'SEO / Social',
            'image'        => 'Image',
            'validation'   => 'Validation',
        );
    }

    /**
     * The 40 Journal fields.
     *
     * Types: text, textarea, select, taxonomy, number, url, datetime, boolean,
     * sources. A read-only field is written by the server only.
     *
     * @return array<string,array<string,mixed>> Field name => definition.
     */
    public static function schema() {
        static $schema = null;
        if ( null !== $schema ) {
            return $schema;
        }

        $fields = array(
            // Editorial.
            'journal_kicker' => array(
                'label'        => 'Kicker',
                'type'         => 'text',
                'tab'          => 'editorial',
                'instructions' => 'Small editorial label above the headline. Example: Trailer Watch, Awards Season, Industry Signal.',
                'maxlength'    => 80,
            ),
            'journal_deck' => array(
                'label'        => 'Deck',
                'type'         => 'textarea',
                'tab'          => 'editorial',
                'instructions' => 'One to two sentence reader-facing summary. This should not repeat the headline.',
                'rows'         => 3,
            ),
            self::PRIMARY_SECTION => array(
                'label'        => 'Primary Journal Section',
                'type'         => 'taxonomy',
                'tab'          => 'editorial',
                'taxonomy'     => self::TAX_SECTION,
                'allow_null'   => true,
                'instructions' => 'Choosing a section here also sets the Journal Section of the entry.',
            ),
            'journal_status' => array(
                'label'        => 'Journal Workflow Status',
                'type'         => 'select',
                'tab'          => 'editorial',
                'instructions' => 'Internal editorial workflow status. This never publishes the post by itself.',
                'choices'      => array(
                    'dispatch_generated'   => 'Dispatch Generated',
                    'needs_chatgpt_review' => 'Needs ChatGPT Review',
                    'ready_for_editor'     => 'Ready for Editor',
                    'editor_approved'      => 'Editor Approved',
                    'published'            => 'Published',
                    'held'                 => 'Held',
                    'rejected'             => 'Rejected',
                ),
                'default'      => 'needs_chatgpt_review',
            ),
            'journal_item_type' => array(
                'label'      => 'Journal Item Type',
                'type'       => 'select',
                'tab'        => 'editorial',
                'choices'    => array(
                    'news'               => 'News',
                    'trailer'            => 'Trailer Reaction',
                    'casting_production' => 'Casting & Production',
                    'awards'             => 'Awards Season',
                    'box_office'         => 'Box Office',
                    'streaming'          => 'Streaming',
                    'physical_media'     => 'Physical Media',
                    'tv_streaming'       => 'TV & Streaming',
                    'festival'           => 'Festival',
                    'industry'           => 'Industry',
                    'signal'             => 'Signal',
                ),
                'allow_null' => true,
            ),
            'journal_priority' => array(
                'label'   => 'Priority',
                'type'    => 'select',
                'tab'     => 'editorial',
                'choices' => array(
                    'low'      => 'Low',
                    'normal'   => 'Normal',
                    'high'     => 'High',
                    'breaking' => 'Breaking',
                ),
                'default' => 'normal',
            ),

            // Sources.
            self::SOURCES => array(
                'label'        => 'Source Items',
                'type'         => 'sources',
                'tab'          => 'sources',
                'instructions' => 'Source material used by Dispatch and/or ChatGPT. At least one source URL is required before marking ready.',
            ),

            // Film context.
            'journal_primary_title' => array(
                'label' => 'Primary Film / Series Title',
                'type'  => 'text',
                'tab'   => 'film_context',
            ),
            'journal_primary_year' => array(
                'label' => 'Primary Year',
                'type'  => 'number',
                'tab'   => 'film_context',
                'min'   => 1888,
                'max'   => 2100,
            ),
            'journal_people' => array(
                'label'        => 'People Mentioned',
                'type'         => 'textarea',
                'tab'          => 'film_context',
                'instructions' => 'Directors, actors, executives, craftspeople, or critics involved. One per line is fine.',
                'rows'         => 4,
            ),
            'journal_studios_platforms' => array(
                'label' => 'Studios / Platforms',
                'type'  => 'text',
                'tab'   => 'film_context',
            ),
            'journal_trailer_url' => array(
                'label' => 'Trailer / Video URL',
                'type'  => 'url',
                'tab'   => 'film_context',
            ),

            // Dispatch / ChatGPT.
            'journal_original_dispatch_copy' => array(
                'label'        => 'Original Dispatch Copy',
                'type'         => 'textarea',
                'tab'          => 'dispatch',
                'instructions' => 'Unedited original copy generated by Dispatch before ChatGPT/editorial revision.',
                'rows'         => 8,
            ),
            'journal_editorial_angle' => array(
                'label'        => 'Editorial Angle',
                'type'         => 'textarea',
                'tab'          => 'dispatch',
                'instructions' => 'The concrete reason this is worth publishing on LUNARA FILM.',
                'rows'         => 4,
            ),
            'journal_chatgpt_brief' => array(
                'label'        => 'ChatGPT Brief',
                'type'         => 'textarea',
                'tab'          => 'dispatch',
                'instructions' => 'Instructions to ChatGPT for this item.',
                'rows'         => 4,
            ),
            'journal_chatgpt_revision_notes' => array(
                'label' => 'ChatGPT Revision Notes',
                'type'  => 'textarea',
                'tab'   => 'dispatch',
                'rows'  => 5,
            ),
            'journal_last_ai_reviewed_at' => array(
                'label' => 'Last AI Reviewed At',
                'type'  => 'datetime',
                'tab'   => 'dispatch',
            ),
            'journal_writer_source' => array(
                'label'        => 'Writer Source',
                'type'         => 'select',
                'tab'          => 'dispatch',
                'instructions' => 'Who originated the draft. This is attribution metadata only; it never changes the WordPress author.',
                'choices'      => array(
                    'dispatch' => 'Dispatch Automation',
                    'chatgpt'  => 'ChatGPT',
                    'dalton'   => 'Dalton / Human',
                    'mixed'    => 'Mixed',
                    'unknown'  => 'Unknown',
                ),
                'default'      => 'unknown',
            ),
            'journal_dispatch_actor' => array(
                'label'        => 'Dispatch Actor',
                'type'         => 'text',
                'tab'          => 'dispatch',
                'instructions' => 'Named integration profile that created or converted the draft.',
                'readonly'     => true,
            ),
            'journal_ai_editor' => array(
                'label'        => 'AI Editor',
                'type'         => 'text',
                'tab'          => 'dispatch',
                'instructions' => 'Named integration profile that last revised the draft through the bridge.',
                'readonly'     => true,
            ),
            'journal_human_reviewer' => array(
                'label'        => 'Human Reviewer',
                'type'         => 'text',
                'tab'          => 'dispatch',
                'instructions' => 'Optional name of the human who reviewed the draft before publication.',
            ),
            'journal_last_bridge_actor' => array(
                'label'    => 'Last Bridge Actor',
                'type'     => 'text',
                'tab'      => 'dispatch',
                'readonly' => true,
            ),
            'journal_last_bridge_client' => array(
                'label'    => 'Last Bridge Client',
                'type'     => 'text',
                'tab'      => 'dispatch',
                'readonly' => true,
            ),
            'journal_last_bridge_action' => array(
                'label'    => 'Last Bridge Action',
                'type'     => 'text',
                'tab'      => 'dispatch',
                'readonly' => true,
            ),
            'journal_last_bridge_updated_at' => array(
                'label'    => 'Last Bridge Updated At',
                'type'     => 'datetime',
                'tab'      => 'dispatch',
                'readonly' => true,
            ),
            'journal_bridge_audit_summary' => array(
                'label'    => 'Bridge Audit Summary',
                'type'     => 'textarea',
                'tab'      => 'dispatch',
                'rows'     => 3,
                'readonly' => true,
            ),
            'journal_dispatch_ingested_at' => array(
                'label'    => 'Dispatch Ingested At',
                'type'     => 'datetime',
                'tab'      => 'dispatch',
                'readonly' => true,
            ),
            'journal_dispatch_conversion_notes' => array(
                'label'    => 'Dispatch Conversion Notes',
                'type'     => 'textarea',
                'tab'      => 'dispatch',
                'rows'     => 3,
                'readonly' => true,
            ),

            // SEO / Social.
            'journal_seo_title' => array(
                'label'     => 'SEO Title',
                'type'      => 'text',
                'tab'       => 'seo_social',
                'maxlength' => 70,
            ),
            'journal_seo_description' => array(
                'label'     => 'SEO Description',
                'type'      => 'textarea',
                'tab'       => 'seo_social',
                'rows'      => 3,
                'maxlength' => 180,
            ),
            'journal_social_x' => array(
                'label'     => 'X / Typefully Draft',
                'type'      => 'textarea',
                'tab'       => 'seo_social',
                'rows'      => 4,
                'maxlength' => 280,
            ),
            'journal_social_typefully_notes' => array(
                'label' => 'Typefully Notes',
                'type'  => 'textarea',
                'tab'   => 'seo_social',
                'rows'  => 4,
            ),

            // Image.
            'journal_image_source_url' => array(
                'label' => 'Image Source URL',
                'type'  => 'url',
                'tab'   => 'image',
            ),
            'journal_image_credit' => array(
                'label' => 'Image Credit',
                'type'  => 'text',
                'tab'   => 'image',
            ),
            'journal_image_alt' => array(
                'label' => 'Image Alt Text',
                'type'  => 'text',
                'tab'   => 'image',
            ),

            // Validation.
            'journal_validation_status' => array(
                'label'        => 'Validation Status',
                'type'         => 'select',
                'tab'          => 'validation',
                'instructions' => 'Written by the validator each time the entry is checked.',
                'choices'      => array(
                    'unchecked' => 'Unchecked',
                    'passed'    => 'Passed',
                    'warnings'  => 'Warnings',
                    'errors'    => 'Errors',
                    'failed'    => 'Failed',
                ),
                'default'      => 'unchecked',
                'readonly'     => true,
            ),
            'journal_ready_for_review' => array(
                'label' => 'Ready for Review',
                'type'  => 'boolean',
                'tab'   => 'validation',
            ),
            'journal_bridge_locked' => array(
                'label'        => 'Bridge Locked',
                'type'         => 'boolean',
                'tab'          => 'validation',
                'instructions' => 'When enabled, the ChatGPT bridge refuses updates to this entry.',
            ),
            'journal_bridge_update_count' => array(
                'label'    => 'Bridge Update Count',
                'type'     => 'number',
                'tab'      => 'validation',
                'min'      => 0,
                'readonly' => true,
            ),
            'journal_validation_report' => array(
                'label'    => 'Validation Report',
                'type'     => 'textarea',
                'tab'      => 'validation',
                'rows'     => 8,
                'readonly' => true,
            ),
        );

        $schema = array();
        foreach ( $fields as $name => $field ) {
            $schema[ $name ] = array_merge(
                array(
                    'name'         => $name,
                    'label'        => $name,
                    'type'         => 'text',
                    'tab'          => 'editorial',
                    'instructions' => '',
                    'readonly'     => false,
                    'choices'      => array(),
                    'default'      => '',
                    'allow_null'   => false,
                ),
                $field
            );
        }
        return $schema;
    }

    /**
     * The seven sub-fields of one source row.
     *
     * @return array<string,array<string,mixed>> Sub-field name => definition.
     */
    public static function source_sub_fields() {
        return array(
            'source_headline'     => array( 'label' => 'Source Headline', 'type' => 'text' ),
            'source_publication'  => array( 'label' => 'Publication', 'type' => 'text' ),
            'source_author'       => array( 'label' => 'Author', 'type' => 'text' ),
            'source_url'          => array( 'label' => 'Source URL', 'type' => 'url' ),
            'source_published_at' => array( 'label' => 'Published At', 'type' => 'datetime' ),
            'source_reliability'  => array(
                'label'   => 'Source Reliability',
                'type'    => 'select',
                'choices' => array(
                    'primary'   => 'Primary / Official',
                    'trade'     => 'Trade',
                    'secondary' => 'Secondary',
                    'social'    => 'Social',
                    'unknown'   => 'Unknown',
                ),
                'default' => 'unknown',
            ),
            'source_excerpt'      => array( 'label' => 'Source Excerpt / Notes', 'type' => 'textarea' ),
        );
    }

    /** @return string[] Every field name, in schema order. */
    public static function names() {
        return array_keys( self::schema() );
    }

    /**
     * @param string $name Field name.
     * @return array<string,mixed>|null Definition, or null for an unknown name.
     */
    public static function field( $name ) {
        $schema = self::schema();
        return isset( $schema[ $name ] ) ? $schema[ $name ] : null;
    }

    /** @return bool Whether the field stores a yes/no value. */
    public static function is_boolean( $name ) {
        $field = self::field( $name );
        return null !== $field && 'boolean' === $field['type'];
    }

    public static function mark_published( $new_status, $old_status, $post ) {
        if ( 'publish' !== $new_status || $new_status === $old_status || self::POST_TYPE !== $post->post_type ) {
            return;
        }

        $post_id = (int) $post->ID;
        self::set( $post_id, 'journal_status', 'published' );
        if ( in_array( self::get( $post_id, 'journal_ready_for_review' ), array( true, 1, '1', 'true', 'yes', 'on' ), true ) ) {
            self::set( $post_id, 'journal_ready_for_review', 0 );
        }
    }

    /**
     * Read one field from post meta.
     *
     * Source items always come back as a list of rows with the seven sub-field
     * keys, whatever shape is stored. Every other field comes back as stored.
     *
     * @param int    $post_id Post ID.
     * @param string $name    Field name.
     * @return mixed
     */
    public static function get( $post_id, $name ) {
        $post_id = (int) $post_id;
        $name    = (string) $name;
        if ( $post_id <= 0 || '' === $name ) {
            return self::SOURCES === $name ? array() : '';
        }
        if ( self::SOURCES === $name ) {
            return self::source_rows( $post_id );
        }
        return get_post_meta( $post_id, $name, true );
    }

    /**
     * Write one field to post meta.
     *
     * Like update_post_meta(), this expects slashed data. Source items are
     * written as one array, then the old per-row meta is removed. The primary
     * section also sets the Journal Section term, so the two cannot disagree.
     *
     * @param int    $post_id Post ID.
     * @param string $name    Field name.
     * @param mixed  $value   Value to store.
     * @return mixed The update_post_meta() result, or false when nothing was written.
     */
    public static function set( $post_id, $name, $value ) {
        $post_id = (int) $post_id;
        $name    = (string) $name;
        if ( $post_id <= 0 || '' === $name ) {
            return false;
        }
        if ( self::SOURCES === $name ) {
            // A count or a string is not a source list. Leave the stored rows alone.
            if ( ! is_array( $value ) ) {
                return false;
            }
            $result = update_post_meta( $post_id, self::SOURCES, self::normalize_source_rows( $value ) );
            // The old rows are the only copy until the array is stored. Read
            // the parent key back, and remove them only when it holds the array.
            if ( is_array( get_post_meta( $post_id, self::SOURCES, true ) ) ) {
                self::delete_legacy_source_rows( $post_id );
            }
            return $result;
        }
        if ( self::PRIMARY_SECTION === $name && ! self::sync_section_term( $post_id, $value ) ) {
            return false;
        }
        return update_post_meta( $post_id, $name, $value );
    }

    /**
     * Whether a value names an existing Journal Section term by its ID.
     *
     * @param mixed $value Candidate term ID.
     * @return bool
     */
    public static function is_section_term( $value ) {
        if ( ! is_scalar( $value ) || 1 !== preg_match( '/^[1-9]\d*$/', trim( (string) $value ) ) ) {
            return false;
        }
        return taxonomy_exists( self::TAX_SECTION ) && (bool) term_exists( (int) $value, self::TAX_SECTION );
    }

    /** A Journal Section ID or an explicit empty selection. */
    public static function is_section_selection( $value ) {
        $selection = is_scalar( $value ) ? trim( (string) $value ) : $value;
        return in_array( $selection, array( null, '', '0' ), true ) || self::is_section_term( $selection );
    }

    /**
     * Make the Journal Section term follow a new primary section.
     *
     * An empty value clears the meta and leaves the terms alone. A value that
     * is not a Journal Section term is refused. An entry that already has the
     * section keeps its other sections. Otherwise the entry gets this one
     * section, as the editor select does.
     *
     * @param int   $post_id Post ID.
     * @param mixed $value   Term ID, or an empty value.
     * @return bool False when the meta must not be written.
     */
    private static function sync_section_term( $post_id, $value ) {
        $text = null === $value ? '' : ( is_scalar( $value ) ? trim( (string) $value ) : null );
        if ( '' === $text || '0' === $text ) {
            return true;
        }
        if ( ! self::is_section_term( $value ) ) {
            return false;
        }
        $term_id  = (int) $value;
        $assigned = wp_get_object_terms( $post_id, self::TAX_SECTION, array( 'fields' => 'ids' ) );
        if ( is_array( $assigned ) ) {
            foreach ( $assigned as $term ) {
                if ( $term_id === (int) ( is_object( $term ) && isset( $term->term_id ) ? $term->term_id : $term ) ) {
                    return true;
                }
            }
        }
        return ! is_wp_error( wp_set_object_terms( $post_id, array( $term_id ), self::TAX_SECTION, false ) );
    }

    /**
     * Source rows for a post, from either stored shape.
     *
     * @param int $post_id Post ID.
     * @return array<int,array<string,mixed>>
     */
    public static function source_rows( $post_id ) {
        $post_id = (int) $post_id;
        $stored  = get_post_meta( $post_id, self::SOURCES, true );
        if ( is_array( $stored ) ) {
            return self::normalize_source_rows( $stored );
        }
        if ( ! is_scalar( $stored ) || 1 !== preg_match( '/^\d+$/', (string) $stored ) ) {
            return array();
        }

        // Old shape: the parent key holds the row count.
        $count = min( (int) $stored, self::MAX_STORED_ROWS );
        $rows  = array();
        for ( $index = 0; $index < $count; $index++ ) {
            $row = array();
            foreach ( array_keys( self::source_sub_fields() ) as $sub_field ) {
                $value             = get_post_meta( $post_id, self::SOURCES . '_' . $index . '_' . $sub_field, true );
                $row[ $sub_field ] = is_scalar( $value ) ? $value : '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Shape any source value into a list of rows with the seven sub-field keys.
     *
     * @param mixed $value Stored or submitted value.
     * @return array<int,array<string,mixed>>
     */
    public static function normalize_source_rows( $value ) {
        if ( ! is_array( $value ) ) {
            return array();
        }
        $sub_fields = array_keys( self::source_sub_fields() );
        // One bare row instead of a list of rows.
        if ( array_intersect( $sub_fields, array_keys( $value ) ) ) {
            $value = array( $value );
        }
        $rows = array();
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $row = array();
            foreach ( $sub_fields as $sub_field ) {
                $row[ $sub_field ] = isset( $item[ $sub_field ] ) && is_scalar( $item[ $sub_field ] ) ? $item[ $sub_field ] : '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Sanitize a value for one field.
     *
     * @param string $name  Field name.
     * @param mixed  $value Raw, unslashed value.
     * @return mixed
     */
    public static function sanitize( $name, $value ) {
        if ( self::SOURCES === $name && is_array( $value ) ) {
            $items = array();
            foreach ( $value as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                // A sub-field holds text. Anything else counts as not supplied.
                $item    = array_filter( $item, 'is_scalar' );
                $items[] = array(
                    'source_headline'     => isset( $item['source_headline'] ) ? sanitize_text_field( $item['source_headline'] ) : '',
                    'source_publication'  => isset( $item['source_publication'] ) ? sanitize_text_field( $item['source_publication'] ) : '',
                    'source_author'       => isset( $item['source_author'] ) ? sanitize_text_field( $item['source_author'] ) : '',
                    'source_url'          => isset( $item['source_url'] ) ? esc_url_raw( $item['source_url'] ) : '',
                    'source_published_at' => isset( $item['source_published_at'] ) ? sanitize_text_field( $item['source_published_at'] ) : '',
                    'source_reliability'  => isset( $item['source_reliability'] ) ? sanitize_key( $item['source_reliability'] ) : 'unknown',
                    'source_excerpt'      => isset( $item['source_excerpt'] ) ? sanitize_textarea_field( $item['source_excerpt'] ) : '',
                );
            }
            return $items;
        }

        if ( is_bool( $value ) ) {
            return $value ? 1 : 0;
        }

        if ( is_numeric( $value ) && in_array( $name, array( 'journal_primary_year', 'journal_bridge_update_count', 'journal_ready_for_review', 'journal_bridge_locked' ), true ) ) {
            return absint( $value );
        }

        if ( in_array( $name, array( 'journal_trailer_url', 'journal_image_source_url' ), true ) ) {
            return esc_url_raw( (string) $value );
        }

        if ( is_array( $value ) ) {
            return array_map( 'sanitize_text_field', $value );
        }

        return sanitize_textarea_field( (string) $value );
    }

    /**
     * Register every field as post meta of the Journal post type.
     *
     * The fields are not added to the core REST "meta" object. The plugin
     * never exposed them there; its own bridge routes serve them.
     */
    public static function register_meta() {
        if ( ! function_exists( 'register_post_meta' ) ) {
            return;
        }
        $types = array(
            'number'   => 'integer',
            'taxonomy' => 'integer',
            'boolean'  => 'boolean',
            'sources'  => 'array',
        );
        foreach ( self::schema() as $name => $field ) {
            register_post_meta(
                self::POST_TYPE,
                $name,
                array(
                    'type'          => isset( $types[ $field['type'] ] ) ? $types[ $field['type'] ] : 'string',
                    'description'   => $field['label'],
                    'single'        => true,
                    'show_in_rest'  => false,
                    'auth_callback' => array( __CLASS__, 'auth_callback' ),
                )
            );
        }
    }

    /**
     * Only a user who may edit the entry may edit its fields.
     *
     * @param bool   $allowed   Unused core default.
     * @param string $meta_key  Meta key.
     * @param int    $object_id Post ID.
     * @param int    $user_id   User ID.
     * @return bool
     */
    public static function auth_callback( $allowed, $meta_key, $object_id, $user_id = 0 ) {
        unset( $allowed, $meta_key );
        return $user_id
            ? user_can( (int) $user_id, 'edit_post', (int) $object_id )
            : current_user_can( 'edit_post', (int) $object_id );
    }

    /**
     * Remove the per-row source meta and its reference rows.
     *
     * @param int $post_id Post ID.
     */
    private static function delete_legacy_source_rows( $post_id ) {
        $all_meta = get_post_meta( $post_id );
        if ( ! is_array( $all_meta ) ) {
            return;
        }
        $row_pattern = '/^_?' . preg_quote( self::SOURCES, '/' ) . '_\d+_/';
        foreach ( array_keys( $all_meta ) as $key ) {
            $key = (string) $key;
            if ( '_' . self::SOURCES === $key || 1 === preg_match( $row_pattern, $key ) ) {
                delete_post_meta( $post_id, $key );
            }
        }
    }
}
