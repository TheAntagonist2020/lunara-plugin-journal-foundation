<?php
/**
 * Runtime contract for Lunara_Journal_Image_Framing, Image_Guard framing metadata,
 * non-upscaling crops, Dispatch block slot framing, and Core 0.12.0+ delegation.
 *
 * Run: php tests/journal-framing-runtime.php
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['jf_meta']             = array();
$GLOBALS['jf_thumbs']           = array();
$GLOBALS['jf_files']            = array();
$GLOBALS['jf_urls']             = array();
$GLOBALS['jf_att_meta']         = array();
$GLOBALS['jf_mimes']            = array();
$GLOBALS['jf_post_types']       = array( 42 => 'journal', 9 => 'attachment', 15 => 'attachment', 43 => 'journal' );
$GLOBALS['jf_registered_meta']  = array();
$GLOBALS['jf_pre_registered']   = array();
$GLOBALS['jf_actions']          = array();
$GLOBALS['jf_filters']          = array();
$GLOBALS['jf_crop_calls']       = array();
$GLOBALS['jf_fast_desk_clears'] = 0;
$GLOBALS['jf_can']              = true;
$GLOBALS['jf_tmp_dir']          = sys_get_temp_dir() . '/lunara-jf-framing-' . getmypid();
@mkdir( $GLOBALS['jf_tmp_dir'], 0777, true );

function jf_assert( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	$GLOBALS['jf_checks'] = ( $GLOBALS['jf_checks'] ?? 0 ) + 1;
}

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $v ) ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_title( $v ) { return sanitize_key( str_replace( ' ', '-', (string) $v ) ); }
function esc_url_raw( $v ) { return trim( (string) $v ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $v, $d = '' ) { unset( $d ); return esc_html( $v ); }
function esc_attr__( $v, $d = '' ) { unset( $d ); return esc_attr( $v ); }
function __( $v, $d = '' ) { unset( $d ); return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function current_user_can( $cap, $id = 0 ) { unset( $cap, $id ); return (bool) $GLOBALS['jf_can']; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['jf_actions'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio, 'args' => $args ); }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['jf_filters'][ $tag ][] = $cb; }
function do_action( $tag ) {
	$args = func_get_args();
	array_shift( $args );
	foreach ( $GLOBALS['jf_actions'][ $tag ] ?? array() as $entry ) {
		call_user_func_array( $entry['cb'], array_slice( $args, 0, (int) $entry['args'] ) );
	}
}
function registered_meta_key_exists( $object_type, $meta_key, $object_subtype = '' ) {
	unset( $object_type );
	return ! empty( $GLOBALS['jf_pre_registered'][ $object_subtype ][ $meta_key ] );
}
function register_post_meta( $post_type, $key, $args ) {
	$GLOBALS['jf_registered_meta'][ $post_type ][ $key ] = $args;
}
function get_post_type( $id ) { return $GLOBALS['jf_post_types'][ (int) $id ] ?? ''; }
function get_post( $id ) {
	$type = get_post_type( $id );
	return '' !== $type ? (object) array( 'ID' => (int) $id, 'post_type' => $type, 'post_title' => 'Film Story ' . (int) $id ) : null;
}
function get_post_meta( $id, $key = '', $single = false ) {
	$meta = $GLOBALS['jf_meta'][ (int) $id ] ?? array();
	if ( '' === $key ) {
		return $meta;
	}
	if ( ! array_key_exists( $key, $meta ) ) {
		return $single ? '' : array();
	}
	return $single ? $meta[ $key ] : array( $meta[ $key ] );
}
function update_post_meta( $id, $key, $value ) {
	$existed                                  = isset( $GLOBALS['jf_meta'][ (int) $id ][ $key ] );
	$GLOBALS['jf_meta'][ (int) $id ][ $key ] = $value;
	do_action( $existed ? 'updated_post_meta' : 'added_post_meta', 1, (int) $id, $key, $value );
	return true;
}
function get_post_thumbnail_id( $id ) { return $GLOBALS['jf_thumbs'][ (int) $id ] ?? 0; }
function wp_attachment_is_image( $id ) { return 'attachment' === get_post_type( $id ); }
function get_post_mime_type( $id ) { return $GLOBALS['jf_mimes'][ (int) $id ] ?? 'image/png'; }
function get_attached_file( $id ) { return $GLOBALS['jf_files'][ (int) $id ] ?? ''; }
function wp_get_attachment_url( $id ) { return $GLOBALS['jf_urls'][ (int) $id ] ?? ''; }
function wp_get_attachment_metadata( $id ) { return $GLOBALS['jf_att_meta'][ (int) $id ] ?? array(); }
function wp_get_attachment_image_src( $id, $size = 'full' ) {
	unset( $size );
	$url = wp_get_attachment_url( $id );
	$m   = wp_get_attachment_metadata( $id );
	return '' !== $url ? array( $url, (int) ( $m['width'] ?? 0 ), (int) ( $m['height'] ?? 0 ), false ) : false;
}
function wp_get_upload_dir() {
	return array(
		'basedir' => $GLOBALS['jf_tmp_dir'],
		'baseurl' => 'https://example.com/wp-content/uploads',
		'error'   => false,
	);
}

class JF_Test_Image_Editor {
	private $file;
	private $crop_w = 0;
	private $crop_h = 0;
	private $src_resource = null;

	public function __construct( $file ) {
		$this->file = $file;
	}

	public function crop( $src_x, $src_y, $src_w, $src_h, $dst_w, $dst_h, $crop = false ) {
		unset( $crop );
		$GLOBALS['jf_crop_calls'][] = array(
			'file'  => $this->file,
			'src_x' => $src_x,
			'src_y' => $src_y,
			'src_w' => $src_w,
			'src_h' => $src_h,
			'dst_w' => $dst_w,
			'dst_h' => $dst_h,
		);
		$this->crop_w = (int) $dst_w;
		$this->crop_h = (int) $dst_h;

		if ( extension_loaded( 'gd' ) && is_file( $this->file ) ) {
			$img = @imagecreatefrompng( $this->file );
			if ( $img ) {
				$out = imagecreatetruecolor( $dst_w, $dst_h );
				imagecopyresampled( $out, $img, 0, 0, $src_x, $src_y, $dst_w, $dst_h, $src_w, $src_h );
				imagedestroy( $img );
				$this->src_resource = $out;
			}
		}
		return true;
	}

	public function save( $destfilename = null ) {
		$path = (string) $destfilename;
		if ( $this->src_resource ) {
			imagepng( $this->src_resource, $path );
			imagedestroy( $this->src_resource );
			$this->src_resource = null;
		} else {
			file_put_contents( $path, 'cropped-' . $this->crop_w . 'x' . $this->crop_h );
		}
		return array(
			'path'   => $path,
			'file'   => basename( $path ),
			'width'  => $this->crop_w,
			'height' => $this->crop_h,
		);
	}
}

function wp_get_image_editor( $file ) {
	if ( ! is_file( $file ) ) {
		return new WP_Error( 'error_loading_image', 'Missing source file.' );
	}
	return new JF_Test_Image_Editor( $file );
}

class Lunara_Journal_Fast_Desk {
	public static function invalidate_cache() { $GLOBALS['jf_fast_desk_clears']++; }
}

// Block renderer WP stubs for Dispatch integration assertions.
function post_type_exists( $t ) { return 'journal' === $t; }
function taxonomy_exists( $t ) { return 'journal_type' === $t; }
function wp_style_is( ...$a ) { return true; }
function wp_enqueue_style( ...$a ) {}
function wp_reset_postdata() {}
function get_the_ID() { return $GLOBALS['jf_loop_post_id'] ?? 42; }
function has_post_thumbnail() { return get_post_thumbnail_id( get_the_ID() ) > 0; }
function get_the_terms( $id, $tax ) { unset( $id, $tax ); return array( (object) array( 'name' => 'Signal' ) ); }
function the_permalink() { echo 'https://example.com/journal/' . get_the_ID() . '/'; }
function the_title() { echo 'Framed Journal Dispatch'; }
function get_the_title( $id = 0 ) { return 'Framed Journal Dispatch ' . (int) $id; }
function get_the_date( $f = '' ) { return 'c' === $f ? '2026-10-24T12:00:00Z' : 'Oct 24, 2026'; }
function get_the_excerpt() { return 'Lead paragraph.'; }
function wp_trim_words( $v, $n = 20 ) { unset( $n ); return $v; }
function wpautop( $v ) { return '<p>' . $v . '</p>'; }
function wp_kses_post( $v ) { return $v; }
function get_the_post_thumbnail( $post_id, $size, $attr ) {
	unset( $size );
	$url   = wp_get_attachment_url( get_post_thumbnail_id( $post_id ) );
	$style = isset( $attr['style'] ) ? ' style="' . esc_attr( $attr['style'] ) . '"' : '';
	return '<img src="' . esc_url( $url ) . '" loading="' . esc_attr( $attr['loading'] ) . '" fetchpriority="' . esc_attr( $attr['fetchpriority'] ) . '" sizes="auto, ' . esc_attr( $attr['sizes'] ) . '"' . $style . ' />';
}
class WP_Query {
	private $ids;
	private $pos = 0;
	public function __construct( $args ) {
		unset( $args );
		$this->ids = $GLOBALS['jf_query_ids'] ?? array( 42, 43 );
	}
	public function have_posts() { return $this->pos < count( $this->ids ); }
	public function the_post() { $GLOBALS['jf_loop_post_id'] = $this->ids[ $this->pos++ ]; }
}

define( 'LUNARA_DISPATCH_URL', '/dispatch/' );
define( 'LUNARA_DISPATCH_VERSION', 'test' );

require_once dirname( __DIR__ ) . '/includes/class-lunara-journal-image-guard.php';
require_once dirname( __DIR__ ) . '/includes/class-lunara-journal-image-framing.php';
require_once dirname( __DIR__ ) . '/includes/dispatch/class-blocks.php';

Lunara_Journal_Image_Framing::bootstrap();

// 1. Meta registration respects pre-registered Core keys and registers journal + attachment keys.
$GLOBALS['jf_pre_registered']['journal']['_lunara_focal_x'] = true;
Lunara_Journal_Image_Framing::register_meta();
jf_assert( ! isset( $GLOBALS['jf_registered_meta']['journal']['_lunara_focal_x'] ), 'Already registered Core key must not be overwritten.' );
jf_assert( isset( $GLOBALS['jf_registered_meta']['journal']['_lunara_image_framing_slots'] ) && ! empty( $GLOBALS['jf_registered_meta']['journal']['_lunara_image_framing_slots']['show_in_rest'] ), '_lunara_image_framing_slots must register with show_in_rest.' );
jf_assert( isset( $GLOBALS['jf_registered_meta']['attachment']['_lunara_image_crops'] ) && ! empty( $GLOBALS['jf_registered_meta']['attachment']['_lunara_image_crops']['show_in_rest'] ), '_lunara_image_crops must register on attachment with show_in_rest.' );

// 2. Sanitizers and clamping.
jf_assert( 0 === Lunara_Journal_Image_Framing::sanitize_focal_x( -12 ) && 100 === Lunara_Journal_Image_Framing::sanitize_focal_x( 140 ), 'Focal X must clamp 0..100.' );
jf_assert( 30 === Lunara_Journal_Image_Framing::sanitize_focal_y( 'not-a-number' ), 'Invalid Focal Y must fall back to default 30.' );
jf_assert( 100 === Lunara_Journal_Image_Framing::sanitize_zoom( 40 ) && 160 === Lunara_Journal_Image_Framing::sanitize_zoom( 250 ), 'Zoom must clamp 100..160.' );
jf_assert( 'contain' === Lunara_Journal_Image_Framing::sanitize_fit( 'full' ) && 'cover' === Lunara_Journal_Image_Framing::sanitize_fit( 'invalid' ), 'Fit must map full->contain and unknown->cover.' );

// 3. Per-slot precedence: defaults -> attachment -> post global -> post slot override.
$GLOBALS['jf_thumbs'][42] = 9;
$def = Lunara_Journal_Image_Framing::get_framing( 42, 'card' );
jf_assert( 50 === $def['focal_x'] && 30 === $def['focal_y'] && 100 === $def['zoom'] && 'cover' === $def['fit'] && false === $def['has_custom'], 'Default framing must be 50/30/100/cover.' );

update_post_meta( 9, '_lunara_focal_x', 22 );
update_post_meta( 9, '_lunara_focal_y', 18 );
$from_att = Lunara_Journal_Image_Framing::get_framing( 42, 'card' );
jf_assert( 22 === $from_att['focal_x'] && 18 === $from_att['focal_y'] && true === $from_att['has_custom'], 'Post without framing must fall back to attachment framing.' );

update_post_meta( 42, '_lunara_focal_x', 65 );
update_post_meta( 42, '_lunara_image_zoom', 135 );
$from_post = Lunara_Journal_Image_Framing::get_framing( 42, 'card' );
jf_assert( 65 === $from_post['focal_x'] && 135 === $from_post['zoom'], 'Post global framing must override attachment framing.' );

update_post_meta( 42, '_lunara_image_framing_slots', array(
	'card' => array( 'focal_x' => 15, 'focal_y' => 75, 'zoom' => 115, 'fit' => 'contain', 'aspect' => '4:3' ),
) );
$from_slot = Lunara_Journal_Image_Framing::get_framing( 42, 'card' );
jf_assert( 15 === $from_slot['focal_x'] && 75 === $from_slot['focal_y'] && 'contain' === $from_slot['fit'], 'Slot override must take precedence over global post framing.' );

// 4. Create a real 1000x800 PNG (when GD available) or dummy file and test HARD non-upscaling crop clamp!
$small_file = $GLOBALS['jf_tmp_dir'] . '/portrait-1000x800.png';
if ( extension_loaded( 'gd' ) ) {
	$im = imagecreatetruecolor( 1000, 800 );
	imagepng( $im, $small_file );
	imagedestroy( $im );
} else {
	file_put_contents( $small_file, 'png-fixture' );
}
$GLOBALS['jf_files'][9]    = $small_file;
$GLOBALS['jf_urls'][9]     = 'https://example.com/wp-content/uploads/portrait-1000x800.png';
$GLOBALS['jf_att_meta'][9] = array( 'width' => 1000, 'height' => 800 );
$GLOBALS['jf_mimes'][9]    = 'image/png';

$clears_before = $GLOBALS['jf_fast_desk_clears'];
$upscale_attempt = Lunara_Journal_Image_Framing::crop_attachment( 9, array(
	'aspect'       => '16:9',
	'slot'         => 'journal_hero',
	'focal_x'      => 50,
	'focal_y'      => 20,
	'zoom'         => 100,
	'fit'          => 'cover',
	'target_width' => 1600, // exceeds 1000px source width!
	'post_id'      => 42,
) );
jf_assert( ! is_wp_error( $upscale_attempt ), 'Non-upscaling crop must succeed even when requested target_width exceeds source.' );
jf_assert( $upscale_attempt['width'] <= 1000 && $upscale_attempt['height'] <= 800, 'Unison #1 failed: cropped output exceeded source dimensions.' );
jf_assert( 1000 === $upscale_attempt['width'] && 563 === $upscale_attempt['height'], 'Expected 16:9 crop clamped to source width 1000x563, got ' . $upscale_attempt['width'] . 'x' . $upscale_attempt['height'] );
jf_assert( is_file( $upscale_attempt['file'] ) && $upscale_attempt['file'] !== $small_file, 'Crop must write a non-destructive derivative without overwriting original.' );
if ( extension_loaded( 'gd' ) ) {
	$real_size = getimagesize( $upscale_attempt['file'] );
	jf_assert( 1000 === $real_size[0] && 563 === $real_size[1], 'Actual cropped PNG byte dimensions must match 1000x563.' );
}
jf_assert( $GLOBALS['jf_fast_desk_clears'] > $clears_before, 'Cropping must invalidate Fast Desk cache via lunara_image_framing_updated.' );

// 5. Zoomed downscale crop on 1920x1080 attachment 15.
$wide_file = $GLOBALS['jf_tmp_dir'] . '/wide-1920x1080.png';
if ( extension_loaded( 'gd' ) ) {
	$im2 = imagecreatetruecolor( 1920, 1080 );
	imagepng( $im2, $wide_file );
	imagedestroy( $im2 );
} else {
	file_put_contents( $wide_file, 'png-wide' );
}
$GLOBALS['jf_files'][15]    = $wide_file;
$GLOBALS['jf_urls'][15]     = 'https://example.com/wp-content/uploads/wide-1920x1080.png';
$GLOBALS['jf_att_meta'][15] = array( 'width' => 1920, 'height' => 1080 );
$GLOBALS['jf_mimes'][15]    = 'image/png';

$downscale = Lunara_Journal_Image_Framing::crop_attachment( 15, array(
	'aspect'       => '4:3',
	'slot'         => 'card',
	'focal_x'      => 20,
	'focal_y'      => 70,
	'zoom'         => 150,
	'fit'          => 'cover',
	'target_width' => 800,
) );
jf_assert( ! is_wp_error( $downscale ) && 800 === $downscale['width'] && 600 === $downscale['height'], '4:3 downscale crop must produce 800x600.' );
jf_assert( 960 === $downscale['crop_rect']['w'] && 720 === $downscale['crop_rect']['h'], '150% zoom on 1440x1080 4:3 base rect must crop 960x720.' );
$crops15 = Lunara_Journal_Image_Framing::get_attachment_crops( 15 );
jf_assert( isset( $crops15['4:3']['url'] ) && 800 === $crops15['4:3']['width'], 'Attachment crops registry must store 4:3 crop.' );

// 6. Image_Guard::inspect exposes framing & crops.
$inspected = Lunara_Journal_Image_Guard::inspect( 42 );
jf_assert( isset( $inspected['framing']['slots']['card'] ) && isset( $inspected['crops']['16:9'] ) && ! empty( $inspected['framing']['img_style'] ), 'Image_Guard::inspect must surface framing, img_style, and crops.' );

// 7. Featured-media change prunes stale slot crop_url references cleanly.
Lunara_Journal_Image_Framing::save_post_framing(
	42,
	array( 'slots' => array( 'journal_hero' => array( 'focal_x' => 40, 'focal_y' => 40, 'zoom' => 110, 'fit' => 'cover', 'attachment_id' => 9, 'crop_url' => $upscale_attempt['url'], 'crop_width' => 1000, 'crop_height' => 563 ) ) ),
	9,
	false
);
$GLOBALS['jf_thumbs'][42] = 15;
Lunara_Journal_Image_Framing::save_post_framing( 42, array(), 15, true );
$slots_after_swap = get_post_meta( 42, '_lunara_image_framing_slots', true );
jf_assert( empty( $slots_after_swap['journal_hero']['crop_url'] ) && 15 === (int) $slots_after_swap['journal_hero']['attachment_id'], 'Changing featured_media must clear stale crop_url from previous attachment.' );

// 8. Lunara_Dispatch_Blocks rendering: pre-cropped derivative (no double zoom) vs uncropped framed image.
// Post 42 uses cropped attachment 15 (4:3 -> 800x600); Post 43 uses uncropped attachment 99 with custom zoom 135.
$GLOBALS['jf_thumbs'][42] = 15;
update_post_meta( 42, '_lunara_image_framing_slots', array(
	'journal_hero' => array( 'focal_x' => 25, 'focal_y' => 20, 'zoom' => 140, 'fit' => 'cover', 'aspect' => '16:9' ),
	'card'         => array( 'focal_x' => 20, 'focal_y' => 70, 'zoom' => 150, 'fit' => 'cover', 'aspect' => '4:3', 'attachment_id' => 15, 'crop_url' => $downscale['url'], 'crop_width' => 800, 'crop_height' => 600 ),
) );
$GLOBALS['jf_post_types'][99] = 'attachment';
$GLOBALS['jf_thumbs'][43]     = 99;
$GLOBALS['jf_urls'][99]       = 'https://example.com/wp-content/uploads/uncropped.jpg';
$GLOBALS['jf_att_meta'][99]   = array( 'width' => 1600, 'height' => 900 );
update_post_meta( 43, '_lunara_focal_x', 30 );
update_post_meta( 43, '_lunara_focal_y', 25 );
update_post_meta( 43, '_lunara_image_zoom', 135 );
update_post_meta( 43, '_lunara_image_fit', 'cover' );

$GLOBALS['jf_query_ids'] = array( 42, 43 );
$feed_html = Lunara_Dispatch_Blocks::render_journal_feed( array(
	'showImage'   => true,
	'showExcerpt' => true,
	'showDate'    => true,
	'showType'    => true,
	'layout'      => 'grid',
) );
jf_assert( false !== strpos( $feed_html, basename( $downscale['file'] ) ), 'Grid card with 4:3 crop must render cropped derivative URL.' );
jf_assert( false !== strpos( $feed_html, 'width="800" height="600"' ), 'Cropped derivative must emit measured <= source dimensions.' );
jf_assert( false === strpos( substr( $feed_html, 0, strpos( $feed_html, '</article>' ) ), 'transform:scale' ), 'Already-cropped card image must NEVER emit transform:scale double-zoom.' );
jf_assert( false !== strpos( $feed_html, 'object-position:30% 25%;object-fit:cover;transform-origin:30% 25%;transform:scale(1.35);' ), 'Uncropped framed post 43 must emit focal CSS variables + scale(1.35).' );

// 9. Spotlight hero Unison #3 check with cropped hero.
$hero_crop = Lunara_Journal_Image_Framing::crop_attachment( 15, array(
	'aspect'       => '16:9',
	'slot'         => 'journal_hero',
	'focal_x'      => 50,
	'focal_y'      => 30,
	'zoom'         => 120,
	'fit'          => 'cover',
	'target_width' => 1280,
) );
jf_assert( ! is_wp_error( $hero_crop ) && 1280 === $hero_crop['width'] && 720 === $hero_crop['height'], 'Hero 16:9 crop must produce 1280x720.' );
$spotlight_html = Lunara_Dispatch_Blocks::render_journal_spotlight( array(
	'showImage'   => true,
	'showExcerpt' => true,
	'showDate'    => true,
	'showType'    => true,
) );
jf_assert( 1 === preg_match( '/<img[^>]+loading="eager"[^>]+fetchpriority="high"[^>]+sizes="\(max-width: 760px\)[^"]+"/', $spotlight_html ), 'Spotlight hero image must stay eager + high priority without leading auto sizes.' );
jf_assert( false === strpos( substr( $spotlight_html, 0, strpos( $spotlight_html, '</article>' ) ), 'sizes="auto' ), 'Spotlight hero must never contain leading auto, in sizes.' );

// 10. Subprocess check: Core 0.12.0+ delegation works cleanly when 3-arg Lunara_Image_Framing exists.
$core_probe = <<<'PHP'
<?php
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['core_calls'] = array();
class WP_Error { public function __construct( $c = '', $m = '', $d = array() ) {} }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $v ) ); }
function add_action( ...$a ) {}
function do_action( ...$a ) {}
function get_post_thumbnail_id( $id ) { return 77; }
final class Lunara_Image_Framing {
	public static function get_framing( $post_id, $slot = '', $attachment_id = 0 ) {
		$GLOBALS['core_calls'][] = array( 'get_framing', $post_id, $slot, $attachment_id );
		return array( 'focal_x' => 11, 'focal_y' => 22, 'zoom' => 130, 'fit' => 'contain', 'object_position' => '11% 22%', 'has_custom' => true );
	}
	public static function crop_attachment( $attachment_id, $args = array() ) {
		$GLOBALS['core_calls'][] = array( 'crop_attachment', $attachment_id, $args );
		return array( 'url' => 'https://example.com/core-crop.jpg', 'width' => 1200, 'height' => 675, 'aspect' => '16:9', 'slot' => 'journal_hero' );
	}
	public static function resolve_slot_image_data( $post_id, $slot = '', $attachment_id = 0, $target_aspect = '' ) {
		$GLOBALS['core_calls'][] = array( 'resolve_slot_image_data', $post_id, $slot, $attachment_id, $target_aspect );
		return array( 'attachment_id' => 77, 'url' => 'https://example.com/core-crop.jpg', 'width' => 1200, 'height' => 675, 'source_width' => 1600, 'source_height' => 900, 'is_cropped' => true );
	}
	public static function img_style_attr( $post_id, $slot = '', $attachment_id = 0 ) {
		$GLOBALS['core_calls'][] = array( 'img_style_attr', $post_id, $slot, $attachment_id );
		return '--lunara-focal-x:11%;--lunara-focal-y:22%;object-position:11% 22%;object-fit:contain;transform:scale(1.30);';
	}
}
require $argv[1] . '/includes/class-lunara-journal-image-framing.php';
$f = Lunara_Journal_Image_Framing::get_framing( 42, 'card' );
$c = Lunara_Journal_Image_Framing::crop_attachment( 77, array( 'aspect' => '16:9' ) );
$r = Lunara_Journal_Image_Framing::resolve_slot_image_data( 42, 'journal_hero', 77, '16:9' );
$s = Lunara_Journal_Image_Framing::img_style_attr( 42, 'card', 77, false );
$s_cropped = Lunara_Journal_Image_Framing::img_style_attr( 42, 'card', 77, true );
$called = array_column( $GLOBALS['core_calls'], 0 );
if (
	11 !== $f['focal_x']
	|| 'https://example.com/core-crop.jpg' !== $c['url']
	|| true !== $r['is_cropped']
	|| false === strpos( $s, '--lunara-focal-x:11%' )
	|| false !== strpos( $s_cropped, 'transform:scale' )
	|| array_diff( array( 'get_framing', 'crop_attachment', 'resolve_slot_image_data', 'img_style_attr' ), $called )
) {
	fwrite( STDERR, "Core 0.12.0+ delegation failed: " . json_encode( $called ) . "\n" );
	exit( 1 );
}
echo 'core-delegation-ok';
PHP;
$core_script = $GLOBALS['jf_tmp_dir'] . '/core-probe.php';
file_put_contents( $core_script, $core_probe );
$core_out = array();
$core_rc  = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $core_script ) . ' ' . escapeshellarg( dirname( __DIR__ ) ) . ' 2>&1', $core_out, $core_rc );

// Cleanup temp directory.
foreach ( glob( $GLOBALS['jf_tmp_dir'] . '/*' ) ?: array() as $tmp_file ) {
	@unlink( $tmp_file );
}
@rmdir( $GLOBALS['jf_tmp_dir'] );

jf_assert( 0 === $core_rc && 'core-delegation-ok' === trim( implode( "\n", $core_out ) ), 'Core 0.12.0+ subprocess delegation failed: ' . implode( "\n", $core_out ) );

echo 'Journal framing runtime passed: ' . $GLOBALS['jf_checks'] . " checks.\n";
