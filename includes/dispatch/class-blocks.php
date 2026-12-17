<?php
/**
 * Gutenberg blocks for the Lunara Journal surfaces.
 *
 * @package Lunara_Dispatch
 */

if (!defined('ABSPATH')) {
    exit;
}

if ( ! class_exists( 'Lunara_Dispatch_Blocks', false ) ) :
class Lunara_Dispatch_Blocks {

    public static function init() {
        add_filter('block_categories_all', array(__CLASS__, 'register_category'));
        add_action('init', array(__CLASS__, 'register_blocks'));
    }

    public static function image_sizes_for($layout) {
        switch ($layout) {
            case 'hero':
                return '(max-width: 760px) calc(100vw - 32px), (max-width: 1200px) 64vw, 860px';
            case 'list':
            case 'rail':
                return '(max-width: 760px) calc(100vw - 32px), 180px';
            default:
                return '(max-width: 540px) calc(100vw - 32px), (max-width: 900px) 50vw, 420px';
        }
    }

    public static function normalize_thumbnail_html($html, $layout) {
        $html = (string) $html;
        if ('hero' === $layout && '' !== $html) {
            $html = (string) preg_replace('/(\ssizes=(["\']))\s*auto\s*,\s*/i', '$1', $html, 1);
            $html = (string) preg_replace_callback(
                '/(\ssizes=(["\']))\s*auto\s*\2/i',
                static function ($matches) {
                    return $matches[1] . esc_attr(self::image_sizes_for('hero')) . $matches[2];
                },
                $html,
                1
            );
        }
        return $html;
    }

    public static function register_category($categories) {
        foreach ($categories as $category) {
            if (isset($category['slug']) && $category['slug'] === 'lunara') {
                return $categories;
            }
        }

        array_unshift($categories, array(
            'slug'  => 'lunara',
            'title' => __('Lunara Film', 'lunara-dispatch'),
            'icon'  => 'format-aside',
        ));

        return $categories;
    }

    private static function register_style() {
        wp_register_style(
            'lunara-dispatch-blocks',
            LUNARA_DISPATCH_URL . 'assets/css/lunara-dispatch-blocks.css',
            array(),
            LUNARA_DISPATCH_VERSION
        );
    }

    public static function register_blocks() {
        self::register_style();
        wp_register_script(
            'lunara-dispatch-blocks',
            LUNARA_DISPATCH_URL . 'assets/js/lunara-dispatch-blocks.js',
            array('wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-server-side-render'),
            LUNARA_DISPATCH_VERSION,
            true
        );

        $common = array(
            'category'      => 'lunara',
            'editor_script' => 'lunara-dispatch-blocks',
            'editor_style'  => 'lunara-dispatch-blocks',
            'supports'      => array(
                'align'    => array('wide', 'full'),
                'anchor'   => true,
                'html'     => false,
                'inserter' => true,
            ),
        );

        register_block_type('lunara-dispatch/journal-feed', array_merge($common, array(
            'title'           => __('Lunara Film Journal Feed', 'lunara-dispatch'),
            'description'     => __('Display Journal entries as cards, list items, or a compact rail.', 'lunara-dispatch'),
            'attributes'      => self::feed_attributes(),
            'render_callback' => array(__CLASS__, 'render_journal_feed'),
        )));

        register_block_type('lunara-dispatch/journal-spotlight', array_merge($common, array(
            'title'           => __('Lunara Film Journal Spotlight', 'lunara-dispatch'),
            'description'     => __('Feature the newest Journal story with supporting entries.', 'lunara-dispatch'),
            'attributes'      => self::feed_attributes(array('count' => 4, 'layout' => 'spotlight')),
            'render_callback' => array(__CLASS__, 'render_journal_spotlight'),
        )));

        register_block_type('lunara-dispatch/journal-lanes', array_merge($common, array(
            'title'           => __('Lunara Film Journal Lanes', 'lunara-dispatch'),
            'description'     => __('Display Journal type links for the many forms the Journal can take.', 'lunara-dispatch'),
            'attributes'      => array(
                'showCounts' => array('type' => 'boolean', 'default' => true),
                'hideEmpty'   => array('type' => 'boolean', 'default' => false),
            ),
            'render_callback' => array(__CLASS__, 'render_journal_lanes'),
        )));
    }

    private static function feed_attributes($overrides = array()) {
        return array_merge(array(
            'count'          => array('type' => 'number', 'default' => 6),
            'layout'         => array('type' => 'string', 'default' => 'grid'),
            'journalType'    => array('type' => 'string', 'default' => ''),
            'showImage'      => array('type' => 'boolean', 'default' => true),
            'showExcerpt'    => array('type' => 'boolean', 'default' => true),
            'showDate'       => array('type' => 'boolean', 'default' => true),
            'showType'       => array('type' => 'boolean', 'default' => true),
            'excludeArchive' => array('type' => 'boolean', 'default' => true),
        ), $overrides);
    }

    private static function target_post_type() {
        return post_type_exists('journal') ? 'journal' : 'post';
    }

    private static function query_posts($attributes) {
        $post_type = self::target_post_type();
        $count = isset($attributes['count']) ? max(1, min(24, (int) $attributes['count'])) : 6;

        $args = array(
            'post_type'              => $post_type,
            'post_status'            => 'publish',
            'posts_per_page'         => $count,
            'orderby'                => 'date',
            'order'                  => 'DESC',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            'update_post_meta_cache' => true,
            'update_post_term_cache' => taxonomy_exists('journal_type'),
        );

        if (taxonomy_exists('journal_type')) {
            $tax_query = array();
            $journal_type = isset($attributes['journalType']) ? sanitize_title($attributes['journalType']) : '';
            if ($journal_type !== '') {
                $tax_query[] = array(
                    'taxonomy' => 'journal_type',
                    'field'    => 'slug',
                    'terms'    => $journal_type,
                );
            }

            if (!empty($attributes['excludeArchive'])) {
                $archive = get_term_by('slug', 'archive', 'journal_type');
                if ($archive && !is_wp_error($archive)) {
                    $tax_query[] = array(
                        'taxonomy' => 'journal_type',
                        'field'    => 'term_id',
                        'terms'    => array((int) $archive->term_id),
                        'operator' => 'NOT IN',
                    );
                }
            }

            if (!empty($tax_query)) {
                $args['tax_query'] = $tax_query;
            }
        }

        return new WP_Query($args);
    }

    public static function render_journal_feed($attributes) {
        self::enqueue_public_style();
        $layout = isset($attributes['layout']) ? sanitize_key($attributes['layout']) : 'grid';
        if (!in_array($layout, array('grid', 'list', 'rail'), true)) {
            $layout = 'grid';
        }

        $query = self::query_posts($attributes);
        if (!$query->have_posts()) {
            return '<p class="lunara-journal-empty">' . esc_html__('No Journal entries found yet.', 'lunara-dispatch') . '</p>';
        }

        ob_start();
        echo '<div class="lunara-journal-block lunara-journal-block--' . esc_attr($layout) . '">';
        while ($query->have_posts()) {
            $query->the_post();
            self::render_card($attributes, $layout);
        }
        echo '</div>';
        wp_reset_postdata();
        return ob_get_clean();
    }

    public static function render_journal_spotlight($attributes) {
        self::enqueue_public_style();
        $query = self::query_posts($attributes);
        if (!$query->have_posts()) {
            return '<p class="lunara-journal-empty">' . esc_html__('No Journal entries found yet.', 'lunara-dispatch') . '</p>';
        }

        ob_start();
        echo '<div class="lunara-journal-spotlight">';
        $index = 0;
        while ($query->have_posts()) {
            $query->the_post();
            self::render_card($attributes, $index === 0 ? 'hero' : 'list');
            $index++;
        }
        echo '</div>';
        wp_reset_postdata();
        return ob_get_clean();
    }

    private static function slot_for_layout($layout) {
        return 'hero' === $layout ? 'journal_hero' : 'card';
    }

    private static function target_aspect_for_layout($layout) {
        switch ($layout) {
            case 'hero':
                return '16:9';
            case 'list':
            case 'rail':
                return '1:1';
            default:
                return '4:3';
        }
    }

    private static function resolve_image_style($post_id, $slot, $attachment_id, $is_cropped) {
        if ($post_id <= 0 && $attachment_id <= 0) {
            return '';
        }
        if (class_exists('Lunara_Journal_Image_Framing')) {
            return Lunara_Journal_Image_Framing::img_style_attr($post_id, $slot, $attachment_id, $is_cropped);
        }
        if (class_exists('Lunara_Image_Framing') && method_exists('Lunara_Image_Framing', 'get_framing')) {
            try {
                $ref = new ReflectionMethod('Lunara_Image_Framing', 'get_framing');
                $f = $ref->getNumberOfParameters() >= 2
                    ? Lunara_Image_Framing::get_framing($post_id, $slot, $attachment_id)
                    : Lunara_Image_Framing::get_framing($post_id);
            } catch (Throwable $error) {
                $f = null;
            }
            if (is_array($f) && (!empty($f['has_custom']) || $is_cropped)) {
                $fit   = (isset($f['fit']) && in_array($f['fit'], array('contain', 'full'), true)) ? 'contain' : 'cover';
                $pos_x = $is_cropped ? 50 : max(0, min(100, (int) ($f['focal_x'] ?? 50)));
                $pos_y = $is_cropped ? 50 : max(0, min(100, (int) ($f['focal_y'] ?? 30)));
                $zoom  = $is_cropped ? 100 : max(100, min(160, (int) ($f['zoom'] ?? 100)));
                $parts = array(
                    '--lunara-focal-x:' . $pos_x . '%',
                    '--lunara-focal-y:' . $pos_y . '%',
                    '--lunara-image-zoom:' . $zoom,
                    '--lunara-image-fit:' . $fit,
                    'object-position:' . $pos_x . '% ' . $pos_y . '%',
                    'object-fit:' . $fit,
                );
                if (!$is_cropped && 'cover' === $fit && $zoom > 100) {
                    $parts[] = 'transform-origin:' . $pos_x . '% ' . $pos_y . '%';
                    $parts[] = 'transform:scale(' . number_format($zoom / 100, 2, '.', '') . ')';
                }
                return implode(';', $parts) . ';';
            }
        }
        return '';
    }

    private static function render_card_image($post_id, $layout) {
        $slot          = self::slot_for_layout($layout);
        $target_aspect = self::target_aspect_for_layout($layout);
        $sizes         = self::image_sizes_for($layout);
        $attachment_id = ($post_id > 0 && function_exists('get_post_thumbnail_id')) ? absint(get_post_thumbnail_id($post_id)) : 0;

        if ($attachment_id > 0) {
            $slot_data = null;
            if (class_exists('Lunara_Image_Framing') && method_exists('Lunara_Image_Framing', 'resolve_slot_image_data')) {
                $slot_data = Lunara_Image_Framing::resolve_slot_image_data($post_id, $slot, $attachment_id, $target_aspect);
            } elseif (class_exists('Lunara_Journal_Image_Framing')) {
                $slot_data = Lunara_Journal_Image_Framing::resolve_slot_image_data($post_id, $slot, $attachment_id, $target_aspect);
            }

            if (
                is_array($slot_data)
                && !empty($slot_data['is_cropped'])
                && !empty($slot_data['url'])
                && !empty($slot_data['width'])
                && !empty($slot_data['height'])
            ) {
                $cw    = (int) $slot_data['width'];
                $ch    = (int) $slot_data['height'];
                $src_w = isset($slot_data['source_width']) ? (int) $slot_data['source_width'] : 0;
                $src_h = isset($slot_data['source_height']) ? (int) $slot_data['source_height'] : 0;
                if ($cw > 0 && $ch > 0 && (0 === $src_w || $cw <= $src_w) && (0 === $src_h || $ch <= $src_h)) {
                    $alt = '';
                    if (function_exists('get_post_meta')) {
                        $alt = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
                    }
                    if ('' === $alt && function_exists('get_the_title')) {
                        $alt = (string) get_the_title($post_id);
                    }
                    $loading       = 'hero' === $layout ? 'eager' : 'lazy';
                    $fetchpriority = 'hero' === $layout ? 'high' : 'auto';
                    $img_sizes     = 'hero' === $layout ? $sizes : 'auto, ' . $sizes;
                    $style         = self::resolve_image_style($post_id, $slot, $attachment_id, true);
                    $img_html      = sprintf(
                        '<img src="%s" width="%d" height="%d" alt="%s" loading="%s" fetchpriority="%s" decoding="async" sizes="%s"%s />',
                        esc_url((string) $slot_data['url']),
                        $cw,
                        $ch,
                        esc_attr($alt),
                        esc_attr($loading),
                        esc_attr($fetchpriority),
                        esc_attr($img_sizes),
                        '' !== $style ? ' style="' . esc_attr($style) . '"' : ''
                    );
                    return self::normalize_thumbnail_html($img_html, $layout);
                }
            }
        }

        $style = self::resolve_image_style($post_id, $slot, $attachment_id, false);
        $image_attributes = 'hero' === $layout
            ? array('loading' => 'eager', 'fetchpriority' => 'high', 'sizes' => $sizes, 'decoding' => 'async')
            : array('loading' => 'lazy', 'fetchpriority' => 'auto', 'sizes' => $sizes, 'decoding' => 'async');
        if ('' !== $style) {
            $image_attributes['style'] = $style;
        }
        $thumb_size = 'hero' === $layout ? 'large' : 'medium_large';
        if (function_exists('get_the_post_thumbnail')) {
            $thumb_html = get_the_post_thumbnail($post_id, $thumb_size, $image_attributes);
        } else {
            ob_start();
            the_post_thumbnail($thumb_size, $image_attributes);
            $thumb_html = (string) ob_get_clean();
        }
        return self::normalize_thumbnail_html($thumb_html, $layout);
    }

    private static function render_card($attributes, $layout) {
        $show_image = !empty($attributes['showImage']);
        $show_excerpt = !empty($attributes['showExcerpt']);
        $show_date = !empty($attributes['showDate']);
        $show_type = !empty($attributes['showType']) && taxonomy_exists('journal_type');
        $post_id = function_exists('get_the_ID') ? (int) get_the_ID() : 0;
        $terms = $show_type ? get_the_terms($post_id, 'journal_type') : array();
        ?>
        <article class="lunara-journal-card lunara-journal-card--<?php echo esc_attr($layout); ?>">
            <?php if ($show_image && has_post_thumbnail()) : ?>
                <a class="lunara-journal-card__image" href="<?php the_permalink(); ?>">
                    <?php echo self::render_card_image($post_id, $layout); ?>
                </a>
            <?php endif; ?>
            <div class="lunara-journal-card__body">
                <div class="lunara-journal-card__meta">
                    <?php if ($show_type && !empty($terms) && !is_wp_error($terms)) : ?>
                        <span><?php echo esc_html($terms[0]->name); ?></span>
                    <?php endif; ?>
                    <?php if ($show_date) : ?>
                        <time datetime="<?php echo esc_attr(get_the_date('c')); ?>"><?php echo esc_html(get_the_date('M j, Y')); ?></time>
                    <?php endif; ?>
                </div>
                <h3 class="lunara-journal-card__title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h3>
                <?php if ($show_excerpt) : ?>
                    <div class="lunara-journal-card__excerpt"><?php echo wp_kses_post(wpautop(wp_trim_words(get_the_excerpt(), $layout === 'hero' ? 34 : 22))); ?></div>
                <?php endif; ?>
            </div>
        </article>
        <?php
    }

    public static function render_journal_lanes($attributes) {
        self::enqueue_public_style();
        if (!taxonomy_exists('journal_type')) {
            return '';
        }

        $terms = get_terms(array(
            'taxonomy'   => 'journal_type',
            'hide_empty' => !empty($attributes['hideEmpty']),
            'orderby'    => 'name',
            'order'      => 'ASC',
        ));

        if (empty($terms) || is_wp_error($terms)) {
            return '';
        }

        ob_start();
        echo '<nav class="lunara-journal-lanes" aria-label="' . esc_attr__('Lunara Film Journal lanes', 'lunara-dispatch') . '">';
        foreach ($terms as $term) {
            if ($term->slug === 'archive') {
                continue;
            }
            $url = get_term_link($term);
            if (is_wp_error($url)) {
                continue;
            }
            echo '<a class="lunara-journal-lane" href="' . esc_url($url) . '">';
            echo '<span>' . esc_html($term->name) . '</span>';
            if (!empty($attributes['showCounts'])) {
                echo '<em>' . esc_html((string) (int) $term->count) . '</em>';
            }
            echo '</a>';
        }
        echo '</nav>';
        return ob_get_clean();
    }

    private static function enqueue_public_style() {
        if (!wp_style_is('lunara-dispatch-blocks', 'registered')) {
            self::register_style();
        }
        wp_enqueue_style('lunara-dispatch-blocks');
    }
}
endif;
