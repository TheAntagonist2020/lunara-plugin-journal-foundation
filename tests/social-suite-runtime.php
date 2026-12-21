<?php
/**
 * Behavior tests for Lunara_Journal_Social_Suite and integrated Dispatch RSS sources.
 *
 * @package Lunara_Journal_Foundation
 */

define( 'ABSPATH', __DIR__ . '/' );

$lunara_test_meta  = array();
$lunara_test_boxes = array();

function add_action( ...$args ) {}
function add_meta_box( $id, $title, $cb, $screen, $context, $priority ) {
	global $lunara_test_boxes;
	$lunara_test_boxes[] = array( 'id' => $id, 'screen' => $screen );
}
function update_post_meta( $post_id, $key, $value ) {
	global $lunara_test_meta;
	$lunara_test_meta[ $post_id ][ $key ] = $value;
	return true;
}
function get_post_meta( $post_id, $key, $single = false ) {
	global $lunara_test_meta;
	return $lunara_test_meta[ $post_id ][ $key ] ?? '';
}
function sanitize_text_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function sanitize_textarea_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function esc_url_raw( $url ) {
	$url = trim( (string) $url );
	if ( preg_match( '#^https?://#i', $url ) ) {
		return $url;
	}
	return '';
}
function __( $text, $domain = '' ) {
	return $text;
}
function assert_ss( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
}

require dirname( __DIR__ ) . '/includes/class-lunara-journal-social-suite.php';
require dirname( __DIR__ ) . '/includes/dispatch/class-sources.php';

// 1. Registers meta box on both canonical `journal` CPT and legacy `post`.
Lunara_Journal_Social_Suite::register_meta_box();
$screens = array_column( $lunara_test_boxes, 'screen' );
assert_ss( in_array( 'journal', $screens, true ), 'Social Suite attaches to journal CPT.' );
assert_ss( in_array( 'post', $screens, true ), 'Social Suite attaches to legacy post type.' );

// 2. save_for_post preserves _cd_* keys, joins xThread arrays, strips unsafe HTML & JS URLs.
Lunara_Journal_Social_Suite::save_for_post(
	42,
	array(
		'academicLens'     => '<b>Bazinian realism</b>',
		'xPost'            => 'Punchy take <script>alert(1)</script>',
		'xThread'          => array( 'Part 1', '  ', 'Part 2' ),
		'blueskyPost'      => 'Bluesky note',
		'instagramCaption' => 'IG caption',
		'sourceName'       => 'Dark Horizons',
		'sourceUrl'        => 'javascript:alert(1)',
	)
);
$stored = Lunara_Journal_Social_Suite::get_for_post( 42 );
assert_ss( 'Bazinian realism' === $stored['academicLens'], 'academicLens stripped and saved.' );
assert_ss( false === strpos( $stored['xPost'], '<script>' ), 'xPost sanitized.' );
assert_ss( "Part 1\n\nPart 2" === $stored['xThread'], 'xThread array joined cleanly.' );
assert_ss( '' === $stored['sourceUrl'], 'Invalid sourceUrl rejected.' );
assert_ss( 'Dark Horizons' === $stored['sourceName'], 'sourceName saved.' );

// 3. All 3 missing Celluloid Dispatch RSS sources present with image_reuse_allowed => false.
$defaults = Lunara_Dispatch_Sources::defaults();
$ids      = array();
foreach ( $defaults as $src ) {
	$ids[ $src['id'] ] = $src;
}
foreach ( array( 'dark-horizons', 'the-wrap', 'hollywood-reporter', 'world-of-reel', 'deadline', 'variety', 'film-stage' ) as $id ) {
	assert_ss( isset( $ids[ $id ] ), "Feed {$id} present in defaults()." );
	assert_ss( false === $ids[ $id ]['image_reuse_allowed'], "Feed {$id} forbids automatic image reuse." );
}

// 4. All 4 editorial writing modalities exist with non-empty prompt instructions.
$modalities = Lunara_Journal_Social_Suite::modalities();
foreach ( array( 'auteur', 'industry', 'festival', 'theory' ) as $slug ) {
	assert_ss( isset( $modalities[ $slug ] ), "Modality {$slug} exists." );
	assert_ss( '' !== trim( Lunara_Journal_Social_Suite::modality_instruction( $slug ) ), "Modality {$slug} has prompt instruction." );
}
assert_ss( 'industry' === Lunara_Journal_Social_Suite::sanitize_modality( 'industry' ), 'Valid modality accepted.' );
assert_ss( 'auteur' === Lunara_Journal_Social_Suite::sanitize_modality( 'nonexistent' ), 'Invalid modality falls back to auteur.' );
Lunara_Journal_Social_Suite::save_for_post( 42, array( 'editorialModality' => 'festival' ) );
assert_ss( 'festival' === Lunara_Journal_Social_Suite::get_for_post( 42 )['editorialModality'], 'Per-post modality saved and read back.' );

echo "PASS: social-suite-runtime (all checks passed)\n";
