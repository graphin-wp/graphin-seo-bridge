<?php
/**
 * Graph'in SEO Bridge — Module Noindex.
 * Balise meta robots (API wp_robots du core), en-tête X-Robots-Tag,
 * exclusion des sitemaps (core WordPress + Yoast si présent).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Noindex
{
    const META = '_graphin_noindex';

    public static function init()
    {
        /* Priorité 20 : passe après un éventuel plugin SEO, notre noindex gagne. */
        add_filter('wp_robots', [__CLASS__, 'filter_robots'], 20);
        add_action('template_redirect', [__CLASS__, 'send_header'], 1);
        add_filter('wp_sitemaps_posts_query_args', [__CLASS__, 'exclude_from_core_sitemap'], 10, 2);
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', [__CLASS__, 'excluded_ids_for_yoast']);
    }

    /* ── Rendu front ── */

    public static function filter_robots(array $robots): array
    {
        if (!is_singular()) {
            return $robots;
        }
        $id = get_queried_object_id();
        if ($id && self::is_noindexed($id)) {
            unset($robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
            $robots['noindex'] = true;
            $robots['follow']  = true;
        }
        return $robots;
    }

    public static function send_header()
    {
        if (is_singular() && self::is_noindexed(get_queried_object_id()) && !headers_sent()) {
            header('X-Robots-Tag: noindex, follow', true);
        }
    }

    /* ── Sitemaps ── */

    public static function exclude_from_core_sitemap(array $args, string $post_type): array
    {
        $meta_query   = isset($args['meta_query']) && is_array($args['meta_query']) ? $args['meta_query'] : [];
        $meta_query[] = [
            'key'     => self::META,
            'compare' => 'NOT EXISTS',
        ];
        $args['meta_query'] = $meta_query;
        return $args;
    }

    public static function excluded_ids_for_yoast($ids): array
    {
        return array_map('intval', array_merge((array) $ids, self::noindexed_ids()));
    }

    /* ── Stockage ── */

    public static function apply(int $post_id, bool $noindex)
    {
        if ($noindex) {
            update_post_meta($post_id, self::META, '1');
        } else {
            delete_post_meta($post_id, self::META);
        }
        clean_post_cache($post_id);
    }

    public static function is_noindexed(int $post_id): bool
    {
        return get_post_meta($post_id, self::META, true) === '1';
    }

    public static function noindexed_ids(): array
    {
        return get_posts([
            'post_type'      => 'any',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_key'       => self::META,
            'meta_value'     => '1',
            'no_found_rows'  => true,
        ]);
    }
}
