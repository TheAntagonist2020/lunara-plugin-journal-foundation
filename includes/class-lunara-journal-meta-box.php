<?php
/**
 * Native Classic Editor box for the Journal editorial fields.
 *
 * The box is drawn from the Lunara_Journal_Fields schema. It is private admin
 * UI. It saves only when its own form was posted, because the bridge, the
 * Journal Desk and the delivery worker also save Journal entries, with no form.
 *
 * The form also carries a digest of what each control showed. A control that
 * comes back as it was drawn, and that the editor did not touch, is left
 * alone. So a save cannot undo a value that the server changed after the page
 * loaded, and an Update with no edit rewrites nothing.
 *
 * One page can save more than once: Preview in the Classic Editor, and every
 * save in the block editor. The digest is from the page load, so the script
 * marks each control the editor changed. A marked control is compared with
 * the stored value, also when it is back to what the page first showed.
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
    const SHOWN_KEY         = '_shown';
    const SOURCES_SHOWN     = '_sources_shown';
    const TOUCHED_KEY       = '_touched';
    const STATUS_SHOWN      = '_post_status_shown';
    const ASSET_HANDLE      = 'lunara-journal-meta-box';
    const NOTICE_PREFIX     = 'lunara_jmb_notice_';
    const NOTICE_SECONDS    = 600;

    /** @var string[] Labels of the fields whose posted value was refused in this save. */
    private static $refused = array();

    public static function bootstrap() {
        add_action( 'add_meta_boxes_' . Lunara_Journal_Fields::POST_TYPE, array( __CLASS__, 'register' ) );
        add_action( 'save_post_' . Lunara_Journal_Fields::POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        // After WordPress has renewed its own nonces at priority 10.
        add_filter( 'wp_refresh_nonces', array( __CLASS__, 'refresh_nonce' ), 11, 2 );
        add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
    }

    /**
     * Renew the box nonce with the nonces of the edit screen.
     *
     * An edit screen can stay open longer than a nonce lives, and the editor
     * can sign in again from it. WordPress then sends new nonces over the
     * heartbeat, and its script writes each one into the field whose id is
     * the key. Without this, the post form would save and the box would not.
     *
     * @param array $response Heartbeat response.
     * @param array $data     Heartbeat data from the browser.
     * @return array
     */
    public static function refresh_nonce( $response, $data = array() ) {
        // WordPress adds "replace" only for a user who may edit the post.
        if ( ! is_array( $response ) || ! isset( $response['wp-refresh-post-nonces']['replace'] ) || ! is_array( $response['wp-refresh-post-nonces']['replace'] ) ) {
            return $response;
        }
        $post_id = is_array( $data ) && isset( $data['wp-refresh-post-nonces']['post_id'] ) && is_scalar( $data['wp-refresh-post-nonces']['post_id'] )
            ? absint( $data['wp-refresh-post-nonces']['post_id'] )
            : 0;
        if ( $post_id && Lunara_Journal_Fields::POST_TYPE === get_post_type( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
            $response['wp-refresh-post-nonces']['replace'][ self::NONCE_NAME ] = wp_create_nonce( self::NONCE_ACTION . '_' . $post_id );
        }
        return $response;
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
        // The post status when the form was drawn. See save().
        echo '<input type="hidden" name="' . esc_attr( self::FIELD_KEY . '[' . self::STATUS_SHOWN . ']' ) . '" value="' . esc_attr( (string) get_post_status( $post_id ) ) . '" />';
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
        if ( class_exists( 'Lunara_Journal_Image_Framing' ) ) {
            echo '<dt>Image Framing</dt>';
            echo '<dd>' . esc_html( Lunara_Journal_Image_Framing::provenance_summary( (int) $post->ID ) ) . '</dd>';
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

        // A stored list is drawn one entry per line, whatever the field type,
        // so an entry that holds a comma stays one entry.
        $is_list = is_array( $stored ) && in_array( $field['type'], array( 'text', 'textarea' ), true );
        $class   = $is_list ? 'textarea' : $field['type'];

        echo '<div class="lunara-jmb__field lunara-jmb__field--' . esc_attr( $class ) . '">';

        if ( 'boolean' === $field['type'] ) {
            self::render_shown( $name, self::truthy( $stored ) ? '1' : '0' );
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
                // An entry that is live and has no stored status is published.
                if ( 'journal_status' === $name && 'publish' === get_post_status( $post_id ) ) {
                    $value = 'published';
                }
            }
            $choices = $field['choices'];
            if ( '' !== $value && ! isset( $choices[ $value ] ) ) {
                // Keep a stored value the list does not name, so a save cannot change it.
                $choices[ $value ] = $value;
            }
            self::render_shown( $name, $value );
            self::render_select( $id, $input, $choices, $value, ! empty( $field['allow_null'] ) );
        } elseif ( 'textarea' === $class ) {
            $text = self::display_string( $stored, "\n" );
            self::render_shown( $name, $text );
            // The line break after the start tag is the one the HTML parser
            // drops. Without it, a stored value that starts with a line break
            // would come back without it and read as an edit.
            printf(
                '<textarea class="widefat" id="%1$s" name="%2$s" rows="%3$d">' . "\n" . '%4$s</textarea>',
                esc_attr( $id ),
                esc_attr( $input ),
                isset( $field['rows'] ) ? (int) $field['rows'] : 3,
                esc_textarea( $text )
            );
            if ( $is_list && 'text' === $field['type'] ) {
                echo '<p class="description">One per line.</p>';
            } elseif ( ! $is_list ) {
                self::render_length_hint( $id, $field );
            }
        } else {
            // Plain text inputs on purpose. A url or number input, or a
            // maxlength, makes the browser refuse the whole post form when a
            // stored value does not fit, and it cannot say so while the field
            // sits in a hidden tab. The save handler checks the value instead.
            $modes       = array( 'number' => 'numeric', 'url' => 'url' );
            $attributes  = '';
            $attributes .= isset( $modes[ $field['type'] ] ) ? ' inputmode="' . $modes[ $field['type'] ] . '"' : '';
            $attributes .= 'datetime' === $field['type'] ? ' placeholder="YYYY-MM-DD HH:MM:SS"' : '';
            $attributes .= 'number' === $field['type'] && isset( $field['min'], $field['max'] ) ? ' placeholder="' . (int) $field['min'] . ' to ' . (int) $field['max'] . '"' : '';
            $text        = self::one_line( self::display_string( $stored, ', ' ) );
            self::render_shown( $name, $text );
            printf(
                '<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s"%4$s />',
                esc_attr( $id ),
                esc_attr( $input ),
                self::exact_attr( $text ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in exact_attr().
                $attributes // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers and fixed text above.
            );
            if ( ! $is_list ) {
                self::render_length_hint( $id, $field );
            }
        }

        self::render_instructions( $field );
        echo '</div>';
    }

    /**
     * Say how long the text should be. This is advice. The browser enforces
     * nothing, and the script adds a live count.
     *
     * @param string $id    ID of the control.
     * @param array  $field Field definition.
     */
    private static function render_length_hint( $id, array $field ) {
        if ( ! isset( $field['maxlength'] ) || (int) $field['maxlength'] < 1 ) {
            return;
        }
        printf(
            '<p class="description lunara-jmb__length" data-lunara-jmb-length="%1$d" data-lunara-jmb-length-for="%2$s">Recommended length: up to %1$d characters.</p>',
            (int) $field['maxlength'],
            esc_attr( $id )
        );
    }

    /**
     * Print the digest of what one control shows.
     *
     * @param string $name Field name.
     * @param string $text The value the browser posts back when nobody edits the control.
     */
    private static function render_shown( $name, $text ) {
        printf(
            '<input type="hidden" name="%1$s" value="%2$s" />',
            esc_attr( self::FIELD_KEY . '[' . self::SHOWN_KEY . '][' . $name . ']' ),
            esc_attr( self::digest( $text ) )
        );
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
                self::exact_attr( (string) $choice ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in exact_attr().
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
        echo '<input type="hidden" name="' . esc_attr( self::FIELD_KEY . '[' . self::SOURCES_SHOWN . ']' ) . '" value="' . esc_attr( self::rows_digest( array_map( array( __CLASS__, 'shown_source_row' ), array_values( $rows ) ) ) ) . '" />';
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
        $row = self::shown_source_row( $row );
        foreach ( Lunara_Journal_Fields::source_sub_fields() as $sub_name => $sub_field ) {
            $value = $row[ $sub_name ];
            $id    = $id_base . $sub_name;
            $input = $base . '[' . $sub_name . ']';
            echo '<div class="lunara-jmb__source-field lunara-jmb__source-field--' . esc_attr( $sub_name ) . '">';
            echo '<label class="lunara-jmb__label" for="' . esc_attr( $id ) . '">' . esc_html( $sub_field['label'] ) . '</label>';
            if ( 'select' === $sub_field['type'] ) {
                $choices = $sub_field['choices'];
                if ( ! isset( $choices[ $value ] ) ) {
                    $choices[ $value ] = $value;
                }
                self::render_select( $id, $input, $choices, $value, false );
            } elseif ( 'textarea' === $sub_field['type'] ) {
                // The parser drops the line break after the start tag. See render_field().
                echo '<textarea class="widefat" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $input ) . '">' . "\n" . esc_textarea( $value ) . '</textarea>';
            } else {
                printf(
                    '<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s"%4$s />',
                    esc_attr( $id ),
                    esc_attr( $input ),
                    self::exact_attr( $value ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in exact_attr().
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
        if ( ! current_user_can( 'edit_post', $post_id ) ) {
            return;
        }

        // Each value is sanitized by type below, then by the shared field sanitizer.
        $submitted = isset( $_POST[ self::FIELD_KEY ] ) && is_array( $_POST[ self::FIELD_KEY ] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked just below.
            ? wp_unslash( $_POST[ self::FIELD_KEY ] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
            : array();

        // The controls the editor changed on this page. The script marks them.
        $touched = isset( $submitted[ self::TOUCHED_KEY ] ) && is_array( $submitted[ self::TOUCHED_KEY ] ) ? $submitted[ self::TOUCHED_KEY ] : array();

        $nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) );
        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . '_' . $post_id ) ) {
            // Nothing of the box is saved. The post form itself may have
            // saved, so the editor would not see that. Say it after the reload.
            if ( $submitted ) {
                self::leave_notice( $post_id, true, self::labels( array_keys( $touched ) ) );
            }
            return;
        }
        self::$refused = array();

        // The form was drawn before the entry went public, and the entry is
        // public now. The publish set the workflow status and cleared the
        // ready flag. The two controls still show the draft, in this request
        // and in every later one from the same page, so they are not saved.
        $drawn_status    = isset( $submitted[ self::STATUS_SHOWN ] ) && is_string( $submitted[ self::STATUS_SHOWN ] ) ? sanitize_key( $submitted[ self::STATUS_SHOWN ] ) : '';
        $drawn_as_draft  = '' !== $drawn_status && 'publish' !== $drawn_status && 'publish' === get_post_status( $post_id );
        $set_by_publish  = array( 'journal_status', 'journal_ready_for_review' );

        foreach ( Lunara_Journal_Fields::schema() as $name => $field ) {
            if ( ! empty( $field['readonly'] ) || 'taxonomy' === $field['type'] ) {
                continue;
            }
            if ( 'sources' === $field['type'] ) {
                self::save_sources( $post_id, $submitted, ! empty( $touched[ $name ] ) );
                continue;
            }
            if ( ! array_key_exists( $name, $submitted ) ) {
                continue;
            }
            if ( $drawn_as_draft && in_array( $name, $set_by_publish, true ) ) {
                continue;
            }
            // A touched control has no digest to match. It is compared with the stored value.
            $shown = empty( $touched[ $name ] ) && isset( $submitted[ self::SHOWN_KEY ] ) && is_array( $submitted[ self::SHOWN_KEY ] ) && isset( $submitted[ self::SHOWN_KEY ][ $name ] ) && is_string( $submitted[ self::SHOWN_KEY ][ $name ] )
                ? $submitted[ self::SHOWN_KEY ][ $name ]
                : '';
            self::save_field( $post_id, $name, $field, $submitted[ $name ], $shown );
        }

        self::save_section( $post_id, $submitted, ! empty( $touched[ Lunara_Journal_Fields::PRIMARY_SECTION ] ) );

        // The message is about the newest save of this user on this entry. A
        // save can come from a page that is not drawn again, as Preview does,
        // so a save with nothing to report also takes an older message away.
        if ( self::$refused ) {
            self::leave_notice( $post_id, false, self::$refused );
            self::$refused = array();
        } else {
            delete_transient( self::notice_key( $post_id ) );
        }
    }

    /**
     * Keep one message for the editor until the edit screen is drawn again.
     *
     * @param int      $post_id Post ID.
     * @param bool     $expired True when the box nonce failed and no field was saved.
     * @param string[] $labels  Labels of the fields the message is about.
     */
    private static function leave_notice( $post_id, $expired, array $labels ) {
        set_transient( self::notice_key( $post_id ), array( 'expired' => (bool) $expired, 'labels' => array_values( array_unique( $labels ) ) ), self::NOTICE_SECONDS );
    }

    private static function notice_key( $post_id ) {
        return self::NOTICE_PREFIX . (int) get_current_user_id() . '_' . (int) $post_id;
    }

    /** @return string[] Labels of the named fields that the box can edit. */
    private static function labels( array $names ) {
        $schema = Lunara_Journal_Fields::schema();
        $labels = array();
        foreach ( $names as $name ) {
            if ( is_string( $name ) && isset( $schema[ $name ] ) && empty( $schema[ $name ]['readonly'] ) ) {
                $labels[] = (string) $schema[ $name ]['label'];
            }
        }
        return $labels;
    }

    /** Show the message a save left for this user and this entry, once. */
    public static function render_notice() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! is_object( $screen ) || ! isset( $screen->post_type ) || Lunara_Journal_Fields::POST_TYPE !== $screen->post_type ) {
            return;
        }
        $post_id = isset( $_GET['post'] ) && is_scalar( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
        if ( ! $post_id ) {
            return;
        }
        $key    = self::notice_key( $post_id );
        $notice = get_transient( $key );
        if ( ! is_array( $notice ) ) {
            return;
        }
        delete_transient( $key );
        $labels = isset( $notice['labels'] ) && is_array( $notice['labels'] ) ? array_filter( array_map( 'strval', $notice['labels'] ) ) : array();
        $list   = $labels ? implode( ', ', $labels ) : '';
        if ( ! empty( $notice['expired'] ) ) {
            $text = 'The Journal Editorial Control box was not saved. This page was open for too long, or you signed in again, and the box could no longer be checked. The title and the text of the entry were saved. '
                . ( '' !== $list ? 'Changes that were lost: ' . $list . '. Make them again on this page and save.' : 'If you changed a field in the box, make the change again on this page and save.' );
        } elseif ( '' !== $list ) {
            $text = 'These Journal fields kept their saved value, because the new value is not one the field can hold: ' . $list . '.';
        } else {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
    }

    /**
     * Save one posted control.
     *
     * @param int    $post_id Post ID.
     * @param string $name    Field name.
     * @param array  $field   Field definition.
     * @param mixed  $raw     Posted, unslashed value.
     * @param string $shown   Digest of what the control showed, or '' when the form sent none.
     */
    private static function save_field( $post_id, $name, array $field, $raw, $shown = '' ) {
        if ( is_array( $raw ) || is_object( $raw ) ) {
            return;
        }
        // A browser posts every line break as CR LF. Store one kind only.
        $raw    = self::newlines( (string) $raw );
        $stored = Lunara_Journal_Fields::get( $post_id, $name );

        // The control came back as it was drawn and the editor did not touch
        // it. Leave the stored value alone, also when the server changed it
        // after the page loaded. A default that was only shown is not written either.
        if ( '' !== $shown && hash_equals( $shown, self::digest( $raw ) ) ) {
            return;
        }

        if ( 'boolean' === $field['type'] ) {
            $value = self::truthy( $raw ) ? 1 : 0;
            if ( self::truthy( $stored ) !== (bool) $value ) {
                Lunara_Journal_Fields::set( $post_id, $name, Lunara_Journal_Fields::sanitize( $name, $value ) );
            }
            return;
        }

        // A field that already holds a list keeps holding a list, one entry per line.
        if ( is_array( $stored ) && in_array( $field['type'], array( 'text', 'textarea' ), true ) ) {
            $list = array();
            foreach ( explode( "\n", $raw ) as $part ) {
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
            // The field cannot hold what was typed. The stored value stays,
            // and the editor is told, unless the control only repeats it.
            if ( '' !== trim( $raw ) && ( ! is_scalar( $stored ) || trim( $raw ) !== trim( (string) $stored ) ) ) {
                self::$refused[] = (string) $field['label'];
            }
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
                $raw = trim( $raw );
                if ( '' === $raw ) {
                    return '';
                }
                // An address WordPress rejects, such as a mistyped scheme, must not blank the stored one.
                $url = esc_url_raw( $raw );
                return '' === $url ? null : $url;

            // A length limit is a hint in the browser only. The bridge may have
            // stored a longer value, and a save here must not cut it.
            case 'textarea':
                return sanitize_textarea_field( $raw );

            default:
                return sanitize_text_field( $raw );
        }
    }

    private static function save_sources( $post_id, array $submitted, $touched = false ) {
        // Without the marker the Sources tab was not part of the form.
        if ( empty( $submitted[ self::SOURCES_MARKER ] ) ) {
            return;
        }
        $posted = isset( $submitted[ Lunara_Journal_Fields::SOURCES ] ) && is_array( $submitted[ Lunara_Journal_Fields::SOURCES ] )
            ? array_values( $submitted[ Lunara_Journal_Fields::SOURCES ] )
            : array();
        // Text as typed, with one kind of line break, and only the seven sub-fields.
        $typed = array();
        foreach ( $posted as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $clean = array();
            foreach ( array_keys( Lunara_Journal_Fields::source_sub_fields() ) as $sub_name ) {
                $clean[ $sub_name ] = isset( $row[ $sub_name ] ) && is_scalar( $row[ $sub_name ] ) ? self::newlines( (string) $row[ $sub_name ] ) : '';
            }
            $typed[] = $clean;
        }
        // The rows came back as they were drawn and the editor did not touch
        // them. Leave the stored rows alone, in whatever shape they are.
        $shown = ! $touched && isset( $submitted[ self::SOURCES_SHOWN ] ) && is_string( $submitted[ self::SOURCES_SHOWN ] ) ? $submitted[ self::SOURCES_SHOWN ] : '';
        if ( '' !== $shown && hash_equals( $shown, self::rows_digest( $typed ) ) ) {
            return;
        }
        $posted = $typed;

        $stored = Lunara_Journal_Fields::get( $post_id, Lunara_Journal_Fields::SOURCES );
        $limit  = max( Lunara_Journal_Fields::MAX_SOURCE_ROWS, count( $stored ) );

        $sub_fields  = Lunara_Journal_Fields::source_sub_fields();
        $reliability = $sub_fields['source_reliability'];

        // A row that came back exactly as a stored row is drawn keeps every
        // stored cell. Only a row the editor changed or added is cleaned. So
        // one edited cell cannot rewrite the rows next to it.
        $drawn  = array();
        $in_use = array();
        foreach ( $stored as $stored_row ) {
            $drawn[ self::rows_digest( array( self::shown_source_row( $stored_row ) ) ) ][] = $stored_row;
            $in_use[] = isset( $stored_row['source_reliability'] ) && is_scalar( $stored_row['source_reliability'] ) ? (string) $stored_row['source_reliability'] : '';
        }

        $rows = array();
        foreach ( $posted as $typed_row ) {
            $key = self::rows_digest( array( $typed_row ) );
            if ( ! empty( $drawn[ $key ] ) ) {
                $row = array_shift( $drawn[ $key ] );
            } else {
                $cleaned = Lunara_Journal_Fields::sanitize( Lunara_Journal_Fields::SOURCES, array( $typed_row ) );
                $row     = $cleaned[0];
                if ( in_array( $typed_row['source_reliability'], $in_use, true ) ) {
                    // The select still posts a stored value the list does not name. Keep it.
                    $row['source_reliability'] = $typed_row['source_reliability'];
                } elseif ( ! isset( $reliability['choices'][ $row['source_reliability'] ] ) ) {
                    $row['source_reliability'] = $reliability['default'];
                }
            }
            $content = array_map( 'strval', $row );
            unset( $content['source_reliability'] );
            if ( '' === trim( implode( '', $content ) ) ) {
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
     * Sections box decides and the meta follows it. An entry that had no
     * section when the page loaded, and has none now, keeps its stored meta.
     *
     * @param int   $post_id   Post ID.
     * @param array $submitted Posted, unslashed box fields.
     * @param bool  $touched   The editor changed the select on this page.
     */
    private static function save_section( $post_id, array $submitted, $touched = false ) {
        $name     = Lunara_Journal_Fields::PRIMARY_SECTION;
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

        $assigned = self::assigned_sections( $post_id );
        // A touched select that is back on its first value still decides,
        // unless the entry already has that section.
        $decides = $chosen !== $shown || ( $touched && ( $chosen ? ! in_array( $chosen, $assigned, true ) : (bool) $assigned ) );

        if ( $decides ) {
            $set = wp_set_object_terms( $post_id, $chosen ? array( $chosen ) : array(), $taxonomy, false );
            if ( is_wp_error( $set ) ) {
                return;
            }
            $primary = $chosen;
        } elseif ( $touched ) {
            $primary = $chosen;
        } elseif ( ! $assigned && 0 === $shown ) {
            // No section then and none now. A stored meta with no term is
            // older data, and an Update with no edit must not erase it.
            return;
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
        $assigned = self::assigned_sections( $post_id );
        if ( ! $assigned ) {
            return 0;
        }
        $stored = Lunara_Journal_Fields::get( $post_id, 'journal_primary_section' );
        $stored = is_scalar( $stored ) ? absint( $stored ) : 0;
        return in_array( $stored, $assigned, true ) ? $stored : $assigned[0];
    }

    /** @return int[] IDs of the Journal Section terms the entry has. */
    private static function assigned_sections( $post_id ) {
        $assigned = taxonomy_exists( Lunara_Journal_Fields::TAX_SECTION )
            ? wp_get_object_terms( $post_id, Lunara_Journal_Fields::TAX_SECTION, array( 'fields' => 'ids' ) )
            : array();
        return is_array( $assigned ) ? array_values( array_map( 'intval', $assigned ) ) : array();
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

    /**
     * One source row as its controls show it: every sub-field as text, the
     * reliability select on a choice, one-line inputs with no line break.
     *
     * @param array $row Stored row.
     * @return array<string,string>
     */
    private static function shown_source_row( array $row ) {
        $shown = array();
        foreach ( Lunara_Journal_Fields::source_sub_fields() as $sub_name => $sub_field ) {
            $value = isset( $row[ $sub_name ] ) && is_scalar( $row[ $sub_name ] ) ? self::newlines( (string) $row[ $sub_name ] ) : '';
            if ( 'select' === $sub_field['type'] && '' === $value ) {
                $value = (string) $sub_field['default'];
            } elseif ( 'textarea' !== $sub_field['type'] && 'select' !== $sub_field['type'] ) {
                $value = self::one_line( $value );
            }
            $shown[ $sub_name ] = $value;
        }
        return $shown;
    }

    /** One kind of line break. A browser posts CR LF for each one. */
    private static function newlines( $text ) {
        return str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
    }

    /** A one-line input drops every line break. */
    private static function one_line( $text ) {
        return str_replace( "\n", '', self::newlines( $text ) );
    }

    /** Short digest of the text a control shows or posts. It is a change check, not a secret. */
    private static function digest( $text ) {
        return md5( self::newlines( $text ) );
    }

    private static function rows_digest( array $rows ) {
        return md5( (string) wp_json_encode( array_values( $rows ) ) );
    }

    /**
     * Escape text for an attribute so the browser hands back the stored
     * string. esc_attr() leaves an existing entity alone, so a stored "&amp;"
     * would come back as "&". esc_textarea() encodes every "&" and both quotes.
     */
    private static function exact_attr( $text ) {
        return esc_textarea( (string) $text );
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
