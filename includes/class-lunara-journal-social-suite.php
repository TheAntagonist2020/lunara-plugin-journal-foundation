<?php
/**
 * Accompanying Social Media Suite meta box & storage helper (2.2.0).
 *
 * Integrates the Social Media Suite from celluloid-dispatch-agent directly
 * into Lunara Film Journal Foundation on the canonical `journal` CPT (plus
 * legacy `post` for backward compatibility). Reuses the `_cd_*` meta keys so
 * any existing drafts created by the standalone plugin retain their social
 * copy without migration.
 *
 * @package Lunara_Journal_Foundation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lunara_Journal_Social_Suite {

	const NONCE_ACTION = 'lunara_journal_social_suite_save';
	const NONCE_FIELD  = 'lunara_journal_social_suite_nonce';

	/**
	 * Map of form/payload keys to canonical post meta keys.
	 *
	 * @return array<string, string>
	 */
	public static function field_map() {
		return array(
			'academicLens'     => '_cd_academic_lens',
			'xPost'            => '_cd_x_post',
			'xThread'          => '_cd_x_thread',
			'blueskyPost'      => '_cd_bluesky_post',
			'instagramCaption' => '_cd_instagram_caption',
			'sourceName'       => '_cd_source_name',
			'sourceUrl'        => '_cd_source_url',
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'handle_save_post' ) );
	}

	/**
	 * Attach the Social Media Suite meta box to `journal` and legacy `post`.
	 *
	 * @return void
	 */
	public static function register_meta_box() {
		foreach ( array( 'journal', 'post' ) as $post_type ) {
			add_meta_box(
				'lunara_journal_social_suite',
				__( 'Lunara Film — Accompanying Social Media Suite', 'lunara-journal-foundation' ),
				array( __CLASS__, 'render_meta_box' ),
				$post_type,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Sanitize and persist a social suite payload onto any journal/post draft.
	 *
	 * @param int   $post_id Target post ID.
	 * @param array $payload Associative payload using field_map() keys.
	 * @return void
	 */
	public static function save_for_post( $post_id, $payload ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! is_array( $payload ) ) {
			return;
		}

		foreach ( self::field_map() as $key => $meta_key ) {
			if ( ! array_key_exists( $key, $payload ) ) {
				continue;
			}
			$raw = $payload[ $key ];
			if ( 'xThread' === $key && is_array( $raw ) ) {
				$parts = array_filter( array_map( 'sanitize_textarea_field', $raw ), static function ( $s ) {
					return '' !== trim( (string) $s );
				} );
				$clean = implode( "\n\n", $parts );
			} elseif ( 'sourceUrl' === $key ) {
				$clean = esc_url_raw( trim( (string) $raw ) );
			} elseif ( 'academicLens' === $key || 'sourceName' === $key ) {
				$clean = sanitize_text_field( (string) $raw );
			} else {
				$clean = sanitize_textarea_field( (string) $raw );
			}
			update_post_meta( $post_id, $meta_key, $clean );
		}
	}

	/**
	 * Read the stored social suite for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, string>
	 */
	public static function get_for_post( $post_id ) {
		$out = array();
		foreach ( self::field_map() as $key => $meta_key ) {
			$out[ $key ] = (string) get_post_meta( (int) $post_id, $meta_key, true );
		}
		return $out;
	}

	/**
	 * Render the admin meta box with one-click Copy buttons.
	 *
	 * @param WP_Post $post Current post.
	 * @return void
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		$data = self::get_for_post( $post->ID );
		?>
		<p class="description">
			<?php esc_html_e( 'Integrated from Celluloid Dispatch Agent into Lunara Film Journal Foundation. Existing _cd_* draft copy loads automatically.', 'lunara-journal-foundation' ); ?>
		</p>
		<p>
			<label for="lunara_cd_academic_lens"><strong><?php esc_html_e( 'Academic / Film Theory Lens', 'lunara-journal-foundation' ); ?></strong></label><br />
			<input type="text" id="lunara_cd_academic_lens" name="lunara_social[academicLens]" class="widefat" value="<?php echo esc_attr( $data['academicLens'] ); ?>" />
		</p>
		<p>
			<label for="lunara_cd_x_post"><strong><?php esc_html_e( 'X / Film Twitter Post', 'lunara-journal-foundation' ); ?></strong></label>
			<button type="button" class="button button-small" data-lunara-copy="lunara_cd_x_post"><?php esc_html_e( 'Copy', 'lunara-journal-foundation' ); ?></button><br />
			<textarea id="lunara_cd_x_post" name="lunara_social[xPost]" rows="3" class="widefat"><?php echo esc_textarea( $data['xPost'] ); ?></textarea>
		</p>
		<p>
			<label for="lunara_cd_x_thread"><strong><?php esc_html_e( 'X / Film Twitter Thread', 'lunara-journal-foundation' ); ?></strong></label>
			<button type="button" class="button button-small" data-lunara-copy="lunara_cd_x_thread"><?php esc_html_e( 'Copy', 'lunara-journal-foundation' ); ?></button><br />
			<textarea id="lunara_cd_x_thread" name="lunara_social[xThread]" rows="5" class="widefat"><?php echo esc_textarea( $data['xThread'] ); ?></textarea>
		</p>
		<p>
			<label for="lunara_cd_bluesky_post"><strong><?php esc_html_e( 'Bluesky Post', 'lunara-journal-foundation' ); ?></strong></label>
			<button type="button" class="button button-small" data-lunara-copy="lunara_cd_bluesky_post"><?php esc_html_e( 'Copy', 'lunara-journal-foundation' ); ?></button><br />
			<textarea id="lunara_cd_bluesky_post" name="lunara_social[blueskyPost]" rows="3" class="widefat"><?php echo esc_textarea( $data['blueskyPost'] ); ?></textarea>
		</p>
		<p>
			<label for="lunara_cd_instagram_caption"><strong><?php esc_html_e( 'Instagram / Letterboxd Caption', 'lunara-journal-foundation' ); ?></strong></label>
			<button type="button" class="button button-small" data-lunara-copy="lunara_cd_instagram_caption"><?php esc_html_e( 'Copy', 'lunara-journal-foundation' ); ?></button><br />
			<textarea id="lunara_cd_instagram_caption" name="lunara_social[instagramCaption]" rows="4" class="widefat"><?php echo esc_textarea( $data['instagramCaption'] ); ?></textarea>
		</p>
		<p>
			<label for="lunara_cd_source_name"><strong><?php esc_html_e( 'Source Outlet', 'lunara-journal-foundation' ); ?></strong></label><br />
			<input type="text" id="lunara_cd_source_name" name="lunara_social[sourceName]" class="regular-text" value="<?php echo esc_attr( $data['sourceName'] ); ?>" />
		</p>
		<p>
			<label for="lunara_cd_source_url"><strong><?php esc_html_e( 'Source URL', 'lunara-journal-foundation' ); ?></strong></label><br />
			<input type="url" id="lunara_cd_source_url" name="lunara_social[sourceUrl]" class="widefat" value="<?php echo esc_attr( $data['sourceUrl'] ); ?>" />
		</p>
		<script>
		(function(){
			document.querySelectorAll('[data-lunara-copy]').forEach(function(btn){
				btn.addEventListener('click',function(){
					var target=document.getElementById(btn.getAttribute('data-lunara-copy'));
					if(!target||!navigator.clipboard){return;}
					navigator.clipboard.writeText(target.value||'').then(function(){
						var prev=btn.textContent;
						btn.textContent='Copied';
						setTimeout(function(){btn.textContent=prev;},1200);
					});
				});
			});
		})();
		</script>
		<?php
	}

	/**
	 * Save meta box submissions securely.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function handle_save_post( $post_id ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['lunara_social'] ) || ! is_array( $_POST['lunara_social'] ) ) {
			return;
		}
		self::save_for_post( $post_id, wp_unslash( $_POST['lunara_social'] ) );
	}
}
