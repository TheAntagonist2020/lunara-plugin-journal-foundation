<?php
/**
 * Native Celluloid Wire Agent for LUNARA FILM Journal Foundation.
 *
 * Integrates directly with Lunara_Journal_Foundation::POST_TYPE ('journal'),
 * Lunara_Journal_Fields, Lunara_Journal_Ingest::ingest(), and
 * Lunara_Journal_Social_Suite (canonical `_cd_*` keys and four editorial
 * writing modalities) while enforcing draft-first editorial rules, zero
 * <h2> headings, and clean semantic HTML.
 *
 * @package Lunara_Journal_Foundation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Lunara_Journal_Celluloid_Wire', false ) ) :
final class Lunara_Journal_Celluloid_Wire {
	const OPTION_KEY       = 'lunara_journal_celluloid_wire_settings';
	const SEEN_LINKS_KEY   = 'lunara_journal_celluloid_seen_links';
	const CRON_HOOK        = 'lunara_journal_celluloid_wire_tick';
	const DEFAULT_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/interactions';
	const DEFAULT_MODEL    = 'gemini-helium';

	/**
	 * Register WordPress hooks.
	 *
	 * Social Media Suite UI lives in Lunara_Journal_Social_Suite so there is
	 * one unified meta box on `journal` posts using canonical `_cd_*` keys.
	 */
	public static function bootstrap() {
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_submenu' ), 35 );
		add_action( 'admin_post_lunara_celluloid_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_lunara_celluloid_run_now', array( __CLASS__, 'handle_manual_run' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_wire_ingest' ) );
	}

	/**
	 * Schedule WP-Cron tick on plugin activation.
	 */
	public static function activate() {
		$settings = self::get_settings();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 180, $settings['cadence'], self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule WP-Cron tick.
	 */
	public static function deactivate() {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::CRON_HOOK );
			return;
		}
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Canonical Journal post type.
	 *
	 * @return string
	 */
	public static function post_type() {
		return class_exists( 'Lunara_Journal_Foundation', false ) ? Lunara_Journal_Foundation::POST_TYPE : 'journal';
	}

	/**
	 * Seven cinema RSS wire feeds synced from Celluloid Dispatch.
	 *
	 * @return array<int, array{name:string, url:string, category:string}>
	 */
	public static function get_default_feeds() {
		return array(
			array( 'name' => 'World of Reel', 'url' => 'https://www.worldofreel.com/blog?format=rss', 'category' => 'film_twitter' ),
			array( 'name' => 'Dark Horizons', 'url' => 'https://www.darkhorizons.com/feed/', 'category' => 'film_twitter' ),
			array( 'name' => 'The Film Stage', 'url' => 'https://thefilmstage.com/feed/', 'category' => 'film_twitter' ),
			array( 'name' => 'Deadline', 'url' => 'https://deadline.com/feed/', 'category' => 'trade' ),
			array( 'name' => 'Variety', 'url' => 'https://variety.com/feed/', 'category' => 'trade' ),
			array( 'name' => 'The Wrap', 'url' => 'https://www.thewrap.com/feed/', 'category' => 'trade' ),
			array( 'name' => 'The Hollywood Reporter', 'url' => 'https://www.hollywoodreporter.com/feed/', 'category' => 'trade' ),
		);
	}

	/**
	 * Retrieve Celluloid Wire settings with safe defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings() {
		$default_modality = class_exists( 'Lunara_Journal_Social_Suite', false )
			? Lunara_Journal_Social_Suite::get_default_modality()
			: 'auteur';

		$defaults = array(
			'gemini_api_key'  => '',
			'gemini_model'    => self::DEFAULT_MODEL,
			'cadence'         => 'twicedaily',
			'default_angle'   => $default_modality,
			'default_section' => 'News',
			'default_length'  => 'standard',
			'max_drafts'      => 2,
			'feeds'           => self::get_default_feeds(),
		);
		$saved = function_exists( 'get_option' ) ? get_option( self::OPTION_KEY, array() ) : array();
		if ( function_exists( 'wp_parse_args' ) ) {
			return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
		}
		return is_array( $saved ) ? array_merge( $defaults, $saved ) : $defaults;
	}

	/**
	 * Resolve Gemini API key from wp-config constants or saved option.
	 *
	 * @return string
	 */
	private static function get_api_key() {
		if ( defined( 'LUNARA_GEMINI_API_KEY' ) && LUNARA_GEMINI_API_KEY ) {
			return (string) LUNARA_GEMINI_API_KEY;
		}
		if ( defined( 'CELLULOID_GEMINI_API_KEY' ) && CELLULOID_GEMINI_API_KEY ) {
			return (string) CELLULOID_GEMINI_API_KEY;
		}
		$settings = self::get_settings();
		return isset( $settings['gemini_api_key'] ) ? trim( (string) $settings['gemini_api_key'] ) : '';
	}

	/**
	 * Resolve Gemini model from wp-config constant or saved option.
	 *
	 * @return string
	 */
	private static function get_model() {
		if ( defined( 'LUNARA_GEMINI_MODEL' ) && LUNARA_GEMINI_MODEL ) {
			return (string) LUNARA_GEMINI_MODEL;
		}
		$settings = self::get_settings();
		$model    = isset( $settings['gemini_model'] ) ? trim( (string) $settings['gemini_model'] ) : '';
		return '' !== $model ? $model : self::DEFAULT_MODEL;
	}

	/**
	 * Resolve Gemini API endpoint from wp-config constant or default.
	 *
	 * @return string
	 */
	private static function get_endpoint() {
		if ( defined( 'LUNARA_GEMINI_ENDPOINT' ) && LUNARA_GEMINI_ENDPOINT ) {
			return (string) LUNARA_GEMINI_ENDPOINT;
		}
		return self::DEFAULT_ENDPOINT;
	}

	/**
	 * Register Celluloid Wire submenu under Journal posts.
	 */
	public static function register_admin_submenu() {
		add_submenu_page(
			'edit.php?post_type=' . self::post_type(),
			__( 'Lunara Film Celluloid Wire', 'lunara-journal-foundation' ),
			__( 'Celluloid Wire', 'lunara-journal-foundation' ),
			'manage_options',
			'lunara-journal-celluloid-wire',
			array( __CLASS__, 'render_admin_page' )
		);
	}

	/**
	 * Render Celluloid Wire admin settings & manual run page.
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'lunara-journal-foundation' ) );
		}

		$settings   = self::get_settings();
		$has_const  = ( defined( 'LUNARA_GEMINI_API_KEY' ) && LUNARA_GEMINI_API_KEY )
			|| ( defined( 'CELLULOID_GEMINI_API_KEY' ) && CELLULOID_GEMINI_API_KEY );
		$model_lock = defined( 'LUNARA_GEMINI_MODEL' ) && LUNARA_GEMINI_MODEL;
		$next_run   = wp_next_scheduled( self::CRON_HOOK );
		$notice     = isset( $_GET['lcw_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['lcw_notice'] ) ) : '';
		$has_found  = class_exists( 'Lunara_Journal_Foundation', false );
		$modalities = class_exists( 'Lunara_Journal_Social_Suite', false )
			? Lunara_Journal_Social_Suite::modalities()
			: array(
				'auteur'   => array( 'label' => 'Auteur & Formalist' ),
				'industry' => array( 'label' => 'Industry & Distribution' ),
				'festival' => array( 'label' => 'Festival & Awards' ),
				'theory'   => array( 'label' => 'Critical Theory' ),
			);
		$sections   = array(
			'News',
			'Trailer Reactions',
			'Awards Season',
			'Box Office',
			'Casting & Production',
			'Physical Media',
			'Streaming',
			'TV & Streaming',
			'Signal',
			'Rumors & Scoops',
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Lunara Film Celluloid Wire', 'lunara-journal-foundation' ); ?></h1>
			<p>
				<?php esc_html_e( 'Pulls Film Twitter and trade RSS feeds directly into Lunara Film Journal drafts', 'lunara-journal-foundation' ); ?>
				(<code><?php echo esc_html( self::post_type() ); ?></code>)
				<?php esc_html_e( 'with native editorial fields, zero', 'lunara-journal-foundation' ); ?>
				<code>&lt;h2&gt;</code>
				<?php esc_html_e( 'headings, and accompanying social posts synced into the Social Media Suite meta box. Draft-first only: entries are never auto-published.', 'lunara-journal-foundation' ); ?>
			</p>

			<?php if ( ! $has_found ) : ?>
				<div class="notice notice-warning"><p><strong><?php esc_html_e( 'Lunara Film Journal Foundation', 'lunara-journal-foundation' ); ?></strong> <?php esc_html_e( 'is not active. Activate Journal Foundation so drafts route into the', 'lunara-journal-foundation' ); ?> <code>journal</code> <?php esc_html_e( 'content model and Fast Journal Desk.', 'lunara-journal-foundation' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $notice ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<div class="card" style="max-width:900px;padding:18px;margin-bottom:18px;">
				<h2><?php esc_html_e( 'Manual Wire Ingest', 'lunara-journal-foundation' ); ?></h2>
				<p>
					<?php esc_html_e( 'Next scheduled WP-Cron tick:', 'lunara-journal-foundation' ); ?>
					<strong><?php echo $next_run ? esc_html( gmdate( 'Y-m-d H:i:s', $next_run ) . ' UTC' ) : esc_html__( 'Not scheduled', 'lunara-journal-foundation' ); ?></strong>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="lunara_celluloid_run_now" />
					<?php wp_nonce_field( 'lunara_celluloid_run_now', 'lcw_nonce' ); ?>
					<?php submit_button( __( 'Pull Film RSS Wire into Journal Drafts Now', 'lunara-journal-foundation' ), 'primary', 'submit', false ); ?>
					<a class="button" style="margin-left:8px;" href="<?php echo esc_url( admin_url( 'admin.php?page=lunara-journal-hub' ) ); ?>"><?php esc_html_e( 'Back to Journal Hub', 'lunara-journal-foundation' ); ?></a>
				</form>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="card" style="max-width:900px;padding:18px;">
				<h2><?php esc_html_e( 'Celluloid Wire Settings', 'lunara-journal-foundation' ); ?></h2>
				<input type="hidden" name="action" value="lunara_celluloid_save_settings" />
				<?php wp_nonce_field( 'lunara_celluloid_save_settings', 'lcw_nonce' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="lcw_gemini_key"><?php esc_html_e( 'Gemini API Key', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<?php if ( $has_const ) : ?>
								<p><strong><?php esc_html_e( 'Configured securely via', 'lunara-journal-foundation' ); ?> <code>wp-config.php</code> <?php esc_html_e( 'constant.', 'lunara-journal-foundation' ); ?></strong></p>
							<?php else : ?>
								<input id="lcw_gemini_key" name="gemini_api_key" type="password" class="regular-text" value="<?php echo esc_attr( $settings['gemini_api_key'] ); ?>" autocomplete="off" />
								<p class="description"><?php esc_html_e( 'Recommended: define', 'lunara-journal-foundation' ); ?> <code>LUNARA_GEMINI_API_KEY</code> <?php esc_html_e( 'in', 'lunara-journal-foundation' ); ?> <code>wp-config.php</code> <?php esc_html_e( 'instead of storing it in options.', 'lunara-journal-foundation' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lcw_gemini_model"><?php esc_html_e( 'Gemini Model', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<?php if ( $model_lock ) : ?>
								<p><code><?php echo esc_html( (string) LUNARA_GEMINI_MODEL ); ?></code> (<?php esc_html_e( 'set via wp-config.php', 'lunara-journal-foundation' ); ?>)</p>
							<?php else : ?>
								<input id="lcw_gemini_model" name="gemini_model" type="text" class="regular-text" value="<?php echo esc_attr( $settings['gemini_model'] ); ?>" />
								<p class="description"><?php esc_html_e( 'Optional override via', 'lunara-journal-foundation' ); ?> <code>LUNARA_GEMINI_MODEL</code> <?php esc_html_e( 'and', 'lunara-journal-foundation' ); ?> <code>LUNARA_GEMINI_ENDPOINT</code> <?php esc_html_e( 'in wp-config.php.', 'lunara-journal-foundation' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lcw_cadence"><?php esc_html_e( 'WP-Cron Schedule', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<select id="lcw_cadence" name="cadence">
								<option value="hourly" <?php selected( $settings['cadence'], 'hourly' ); ?>><?php esc_html_e( 'Hourly', 'lunara-journal-foundation' ); ?></option>
								<option value="twicedaily" <?php selected( $settings['cadence'], 'twicedaily' ); ?>><?php esc_html_e( 'Twice Daily', 'lunara-journal-foundation' ); ?></option>
								<option value="daily" <?php selected( $settings['cadence'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'lunara-journal-foundation' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lcw_section"><?php esc_html_e( 'Default Journal Section', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<select id="lcw_section" name="default_section">
								<?php foreach ( $sections as $sec ) : ?>
									<option value="<?php echo esc_attr( $sec ); ?>" <?php selected( $settings['default_section'], $sec ); ?>><?php echo esc_html( $sec ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lcw_angle"><?php esc_html_e( 'Default Editorial Modality', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<select id="lcw_angle" name="default_angle">
								<?php foreach ( $modalities as $slug => $meta ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $settings['default_angle'], $slug ); ?>><?php echo esc_html( $meta['label'] ?? $slug ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="lcw_max_drafts"><?php esc_html_e( 'Max New Journal Drafts Per Run', 'lunara-journal-foundation' ); ?></label></th>
						<td>
							<input id="lcw_max_drafts" name="max_drafts" type="number" min="1" max="5" value="<?php echo esc_attr( $settings['max_drafts'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Draft-first guardrail: all entries land as', 'lunara-journal-foundation' ); ?> <code>draft</code> <?php esc_html_e( 'with', 'lunara-journal-foundation' ); ?> <code>journal_status = needs_chatgpt_review</code>.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Bundled Film Wire Feeds', 'lunara-journal-foundation' ); ?></th>
						<td>
							<ul style="margin:0;">
								<?php foreach ( $settings['feeds'] as $feed ) : ?>
									<li><strong><?php echo esc_html( $feed['name'] ); ?></strong> — <code><?php echo esc_url( $feed['url'] ); ?></code></li>
								<?php endforeach; ?>
							</ul>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save Celluloid Wire Settings', 'lunara-journal-foundation' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle settings save form submission.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'lunara-journal-foundation' ) );
		}
		check_admin_referer( 'lunara_celluloid_save_settings', 'lcw_nonce' );

		$current = self::get_settings();
		$cadence = isset( $_POST['cadence'] ) ? sanitize_key( wp_unslash( $_POST['cadence'] ) ) : 'twicedaily';
		$angle   = isset( $_POST['default_angle'] ) ? sanitize_key( wp_unslash( $_POST['default_angle'] ) ) : 'auteur';
		$section = isset( $_POST['default_section'] ) ? sanitize_text_field( wp_unslash( $_POST['default_section'] ) ) : 'News';
		$max     = isset( $_POST['max_drafts'] ) ? max( 1, min( 5, absint( $_POST['max_drafts'] ) ) ) : 2;
		$api_key = isset( $_POST['gemini_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['gemini_api_key'] ) ) : $current['gemini_api_key'];
		$model   = isset( $_POST['gemini_model'] ) ? sanitize_text_field( wp_unslash( $_POST['gemini_model'] ) ) : $current['gemini_model'];

		if ( ! in_array( $cadence, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
			$cadence = 'twicedaily';
		}
		if ( ! in_array( $angle, array( 'auteur', 'industry', 'festival', 'theory' ), true ) ) {
			$angle = 'auteur';
		}
		if ( '' === trim( $model ) ) {
			$model = self::DEFAULT_MODEL;
		}

		$updated = array_merge(
			$current,
			array(
				'gemini_api_key'  => $api_key,
				'gemini_model'    => $model,
				'cadence'         => $cadence,
				'default_angle'   => $angle,
				'default_section' => $section,
				'max_drafts'      => $max,
			)
		);
		update_option( self::OPTION_KEY, $updated, false );

		self::deactivate();
		wp_schedule_event( time() + 180, $cadence, self::CRON_HOOK );

		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'  => self::post_type(),
					'page'       => 'lunara-journal-celluloid-wire',
					'lcw_notice' => rawurlencode( 'Celluloid Wire settings saved and WP-Cron schedule updated.' ),
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * Handle manual ingest trigger.
	 */
	public static function handle_manual_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'lunara-journal-foundation' ) );
		}
		check_admin_referer( 'lunara_celluloid_run_now', 'lcw_nonce' );

		$message = self::run_scheduled_wire_ingest();
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'  => self::post_type(),
					'page'       => 'lunara-journal-celluloid-wire',
					'lcw_notice' => rawurlencode( $message ),
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}

	/**
	 * Formats drafted story body as semantic HTML strictly compliant with
	 * Lunara_Journal_Foundation::validate_journal_post() (no <h2>, no inline styles).
	 *
	 * @param array<string, mixed> $story       Drafted story payload.
	 * @param string               $source_name Outlet display name.
	 * @param string               $source_url  Source article URL.
	 * @return string
	 */
	public static function format_journal_html( array $story, $source_name, $source_url ) {
		$raw_body   = isset( $story['body'] ) ? (string) $story['body'] : '';
		$paragraphs = preg_split( '/\r?\n\s*\r?\n/', $raw_body );
		$html_parts = array();

		foreach ( $paragraphs as $idx => $paragraph ) {
			$clean = trim( preg_replace( '/^#{1,6}\s+/', '', wp_strip_all_tags( (string) $paragraph ) ) );
			if ( '' === $clean ) {
				continue;
			}
			$html_parts[] = '<p>' . esc_html( $clean ) . '</p>';
			if ( 0 === $idx && ! empty( $story['pullQuote'] ) ) {
				$html_parts[] = '<blockquote><p>' . esc_html( wp_strip_all_tags( (string) $story['pullQuote'] ) ) . '</p></blockquote>';
			}
		}

		$safe_url = esc_url( $source_url );
		if ( $safe_url && $source_name ) {
			$html_parts[] = '<p><em>Via <a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . esc_html( $source_name ) . '</a>.</em></p>';
		}

		// Enforce Foundation's strict zero-<h2> contract.
		$output = preg_replace( '/<\/?h2\b[^>]*>/i', '', implode( "\n\n", $html_parts ) );
		return wp_kses_post( (string) $output );
	}

	/**
	 * Builds the native LUNARA FILM Journal Foundation ingest payload.
	 *
	 * @param array<string, mixed> $story       Drafted story payload.
	 * @param string               $source_name Outlet display name.
	 * @param string               $source_url  Source article URL.
	 * @param string               $section     Journal section label.
	 * @param string               $angle       Writing modality slug.
	 * @return array<string, mixed>
	 */
	public static function build_ingest_payload( array $story, $source_name, $source_url, $section, $angle ) {
		$headline = sanitize_text_field( (string) ( $story['headline'] ?? '' ) );
		$dek      = sanitize_textarea_field( (string) ( $story['dek'] ?? '' ) );
		$html     = self::format_journal_html( $story, $source_name, $source_url );
		$seo_src  = $dek ? $dek : wp_strip_all_tags( $html );
		$seo_desc = function_exists( 'mb_substr' ) ? mb_substr( $seo_src, 0, 155 ) : substr( $seo_src, 0, 155 );

		$thread_lines = array();
		if ( ! empty( $story['xThread'] ) && is_array( $story['xThread'] ) ) {
			foreach ( array_values( $story['xThread'] ) as $i => $line ) {
				$clean = trim( sanitize_textarea_field( (string) $line ) );
				if ( '' !== $clean ) {
					$thread_lines[] = ( $i + 1 ) . '/ ' . $clean;
				}
			}
		}

		$typefully_parts = array();
		if ( ! empty( $story['academicLens'] ) ) {
			$typefully_parts[] = "ACADEMIC / CRITICAL LENS\n" . sanitize_text_field( (string) $story['academicLens'] );
		}
		if ( ! empty( $thread_lines ) ) {
			$typefully_parts[] = "X THREAD\n" . implode( "\n\n", $thread_lines );
		}
		if ( ! empty( $story['blueskyPost'] ) ) {
			$typefully_parts[] = "BLUESKY\n" . sanitize_textarea_field( (string) $story['blueskyPost'] );
		}
		if ( ! empty( $story['instagramCaption'] ) ) {
			$typefully_parts[] = "INSTAGRAM / LETTERBOXD\n" . sanitize_textarea_field( (string) $story['instagramCaption'] );
		}

		$safe_url = esc_url_raw( (string) $source_url );
		$topics   = ! empty( $story['tags'] ) && is_array( $story['tags'] )
			? array_values( array_slice( array_map( 'sanitize_text_field', $story['tags'] ), 0, 8 ) )
			: array();

		return array(
			'title'           => $headline,
			'content'         => $html,
			'excerpt'         => $dek,
			'section'         => sanitize_text_field( (string) $section ),
			'topics'          => $topics,
			'idempotency_key' => 'celluloid_' . substr( md5( $safe_url . '|' . $headline ), 0, 20 ),
			'fields'          => array(
				'journal_kicker'                 => sanitize_text_field( (string) $section ),
				'journal_deck'                   => $dek,
				'journal_item_type'              => 'news',
				'journal_priority'               => 'normal',
				'journal_source_items'           => $safe_url ? array(
					array(
						'source_headline'     => $headline,
						'source_publication'  => sanitize_text_field( (string) $source_name ),
						'source_author'       => '',
						'source_url'          => $safe_url,
						'source_published_at' => current_time( 'mysql' ),
						'source_reliability'  => 'trade_or_film_wire',
						'source_excerpt'      => $dek,
					),
				) : array(),
				'journal_editorial_angle'        => sanitize_text_field( trim( $angle . ' — ' . (string) ( $story['academicLens'] ?? '' ) ) ),
				'journal_original_dispatch_copy' => $html,
				'journal_writer_source'          => 'dispatch',
				'journal_seo_title'              => $headline,
				'journal_seo_description'        => $seo_desc,
				'journal_social_x'               => sanitize_textarea_field( (string) ( $story['xPost'] ?? '' ) ),
				'journal_social_typefully_notes' => implode( "\n\n---\n\n", $typefully_parts ),
				'journal_status'                 => 'needs_chatgpt_review',
				'journal_ready_for_review'       => 0,
			),
		);
	}

	/**
	 * Build canonical `_cd_*` social suite meta map synced with Lunara_Journal_Social_Suite.
	 *
	 * @param array<string, mixed> $story       Drafted story payload.
	 * @param string               $source_name Outlet display name.
	 * @param string               $source_url  Source article URL.
	 * @param string               $angle       Writing modality slug.
	 * @return array<string, string>
	 */
	public static function build_social_suite_meta( array $story, $source_name, $source_url, $angle ) {
		$modality = class_exists( 'Lunara_Journal_Social_Suite', false )
			? Lunara_Journal_Social_Suite::sanitize_modality( $angle )
			: sanitize_text_field( (string) $angle );

		$thread = ! empty( $story['xThread'] ) && is_array( $story['xThread'] )
			? implode( "\n\n", array_map( 'sanitize_textarea_field', $story['xThread'] ) )
			: '';

		return array(
			'_cd_editorial_modality' => $modality,
			'_cd_academic_lens'      => sanitize_text_field( (string) ( $story['academicLens'] ?? '' ) ),
			'_cd_x_post'             => sanitize_textarea_field( (string) ( $story['xPost'] ?? '' ) ),
			'_cd_x_thread'           => $thread,
			'_cd_bluesky_post'       => sanitize_textarea_field( (string) ( $story['blueskyPost'] ?? '' ) ),
			'_cd_instagram_caption'  => sanitize_textarea_field( (string) ( $story['instagramCaption'] ?? '' ) ),
			'_cd_source_name'        => sanitize_text_field( (string) $source_name ),
			'_cd_source_url'         => esc_url_raw( (string) $source_url ),
		);
	}

	/**
	 * Execute a scheduled or manual wire ingest run.
	 *
	 * @return string Status summary message.
	 */
	public static function run_scheduled_wire_ingest() {
		$api_key = self::get_api_key();
		if ( '' === $api_key ) {
			return 'Skipped: define LUNARA_GEMINI_API_KEY in wp-config.php or save a key in Celluloid Wire settings.';
		}

		if ( ! function_exists( 'fetch_feed' ) ) {
			require_once ABSPATH . WPINC . '/feed.php';
		}

		$settings   = self::get_settings();
		$seen_links = get_option( self::SEEN_LINKS_KEY, array() );
		if ( ! is_array( $seen_links ) ) {
			$seen_links = array();
		}

		$created_count = 0;
		$max_drafts    = absint( $settings['max_drafts'] );

		foreach ( $settings['feeds'] as $feed_cfg ) {
			if ( $created_count >= $max_drafts ) {
				break;
			}
			$rss = fetch_feed( esc_url_raw( $feed_cfg['url'] ) );
			if ( is_wp_error( $rss ) ) {
				continue;
			}
			$items = $rss->get_items( 0, 3 );
			foreach ( $items as $item ) {
				if ( $created_count >= $max_drafts ) {
					break;
				}
				$link = esc_url_raw( (string) $item->get_permalink() );
				if ( ! $link || in_array( $link, $seen_links, true ) ) {
					continue;
				}
				$title   = wp_strip_all_tags( (string) $item->get_title() );
				$excerpt = wp_trim_words( wp_strip_all_tags( (string) $item->get_description() ), 55 );
				$story   = self::call_gemini_writer( $api_key, $title, $excerpt, $feed_cfg['name'], $link, $settings['default_angle'] );
				if ( ! is_array( $story ) || empty( $story['headline'] ) || empty( $story['body'] ) ) {
					continue;
				}

				$post_id = self::ingest_into_journal( $story, $feed_cfg['name'], $link, $settings['default_section'], $settings['default_angle'] );
				if ( $post_id && ! is_wp_error( $post_id ) ) {
					$seen_links[] = $link;
					$created_count++;
				}
			}
		}

		$seen_links = array_slice( array_values( array_unique( $seen_links ) ), -200 );
		update_option( self::SEEN_LINKS_KEY, $seen_links, false );

		return sprintf( 'Celluloid Wire run complete: %d new Journal draft(s) queued for review.', $created_count );
	}

	/**
	 * Ingest a drafted story into the canonical `journal` CPT.
	 *
	 * @param array<string, mixed> $story       Drafted story payload.
	 * @param string               $source_name Outlet display name.
	 * @param string               $source_url  Source article URL.
	 * @param string               $section     Journal section label.
	 * @param string               $angle       Writing modality slug.
	 * @return int|WP_Error
	 */
	public static function ingest_into_journal( array $story, $source_name, $source_url, $section, $angle ) {
		$payload = self::build_ingest_payload( $story, $source_name, $source_url, $section, $angle );

		// Primary native path: route directly through Lunara_Journal_Ingest::ingest()
		// so Foundation handles idempotency, native fields, provenance, and validation.
		if ( class_exists( 'Lunara_Journal_Ingest', false ) && method_exists( 'Lunara_Journal_Ingest', 'ingest' ) ) {
			$result = Lunara_Journal_Ingest::ingest( $payload, false );
			if ( ! is_wp_error( $result ) && ! empty( $result['post_id'] ) ) {
				self::save_structured_social_meta( absint( $result['post_id'] ), $story, $source_name, $source_url, $angle );
				return absint( $result['post_id'] );
			}
		}

		// Safe draft-only fallback writing directly into the 'journal' CPT & native fields.
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_title'   => $payload['title'],
					'post_excerpt' => $payload['excerpt'],
					'post_content' => $payload['content'],
					'post_status'  => 'draft',
					'post_type'    => self::post_type(),
				)
			),
			true
		);

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			return $post_id;
		}

		// Honor Foundation's Jetpack Publicize suppression for drafts.
		update_post_meta( $post_id, '_jetpack_dont_email_post_to_subs', 1 );
		update_post_meta( $post_id, 'jetpack_publicize_feature_enabled', 0 );
		update_post_meta( $post_id, 'jetpack_publicize_message', '' );

		if ( class_exists( 'Lunara_Journal_Fields', false ) ) {
			foreach ( $payload['fields'] as $field_name => $value ) {
				Lunara_Journal_Fields::set( $post_id, $field_name, wp_slash( $value ) );
			}
		}

		if ( class_exists( 'Lunara_Journal_Foundation', false ) ) {
			if ( taxonomy_exists( Lunara_Journal_Foundation::TAX_SECTION ) ) {
				wp_set_object_terms( $post_id, array( $payload['section'] ), Lunara_Journal_Foundation::TAX_SECTION, false );
			}
			if ( ! empty( $payload['topics'] ) && taxonomy_exists( Lunara_Journal_Foundation::TAX_TOPIC ) ) {
				wp_set_object_terms( $post_id, $payload['topics'], Lunara_Journal_Foundation::TAX_TOPIC, false );
			}
		}

		self::save_structured_social_meta( $post_id, $story, $source_name, $source_url, $angle );
		return $post_id;
	}

	/**
	 * Persist canonical `_cd_*` keys consumed by Lunara_Journal_Social_Suite.
	 *
	 * @param int                  $post_id     Journal post ID.
	 * @param array<string, mixed> $story       Drafted story payload.
	 * @param string               $source_name Outlet display name.
	 * @param string               $source_url  Source article URL.
	 * @param string               $angle       Writing modality slug.
	 */
	private static function save_structured_social_meta( $post_id, array $story, $source_name, $source_url, $angle ) {
		$meta = self::build_social_suite_meta( $story, $source_name, $source_url, $angle );
		foreach ( $meta as $meta_key => $meta_value ) {
			update_post_meta( $post_id, $meta_key, $meta_value );
		}
	}

	/**
	 * Draft a story and accompanying social suite via the configured Gemini endpoint.
	 *
	 * @param string $api_key     Gemini API key.
	 * @param string $title       Source headline.
	 * @param string $excerpt     Source excerpt.
	 * @param string $source_name Outlet name.
	 * @param string $source_url  Outlet URL.
	 * @param string $angle       Writing modality slug.
	 * @return array<string, mixed>|null
	 */
	private static function call_gemini_writer( $api_key, $title, $excerpt, $source_name, $source_url, $angle ) {
		$endpoint  = self::get_endpoint();
		$model     = self::get_model();
		$forbidden = implode( ', ', array( 'highly anticipated', 'fans are excited', 'set to captivate', 'promises to', 'must-watch', 'game-changer', 'cinematic universe', 'delves into', 'eagerly awaited', 'buzzing with excitement' ) );
		$directive = class_exists( 'Lunara_Journal_Social_Suite', false )
			? Lunara_Journal_Social_Suite::modality_instruction( $angle )
			: "Editorial Angle: {$angle}.";

		$prompt = "Source Outlet: {$source_name}\nSource URL: {$source_url}\nHeadline: {$title}\nContext: {$excerpt}\nEditorial Modality: {$angle}\nVoice Directive: {$directive}\n\nWrite a unique, punchy LUNARA FILM Journal story (plain paragraphs, ZERO <h2> headings, never use these forbidden PR phrases: {$forbidden}) plus an accompanying social media suite (X post <= 270 chars, 3-part X thread, Bluesky post <= 290 chars, Instagram/Letterboxd caption, academicLens, pullQuote, dek, tags).";

		$payload = array(
			'model'              => $model,
			'store'              => false,
			'system_instruction' => 'You are the senior film editor writing for LUNARA FILM Journal. Write punchy, talk-not-essay film news with sharp cinema-history stakes, zero <h2> headings, zero PR clichés, and academically incisive social posts. Return strictly valid JSON.',
			'input'              => $prompt,
			'response_format'    => array(
				'type'      => 'text',
				'mime_type' => 'application/json',
				'schema'    => array(
					'type'       => 'object',
					'properties' => array(
						'headline'         => array( 'type' => 'string' ),
						'dek'              => array( 'type' => 'string' ),
						'body'             => array( 'type' => 'string' ),
						'pullQuote'        => array( 'type' => 'string' ),
						'academicLens'     => array( 'type' => 'string' ),
						'xPost'            => array( 'type' => 'string' ),
						'xThread'          => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'blueskyPost'      => array( 'type' => 'string' ),
						'instagramCaption' => array( 'type' => 'string' ),
						'tags'             => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					'required'   => array( 'headline', 'dek', 'body', 'pullQuote', 'academicLens', 'xPost', 'xThread', 'blueskyPost', 'instagramCaption', 'tags' ),
				),
			),
		);

		$response = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 30,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $api_key,
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$text = '';
		if ( ! empty( $decoded['output_text'] ) ) {
			$text = (string) $decoded['output_text'];
		} elseif ( ! empty( $decoded['outputs'] ) && is_array( $decoded['outputs'] ) ) {
			foreach ( $decoded['outputs'] as $out ) {
				if ( isset( $out['text'] ) ) {
					$text .= (string) $out['text'];
				}
			}
		}

		$parsed = json_decode( trim( $text ), true );
		return is_array( $parsed ) ? $parsed : null;
	}
}
endif;
