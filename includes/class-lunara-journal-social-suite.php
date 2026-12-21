<?php
/**
 * Lunara Journal Hub, Editorial Writing Modalities & Social Media Suite (2.3.0).
 *
 * Unifies the standalone celluloid-dispatch-agent features natively inside
 * Lunara Film Journal Foundation on the canonical `journal` CPT:
 * - Top-level "Lunara Journal Hub" admin page with quick Desk/Stories/Tower
 *   links, default writing modality selector, and active RSS Wire overview.
 * - Four editorial writing modalities (Auteur & Formalist, Industry &
 *   Distribution, Festival & Awards, Critical Theory) with prompt directives.
 * - Accompanying Social Media Suite meta box with zero-data-loss `_cd_*` keys
 *   and one-click Copy buttons.
 *
 * @package Lunara_Journal_Foundation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Lunara_Journal_Social_Suite {

	const NONCE_ACTION      = 'lunara_journal_social_suite_save';
	const NONCE_FIELD       = 'lunara_journal_social_suite_nonce';
	const HUB_NONCE_ACTION  = 'lunara_journal_hub_save';
	const HUB_NONCE_FIELD   = 'lunara_journal_hub_nonce';
	const MODALITY_OPTION   = 'lunara_journal_default_modality';
	const HUB_SLUG          = 'lunara-journal-hub';

	/**
	 * Four editorial writing modalities ported from Celluloid Dispatch Agent.
	 *
	 * @return array<string, array{label:string, description:string, prompt:string}>
	 */
	public static function modalities() {
		return array(
			'auteur'   => array(
				'label'       => __( 'Auteur & Formalist', 'lunara-journal-foundation' ),
				'description' => __( 'Frames news through director signature, mise-en-scene, cinematography, and film history lineage.', 'lunara-journal-foundation' ),
				'prompt'      => 'Write with an auteur and formalist lens: connect this news directly to the filmmaker\'s visual grammar, editing rhythm, past collaborators, and cinema history lineage.',
			),
			'industry' => array(
				'label'       => __( 'Industry & Distribution', 'lunara-journal-foundation' ),
				'description' => __( 'Focuses on theatrical windows, studio strategy, acquisitions, box office realities, and exhibitor impact.', 'lunara-journal-foundation' ),
				'prompt'      => 'Write with an industry and distribution lens: explain the theatrical window, acquisition logic, studio positioning, and real stakes for independent and major exhibitors.',
			),
			'festival' => array(
				'label'       => __( 'Festival & Awards', 'lunara-journal-foundation' ),
				'description' => __( 'Tracks Cannes/Venice/TIFF/Telluride premieres, campaign arcs, precursor momentum, and Academy race implications.', 'lunara-journal-foundation' ),
				'prompt'      => 'Write with a festival and awards lens: situate the story inside the seasonal calendar, premiere strategy, precursor momentum, and realistic Oscars nomination paths.',
			),
			'theory'   => array(
				'label'       => __( 'Critical Theory', 'lunara-journal-foundation' ),
				'description' => __( 'Situates cultural shifts, genre reinvention, and audience politics in deeper cinematic and critical context.', 'lunara-journal-foundation' ),
				'prompt'      => 'Write with a critical theory lens: interrogate the cultural, ideological, and aesthetic stakes behind the story with clarity and zero academic jargon bloat.',
			),
		);
	}

	/**
	 * Strict modality sanitizer.
	 *
	 * @param mixed $value Candidate modality slug.
	 * @return string
	 */
	public static function sanitize_modality( $value ) {
		$slug       = is_string( $value ) ? strtolower( trim( $value ) ) : '';
		$modalities = self::modalities();
		return isset( $modalities[ $slug ] ) ? $slug : 'auteur';
	}

	/**
	 * Active default editorial writing modality for new Journal dispatches.
	 *
	 * @return string
	 */
	public static function get_default_modality() {
		$raw = function_exists( 'get_option' ) ? get_option( self::MODALITY_OPTION, 'auteur' ) : 'auteur';
		return self::sanitize_modality( $raw );
	}

	/**
	 * Prompt directive for a given modality slug.
	 *
	 * @param string $slug Modality slug.
	 * @return string
	 */
	public static function modality_instruction( $slug ) {
		$key        = self::sanitize_modality( $slug );
		$modalities = self::modalities();
		return $modalities[ $key ]['prompt'];
	}

	/**
	 * Map of form/payload keys to canonical post meta keys.
	 *
	 * @return array<string, string>
	 */
	public static function field_map() {
		return array(
			'editorialModality' => '_cd_editorial_modality',
			'academicLens'      => '_cd_academic_lens',
			'xPost'             => '_cd_x_post',
			'xThread'           => '_cd_x_thread',
			'blueskyPost'       => '_cd_bluesky_post',
			'instagramCaption'  => '_cd_instagram_caption',
			'sourceName'        => '_cd_source_name',
			'sourceUrl'         => '_cd_source_url',
		);
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_hub_menu' ), 20 );
		add_action( 'admin_post_lunara_journal_hub_save', array( __CLASS__, 'handle_hub_save' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_box' ) );
		add_action( 'save_post', array( __CLASS__, 'handle_save_post' ) );
	}

	/**
	 * Register top-level "Lunara Film Journal Hub" admin menu entry.
	 *
	 * @return void
	 */
	public static function register_hub_menu() {
		if ( ! function_exists( 'add_menu_page' ) ) {
			return;
		}
		add_menu_page(
			__( 'Lunara Film Journal Hub', 'lunara-journal-foundation' ),
			__( 'Journal Hub', 'lunara-journal-foundation' ),
			'manage_options',
			self::HUB_SLUG,
			array( __CLASS__, 'render_hub_page' ),
			'dashicons-editor-video',
			26
		);
	}

	/**
	 * Persist default writing modality submitted from Lunara Film Journal Hub.
	 *
	 * @return void
	 */
	public static function handle_hub_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'lunara-journal-foundation' ) );
		}
		check_admin_referer( self::HUB_NONCE_ACTION, self::HUB_NONCE_FIELD );

		$modality = isset( $_POST['default_modality'] ) ? self::sanitize_modality( wp_unslash( $_POST['default_modality'] ) ) : 'auteur';
		update_option( self::MODALITY_OPTION, $modality );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::HUB_SLUG,
					'saved'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the top-level Lunara Film Journal Hub dashboard page.
	 *
	 * @return void
	 */
	public static function render_hub_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'lunara-journal-foundation' ) );
		}

		$active_modality = self::get_default_modality();
		$modalities      = self::modalities();
		$saved           = isset( $_GET['saved'] ) && '1' === (string) $_GET['saved'];
		$sources         = class_exists( 'Lunara_Dispatch_Sources' ) ? Lunara_Dispatch_Sources::defaults() : array();
		?>
		<div class="wrap" style="max-width:980px;">
			<h1><?php esc_html_e( 'Lunara Film Journal Hub', 'lunara-journal-foundation' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'One central newsroom desk for Journal stories (separate from Reviews), editorial writing modalities, RSS Wire sources, and the accompanying Social Media Suite.', 'lunara-journal-foundation' ); ?>
			</p>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Default editorial writing modality saved.', 'lunara-journal-foundation' ); ?></p></div>
			<?php endif; ?>

			<div class="card" style="max-width:100%;padding:20px;margin:18px 0;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Quick Jump', 'lunara-journal-foundation' ); ?></h2>
				<p style="display:flex;flex-wrap:wrap;gap:10px;margin-bottom:0;">
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'edit.php?post_type=journal&page=lunara-journal-desk' ) ); ?>"><?php esc_html_e( 'Open Journal Desk', 'lunara-journal-foundation' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=journal&page=lunara-journal-celluloid-wire' ) ); ?>"><?php esc_html_e( 'Celluloid Wire', 'lunara-journal-foundation' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'edit.php?post_type=journal' ) ); ?>"><?php esc_html_e( 'All Journal Stories', 'lunara-journal-foundation' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=journal' ) ); ?>"><?php esc_html_e( 'New Journal Story', 'lunara-journal-foundation' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=lunara-journal-control-tower' ) ); ?>"><?php esc_html_e( 'Control Tower', 'lunara-journal-foundation' ); ?></a>
				</p>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="card" style="max-width:100%;padding:20px;margin:18px 0;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Editorial Writing Modalities', 'lunara-journal-foundation' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Choose the default voice lens for new Journal drafts. You can also override the modality per story inside the Social Media Suite box.', 'lunara-journal-foundation' ); ?></p>
				<input type="hidden" name="action" value="lunara_journal_hub_save" />
				<?php wp_nonce_field( self::HUB_NONCE_ACTION, self::HUB_NONCE_FIELD ); ?>

				<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin:16px 0;">
					<?php foreach ( $modalities as $slug => $meta ) : ?>
						<label style="display:block;padding:12px 14px;border:1px solid <?php echo $active_modality === $slug ? '#2271b1' : '#dcdcde'; ?>;background:<?php echo $active_modality === $slug ? '#f0f6fc' : '#fff'; ?>;cursor:pointer;">
							<input type="radio" name="default_modality" value="<?php echo esc_attr( $slug ); ?>" <?php checked( $active_modality, $slug ); ?> />
							<strong><?php echo esc_html( $meta['label'] ); ?></strong>
							<span style="display:block;margin-top:6px;color:#50575e;font-size:12px;line-height:1.45;"><?php echo esc_html( $meta['description'] ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>

				<?php submit_button( __( 'Save Default Modality', 'lunara-journal-foundation' ), 'primary', 'submit', false ); ?>
			</form>

			<div class="card" style="max-width:100%;padding:20px;margin:18px 0;">
				<h2 style="margin-top:0;"><?php esc_html_e( 'Integrated RSS Wire Sources', 'lunara-journal-foundation' ); ?></h2>
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Outlet', 'lunara-journal-foundation' ); ?></th>
							<th><?php esc_html_e( 'Feed URL', 'lunara-journal-foundation' ); ?></th>
							<th><?php esc_html_e( 'Status', 'lunara-journal-foundation' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $sources as $src ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $src['label'] ?? '' ); ?></strong></td>
								<td><code><?php echo esc_html( $src['url'] ?? '' ); ?></code></td>
								<td><?php echo ! empty( $src['enabled'] ) ? esc_html__( 'Active', 'lunara-journal-foundation' ) : esc_html__( 'Paused', 'lunara-journal-foundation' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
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
			if ( 'editorialModality' === $key ) {
				$clean = self::sanitize_modality( $raw );
			} elseif ( 'xThread' === $key && is_array( $raw ) ) {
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
			$val = (string) get_post_meta( (int) $post_id, $meta_key, true );
			if ( 'editorialModality' === $key && '' === $val ) {
				$val = self::get_default_modality();
			}
			$out[ $key ] = $val;
		}
		return $out;
	}

	/**
	 * Render the admin meta box with modality picker and one-click Copy buttons.
	 *
	 * @param WP_Post $post Current post.
	 * @return void
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		$data       = self::get_for_post( $post->ID );
		$modalities = self::modalities();
		?>
		<p class="description">
			<?php esc_html_e( 'Integrated from Celluloid Dispatch Agent into Lunara Film Journal Foundation. Existing _cd_* draft copy loads automatically.', 'lunara-journal-foundation' ); ?>
		</p>
		<p>
			<label for="lunara_cd_modality"><strong><?php esc_html_e( 'Editorial Writing Modality', 'lunara-journal-foundation' ); ?></strong></label><br />
			<select id="lunara_cd_modality" name="lunara_social[editorialModality]">
				<?php foreach ( $modalities as $slug => $meta ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $data['editorialModality'], $slug ); ?>><?php echo esc_html( $meta['label'] ); ?></option>
				<?php endforeach; ?>
			</select>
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
