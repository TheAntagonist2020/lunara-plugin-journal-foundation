<?php
/**
 * Native Classic Editor box for the Journal editorial fields.
 *
 * The box is drawn from the Lunara_Journal_Fields schema. It is private admin
 * UI. It saves only when its own form was posted, because the bridge, the
 * Journal Desk and the delivery worker also save Journal entries, with no form.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/class-lunara-journal-fields.php';

final class Lunara_Journal_Meta_Box {
    const BOX_ID            = 'lunara_journal_editorial';
    const PROVENANCE_BOX_ID = 'lunara_journal_provenance';
    const NONCE_NAME        = 'lunara_journal_meta_box_nonce';
    const NONCE_ACTION      = 'lunara_journal_meta_box_save';
    const FIELD_KEY         = 'lunara_journal_fields';
    const SOURCES_MARKER    = '_sources_present';
    const SECTION_SHOWN     = '_primary_section_shown';
    const ASSET_HANDLE      = 'lunara-journal-meta-box';

    public static function bootstrap() {
        add_action( 'add_meta_boxes_' . Lunara_Journal_Fields::POST_TYPE, array( __CLASS__, 'register' ) );
        add_action( 'save_post_' . Lunara_Journal_Fields::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
    }

    public static function register() {
        add_meta_box(
            self::BOX_ID,
            'LUNARA FILM Journal Editorial Control',
            array( __CLASS__, 'render' ),
            Lunara_Journal_Fields::POST_TYPE,
            'normal',
            'high'
        );
        add_meta_box(
            self::PROVENANCE_BOX_ID,
            'LUNARA FILM Journal Control Plane Provenance',
            array( __CLASS__, 'render_provenance' ),
            Lunara_Journal_Fields::POST_TYPE,
            'side',
            'default'
        );
        // The raw custom fields box would list every Journal meta row.
        remove_meta_box( 'postcustom', Lunara_Journal_Fields::POST_TYPE, 'normal' );
    }

    /**
     * Load the box assets on the Journal edit screens only.
     *
     * @param string $hook Current admin page hook.
     */
    public static function enqueue_assets( $hook ) {
        if ( ! in_array( (string) $hook, array( 'post.php', 'post-new.php' ), true ) || ! defined( 'LUNARA_JOURNAL_FOUNDATION_FILE' ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! is_object( $screen ) || ! isset( $screen->post_type ) || Lunara_Journal_Fields::POST_TYPE !== $screen->post_type ) {
            return;
        }
        $version = defined( 'LUNARA_JOURNAL_FOUNDATION_VERSION' ) ? LUNARA_JOURNAL_FOUNDATION_VERSION : false;
        wp_enqueue_style(
            self::ASSET_HANDLE,
            plugins_url( 'assets/admin/journal-meta-box.css', LUNARA_JOURNAL_FOUNDATION_FILE ),
            array(),
            $version
        );
        wp_enqueue_script(
            self::ASSET_HANDLE,
            plugins_url( 'assets/admin/journal-meta-box.js', LUNARA_JOURNAL_FOUNDATION_FILE ),
            array(),
            $version,
            true
        );
    }

    /**
     * Draw the editorial box.
     *
     * @param WP_Post $post Entry being edited.
     */
    public static function render( $post ) {
        $post_id = (int) $post->ID;
        $by_tab  = array();
        foreach ( Lunara_Journal_Fields::schema() as $name => $field ) {
            $by_tab[ $field['tab'] ][ $name ] = $field;
        }

        wp_nonce_field( self::NONCE_ACTION . '_' . $post_id, self::NONCE_NAME );

        echo '<div class="lunara-jmb" data-lunara-jmb>';
        echo '<div class="lunara-jmb__tabs" role="tablist" aria-label="Journal field groups">';
        foreach ( Lunara_Journal_Fields::tabs() as $tab_id => $tab_label ) {
            printf(
                '<button type="button" class="lunara-jmb__tab" role="tab" id="lunara-jmb-tab-%1$s" aria-controls="lunara-jmb-panel-%1$s" data-lunara-jmb-tab="%1$s">%2$s</button>',
                esc_attr( $tab_id ),
                esc_html( $tab_label )
            );
        }
        echo '</div>';

        foreach ( Lunara_Journal_Fields::tabs() as $tab_id => $tab_label ) {
            printf(
                '<section class="lunara-jmb__panel" role="tabpanel" id="lunara-jmb-panel-%1$s" aria-labelledby="lunara-jmb-tab-%1$s" data-lunara-jmb-panel="%1$s">',
                esc_attr( $tab_id )
            );
            echo '<h3 class="lunara-jmb__panel-title">' . esc_html( $tab_label ) . '</h3>';
            echo '<div class="lunara-jmb__fields">';
            foreach ( isset( $by_tab[ $tab_id ] ) ? $by_tab[ $tab_id ] : array() as $name => $field ) {
                self::render_field( $post_id, $name, $field );
            }
            echo '</div></section>';
        }
        echo '</div>';
    }

    /**
     * Draw the read-only Control Plane provenance of the entry.
     *
     * @param WP_Post $post Entry being edited.
     */
    public static function render_provenance( $post ) {
        $rows = array(
            '_lunara_journal_config_version'   => 'Configuration Version',
            '_lunara_journal_prompt_version'   => 'Prompt Version',
            '_lunara_journal_initial_provider' => 'Initial Provider',
            '_lunara_journal_initial_model'    => 'Initial Model',
            '_lunara_journal_generated_at_gmt' => 'Generated At GMT',
        );
        echo '<dl class="lunara-jmb__provenance">';
        foreach ( $rows as $key => $label ) {
            $value = get_post_meta( (int) $post->ID, $key, true );
            $value = is_scalar( $value ) ? trim( (string) $value ) : '';
            echo '<dt>' . esc_html( $label ) . '</dt>';
            echo '<dd>' . esc_html( '' !== $value ? $value : 'Not recorded' ) . '</dd>';
        }
        echo '</dl>';
    }

    private static function render_field( $post_id, $name, array $field ) {
        if ( 'sources' === $field['type'] ) {
            self::render_sources( $post_id, $field );
            return;
        }

        $stored = Lunara_Journal_Fields::get( $post_id, $name );
        $id     = 'lunara-jmb-' . $name;
        $input  = self::FIELD_KEY . '[' . $name . ']';

        if ( ! empty( $field['readonly'] ) ) {
            self::render_readonly( $field, $stored );
            return;
        }

        echo '<div class="lunara-jmb__field lunara-jmb__field--' . esc_attr( $field['type'] ) . '">';

        if ( 'boolean' === $field['type'] ) {
            echo '<input type="hidden" name="' . esc_attr( $input ) . '" value="0" />';
            echo '<label class="lunara-jmb__check" for="' . esc_attr( $id ) . '">';
            echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '" value="1"' . ( self::truthy( $stored ) ? ' checked="checked"' : '' ) . ' /> ';
            echo esc_html( $field['label'] ) . '</label>';
            self::render_instructions( $field );
            echo '</div>';
            return;
        }

        echo '<label class="lunara-jmb__label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label>';

        if ( 'taxonomy' === $field['type'] ) {
            $shown = self::shown_section( $post_id );
            echo '<input type="hidden" name="' . esc_attr( self::FIELD_KEY . '[' . self::SECTION_SHOWN . ']' ) . '" value="' . esc_attr( (string) $shown ) . '" />';
            self::render_select( $id, $input, self::section_choices(), (string) ( $shown ? $shown : '' ), true );
        } elseif ( 'select' === $field['type'] ) {
            $value = is_scalar( $stored ) ? (string) $stored : '';
            if ( '' === $value && empty( $field['allow_null'] ) ) {
                $value = (string) $field['default'];
            }
            $choices = $field['choices'];
            if ( '' !== $value && ! isset( $choices[ $value ] ) ) {
                // Keep a stored value the list does not name, so a save cannot change it.
                $choices[ $value ] = $value;
            }
            self::render_select( $id, $input, $choices, $value, ! empty( $field['allow_null'] ) );
        } elseif ( 'textarea' === $field['type'] ) {
            printf(
                '<textarea class="widefat" id="%1$s" name="%2$s" rows="%3$d"%4$s>%5$s</textarea>',
                esc_attr( $id ),
                esc_attr( $input ),
                isset( $field['rows'] ) ? (int) $field['rows'] : 3,
                isset( $field['maxlength'] ) ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
                esc_textarea( self::display_string( $stored, "\n" ) )
            );
        } else {
            // Plain text inputs on purpose. A url or number input makes the
            // browser refuse the whole post form when a stored value does not
            // fit, and it cannot say so while the field sits in a hidden tab.
            // The save handler checks the value instead.
            $modes       = array( 'number' => 'numeric', 'url' => 'url' );
            $attributes  = isset( $field['maxlength'] ) ? ' maxlength="' . (int) $field['maxlength'] . '"' : '';
            $attributes .= isset( $modes[ $field['type'] ] ) ? ' inputmode="' . $modes[ $field['type'] ] . '"' : '';
            $attributes .= 'datetime' === $field['type'] ? ' placeholder="YYYY-MM-DD HH:MM:SS"' : '';
            $attributes .= 'number' === $field['type'] && isset( $field['min'], $field['max'] ) ? ' placeholder="' . (int) $field['min'] . ' to ' . (int) $field['max'] . '"' : '';
            printf(
                '<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s"%4$s />',
                esc_attr( $id ),
                esc_attr( $input ),
                esc_attr( self::display_string( $stored, ', ' ) ),
                $attributes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers and fixed text above.
            );
        }

        self::render_instructions( $field );
        echo '</div>';
    }

    private static function render_readonly( array $field, $stored ) {
        $value = self::display_string( $stored, "\n" );
        if ( 'select' === $field['type'] && isset( $field['choices'][ $value ] ) ) {
            $value = $field['choices'][ $value ];
        }
        $block = 'textarea' === $field['type'];
        echo '<div class="lunara-jmb__field lunara-jmb__field--readonly' . ( $block ? ' lunara-jmb__field--textarea' : '' ) . '">';
        echo '<span class="lunara-jmb__label">' . esc_html( $field['label'] ) . ' <span class="lunara-jmb__badge">Read only</span></span>';
        if ( '' === trim( $value ) ) {
            echo '<div class="lunara-jmb__readonly lunara-jmb__readonly--empty">Not set</div>';
        } elseif ( $block ) {
            echo '<pre class="lunara-jmb__readonly lunara-jmb__readonly--block">' . esc_html( $value ) . '</pre>';
        } else {
            echo '<div class="lunara-jmb__readonly">' . esc_html( $value ) . '</div>';
        }
        self::render_instructions( $field );
        echo '</div>';
    }

    private static function render_instructions( array $field ) {
        if ( ! empty( $field['instructions'] ) ) {
            echo '<p class="description">' . esc_html( $field['instructions'] ) . '</p>';
        }
    }

    private static function render_select( $id, $input, array $choices, $value, $allow_null ) {
        echo '<select class="widefat" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '">';
        if ( $allow_null ) {
            echo '<option value="">' . esc_html( 'None' ) . '</option>';
        }
        foreach ( $choices as $choice => $label ) {
            printf(
                '<option value="%1$s"%2$s>%3$s</option>',
                esc_attr( (string) $choice ),
                (string) $choice === (string) $value ? ' selected="selected"' : '',
                esc_html( (string) $label )
            );
        }
        echo '</select>';
    }

    private static function render_sources( $post_id, array $field ) {
        $rows  = Lunara_Journal_Fields::get( $post_id, Lunara_Journal_Fields::SOURCES );
        $limit = max( Lunara_Journal_Fields::MAX_SOURCE_ROWS, count( $rows ) );

        echo '<div class="lunara-jmb__field lunara-jmb__field--sources" data-lunara-jmb-sources data-max-rows="' . (int) $limit . '">';
        echo '<input type="hidden" name="' . esc_attr( self::FIELD_KEY . '[' . self::SOURCES_MARKER . ']' ) . '" value="1" />';
        self::render_instructions( $field );
        echo '<div class="lunara-jmb__source-rows" data-lunara-jmb-source-rows>';
        foreach ( array_values( $rows ) as $index => $row ) {
            self::render_source_row( (string) $index, $row );
        }
        echo '</div>';
        echo '<p class="lunara-jmb__source-actions">';
        echo '<button type="button" class="button" data-lunara-jmb-add-source>Add Source</button> ';
        echo '<span class="description">Up to ' . (int) Lunara_Journal_Fields::MAX_SOURCE_ROWS . ' sources. Empty rows are not saved.</span>';
        echo '</p>';
        // The browser does not submit template content. The script copies it.
        echo '<template data-lunara-jmb-source-template>';
        self::render_source_row( '__INDEX__', array() );
        echo '</template>';
        echo '</div>';
    }

    private static function render_source_row( $index, array $row ) {
        $base    = self::FIELD_KEY . '[' . Lunara_Journal_Fields::SOURCES . '][' . $index . ']';
        $id_base = 'lunara-jmb-source-' . $index . '-';
        $number  = ctype_digit( (string) $index ) ? (string) ( (int) $index + 1 ) : '';

        echo '<fieldset class="lunara-jmb__source" data-lunara-jmb-source>';
        echo '<legend>Source <span data-lunara-jmb-source-number>' . esc_html( $number ) . '</span></legend>';
        echo '<div class="lunara-jmb__source-grid">';
        foreach ( Lunara_Journal_Fields::source_sub_fields() as $sub_name => $sub_field ) {
            $value = isset( $row[ $sub_name ] ) && is_scalar( $row[ $sub_name ] ) ? (string) $row[ $sub_name ] : '';
            $id    = $id_base . $sub_name;
            $input = $base . '[' . $sub_name . ']';
            echo '<div class="lunara-jmb__source-field lunara-jmb__source-field--' . esc_attr( $sub_name ) . '">';
            echo '<label class="lunara-jmb__label" for="' . esc_attr( $id ) . '">' . esc_html( $sub_field['label'] ) . '</label>';
            if ( 'select' === $sub_field['type'] ) {
                $choices = $sub_field['choices'];
                if ( '' === $value ) {
                    $value = (string) $sub_field['default'];
                }
                if ( ! isset( $choices[ $value ] ) ) {
                    $choices[ $value ] = $value;
                }
                self::render_select( $id, $input, $choices, $value, false );
            } elseif ( 'textarea' === $sub_field['type'] ) {
                echo '<textarea class="widefat" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '">' . esc_textarea( $value ) . '</textarea>';
            } else {
                printf(
                    '<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s"%4$s />',
                    esc_attr( $id ),
                    esc_attr( $input ),
                    esc_attr( $value ),
                    'datetime' === $sub_field['type'] ? ' placeholder="YYYY-MM-DD HH:MM:SS"' : ( 'url' === $sub_field['type'] ? ' inputmode="url"' : '' )
                );
            }
            echo '</div>';
        }
        echo '</div>';
        echo '<button type="button" class="button-link button-link-delete" data-lunara-jmb-remove-source>Remove source</button>';
        echo '</fieldset>';
    }

    /**
     * Save the box.
     *
     * @param int          $post_id Post ID.
     * @param WP_Post|null $post    Post object. Unused.
     */
    public static function save( $post_id, $post = null ) {
        unset( $post );
        $post_id = (int) $post_id;

        // wp_update_post() from the bridge, the Desk or the delivery worker
        // fires this hook with no form. Then there is nothing to save, and
        // every stored value must stay as it is.
        if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! is_string( $_POST[ self::NONCE_NAME ] ) ) {
            return;
        }
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }
        if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
            return;
        }
        if ( Lunara_Journal_Fields::POST_TYPE !== get_post_type( $post_id ) ) {
            return;
        }
        $nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) );
        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . '_' . $post_id ) ) {
            return;
        }
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Each value is sanitized by type below, then by the shared field sanitizer.
        $submitted = isset( $_POST[ self::FIELD_KEY ] ) && is_array( $_POST[ self::FIELD_KEY ] )
            ? wp_unslash( $_POST[ self::FIELD_KEY ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            : array();

        foreach ( Lunara_Journal_Fields::schema() as $name => $field ) {
            if ( ! empty( $field['readonly'] ) || 'taxonomy' === $field['type'] ) {
                continue;
            }
            if ( 'sources' === $field['type'] ) {
                self::save_sources( $post_id, $submitted );
                continue;
            }
            if ( ! array_key_exists( $name, $submitted ) ) {
                continue;
            }
            self::save_field( $post_id, $name, $field, $submitted[ $name ] );
        }

        self::save_section( $post_id, $submitted );
    }

    private static function save_field( $post_id, $name, array $field, $raw ) {
        if ( is_array( $raw ) || is_object( $raw ) ) {
            return;
        }
        $raw    = (string) $raw;
        $stored = Lunara_Journal_Fields::get( $post_id, $name );

        if ( 'boolean' === $field['type'] ) {
            $value = self::truthy( $raw ) ? 1 : 0;
            if ( self::truthy( $stored ) !== (bool) $value ) {
                Lunara_Journal_Fields::set( $post_id, $name, Lunara_Journal_Fields::sanitize( $name, $value ) );
            }
            return;
        }

        // A field that already holds a list keeps holding a list.
        if ( is_array( $stored ) && in_array( $field['type'], array( 'text', 'textarea' ), true ) ) {
            $parts = 'textarea' === $field['type'] ? preg_split( '/\R/', $raw ) : explode( ',', $raw );
            $list  = array();
            foreach ( is_array( $parts ) ? $parts : array() as $part ) {
                $part = sanitize_text_field( $part );
                if ( '' !== $part ) {
                    $list[] = $part;
                }
            }
            $list = Lunara_Journal_Fields::sanitize( $name, $list );
            if ( $list !== self::scalar_list( $stored ) ) {
                Lunara_Journal_Fields::set( $post_id, $name, wp_slash( $list ) );
            }
            return;
        }

        $value = self::coerce( $field, $raw );
        if ( null === $value ) {
            return;
        }
        $value = (string) Lunara_Journal_Fields::sanitize( $name, $value );
        if ( is_scalar( $stored ) && (string) $stored === $value ) {
            return;
        }
        Lunara_Journal_Fields::set( $post_id, $name, wp_slash( $value ) );
    }

    /**
     * Shape one posted value by field type.
     *
     * @param array  $field Field definition.
     * @param string $raw   Posted, unslashed value.
     * @return string|null The value to store, or null to leave the field alone.
     */
    private static function coerce( array $field, $raw ) {
        switch ( $field['type'] ) {
            case 'select':
                $value = sanitize_key( $raw );
                if ( '' === $value ) {
                    return ! empty( $field['allow_null'] ) ? '' : null;
                }
                return isset( $field['choices'][ $value ] ) ? $value : null;

            case 'number':
                $raw = trim( $raw );
                if ( '' === $raw ) {
                    return '';
                }
                if ( 1 !== preg_match( '/^\d+$/', $raw ) ) {
                    return null;
                }
                $number = (int) $raw;
                if ( ( isset( $field['min'] ) && $number < (int) $field['min'] ) || ( isset( $field['max'] ) && $number > (int) $field['max'] ) ) {
                    return null;
                }
                return (string) $number;

            case 'datetime':
                $raw = trim( $raw );
                if ( '' === $raw ) {
                    return '';
                }
                if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(?::(\d{2}))?)?$/', $raw, $parts ) ) {
                    return null;
                }
                return $parts[1] . ' ' . ( isset( $parts[2] ) ? $parts[2] : '00:00' ) . ':' . ( isset( $parts[3] ) ? $parts[3] : '00' );

            case 'url':
                return esc_url_raw( trim( $raw ) );

            // A length limit is a hint in the browser only. The bridge may have
            // stored a longer value, and a save here must not cut it.
            case 'textarea':
                return sanitize_textarea_field( $raw );

            default:
                return sanitize_text_field( $raw );
        }
    }

    private static function save_sources( $post_id, array $submitted ) {
        // Without the marker the Sources tab was not part of the form.
        if ( empty( $submitted[ self::SOURCES_MARKER ] ) ) {
            return;
        }
        $posted = isset( $submitted[ Lunara_Journal_Fields::SOURCES ] ) && is_array( $submitted[ Lunara_Journal_Fields::SOURCES ] )
            ? array_values( $submitted[ Lunara_Journal_Fields::SOURCES ] )
            : array();
        $stored = Lunara_Journal_Fields::get( $post_id, Lunara_Journal_Fields::SOURCES );
        $limit  = max( Lunara_Journal_Fields::MAX_SOURCE_ROWS, count( $stored ) );

        $sub_fields  = Lunara_Journal_Fields::source_sub_fields();
        $reliability = $sub_fields['source_reliability'];
        $rows        = array();
        foreach ( Lunara_Journal_Fields::sanitize( Lunara_Journal_Fields::SOURCES, $posted ) as $row ) {
            if ( ! isset( $reliability['choices'][ $row['source_reliability'] ] ) ) {
                $row['source_reliability'] = $reliability['default'];
            }
            $content = $row;
            unset( $content['source_reliability'] );
            if ( '' === implode( '', $content ) ) {
                continue;
            }
            $rows[] = $row;
            if ( count( $rows ) >= $limit ) {
                break;
            }
        }

        if ( self::comparable_rows( $rows ) === self::comparable_rows( $stored ) ) {
            return;
        }
        Lunara_Journal_Fields::set( $post_id, Lunara_Journal_Fields::SOURCES, wp_slash( $rows ) );
    }

    /**
     * Keep the journal_section term and the journal_primary_section meta equal.
     *
     * When the editor changed the select, the select decides and the entry
     * gets that one section. When the select was left alone, the Journal
     * Sections box decides and the meta follows it.
     */
    private static function save_section( $post_id, array $submitted ) {
        $name     = 'journal_primary_section';
        $taxonomy = Lunara_Journal_Fields::TAX_SECTION;
        if ( ! array_key_exists( $name, $submitted ) || ! is_scalar( $submitted[ $name ] ) || ! taxonomy_exists( $taxonomy ) ) {
            return;
        }
        $taxonomy_object = get_taxonomy( $taxonomy );
        if ( is_object( $taxonomy_object ) && isset( $taxonomy_object->cap->assign_terms ) && ! current_user_can( $taxonomy_object->cap->assign_terms ) ) {
            return;
        }

        $chosen = absint( $submitted[ $name ] );
        if ( $chosen && ! term_exists( $chosen, $taxonomy ) ) {
            return;
        }
        $shown = isset( $submitted[ self::SECTION_SHOWN ] ) && is_scalar( $submitted[ self::SECTION_SHOWN ] )
            ? absint( $submitted[ self::SECTION_SHOWN ] )
            : -1;

        if ( $chosen !== $shown ) {
            $set = wp_set_object_terms( $post_id, $chosen ? array( $chosen ) : array(), $taxonomy, false );
            if ( is_wp_error( $set ) ) {
                return;
            }
            $primary = $chosen;
        } else {
            $primary = self::shown_section( $post_id );
        }

        $stored = Lunara_Journal_Fields::get( $post_id, $name );
        $value  = $primary ? (string) $primary : '';
        if ( is_scalar( $stored ) && (string) $stored === $value ) {
            return;
        }
        Lunara_Journal_Fields::set( $post_id, $name, $value );
    }

    /**
     * The section the select shows: an assigned term, the stored one first.
     *
     * @return int Term ID, or 0 when the entry has no section.
     */
    private static function shown_section( $post_id ) {
        $assigned = taxonomy_exists( Lunara_Journal_Fields::TAX_SECTION )
            ? wp_get_object_terms( $post_id, Lunara_Journal_Fields::TAX_SECTION, array( 'fields' => 'ids' ) )
            : array();
        $assigned = is_array( $assigned ) ? array_values( array_map( 'intval', $assigned ) ) : array();
        if ( ! $assigned ) {
            return 0;
        }
        $stored = Lunara_Journal_Fields::get( $post_id, 'journal_primary_section' );
        $stored = is_scalar( $stored ) ? absint( $stored ) : 0;
        return in_array( $stored, $assigned, true ) ? $stored : $assigned[0];
    }

    /** @return array<int,string> Section term ID => name. */
    private static function section_choices() {
        $terms = taxonomy_exists( Lunara_Journal_Fields::TAX_SECTION )
            ? get_terms( array( 'taxonomy' => Lunara_Journal_Fields::TAX_SECTION, 'hide_empty' => false ) )
            : array();
        $choices = array();
        foreach ( is_array( $terms ) ? $terms : array() as $term ) {
            if ( is_object( $term ) && isset( $term->term_id, $term->name ) ) {
                $choices[ (int) $term->term_id ] = (string) $term->name;
            }
        }
        return $choices;
    }

    /** Join a stored value for display. Lists are joined, never printed as "Array". */
    private static function display_string( $value, $glue ) {
        if ( is_array( $value ) ) {
            return implode( $glue, self::scalar_list( $value ) );
        }
        return is_scalar( $value ) ? (string) $value : '';
    }

    /** @return string[] The scalar entries of a stored list, as strings. */
    private static function scalar_list( array $value ) {
        $list = array();
        foreach ( $value as $entry ) {
            if ( is_scalar( $entry ) && '' !== trim( (string) $entry ) ) {
                $list[] = (string) $entry;
            }
        }
        return $list;
    }

    /** Rows as strings, so two source lists can be compared whatever their stored shape. */
    private static function comparable_rows( array $rows ) {
        $out = array();
        foreach ( Lunara_Journal_Fields::normalize_source_rows( $rows ) as $row ) {
            $row = array_map( 'strval', $row );
            if ( '' === $row['source_reliability'] ) {
                $row['source_reliability'] = 'unknown';
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function truthy( $value ) {
        return in_array( $value, array( true, 1, '1', 'true', 'yes', 'on' ), true );
    }
}
