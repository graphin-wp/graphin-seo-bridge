<?php
/**
 * Graph'in SEO Bridge — Module JSON-LD.
 * Impression dans wp_head : blocs globaux (ex. LocalBusiness site-wide),
 * blocs propres à la page, et FAQPage auto-généré depuis la donnée FAQ.
 * Règle Graph'in : chaque bloc dans son propre <script type="application/ld+json">,
 * jamais fusionnés.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Jsonld
{
    const META       = '_graphin_jsonld';
    const OPT_GLOBAL = 'graphin_jsonld_global';

    public static function init()
    {
        add_action('wp_head', [__CLASS__, 'print_head'], 5);
    }

    /* ── Rendu front ── */

    public static function print_head()
    {
        /* Blocs globaux, sur tout le site */
        foreach (self::get_global() as $block) {
            self::print_block($block);
        }

        if (!is_singular()) {
            return;
        }
        $post_id = get_queried_object_id();
        if (!$post_id) {
            return;
        }

        /* Blocs propres à la page */
        foreach (self::get_for_post($post_id) as $block) {
            self::print_block($block);
        }

        /* FAQPage auto — toujours synchrone avec l'accordéon [graphin_faq] */
        $faq = GSB_Faq::build_jsonld($post_id);
        if ($faq) {
            self::print_block($faq);
        }
    }

    public static function print_block($block)
    {
        if (!is_array($block) || empty($block)) {
            return;
        }
        /* wp_json_encode échappe les slashes : la séquence </script> devient
           <\/script>, impossible de casser ou d'injecter dans le head. */
        echo '<script type="application/ld+json">' . wp_json_encode($block, JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
    }

    /* ── Stockage ── */

    public static function get_global(): array
    {
        $blocks = get_option(self::OPT_GLOBAL, []);
        return is_array($blocks) ? array_values($blocks) : [];
    }

    public static function set_global(array $blocks)
    {
        if (empty($blocks)) {
            delete_option(self::OPT_GLOBAL);
        } else {
            update_option(self::OPT_GLOBAL, $blocks, false);
        }
    }

    public static function get_for_post(int $post_id): array
    {
        $blocks = get_post_meta($post_id, self::META, true);
        return is_array($blocks) ? array_values($blocks) : [];
    }

    public static function set_for_post(int $post_id, array $blocks)
    {
        if (empty($blocks)) {
            delete_post_meta($post_id, self::META);
        } else {
            update_post_meta($post_id, self::META, $blocks);
        }
        clean_post_cache($post_id);
    }

    public static function pages_with_jsonld_count(): int
    {
        return count(get_posts([
            'post_type'      => 'any',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_key'       => self::META,
            'meta_compare'   => 'EXISTS',
            'no_found_rows'  => true,
        ]));
    }
}
