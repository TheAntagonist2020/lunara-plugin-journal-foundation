<?php
/**
 * Visual Image Framing, Per-Slot Overrides & Non-Upscaling Crop Engine.
 *
 * Canonical meta schema shared with LUNARA FILM Core (`Lunara_Image_Framing`):
 * - `_lunara_focal_x`             (int 0..100, default 50)
 * - `_lunara_focal_y`             (int 0..100, default 30)
 * - `_lunara_image_zoom`          (int 100..160, default 100)
 * - `_lunara_image_fit`           ('cover'|'contain', normalizing 'full' -> 'contain')
 * - `_lunara_image_framing_slots` (per-slot overrides: hero_banner, card, journal_hero,
 *                                  context_shot, visual_evidence, thematic_echo, featured, mobile_portrait)
 * - `_lunara_image_crops`         (per-attachment cropped derivative registry, strictly <= source dimensions)
 *
 * Delegates to `Lunara_Image_Framing` when LUNARA FILM Core 0.12.0+ is active and
 * provides a complete standalone WordPress `wp_get_image_editor()` fallback otherwise.
 *
 * @package Lunara_Journal_Foundation
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Lunara_Journal_Image_Framing', false ) ) :
final class Lunara_Journal_Image_Framing {

	const META_FOCAL_X = '_lunara_focal_x';
	const META_FOCAL_Y = '_lunara_focal_y';
	const META_ZOOM    = '_lunara_image_zoom';
	const META_FIT     = '_lunara_image_fit';
	const META_SLOTS   = '_lunara_image_framing_slots';
	const META_CROPS   = '_lunara_image_crops';

	const DEFAULT_X    = 50;
	const DEFAULT_Y    = 30;
	const DEFAULT_ZOOM = 100;
	const DEFAULT_FIT  = 'cover';

	/**
	 * Guarded meta keys whose mutations invalidate Journal caches.
	 *
	 * @var array<int,string>
	 */
	private static $watched_meta_keys = array(
		'_lunara_focal_x',
		'_lunara_focal_y',
		'_lunara_image_zoom',
		'_lunara_image_fit',
		'_lunara_image_framing_slots',
		'_lunara_image_crops',
		'_thumbnail_id',
	);

	/**
	 * Register WordPress hooks without top-level side effects.
	 */
	public static function bootstrap() {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		// Run after LUNARA FILM Core (priority 30) so Core-registered meta takes precedence.
		add_action( 'init', array( __CLASS__, 'register_meta' ), 35 );
		add_action( 'lunara_image_framing_updated', array( __CLASS__, 'on_framing_updated' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta_changed' ), 10, 4 );
		add_action( 'save_post_journal', array( __CLASS__, 'on_save_journal' ), 30, 1 );
	}

	/**
	 * Allowed framing slots across Journal, Reviews, and Theme surfaces.
	 *
	 * @return array<int,string>
	 */
	public static function allowed_slots() {
		return array(
			'hero_banner',
			'card',
			'journal_hero',
			'context_shot',
			'visual_evidence',
			'thematic_echo',
			'featured',
			'mobile_portrait',
		);
	}

	/**
	 * Allowed aspect ratio tokens for server-side cropping.
	 *
	 * @return array<int,string>
	 */
	public static function allowed_aspects() {
		return array( '16:9', '4:3', '3:4', '2:3', '1:1', 'custom' );
	}

	/**
	 * Register canonical framing meta keys on journal and attachment with show_in_rest => true.
	 */
	public static function register_meta() {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}

		$post_types = array( 'journal', 'attachment' );
		foreach ( $post_types as $post_type ) {
			self::register_meta_if_missing(
				$post_type,
				self::META_FOCAL_X,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => self::DEFAULT_X,
					'show_in_rest'      => true,
					'sanitize_callback' => array( __CLASS__, 'sanitize_focal_x' ),
					'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
				)
			);
			self::register_meta_if_missing(
				$post_type,
				self::META_FOCAL_Y,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => self::DEFAULT_Y,
					'show_in_rest'      => true,
					'sanitize_callback' => array( __CLASS__, 'sanitize_focal_y' ),
					'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
				)
			);
			self::register_meta_if_missing(
				$post_type,
				self::META_ZOOM,
				array(
					'type'              => 'integer',
					'single'            => true,
					'default'           => self::DEFAULT_ZOOM,
					'show_in_rest'      => true,
					'sanitize_callback' => array( __CLASS__, 'sanitize_zoom' ),
					'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
				)
			);
			self::register_meta_if_missing(
				$post_type,
				self::META_FIT,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => self::DEFAULT_FIT,
					'show_in_rest'      => true,
					'sanitize_callback' => array( __CLASS__, 'sanitize_fit' ),
					'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
				)
			);
		}

		self::register_meta_if_missing(
			'journal',
			self::META_SLOTS,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => true,
					),
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize_slots' ),
				'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
			)
		);

		self::register_meta_if_missing(
			'attachment',
			self::META_CROPS,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => true,
					),
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize_crops' ),
				'auth_callback'     => array( __CLASS__, 'can_edit_meta' ),
			)
		);
	}

	/**
	 * Register post meta only if not already registered (e.g. by LUNARA FILM Core).
	 *
	 * @param string $post_type Post type slug.
	 * @param string $meta_key  Meta key.
	 * @param array  $args      Registration args.
	 */
	private static function register_meta_if_missing( $post_type, $meta_key, array $args ) {
		if ( function_exists( 'registered_meta_key_exists' ) && registered_meta_key_exists( 'post', $meta_key, $post_type ) ) {
			return;
		}
		register_post_meta( $post_type, $meta_key, $args );
	}

	/**
	 * Meta capability callback.
	 *
	 * @param bool   $allowed  Default allowed.
	 * @param string $meta_key Meta key.
	 * @param int    $post_id  Post ID.
	 * @return bool
	 */
	public static function can_edit_meta( $allowed = false, $meta_key = '', $post_id = 0 ) {
		unset( $allowed, $meta_key );
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		$post_id = (int) $post_id;
		return $post_id > 0 ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'edit_posts' );
	}

	/**
	 * Invalidate Journal caches when framing or crops update.
	 *
	 * @param int    $post_id       Post ID.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $slot          Slot slug.
	 */
	public static function on_framing_updated( $post_id = 0, $attachment_id = 0, $slot = '' ) {
		unset( $attachment_id, $slot );
		$post_id = absint( $post_id );
		if ( class_exists( 'Lunara_Journal_Image_Guard' ) ) {
			Lunara_Journal_Image_Guard::clear_cache( $post_id );
		}
		if ( class_exists( 'Lunara_Journal_Fast_Desk' ) ) {
			Lunara_Journal_Fast_Desk::invalidate_cache();
		}
	}

	/**
	 * Invalidate caches on framing/crop/thumbnail meta mutations.
	 *
	 * @param int    $meta_id    Meta row ID.
	 * @param int    $object_id  Post or attachment ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public static function on_meta_changed( $meta_id, $object_id, $meta_key, $meta_value = '' ) {
		unset( $meta_id, $meta_value );
		if ( ! in_array( (string) $meta_key, self::$watched_meta_keys, true ) ) {
			return;
		}
		$object_id = absint( $object_id );
		$post_type = function_exists( 'get_post_type' ) ? (string) get_post_type( $object_id ) : '';
		if ( 'attachment' === $post_type ) {
			if ( class_exists( 'Lunara_Journal_Image_Guard' ) ) {
				Lunara_Journal_Image_Guard::clear_cache( 0 );
			}
			if ( class_exists( 'Lunara_Journal_Fast_Desk' ) ) {
				Lunara_Journal_Fast_Desk::invalidate_cache();
			}
			return;
		}
		if ( '' === $post_type || 'journal' === $post_type ) {
			self::on_framing_updated( $object_id, 0, '' );
		}
	}

	/**
	 * Clear caches after Journal post save (runs after Core framing save at priority 25).
	 *
	 * @param int $post_id Journal post ID.
	 */
	public static function on_save_journal( $post_id ) {
		$post_id = absint( $post_id );
		if ( class_exists( 'Lunara_Journal_Image_Guard' ) ) {
			Lunara_Journal_Image_Guard::clear_cache( $post_id );
		}
		if ( class_exists( 'Lunara_Journal_Fast_Desk' ) ) {
			Lunara_Journal_Fast_Desk::invalidate_cache();
		}
	}

	/**
	 * Clamp focal X percentage (0..100).
	 *
	 * @param mixed $value Raw input.
	 * @return int
	 */
	public static function sanitize_focal_x( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return self::DEFAULT_X;
		}
		return max( 0, min( 100, (int) round( (float) $value ) ) );
	}

	/**
	 * Clamp focal Y percentage (0..100).
	 *
	 * @param mixed $value Raw input.
	 * @return int
	 */
	public static function sanitize_focal_y( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return self::DEFAULT_Y;
		}
		return max( 0, min( 100, (int) round( (float) $value ) ) );
	}

	/**
	 * Clamp zoom percentage (100..160).
	 *
	 * @param mixed $value Raw input.
	 * @return int
	 */
	public static function sanitize_zoom( $value ) {
		if ( ! is_scalar( $value ) || '' === trim( (string) $value ) || ! is_numeric( $value ) ) {
			return self::DEFAULT_ZOOM;
		}
		return max( 100, min( 160, (int) round( (float) $value ) ) );
	}

	/**
	 * Allowlist fit mode: 'cover' or 'contain' (normalizing 'full' -> 'contain').
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	public static function sanitize_fit( $value ) {
		$v = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		if ( in_array( $v, array( 'contain', 'full' ), true ) ) {
			return 'contain';
		}
		return 'cover';
	}

	/**
	 * Check whether raw aspect value is valid.
	 *
	 * @param mixed $value Raw input.
	 * @return bool
	 */
	public static function is_valid_aspect( $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
		$normalized = self::normalize_aspect_token( $value );
		return '' !== $normalized;
	}

	/**
	 * Normalize an aspect token, returning '' when unsupported.
	 *
	 * @param string $value Raw aspect string.
	 * @return string
	 */
	private static function normalize_aspect_token( $value ) {
		$v   = strtolower( trim( (string) $value ) );
		$map = array(
			'16:9'   => '16:9',
			'16-9'   => '16:9',
			'16x9'   => '16:9',
			'4:3'    => '4:3',
			'4-3'    => '4:3',
			'4x3'    => '4:3',
			'3:4'    => '3:4',
			'3-4'    => '3:4',
			'3x4'    => '3:4',
			'2:3'    => '2:3',
			'2-3'    => '2:3',
			'2x3'    => '2:3',
			'1:1'    => '1:1',
			'1-1'    => '1:1',
			'1x1'    => '1:1',
			'custom' => 'custom',
		);
		return isset( $map[ $v ] ) ? $map[ $v ] : '';
	}

	/**
	 * Sanitize an aspect ratio token with fallback default.
	 *
	 * @param mixed  $value    Raw input.
	 * @param string $fallback Fallback aspect when empty/invalid.
	 * @return string
	 */
	public static function sanitize_aspect( $value, $fallback = '16:9' ) {
		if ( ! is_scalar( $value ) ) {
			return $fallback;
		}
		$normalized = self::normalize_aspect_token( (string) $value );
		return '' !== $normalized ? $normalized : $fallback;
	}

	/**
	 * Sanitize a slot slug against the canonical allowlist.
	 *
	 * @param mixed $value Raw slot.
	 * @return string Valid slot slug or ''.
	 */
	public static function sanitize_slot( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$slug = function_exists( 'sanitize_key' )
			? sanitize_key( (string) $value )
			: preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
		return in_array( $slug, self::allowed_slots(), true ) ? $slug : '';
	}

	/**
	 * Default aspect ratio associated with a slot.
	 *
	 * @param string $slot Slot slug.
	 * @return string
	 */
	public static function default_aspect_for_slot( $slot ) {
		switch ( self::sanitize_slot( $slot ) ) {
			case 'card':
			case 'context_shot':
			case 'visual_evidence':
				return '4:3';
			case 'mobile_portrait':
				return '3:4';
			case 'thematic_echo':
				return '2:3';
			case 'hero_banner':
			case 'journal_hero':
			case 'featured':
			default:
				return '16:9';
		}
	}

	/**
	 * Default slot slug associated with an aspect ratio.
	 *
	 * @param string $aspect Aspect token.
	 * @return string
	 */
	public static function default_slot_for_aspect( $aspect ) {
		switch ( self::sanitize_aspect( $aspect ) ) {
			case '4:3':
				return 'card';
			case '3:4':
				return 'mobile_portrait';
			case '2:3':
				return 'thematic_echo';
			case '16:9':
			default:
				return 'journal_hero';
		}
	}

	/**
	 * Numeric width/height ratio for an aspect token, or 0.0 for custom.
	 *
	 * @param string $aspect Aspect token.
	 * @return float
	 */
	public static function aspect_ratio_float( $aspect ) {
		switch ( self::sanitize_aspect( $aspect ) ) {
			case '16:9':
				return 16.0 / 9.0;
			case '4:3':
				return 4.0 / 3.0;
			case '3:4':
				return 3.0 / 4.0;
			case '2:3':
				return 2.0 / 3.0;
			case '1:1':
				return 1.0;
			case 'custom':
			default:
				return 0.0;
		}
	}

	/**
	 * Sanitize a pixel crop rectangle and optionally clamp inside source dimensions.
	 *
	 * @param mixed $rect  Raw rectangle array.
	 * @param int   $src_w Source image width (0 if unknown).
	 * @param int   $src_h Source image height (0 if unknown).
	 * @return array{x:int,y:int,w:int,h:int}|null
	 */
	public static function sanitize_crop_rect( $rect, $src_w = 0, $src_h = 0 ) {
		if ( ! is_array( $rect ) ) {
			return null;
		}
		foreach ( array( 'x', 'y', 'w', 'h' ) as $k ) {
			if ( ! isset( $rect[ $k ] ) || ! is_numeric( $rect[ $k ] ) ) {
				return null;
			}
		}
		$x     = max( 0, (int) round( (float) $rect['x'] ) );
		$y     = max( 0, (int) round( (float) $rect['y'] ) );
		$w     = (int) round( (float) $rect['w'] );
		$h     = (int) round( (float) $rect['h'] );
		$src_w = (int) $src_w;
		$src_h = (int) $src_h;
		if ( $w < 1 || $h < 1 ) {
			return null;
		}
		if ( $src_w > 0 && $src_h > 0 ) {
			$x = min( max( 0, $src_w - 1 ), $x );
			$y = min( max( 0, $src_h - 1 ), $y );
			$w = max( 1, min( $src_w - $x, $w ) );
			$h = max( 1, min( $src_h - $y, $h ) );
		}
		return array(
			'x' => $x,
			'y' => $y,
			'w' => $w,
			'h' => $h,
		);
	}

	/**
	 * Sanitize one slot override entry.
	 *
	 * @param mixed  $entry Raw slot array.
	 * @param string $slot  Slot slug.
	 * @return array<string,mixed>
	 */
	public static function sanitize_slot_entry( $entry, $slot = '' ) {
		$entry = is_array( $entry ) ? $entry : array();
		$out   = array(
			'focal_x' => self::sanitize_focal_x( isset( $entry['focal_x'] ) ? $entry['focal_x'] : self::DEFAULT_X ),
			'focal_y' => self::sanitize_focal_y( isset( $entry['focal_y'] ) ? $entry['focal_y'] : self::DEFAULT_Y ),
			'zoom'    => self::sanitize_zoom( isset( $entry['zoom'] ) ? $entry['zoom'] : self::DEFAULT_ZOOM ),
			'fit'     => self::sanitize_fit( isset( $entry['fit'] ) ? $entry['fit'] : self::DEFAULT_FIT ),
		);
		$aspect = isset( $entry['aspect'] ) ? self::normalize_aspect_token( (string) $entry['aspect'] ) : '';
		if ( '' === $aspect && '' !== $slot ) {
			$aspect = self::default_aspect_for_slot( $slot );
		}
		if ( '' !== $aspect ) {
			$out['aspect'] = $aspect;
		}
		if ( ! empty( $entry['attachment_id'] ) && is_numeric( $entry['attachment_id'] ) ) {
			$att_id = abs( (int) $entry['attachment_id'] );
			if ( $att_id > 0 ) {
				$out['attachment_id'] = $att_id;
			}
		}
		if ( ! empty( $entry['crop_rect'] ) ) {
			$rect = self::sanitize_crop_rect( $entry['crop_rect'] );
			if ( is_array( $rect ) ) {
				$out['crop_rect'] = $rect;
			}
		}
		if ( ! empty( $entry['crop_url'] ) && is_string( $entry['crop_url'] ) ) {
			$crop_url = self::clean_url( $entry['crop_url'] );
			if ( '' !== $crop_url ) {
				$out['crop_url']    = $crop_url;
				$out['crop_width']  = isset( $entry['crop_width'] ) ? max( 0, (int) $entry['crop_width'] ) : 0;
				$out['crop_height'] = isset( $entry['crop_height'] ) ? max( 0, (int) $entry['crop_height'] ) : 0;
			}
		}
		return $out;
	}

	/**
	 * Sanitize the full `_lunara_image_framing_slots` map.
	 *
	 * @param mixed $raw Raw slots map.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_slots( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $raw_slot => $entry ) {
			$slot = self::sanitize_slot( $raw_slot );
			if ( '' === $slot || ! is_array( $entry ) ) {
				continue;
			}
			$out[ $slot ] = self::sanitize_slot_entry( $entry, $slot );
		}
		return $out;
	}

	/**
	 * Sanitize `_lunara_image_crops` registry while enforcing non-upscale invariants.
	 *
	 * @param mixed $raw Raw crops registry.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_crops( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $raw_key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$aspect = self::normalize_aspect_token( (string) $raw_key );
			$slot   = self::sanitize_slot( $raw_key );
			$key    = '' !== $aspect ? $aspect : $slot;
			if ( '' === $key ) {
				continue;
			}
			$url    = isset( $entry['url'] ) && is_string( $entry['url'] ) ? self::clean_url( $entry['url'] ) : '';
			$width  = isset( $entry['width'] ) ? max( 0, (int) $entry['width'] ) : 0;
			$height = isset( $entry['height'] ) ? max( 0, (int) $entry['height'] ) : 0;
			$src_w  = isset( $entry['source_width'] ) ? max( 0, (int) $entry['source_width'] ) : 0;
			$src_h  = isset( $entry['source_height'] ) ? max( 0, (int) $entry['source_height'] ) : 0;
			if ( '' === $url || $width < 1 || $height < 1 ) {
				continue;
			}
			if ( $src_w > 0 && $src_h > 0 ) {
				$width  = min( $src_w, $width );
				$height = min( $src_h, $height );
			}
			$record = array(
				'file'          => isset( $entry['file'] ) && is_string( $entry['file'] ) ? self::clean_text( $entry['file'] ) : '',
				'url'           => $url,
				'width'         => $width,
				'height'        => $height,
				'source_width'  => $src_w,
				'source_height' => $src_h,
				'focal_x'       => self::sanitize_focal_x( isset( $entry['focal_x'] ) ? $entry['focal_x'] : self::DEFAULT_X ),
				'focal_y'       => self::sanitize_focal_y( isset( $entry['focal_y'] ) ? $entry['focal_y'] : self::DEFAULT_Y ),
				'zoom'          => self::sanitize_zoom( isset( $entry['zoom'] ) ? $entry['zoom'] : self::DEFAULT_ZOOM ),
				'fit'           => self::sanitize_fit( isset( $entry['fit'] ) ? $entry['fit'] : self::DEFAULT_FIT ),
				'aspect'        => isset( $entry['aspect'] ) ? self::sanitize_aspect( $entry['aspect'], '' !== $aspect ? $aspect : 'custom' ) : ( '' !== $aspect ? $aspect : 'custom' ),
				'slot'          => isset( $entry['slot'] ) ? self::sanitize_slot( $entry['slot'] ) : $slot,
				'updated_at'    => isset( $entry['updated_at'] ) && is_string( $entry['updated_at'] ) ? self::clean_text( $entry['updated_at'] ) : '',
			);
			if ( ! empty( $entry['crop_rect'] ) ) {
				$rect = self::sanitize_crop_rect( $entry['crop_rect'], $src_w, $src_h );
				if ( is_array( $rect ) ) {
					$record['crop_rect'] = $rect;
				}
			}
			$out[ $key ] = $record;
		}
		return $out;
	}

	/**
	 * Strictly validate REST `framing` payload before acquiring locks or mutating data.
	 *
	 * @param mixed $input Raw request `framing` field.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function validate_framing_payload( $input ) {
		if ( ! is_array( $input ) ) {
			return self::error( 'lunara_desk_invalid_framing', 'Image framing must be an object.', 400 );
		}
		$allowed_top = array( 'focal_x', 'focal_y', 'zoom', 'fit', 'slots' );
		if ( array_diff( array_keys( $input ), $allowed_top ) ) {
			return self::error( 'lunara_desk_invalid_framing', 'Image framing contains unsupported fields.', 400 );
		}
		$out = array();
		if ( array_key_exists( 'focal_x', $input ) ) {
			if ( ! is_numeric( $input['focal_x'] ) || (float) $input['focal_x'] < 0 || (float) $input['focal_x'] > 100 ) {
				return self::error( 'lunara_desk_invalid_framing', 'Focal X must be between 0 and 100.', 400 );
			}
			$out['focal_x'] = self::sanitize_focal_x( $input['focal_x'] );
		}
		if ( array_key_exists( 'focal_y', $input ) ) {
			if ( ! is_numeric( $input['focal_y'] ) || (float) $input['focal_y'] < 0 || (float) $input['focal_y'] > 100 ) {
				return self::error( 'lunara_desk_invalid_framing', 'Focal Y must be between 0 and 100.', 400 );
			}
			$out['focal_y'] = self::sanitize_focal_y( $input['focal_y'] );
		}
		if ( array_key_exists( 'zoom', $input ) ) {
			if ( ! is_numeric( $input['zoom'] ) || (float) $input['zoom'] < 100 || (float) $input['zoom'] > 160 ) {
				return self::error( 'lunara_desk_invalid_framing', 'Image zoom must be between 100 and 160.', 400 );
			}
			$out['zoom'] = self::sanitize_zoom( $input['zoom'] );
		}
		if ( array_key_exists( 'fit', $input ) ) {
			if ( ! is_string( $input['fit'] ) || ! in_array( strtolower( trim( $input['fit'] ) ), array( 'cover', 'contain', 'full' ), true ) ) {
				return self::error( 'lunara_desk_invalid_framing', 'Image fit must be cover or contain.', 400 );
			}
			$out['fit'] = self::sanitize_fit( $input['fit'] );
		}
		if ( array_key_exists( 'slots', $input ) ) {
			if ( ! is_array( $input['slots'] ) ) {
				return self::error( 'lunara_desk_invalid_framing', 'Framing slots must be an object.', 400 );
			}
			$allowed_slot_keys = array( 'focal_x', 'focal_y', 'zoom', 'fit', 'aspect', 'attachment_id', 'crop_rect', 'crop_url', 'crop_width', 'crop_height' );
			$slots             = array();
			foreach ( $input['slots'] as $raw_slot => $raw_entry ) {
				$slot = self::sanitize_slot( $raw_slot );
				if ( '' === $slot || ! is_array( $raw_entry ) || array_diff( array_keys( $raw_entry ), $allowed_slot_keys ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Framing contains an unsupported slot or slot field.', 400 );
				}
				if ( array_key_exists( 'focal_x', $raw_entry ) && ( ! is_numeric( $raw_entry['focal_x'] ) || (float) $raw_entry['focal_x'] < 0 || (float) $raw_entry['focal_x'] > 100 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot focal X must be between 0 and 100.', 400 );
				}
				if ( array_key_exists( 'focal_y', $raw_entry ) && ( ! is_numeric( $raw_entry['focal_y'] ) || (float) $raw_entry['focal_y'] < 0 || (float) $raw_entry['focal_y'] > 100 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot focal Y must be between 0 and 100.', 400 );
				}
				if ( array_key_exists( 'zoom', $raw_entry ) && ( ! is_numeric( $raw_entry['zoom'] ) || (float) $raw_entry['zoom'] < 100 || (float) $raw_entry['zoom'] > 160 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot zoom must be between 100 and 160.', 400 );
				}
				if ( array_key_exists( 'fit', $raw_entry ) && ( ! is_string( $raw_entry['fit'] ) || ! in_array( strtolower( trim( $raw_entry['fit'] ) ), array( 'cover', 'contain', 'full' ), true ) ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot fit must be cover or contain.', 400 );
				}
				if ( array_key_exists( 'aspect', $raw_entry ) && '' !== (string) $raw_entry['aspect'] && ! self::is_valid_aspect( $raw_entry['aspect'] ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot aspect ratio is not supported.', 400 );
				}
				if ( array_key_exists( 'attachment_id', $raw_entry ) && ( ! is_numeric( $raw_entry['attachment_id'] ) || (int) $raw_entry['attachment_id'] < 0 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot attachment ID must be a non-negative integer.', 400 );
				}
				if ( array_key_exists( 'crop_rect', $raw_entry ) && null !== $raw_entry['crop_rect'] ) {
					if ( ! is_array( $raw_entry['crop_rect'] ) || array_diff( array_keys( $raw_entry['crop_rect'] ), array( 'x', 'y', 'w', 'h' ) ) || null === self::sanitize_crop_rect( $raw_entry['crop_rect'] ) ) {
						return self::error( 'lunara_desk_invalid_framing', 'Slot crop rectangle is invalid.', 400 );
					}
				}
				if ( array_key_exists( 'crop_width', $raw_entry ) && ( ! is_numeric( $raw_entry['crop_width'] ) || (int) $raw_entry['crop_width'] < 0 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot crop width must be non-negative.', 400 );
				}
				if ( array_key_exists( 'crop_height', $raw_entry ) && ( ! is_numeric( $raw_entry['crop_height'] ) || (int) $raw_entry['crop_height'] < 0 ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot crop height must be non-negative.', 400 );
				}
				if ( array_key_exists( 'crop_url', $raw_entry ) && ! is_string( $raw_entry['crop_url'] ) ) {
					return self::error( 'lunara_desk_invalid_framing', 'Slot crop URL must be a string.', 400 );
				}
				$slots[ $slot ] = self::sanitize_slot_entry( $raw_entry, $slot );
			}
			$out['slots'] = $slots;
		}
		return $out;
	}

	/**
	 * Detect whether active LUNARA FILM Core supports 3-arg per-slot framing.
	 *
	 * @return bool
	 */
	private static function core_supports_slot_framing() {
		if ( ! class_exists( 'Lunara_Image_Framing' ) || ! method_exists( 'Lunara_Image_Framing', 'get_framing' ) ) {
			return false;
		}
		try {
			$ref = new ReflectionMethod( 'Lunara_Image_Framing', 'get_framing' );
			return $ref->getNumberOfParameters() >= 2;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Read attachment-level framing defaults.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{focal_x:int,focal_y:int,zoom:int,fit:string,object_position:string,has_custom:bool}
	 */
	public static function get_attachment_framing( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return self::default_framing();
		}
		return self::read_meta_framing( $attachment_id );
	}

	/**
	 * Read validated cropped derivatives stored on an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string,array<string,mixed>>
	 */
	public static function get_attachment_crops( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return array();
		}
		$raw = get_post_meta( $attachment_id, self::META_CROPS, true );
		return self::sanitize_crops( $raw );
	}

	/**
	 * Read validated framing for a post, optional slot, and optional attachment.
	 *
	 * Resolution order:
	 * 1. Core 0.12.0+ `Lunara_Image_Framing::get_framing($post_id, $slot, $attachment_id)` when active.
	 * 2. Post slot override in `_lunara_image_framing_slots[$slot]`.
	 * 3. Post global `_lunara_focal_*` / `_lunara_image_*` (including Core 0.11.0 1-arg).
	 * 4. Attachment `_lunara_focal_*` / `_lunara_image_*`.
	 * 5. Canonical defaults `(50, 30, 100, 'cover')`.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $slot          Optional slot slug.
	 * @param int    $attachment_id Optional attachment ID.
	 * @return array<string,mixed>
	 */
	public static function get_framing( $post_id, $slot = '', $attachment_id = 0 ) {
		$post_id       = (int) $post_id;
		$slot          = self::sanitize_slot( $slot );
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 && $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) {
			$attachment_id = (int) get_post_thumbnail_id( $post_id );
		}

		if ( $post_id > 0 && self::core_supports_slot_framing() ) {
			$core = Lunara_Image_Framing::get_framing( $post_id, $slot, $attachment_id );
			if ( is_array( $core ) ) {
				$x    = self::sanitize_focal_x( isset( $core['focal_x'] ) ? $core['focal_x'] : self::DEFAULT_X );
				$y    = self::sanitize_focal_y( isset( $core['focal_y'] ) ? $core['focal_y'] : self::DEFAULT_Y );
				$zoom = self::sanitize_zoom( isset( $core['zoom'] ) ? $core['zoom'] : self::DEFAULT_ZOOM );
				$fit  = self::sanitize_fit( isset( $core['fit'] ) ? $core['fit'] : self::DEFAULT_FIT );
				return array_merge(
					$core,
					array(
						'focal_x'         => $x,
						'focal_y'         => $y,
						'zoom'            => $zoom,
						'fit'             => $fit,
						'object_position' => $x . '% ' . $y . '%',
						'img_style'       => self::style_for_values( $x, $y, $zoom, $fit, false ),
						'has_custom'      => ! empty( $core['has_custom'] ),
					)
				);
			}
		}

		if ( $post_id <= 0 && $attachment_id <= 0 ) {
			return self::default_framing();
		}

		if ( $post_id > 0 && '' !== $slot && function_exists( 'get_post_meta' ) ) {
			$slots = self::sanitize_slots( get_post_meta( $post_id, self::META_SLOTS, true ) );
			if ( isset( $slots[ $slot ] ) ) {
				$entry = $slots[ $slot ];
				$out   = array(
					'focal_x'         => $entry['focal_x'],
					'focal_y'         => $entry['focal_y'],
					'zoom'            => $entry['zoom'],
					'fit'             => $entry['fit'],
					'object_position' => $entry['focal_x'] . '% ' . $entry['focal_y'] . '%',
					'img_style'       => self::style_for_values( $entry['focal_x'], $entry['focal_y'], $entry['zoom'], $entry['fit'], ! empty( $entry['crop_url'] ) ),
					'has_custom'      => true,
				);
				if ( isset( $entry['attachment_id'] ) ) {
					$out['attachment_id'] = $entry['attachment_id'];
				}
				if ( isset( $entry['aspect'] ) ) {
					$out['aspect'] = $entry['aspect'];
				}
				if ( isset( $entry['crop_rect'] ) ) {
					$out['crop_rect'] = $entry['crop_rect'];
				}
				$entry_att = isset( $entry['attachment_id'] ) ? (int) $entry['attachment_id'] : 0;
				if ( isset( $entry['crop_url'] ) && ( 0 === $entry_att || 0 === $attachment_id || $entry_att === $attachment_id ) ) {
					$out['crop_url']    = $entry['crop_url'];
					$out['crop_width']  = isset( $entry['crop_width'] ) ? (int) $entry['crop_width'] : 0;
					$out['crop_height'] = isset( $entry['crop_height'] ) ? (int) $entry['crop_height'] : 0;
				}
				return $out;
			}
		}

		if ( $post_id > 0 ) {
			if ( class_exists( 'Lunara_Image_Framing' ) && method_exists( 'Lunara_Image_Framing', 'get_framing' ) ) {
				$core_global = Lunara_Image_Framing::get_framing( $post_id );
				if ( is_array( $core_global ) && ! empty( $core_global['has_custom'] ) ) {
					$x    = self::sanitize_focal_x( isset( $core_global['focal_x'] ) ? $core_global['focal_x'] : self::DEFAULT_X );
					$y    = self::sanitize_focal_y( isset( $core_global['focal_y'] ) ? $core_global['focal_y'] : self::DEFAULT_Y );
					$zoom = self::sanitize_zoom( isset( $core_global['zoom'] ) ? $core_global['zoom'] : self::DEFAULT_ZOOM );
					$fit  = self::sanitize_fit( isset( $core_global['fit'] ) ? $core_global['fit'] : self::DEFAULT_FIT );
					return array(
						'focal_x'         => $x,
						'focal_y'         => $y,
						'zoom'            => $zoom,
						'fit'             => $fit,
						'object_position' => $x . '% ' . $y . '%',
						'img_style'       => self::style_for_values( $x, $y, $zoom, $fit, false ),
						'has_custom'      => true,
					);
				}
			}
			if ( function_exists( 'get_post_meta' ) ) {
				$post_framing = self::read_meta_framing( $post_id );
				if ( $post_framing['has_custom'] ) {
					return $post_framing;
				}
			}
		}

		if ( $attachment_id > 0 && function_exists( 'get_post_meta' ) ) {
			$att_framing = self::read_meta_framing( $attachment_id );
			if ( $att_framing['has_custom'] ) {
				return $att_framing;
			}
		}

		return self::default_framing();
	}

	/**
	 * Build full workspace framing payload including slot overrides and attachment crops.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,mixed>
	 */
	public static function workspace_framing( $post_id ) {
		$post_id       = (int) $post_id;
		$attachment_id = ( $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) ? (int) get_post_thumbnail_id( $post_id ) : 0;
		$base          = self::get_framing( $post_id, '', $attachment_id );
		$slots         = ( $post_id > 0 && function_exists( 'get_post_meta' ) )
			? self::sanitize_slots( get_post_meta( $post_id, self::META_SLOTS, true ) )
			: array();
		$crops         = $attachment_id > 0 ? self::get_attachment_crops( $attachment_id ) : array();

		return array(
			'focal_x'         => (int) $base['focal_x'],
			'focal_y'         => (int) $base['focal_y'],
			'zoom'            => (int) $base['zoom'],
			'fit'             => (string) $base['fit'],
			'object_position' => (string) $base['object_position'],
			'img_style'       => isset( $base['img_style'] ) ? (string) $base['img_style'] : self::style_for_values( (int) $base['focal_x'], (int) $base['focal_y'], (int) $base['zoom'], (string) $base['fit'], false ),
			'has_custom'      => (bool) $base['has_custom'] || ! empty( $slots ),
			'slots'           => $slots,
			'crops'           => $crops,
		);
	}

	/**
	 * Resolve slot-specific image URL, measured dimensions, framing, and CSS custom properties.
	 *
	 * Strictly respects Unison #1 (width <= source_width, height <= source_height).
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $slot          Slot slug.
	 * @param int    $attachment_id Optional attachment ID.
	 * @param string $target_aspect Optional target aspect ratio.
	 * @return array<string,mixed>
	 */
	public static function resolve_slot_image_data( $post_id, $slot = '', $attachment_id = 0, $target_aspect = '' ) {
		$post_id       = (int) $post_id;
		$slot          = self::sanitize_slot( $slot );
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 && $post_id > 0 && function_exists( 'get_post_thumbnail_id' ) ) {
			$attachment_id = (int) get_post_thumbnail_id( $post_id );
		}

		$aspect = '' !== trim( (string) $target_aspect )
			? self::sanitize_aspect( $target_aspect )
			: ( '' !== $slot ? self::default_aspect_for_slot( $slot ) : '16:9' );

		if ( class_exists( 'Lunara_Image_Framing' ) && method_exists( 'Lunara_Image_Framing', 'resolve_slot_image_data' ) ) {
			$core_data = Lunara_Image_Framing::resolve_slot_image_data( $post_id, $slot, $attachment_id, $aspect );
			if ( is_array( $core_data ) && ! empty( $core_data['url'] ) ) {
				return self::normalize_resolved_slot_data( $core_data, $post_id, $slot, $attachment_id, $aspect );
			}
		}

		$framing = self::get_framing( $post_id, $slot, $attachment_id );
		list( $src_w, $src_h ) = self::attachment_dimensions( $attachment_id );
		$url        = '';
		$width      = $src_w;
		$height     = $src_h;
		$is_cropped = false;
		$crop       = null;

		if ( $attachment_id > 0 && function_exists( 'wp_get_attachment_image_src' ) ) {
			$full = wp_get_attachment_image_src( $attachment_id, 'full' );
			if ( is_array( $full ) && ! empty( $full[0] ) ) {
				$url = (string) $full[0];
				if ( $src_w < 1 && ! empty( $full[1] ) ) {
					$src_w = (int) $full[1];
					$width = $src_w;
				}
				if ( $src_h < 1 && ! empty( $full[2] ) ) {
					$src_h  = (int) $full[2];
					$height = $src_h;
				}
			}
		}
		if ( '' === $url && $attachment_id > 0 && function_exists( 'wp_get_attachment_url' ) ) {
			$att_url = wp_get_attachment_url( $attachment_id );
			if ( is_string( $att_url ) ) {
				$url = $att_url;
			}
		}

		$crops = $attachment_id > 0 ? self::get_attachment_crops( $attachment_id ) : array();
		if ( ! empty( $framing['crop_url'] ) && ! empty( $framing['crop_width'] ) && ! empty( $framing['crop_height'] ) ) {
			$cw = (int) $framing['crop_width'];
			$ch = (int) $framing['crop_height'];
			if ( ( $src_w < 1 || $cw <= $src_w ) && ( $src_h < 1 || $ch <= $src_h ) ) {
				$url        = (string) $framing['crop_url'];
				$width      = $cw;
				$height     = $ch;
				$is_cropped = true;
			}
		}

		if ( ! $is_cropped && ! empty( $crops ) ) {
			$candidate_keys = array();
			if ( '' !== $slot ) {
				$candidate_keys[] = $slot;
			}
			if ( isset( $framing['aspect'] ) && '' !== $framing['aspect'] ) {
				$candidate_keys[] = $framing['aspect'];
			}
			if ( '' !== $aspect ) {
				$candidate_keys[] = $aspect;
			}
			foreach ( $candidate_keys as $key ) {
				if ( isset( $crops[ $key ] ) && ! empty( $crops[ $key ]['url'] ) && ! empty( $crops[ $key ]['width'] ) && ! empty( $crops[ $key ]['height'] ) ) {
					$c  = $crops[ $key ];
					$cw = (int) $c['width'];
					$ch = (int) $c['height'];
					if ( ( $src_w < 1 || $cw <= $src_w ) && ( $src_h < 1 || $ch <= $src_h ) ) {
						$url        = (string) $c['url'];
						$width      = $cw;
						$height     = $ch;
						$is_cropped = true;
						$crop       = $c;
						break;
					}
				}
			}
		}

		return array(
			'attachment_id' => $attachment_id,
			'slot'          => $slot,
			'aspect'        => $aspect,
			'url'           => $url,
			'width'         => $width,
			'height'        => $height,
			'source_width'  => $src_w,
			'source_height' => $src_h,
			'is_cropped'    => $is_cropped,
			'crop'          => $crop,
			'framing'       => $framing,
			'css_vars'      => self::css_vars_for_framing( $framing, $is_cropped ),
		);
	}

	/**
	 * Build inline style string for an <img> tag, avoiding double-zoom when pre-cropped.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $slot          Optional slot slug.
	 * @param int    $attachment_id Optional attachment ID.
	 * @param bool   $is_cropped    Whether the rendered src is already a cropped derivative.
	 * @return string
	 */
	public static function img_style_attr( $post_id, $slot = '', $attachment_id = 0, $is_cropped = false ) {
		if ( ! $is_cropped && class_exists( 'Lunara_Image_Framing' ) && method_exists( 'Lunara_Image_Framing', 'img_style_attr' ) ) {
			try {
				$ref = new ReflectionMethod( 'Lunara_Image_Framing', 'img_style_attr' );
				if ( $ref->getNumberOfParameters() >= 2 ) {
					$core_style = (string) Lunara_Image_Framing::img_style_attr( (int) $post_id, self::sanitize_slot( $slot ), (int) $attachment_id );
					if ( '' !== $core_style ) {
						return $core_style;
					}
				}
			} catch ( Throwable $error ) {
				// Fall through to standalone rendering.
			}
		}

		$f = self::get_framing( $post_id, $slot, $attachment_id );
		if ( empty( $f['has_custom'] ) && ! $is_cropped ) {
			return '';
		}

		$fit   = 'contain' === $f['fit'] ? 'contain' : 'cover';
		$pos_x = $is_cropped ? 50 : (int) $f['focal_x'];
		$pos_y = $is_cropped ? 50 : (int) $f['focal_y'];
		$zoom  = $is_cropped ? 100 : (int) $f['zoom'];

		return self::style_for_values( $pos_x, $pos_y, $zoom, $fit, $is_cropped );
	}

	/**
	 * Format CSS custom properties and positioning declarations for framing values.
	 *
	 * @param int    $focal_x    Focal X (0..100).
	 * @param int    $focal_y    Focal Y (0..100).
	 * @param int    $zoom       Zoom (100..160).
	 * @param string $fit        Fit ('cover'|'contain').
	 * @param bool   $is_cropped Whether image is already cropped.
	 * @return string
	 */
	private static function style_for_values( $focal_x, $focal_y, $zoom, $fit, $is_cropped ) {
		$fit   = 'contain' === $fit ? 'contain' : 'cover';
		$pos_x = $is_cropped ? 50 : self::sanitize_focal_x( $focal_x );
		$pos_y = $is_cropped ? 50 : self::sanitize_focal_y( $focal_y );
		$zoom  = $is_cropped ? 100 : self::sanitize_zoom( $zoom );

		$parts = array(
			'--lunara-focal-x:' . $pos_x . '%',
			'--lunara-focal-y:' . $pos_y . '%',
			'--lunara-image-zoom:' . $zoom,
			'--lunara-image-fit:' . $fit,
			'object-position:' . $pos_x . '% ' . $pos_y . '%',
			'object-fit:' . $fit,
		);
		if ( ! $is_cropped && 'cover' === $fit && $zoom > 100 ) {
			$scale   = number_format( $zoom / 100, 2, '.', '' );
			$parts[] = 'transform-origin:' . $pos_x . '% ' . $pos_y . '%';
			$parts[] = 'transform:scale(' . $scale . ')';
		}

		return implode( ';', $parts ) . ';';
	}

	/**
	 * Persist framing edits from Journal Desk save requests and prune stale slot crop refs.
	 *
	 * @param int   $post_id            Journal post ID.
	 * @param array $framing            Validated framing input (may be empty if only image changed).
	 * @param int   $attachment_id      Current featured attachment ID.
	 * @param bool  $attachment_changed Whether featured_media changed on this save.
	 */
	public static function save_post_framing( $post_id, array $framing, $attachment_id = 0, $attachment_changed = false ) {
		$post_id       = (int) $post_id;
		$attachment_id = (int) $attachment_id;
		if ( $post_id <= 0 || ! function_exists( 'update_post_meta' ) ) {
			return;
		}

		if ( array_key_exists( 'focal_x', $framing ) ) {
			update_post_meta( $post_id, self::META_FOCAL_X, self::sanitize_focal_x( $framing['focal_x'] ) );
		}
		if ( array_key_exists( 'focal_y', $framing ) ) {
			update_post_meta( $post_id, self::META_FOCAL_Y, self::sanitize_focal_y( $framing['focal_y'] ) );
		}
		if ( array_key_exists( 'zoom', $framing ) ) {
			update_post_meta( $post_id, self::META_ZOOM, self::sanitize_zoom( $framing['zoom'] ) );
		}
		if ( array_key_exists( 'fit', $framing ) ) {
			update_post_meta( $post_id, self::META_FIT, self::sanitize_fit( $framing['fit'] ) );
		}

		$existing_slots = self::sanitize_slots( get_post_meta( $post_id, self::META_SLOTS, true ) );
		if ( $attachment_changed ) {
			foreach ( $existing_slots as $slot_key => $entry ) {
				$entry_att = isset( $entry['attachment_id'] ) ? (int) $entry['attachment_id'] : 0;
				if ( $entry_att > 0 && $entry_att !== $attachment_id ) {
					unset( $existing_slots[ $slot_key ]['crop_url'], $existing_slots[ $slot_key ]['crop_width'], $existing_slots[ $slot_key ]['crop_height'], $existing_slots[ $slot_key ]['crop_rect'] );
					if ( $attachment_id > 0 ) {
						$existing_slots[ $slot_key ]['attachment_id'] = $attachment_id;
					} else {
						unset( $existing_slots[ $slot_key ]['attachment_id'] );
					}
				}
			}
		}

		$active_slot = '';
		if ( isset( $framing['slots'] ) && is_array( $framing['slots'] ) ) {
			$attachment_crops = $attachment_id > 0 ? self::get_attachment_crops( $attachment_id ) : array();
			foreach ( $framing['slots'] as $slot_key => $raw_entry ) {
				$slot = self::sanitize_slot( $slot_key );
				if ( '' === $slot || ! is_array( $raw_entry ) ) {
					continue;
				}
				if ( '' === $active_slot ) {
					$active_slot = $slot;
				}
				$entry = self::sanitize_slot_entry( $raw_entry, $slot );
				if ( $attachment_id > 0 ) {
					$entry['attachment_id'] = $attachment_id;
					$aspect_key             = isset( $entry['aspect'] ) ? $entry['aspect'] : self::default_aspect_for_slot( $slot );
					if ( empty( $entry['crop_url'] ) && isset( $attachment_crops[ $aspect_key ]['url'] ) ) {
						$c                    = $attachment_crops[ $aspect_key ];
						$entry['crop_url']    = $c['url'];
						$entry['crop_width']  = (int) $c['width'];
						$entry['crop_height'] = (int) $c['height'];
						if ( isset( $c['crop_rect'] ) ) {
							$entry['crop_rect'] = $c['crop_rect'];
						}
					}
				}
				$existing_slots[ $slot ] = $entry;
			}
		}

		if ( $attachment_changed || isset( $framing['slots'] ) ) {
			update_post_meta( $post_id, self::META_SLOTS, $existing_slots );
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'lunara_image_framing_updated', $post_id, $attachment_id, $active_slot );
		}
	}

	/**
	 * Perform a non-destructive, non-upscaling server-side crop & resize on an attachment.
	 *
	 * Delegates to `Lunara_Image_Framing::crop_attachment()` when Core 0.12.0+ is active.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $args          Crop arguments: aspect, slot, focal_x, focal_y, zoom, fit,
	 *                             crop_rect, target_width, target_height, post_id, update_post_slot.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function crop_attachment( $attachment_id, array $args = array() ) {
		$attachment_id = abs( (int) $attachment_id );
		if ( class_exists( 'Lunara_Image_Framing' ) && method_exists( 'Lunara_Image_Framing', 'crop_attachment' ) ) {
			$delegated = Lunara_Image_Framing::crop_attachment( $attachment_id, $args );
			if ( ! is_wp_error( $delegated ) ) {
				return $delegated;
			}
			return $delegated;
		}

		if ( $attachment_id <= 0 || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return self::error( 'lunara_crop_invalid_attachment', 'Choose a valid image attachment to crop.', 400 );
		}
		if ( function_exists( 'get_post_mime_type' ) ) {
			$mime = strtolower( (string) get_post_mime_type( $attachment_id ) );
			if ( '' !== $mime && ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif' ), true ) ) {
				return self::error( 'lunara_crop_unsupported_mime', 'Only JPEG, PNG, WebP, GIF, and AVIF images can be cropped.', 400 );
			}
		}

		$file = function_exists( 'get_attached_file' ) ? (string) get_attached_file( $attachment_id ) : '';
		if ( '' === $file ) {
			return self::error( 'lunara_crop_missing_file', 'The source image file could not be located on disk.', 404 );
		}

		list( $src_w, $src_h ) = self::attachment_dimensions( $attachment_id, $file );
		if ( $src_w < 1 || $src_h < 1 ) {
			return self::error( 'lunara_crop_missing_dimensions', 'The source image dimensions could not be determined.', 422 );
		}

		$slot    = isset( $args['slot'] ) ? self::sanitize_slot( $args['slot'] ) : '';
		$aspect  = isset( $args['aspect'] ) && '' !== trim( (string) $args['aspect'] )
			? self::sanitize_aspect( $args['aspect'] )
			: ( '' !== $slot ? self::default_aspect_for_slot( $slot ) : '16:9' );
		$focal_x = self::sanitize_focal_x( isset( $args['focal_x'] ) ? $args['focal_x'] : self::DEFAULT_X );
		$focal_y = self::sanitize_focal_y( isset( $args['focal_y'] ) ? $args['focal_y'] : self::DEFAULT_Y );
		$zoom    = self::sanitize_zoom( isset( $args['zoom'] ) ? $args['zoom'] : self::DEFAULT_ZOOM );
		$fit     = self::sanitize_fit( isset( $args['fit'] ) ? $args['fit'] : self::DEFAULT_FIT );
		$post_id = isset( $args['post_id'] ) ? abs( (int) $args['post_id'] ) : 0;

		$rect = null;
		if ( ! empty( $args['crop_rect'] ) ) {
			$rect = self::sanitize_crop_rect( $args['crop_rect'], $src_w, $src_h );
		}
		if ( null === $rect ) {
			$rect = self::compute_crop_rect( $src_w, $src_h, $aspect, $focal_x, $focal_y, $zoom );
		}

		$crop_x = $rect['x'];
		$crop_y = $rect['y'];
		$crop_w = $rect['w'];
		$crop_h = $rect['h'];

		list( $dst_w, $dst_h ) = self::compute_target_dimensions(
			$src_w,
			$src_h,
			$crop_w,
			$crop_h,
			isset( $args['target_width'] ) ? $args['target_width'] : 0,
			isset( $args['target_height'] ) ? $args['target_height'] : 0
		);

		if ( ! function_exists( 'wp_get_image_editor' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/image.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return self::error( 'lunara_crop_editor_unavailable', 'WordPress image editing is unavailable on this server.', 500 );
		}

		$editor = wp_get_image_editor( $file );
		if ( is_wp_error( $editor ) ) {
			return $editor;
		}
		if ( ! is_object( $editor ) || ! method_exists( $editor, 'crop' ) || ! method_exists( $editor, 'save' ) ) {
			return self::error( 'lunara_crop_editor_unavailable', 'The active image editor does not support cropping.', 500 );
		}

		$cropped = $editor->crop( $crop_x, $crop_y, $crop_w, $crop_h, $dst_w, $dst_h, false );
		if ( is_wp_error( $cropped ) ) {
			return $cropped;
		}
		if ( false === $cropped ) {
			return self::error( 'lunara_crop_failed', 'WordPress could not crop this image.', 500 );
		}

		$dest_file = self::destination_file_path( $attachment_id, $file, $aspect, $rect, $dst_w, $dst_h );
		$saved     = $editor->save( $dest_file );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		if ( ! is_array( $saved ) ) {
			return self::error( 'lunara_crop_save_failed', 'WordPress could not write the cropped image file.', 500 );
		}

		$saved_path = ! empty( $saved['path'] ) ? (string) $saved['path'] : $dest_file;
		$saved_w    = ! empty( $saved['width'] ) ? max( 1, min( $src_w, $crop_w, (int) $saved['width'] ) ) : $dst_w;
		$saved_h    = ! empty( $saved['height'] ) ? max( 1, min( $src_h, $crop_h, (int) $saved['height'] ) ) : $dst_h;
		$saved_url  = self::resolve_cropped_url( $attachment_id, $file, $saved_path );

		$crop_key = ( 'custom' === $aspect && '' !== $slot ) ? $slot : $aspect;
		$crops    = self::get_attachment_crops( $attachment_id );
		if ( isset( $crops[ $crop_key ]['file'] ) && is_string( $crops[ $crop_key ]['file'] ) ) {
			$previous_file = $crops[ $crop_key ]['file'];
			if ( '' !== $previous_file && $previous_file !== $file && $previous_file !== $saved_path && is_file( $previous_file ) && dirname( $previous_file ) === dirname( $file ) ) {
				@unlink( $previous_file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort cleanup of replaced crop derivative.
			}
		}

		$record = array(
			'file'          => $saved_path,
			'url'           => $saved_url,
			'width'         => $saved_w,
			'height'        => $saved_h,
			'source_width'  => $src_w,
			'source_height' => $src_h,
			'crop_rect'     => $rect,
			'focal_x'       => $focal_x,
			'focal_y'       => $focal_y,
			'zoom'          => $zoom,
			'fit'           => $fit,
			'aspect'        => $aspect,
			'slot'          => $slot,
			'crop_key'      => $crop_key,
			'updated_at'    => gmdate( 'c' ),
		);

		$crops[ $crop_key ] = $record;
		if ( function_exists( 'update_post_meta' ) ) {
			update_post_meta( $attachment_id, self::META_CROPS, $crops );
			update_post_meta( $attachment_id, self::META_FOCAL_X, $focal_x );
			update_post_meta( $attachment_id, self::META_FOCAL_Y, $focal_y );
			update_post_meta( $attachment_id, self::META_ZOOM, $zoom );
			update_post_meta( $attachment_id, self::META_FIT, $fit );
		}

		if (
			$post_id > 0
			&& ! empty( $args['update_post_slot'] )
			&& function_exists( 'get_post_thumbnail_id' )
			&& (int) get_post_thumbnail_id( $post_id ) === $attachment_id
		) {
			$target_slot = '' !== $slot ? $slot : self::default_slot_for_aspect( $aspect );
			self::save_post_framing(
				$post_id,
				array(
					'slots' => array(
						$target_slot => array(
							'focal_x'       => $focal_x,
							'focal_y'       => $focal_y,
							'zoom'          => $zoom,
							'fit'           => $fit,
							'aspect'        => $aspect,
							'attachment_id' => $attachment_id,
							'crop_rect'     => $rect,
							'crop_url'      => $saved_url,
							'crop_width'    => $saved_w,
							'crop_height'   => $saved_h,
						),
					),
				),
				$attachment_id,
				false
			);
			return $record;
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'lunara_image_framing_updated', $post_id, $attachment_id, $slot );
		}

		return $record;
	}

	/**
	 * Compute the pixel crop rectangle inside source bounds for a target aspect, focal point, and zoom.
	 *
	 * @param int    $src_w   Source width.
	 * @param int    $src_h   Source height.
	 * @param string $aspect  Aspect token.
	 * @param int    $focal_x Focal X (0..100).
	 * @param int    $focal_y Focal Y (0..100).
	 * @param int    $zoom    Zoom (100..160).
	 * @return array{x:int,y:int,w:int,h:int}
	 */
	public static function compute_crop_rect( $src_w, $src_h, $aspect, $focal_x, $focal_y, $zoom ) {
		$src_w = max( 1, (int) $src_w );
		$src_h = max( 1, (int) $src_h );
		$ratio = self::aspect_ratio_float( $aspect );
		if ( $ratio <= 0.0 ) {
			$ratio = $src_w / $src_h;
		}

		$src_ratio = $src_w / $src_h;
		if ( $src_ratio > $ratio ) {
			$base_h = $src_h;
			$base_w = max( 1, min( $src_w, (int) round( $base_h * $ratio ) ) );
		} else {
			$base_w = $src_w;
			$base_h = max( 1, min( $src_h, (int) round( $base_w / $ratio ) ) );
		}

		$scale  = 100.0 / max( 100, self::sanitize_zoom( $zoom ) );
		$crop_w = max( 1, min( $src_w, (int) round( $base_w * $scale ) ) );
		$crop_h = max( 1, min( $src_h, (int) round( $base_h * $scale ) ) );

		$center_x = ( self::sanitize_focal_x( $focal_x ) / 100.0 ) * $src_w;
		$center_y = ( self::sanitize_focal_y( $focal_y ) / 100.0 ) * $src_h;

		$crop_x = (int) round( $center_x - ( $crop_w / 2.0 ) );
		$crop_y = (int) round( $center_y - ( $crop_h / 2.0 ) );

		$crop_x = max( 0, min( $src_w - $crop_w, $crop_x ) );
		$crop_y = max( 0, min( $src_h - $crop_h, $crop_y ) );

		return array(
			'x' => $crop_x,
			'y' => $crop_y,
			'w' => $crop_w,
			'h' => $crop_h,
		);
	}

	/**
	 * Compute strictly non-upscaled output dimensions.
	 *
	 * @param int   $src_w         Source image width.
	 * @param int   $src_h         Source image height.
	 * @param int   $crop_w        Crop rectangle width.
	 * @param int   $crop_h        Crop rectangle height.
	 * @param mixed $target_width  Optional requested output width.
	 * @param mixed $target_height Optional requested output height.
	 * @return array{0:int,1:int}
	 */
	public static function compute_target_dimensions( $src_w, $src_h, $crop_w, $crop_h, $target_width = 0, $target_height = 0 ) {
		$src_w  = max( 1, (int) $src_w );
		$src_h  = max( 1, (int) $src_h );
		$crop_w = max( 1, min( $src_w, (int) $crop_w ) );
		$crop_h = max( 1, min( $src_h, (int) $crop_h ) );

		$req_w = is_numeric( $target_width ) ? max( 0, (int) $target_width ) : 0;
		$req_h = is_numeric( $target_height ) ? max( 0, (int) $target_height ) : 0;

		$dst_w = $crop_w;
		$dst_h = $crop_h;

		if ( $req_w > 0 && $req_h > 0 ) {
			$scale = min( $req_w / $crop_w, $req_h / $crop_h, 1.0 );
			$dst_w = (int) round( $crop_w * $scale );
			$dst_h = (int) round( $crop_h * $scale );
		} elseif ( $req_w > 0 && $req_w < $crop_w ) {
			$dst_w = $req_w;
			$dst_h = (int) round( $crop_h * ( $req_w / $crop_w ) );
		} elseif ( $req_h > 0 && $req_h < $crop_h ) {
			$dst_h = $req_h;
			$dst_w = (int) round( $crop_w * ( $req_h / $crop_h ) );
		}

		// Unison #1 strict non-upscale clamp: never exceed source or crop dimensions.
		$dst_w = max( 1, min( $src_w, $crop_w, $dst_w ) );
		$dst_h = max( 1, min( $src_h, $crop_h, $dst_h ) );

		return array( $dst_w, $dst_h );
	}

	/**
	 * Resolve measured dimensions of an attachment from metadata or file header.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Optional file path.
	 * @return array{0:int,1:int}
	 */
	public static function attachment_dimensions( $attachment_id, $file = '' ) {
		$width  = 0;
		$height = 0;
		if ( $attachment_id > 0 && function_exists( 'wp_get_attachment_metadata' ) ) {
			$meta = wp_get_attachment_metadata( $attachment_id );
			if ( is_array( $meta ) ) {
				$width  = isset( $meta['width'] ) ? max( 0, (int) $meta['width'] ) : 0;
				$height = isset( $meta['height'] ) ? max( 0, (int) $meta['height'] ) : 0;
			}
		}
		if ( ( $width < 1 || $height < 1 ) && '' !== $file && is_file( $file ) ) {
			$size = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $file ) : @getimagesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fallback image size probe.
			if ( is_array( $size ) && ! empty( $size[0] ) && ! empty( $size[1] ) ) {
				$width  = (int) $size[0];
				$height = (int) $size[1];
			}
		}
		return array( $width, $height );
	}

	/**
	 * Human-readable framing summary for Classic Meta Box provenance or status readouts.
	 *
	 * @param int $post_id Journal post ID.
	 * @return string
	 */
	public static function provenance_summary( $post_id ) {
		$summary = self::workspace_framing( $post_id );
		$mode    = 'contain' === $summary['fit'] ? 'Full Frame (No Crop)' : 'Full Bleed Crop';
		$parts   = array(
			(int) $summary['focal_x'] . '% × ' . (int) $summary['focal_y'] . '%',
			'Zoom ' . (int) $summary['zoom'] . '%',
			$mode,
		);
		if ( ! empty( $summary['slots'] ) && is_array( $summary['slots'] ) ) {
			$slot_notes = array();
			foreach ( $summary['slots'] as $slot => $entry ) {
				$label = $slot;
				if ( ! empty( $entry['crop_width'] ) && ! empty( $entry['crop_height'] ) ) {
					$label .= ' (' . (int) $entry['crop_width'] . '×' . (int) $entry['crop_height'] . ')';
				}
				$slot_notes[] = $label;
			}
			if ( ! empty( $slot_notes ) ) {
				$parts[] = 'Slots: ' . implode( ', ', $slot_notes );
			}
		}
		if ( ! empty( $summary['crops'] ) && is_array( $summary['crops'] ) ) {
			$crop_notes = array();
			foreach ( $summary['crops'] as $key => $crop ) {
				$crop_notes[] = $key . ' (' . (int) $crop['width'] . '×' . (int) $crop['height'] . ')';
			}
			if ( ! empty( $crop_notes ) ) {
				$parts[] = 'Crops: ' . implode( ', ', $crop_notes );
			}
		}
		return implode( ' · ', $parts ) . ' — Edited in Image Framing & Focal Studio or Journal Desk';
	}

	/**
	 * Default framing array.
	 *
	 * @return array{focal_x:int,focal_y:int,zoom:int,fit:string,object_position:string,has_custom:bool}
	 */
	private static function default_framing() {
		return array(
			'focal_x'         => self::DEFAULT_X,
			'focal_y'         => self::DEFAULT_Y,
			'zoom'            => self::DEFAULT_ZOOM,
			'fit'             => self::DEFAULT_FIT,
			'object_position' => self::DEFAULT_X . '% ' . self::DEFAULT_Y . '%',
			'img_style'       => self::style_for_values( self::DEFAULT_X, self::DEFAULT_Y, self::DEFAULT_ZOOM, self::DEFAULT_FIT, false ),
			'has_custom'      => false,
		);
	}

	/**
	 * Read framing metadata directly from an object ID (post or attachment).
	 *
	 * @param int $object_id Post or attachment ID.
	 * @return array{focal_x:int,focal_y:int,zoom:int,fit:string,object_position:string,img_style:string,has_custom:bool}
	 */
	private static function read_meta_framing( $object_id ) {
		$raw_x    = get_post_meta( $object_id, self::META_FOCAL_X, true );
		$raw_y    = get_post_meta( $object_id, self::META_FOCAL_Y, true );
		$raw_zoom = get_post_meta( $object_id, self::META_ZOOM, true );
		$raw_fit  = get_post_meta( $object_id, self::META_FIT, true );

		$has_custom = ( '' !== $raw_x && null !== $raw_x )
			|| ( '' !== $raw_y && null !== $raw_y )
			|| ( '' !== $raw_zoom && null !== $raw_zoom )
			|| ( '' !== $raw_fit && null !== $raw_fit );

		$x    = self::sanitize_focal_x( $raw_x );
		$y    = self::sanitize_focal_y( $raw_y );
		$zoom = self::sanitize_zoom( $raw_zoom );
		$fit  = self::sanitize_fit( $raw_fit );

		return array(
			'focal_x'         => $x,
			'focal_y'         => $y,
			'zoom'            => $zoom,
			'fit'             => $fit,
			'object_position' => $x . '% ' . $y . '%',
			'img_style'       => self::style_for_values( $x, $y, $zoom, $fit, false ),
			'has_custom'      => $has_custom,
		);
	}

	/**
	 * Build CSS custom property dictionary for framing.
	 *
	 * @param array $framing    Normalized framing array.
	 * @param bool  $is_cropped Whether image is already cropped.
	 * @return array<string,string>
	 */
	private static function css_vars_for_framing( array $framing, $is_cropped ) {
		$pos_x = $is_cropped ? 50 : (int) $framing['focal_x'];
		$pos_y = $is_cropped ? 50 : (int) $framing['focal_y'];
		$zoom  = $is_cropped ? 100 : (int) $framing['zoom'];
		$fit   = 'contain' === $framing['fit'] ? 'contain' : 'cover';

		return array(
			'--lunara-focal-x'    => $pos_x . '%',
			'--lunara-focal-y'    => $pos_y . '%',
			'--lunara-image-zoom' => (string) $zoom,
			'--lunara-image-fit'  => $fit,
		);
	}

	/**
	 * Normalize Core 0.12.0+ resolve_slot_image_data() output.
	 *
	 * @param array  $core_data     Core data array.
	 * @param int    $post_id       Post ID.
	 * @param string $slot          Slot slug.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $aspect        Aspect token.
	 * @return array<string,mixed>
	 */
	private static function normalize_resolved_slot_data( array $core_data, $post_id, $slot, $attachment_id, $aspect ) {
		$framing    = isset( $core_data['framing'] ) && is_array( $core_data['framing'] )
			? $core_data['framing']
			: self::get_framing( $post_id, $slot, $attachment_id );
		$x          = self::sanitize_focal_x( isset( $framing['focal_x'] ) ? $framing['focal_x'] : self::DEFAULT_X );
		$y          = self::sanitize_focal_y( isset( $framing['focal_y'] ) ? $framing['focal_y'] : self::DEFAULT_Y );
		$zoom       = self::sanitize_zoom( isset( $framing['zoom'] ) ? $framing['zoom'] : self::DEFAULT_ZOOM );
		$fit        = self::sanitize_fit( isset( $framing['fit'] ) ? $framing['fit'] : self::DEFAULT_FIT );
		$framing    = array_merge(
			$framing,
			array(
				'focal_x'         => $x,
				'focal_y'         => $y,
				'zoom'            => $zoom,
				'fit'             => $fit,
				'object_position' => $x . '% ' . $y . '%',
			)
		);
		$src_w      = isset( $core_data['source_width'] ) ? max( 0, (int) $core_data['source_width'] ) : 0;
		$src_h      = isset( $core_data['source_height'] ) ? max( 0, (int) $core_data['source_height'] ) : 0;
		$width      = isset( $core_data['width'] ) ? max( 0, (int) $core_data['width'] ) : 0;
		$height     = isset( $core_data['height'] ) ? max( 0, (int) $core_data['height'] ) : 0;
		if ( $src_w > 0 && $width > $src_w ) {
			$width = $src_w;
		}
		if ( $src_h > 0 && $height > $src_h ) {
			$height = $src_h;
		}
		$is_cropped = ! empty( $core_data['is_cropped'] ) || ! empty( $core_data['cropped'] );

		return array(
			'attachment_id' => isset( $core_data['attachment_id'] ) ? (int) $core_data['attachment_id'] : $attachment_id,
			'slot'          => $slot,
			'aspect'        => isset( $core_data['aspect'] ) ? (string) $core_data['aspect'] : $aspect,
			'url'           => (string) $core_data['url'],
			'width'         => $width,
			'height'        => $height,
			'source_width'  => $src_w,
			'source_height' => $src_h,
			'is_cropped'    => $is_cropped,
			'crop'          => isset( $core_data['crop'] ) ? $core_data['crop'] : null,
			'framing'       => $framing,
			'css_vars'      => isset( $core_data['css_vars'] ) && is_array( $core_data['css_vars'] )
				? $core_data['css_vars']
				: self::css_vars_for_framing( $framing, $is_cropped ),
		);
	}

	/**
	 * Build deterministic non-destructive output filename inside the attachment's directory.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Source file path.
	 * @param string $aspect        Aspect token.
	 * @param array  $rect          Crop rectangle.
	 * @param int    $dst_w         Output width.
	 * @param int    $dst_h         Output height.
	 * @return string
	 */
	private static function destination_file_path( $attachment_id, $file, $aspect, array $rect, $dst_w, $dst_h ) {
		$info        = pathinfo( $file );
		$dir         = isset( $info['dirname'] ) ? $info['dirname'] : '.';
		$name        = isset( $info['filename'] ) && '' !== $info['filename'] ? $info['filename'] : 'image-' . $attachment_id;
		$ext         = isset( $info['extension'] ) && '' !== $info['extension'] ? $info['extension'] : 'jpg';
		$slug_aspect = str_replace( ':', 'x', $aspect );
		$hash_input  = function_exists( 'wp_json_encode' )
			? wp_json_encode( array( $attachment_id, $rect, $dst_w, $dst_h, time() ) )
			: json_encode( array( $attachment_id, $rect, $dst_w, $dst_h, time() ) );
		$hash        = substr( hash( 'sha256', (string) $hash_input ), 0, 8 );
		return $dir . DIRECTORY_SEPARATOR . $name . '-lunara-' . $slug_aspect . '-' . $hash . '.' . $ext;
	}

	/**
	 * Resolve the public URL for a cropped derivative stored next to the source attachment.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $source_file   Source file path.
	 * @param string $saved_path    Saved derivative file path.
	 * @return string
	 */
	private static function resolve_cropped_url( $attachment_id, $source_file, $saved_path ) {
		$upload_dir = function_exists( 'wp_get_upload_dir' )
			? wp_get_upload_dir()
			: ( function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : null );
		if ( is_array( $upload_dir ) && empty( $upload_dir['error'] ) && ! empty( $upload_dir['basedir'] ) && ! empty( $upload_dir['baseurl'] ) ) {
			$basedir = rtrim( str_replace( '\\', '/', (string) $upload_dir['basedir'] ), '/' );
			$baseurl = rtrim( (string) $upload_dir['baseurl'], '/' );
			$norm    = str_replace( '\\', '/', (string) $saved_path );
			if ( 0 === strpos( $norm, $basedir . '/' ) ) {
				return $baseurl . substr( $norm, strlen( $basedir ) );
			}
		}

		$source_url = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $attachment_id ) : '';
		if ( '' !== $source_url ) {
			$source_base = basename( $source_file );
			$saved_base  = basename( $saved_path );
			if ( '' !== $source_base && '' !== $saved_base ) {
				$pos = strrpos( $source_url, $source_base );
				if ( false !== $pos ) {
					return substr( $source_url, 0, $pos ) . $saved_base;
				}
			}
		}

		return '';
	}

	/**
	 * Sanitize URL without requiring WordPress when running minimal fixtures.
	 *
	 * @param string $url Raw URL.
	 * @return string
	 */
	private static function clean_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		if ( function_exists( 'esc_url_raw' ) ) {
			return (string) esc_url_raw( $url );
		}
		$parts = parse_url( $url );
		return is_array( $parts ) && isset( $parts['scheme'] ) && in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true ) ? $url : '';
	}

	/**
	 * Sanitize plain text safely in or out of WordPress runtime.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function clean_text( $text ) {
		$text = (string) $text;
		return function_exists( 'sanitize_text_field' ) ? (string) sanitize_text_field( $text ) : trim( strip_tags( $text ) );
	}

	/**
	 * Construct a WP_Error with status metadata.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
endif;
