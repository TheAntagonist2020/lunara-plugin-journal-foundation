<?php
/**
 * Behavior tests for Lunara_Journal_Celluloid_Wire.
 * Run via PHP CLI in lunara-plugin-journal-foundation CI.
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

// Lightweight WordPress function stubs for isolated CLI execution.
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ) { return trim( strip_tags( (string) $str ) ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $str ) { return strip_tags( (string) $str ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $str ) { return htmlspecialchars( (string) $str, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) { return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : ''; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) { return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : ''; }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $html ) { return (string) $html; }
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) { return gmdate( 'Y-m-d H:i:s' ); }
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { return (string) $text; }
}

require_once dirname( __DIR__ ) . '/includes/class-lunara-journal-social-suite.php';
require_once dirname( __DIR__ ) . '/includes/class-lunara-journal-celluloid-wire.php';

$sample_story = array(
	'headline'         => 'Kelly Reichardt Sets 16mm Autumn Shoot in Maine',
	'dek'              => 'Reichardt teams with Josh O’Connor for a coastal feature shot on Super 16mm.',
	'body'             => "## Heading Should Strip\n\nFirst paragraph on celluloid.\n\nSecond paragraph on distribution.",
	'pullQuote'        => 'Small-gauge cinema turns landscape into rhythm.',
	'academicLens'     => 'Slow Cinema & Spatial Realism',
	'xPost'            => 'Reichardt back on Super 16mm with Josh O’Connor.',
	'xThread'          => array( 'Hook post.', 'Critical cut.', 'Read on LUNARA FILM.' ),
	'blueskyPost'      => 'Super 16mm in Maine is the news of the week.',
	'instagramCaption' => 'Super 16mm returns to coastal Maine.',
	'tags'             => array( 'Kelly Reichardt', '16mm' ),
);

$html = Lunara_Journal_Celluloid_Wire::format_journal_html(
	$sample_story,
	'World of Reel',
	'https://www.worldofreel.com/blog/test-item'
);

if ( preg_match( '/<h2\b/i', $html ) ) {
	fwrite( STDERR, "FAIL: Journal HTML must never contain <h2> headings.\n" );
	exit( 1 );
}
if ( false !== stripos( $html, 'style=' ) ) {
	fwrite( STDERR, "FAIL: Journal HTML must never emit inline styles.\n" );
	exit( 1 );
}

$payload = Lunara_Journal_Celluloid_Wire::build_ingest_payload(
	$sample_story,
	'World of Reel',
	'https://www.worldofreel.com/blog/test-item',
	'Casting & Production',
	'festival'
);

if ( 'needs_chatgpt_review' !== $payload['fields']['journal_status'] || 0 !== $payload['fields']['journal_ready_for_review'] ) {
	fwrite( STDERR, "FAIL: Ingest payload must enforce draft-first review state.\n" );
	exit( 1 );
}
if ( empty( $payload['fields']['journal_source_items'][0]['source_url'] ) ) {
	fwrite( STDERR, "FAIL: Ingest payload must include required source_url.\n" );
	exit( 1 );
}
if ( strlen( $payload['fields']['journal_seo_description'] ) > 155 ) {
	fwrite( STDERR, "FAIL: SEO description exceeds 155 characters.\n" );
	exit( 1 );
}
if ( false === strpos( $payload['fields']['journal_social_typefully_notes'], 'X THREAD' ) ) {
	fwrite( STDERR, "FAIL: Social suite notes missing X THREAD block.\n" );
	exit( 1 );
}

$social_meta = Lunara_Journal_Celluloid_Wire::build_social_suite_meta(
	$sample_story,
	'World of Reel',
	'https://www.worldofreel.com/blog/test-item',
	'festival'
);
if ( 'festival' !== $social_meta['_cd_editorial_modality'] ) {
	fwrite( STDERR, "FAIL: Social suite meta must persist canonical _cd_editorial_modality.\n" );
	exit( 1 );
}
if ( 'Slow Cinema & Spatial Realism' !== $social_meta['_cd_academic_lens'] ) {
	fwrite( STDERR, "FAIL: Social suite meta must persist canonical _cd_academic_lens.\n" );
	exit( 1 );
}
if ( 'https://www.worldofreel.com/blog/test-item' !== $social_meta['_cd_source_url'] ) {
	fwrite( STDERR, "FAIL: Social suite meta must persist canonical _cd_source_url.\n" );
	exit( 1 );
}

$feeds = Lunara_Journal_Celluloid_Wire::get_default_feeds();
if ( 7 !== count( $feeds ) ) {
	fwrite( STDERR, "FAIL: Expected 7 default RSS wire feeds.\n" );
	exit( 1 );
}

echo "OK: Lunara_Journal_Celluloid_Wire behavior checks passed.\n";
