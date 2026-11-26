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

    /** @var bool */
    private static $printed = false;

    /** Remise à zéro entre deux rendus (tests). */
    public static function reset_request_state()
    {
        self::$printed = false;
    }

    public static function init()
    {
        add_action('wp_head', [__CLASS__, 'print_head'], 5);
    }

    /* ── Rendu front ── */

    public static function print_head()
    {
        /* Une seule fois par requête, même si le thème appelle wp_head deux fois. */
        if (self::$printed) {
            return;
        }
        self::$printed = true;

        /* Blocs globaux, sur tout le site */
        foreach (self::get_global() as $block) {
            self::print_block($block);
        }

        $post_id = GSB_Helpers::context_post_id();
        if (!$post_id) {
            return;
        }

        /* Blocs propres à la page */
        foreach (self::get_for_post($post_id) as $block) {
            self::print_block($block);
        }

        /*
         * FAQPage auto, toujours synchrone avec l'accordéon [graphin_faq].
         * Jamais deux fois : pas s'il est déjà dans le graphe du mode autonome,
         * ni si un autre FAQPage existe pour ce contenu (GSB_Faq::foreign_faq()).
         */
        if (GSB_Faq::should_emit($post_id)) {
            $faq = GSB_Faq::build_jsonld($post_id);
            if ($faq) {
                self::print_block($faq);
                GSB_Faq::mark_emitted($post_id);
            }
        }
    }

    public static function print_block($block)
    {
        if (!is_array($block) || empty($block)) {
            return;
        }
        /* wp_json_encode échappe les slashes : la séquence </script> devient
           <\/script>, impossible de casser ou d'injecter dans le head. */
        echo '<script type="application/ld+json" class="graphin-seo-block">' . wp_json_encode($block, JSON_UNESCAPED_UNICODE) . '</script>' . "\n";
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
        return GSB_Helpers::count_posts_with_any_meta([self::META]);
    }
}
