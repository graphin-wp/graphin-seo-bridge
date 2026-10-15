<?php
/**
 * Graph'in SEO Bridge — Module FAQ.
 * Une seule source de vérité (les items Q/R en meta) → deux rendus synchrones :
 * l'accordéon visible via le shortcode [graphin_faq], et le FAQPage JSON-LD
 * injecté automatiquement dans le <head> de la page (via GSB_Jsonld).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Faq
{
    const META             = '_graphin_faq';
    const MAX_ITEMS        = 50;
    const PLACEMENT_MANUAL = 'manual';
    const PLACEMENT_APPEND = 'append';
    const PLACEMENTS       = [self::PLACEMENT_MANUAL, self::PLACEMENT_APPEND];

    public static function init()
    {
        add_shortcode('graphin_faq', [__CLASS__, 'shortcode']);

        /* Insertion automatique en fin de contenu (placement="append" côté
           API) — pour que les agents poussent une FAQ sans intervention
           humaine sur la page. Priorité 20 : après les filtres de mise en
           forme habituels (wpautop, wptexturize tournent déjà en amont). */
        add_filter('the_content', [__CLASS__, 'maybe_append_content'], 20);

        /* Bloc Gutenberg natif — sans effet si le core ne supporte pas les
           blocs (WP < 5.0, hors du champ "Requires at least" du plugin,
           gardé par précaution). */
        add_action('init', [__CLASS__, 'register_block']);

        /* Widget Elementor natif — le hook ne se déclenche jamais si
           Elementor n'est pas actif, donc toujours sûr à enregistrer. */
        add_action('elementor/widgets/register', [__CLASS__, 'register_elementor_widget']);
    }

    /* ── Shortcode ── */

    public static function shortcode($atts): string
    {
        $atts = shortcode_atts([
            'id'    => 0,
            'style' => 'native',
        ], $atts, 'graphin_faq');

        $post_id = $atts['id'] ? (int) $atts['id'] : get_the_ID();
        if (!$post_id) {
            return '';
        }
        $items = self::get_items($post_id);
        if (empty($items)) {
            return '';
        }

        if ('enfold' === $atts['style'] && shortcode_exists('av_toggle_container')) {
            return self::render_enfold($items);
        }
        if ('divi' === $atts['style'] && shortcode_exists('et_pb_toggle')) {
            return self::render_divi($items);
        }
        return self::render_native($items);
    }

    /**
     * Insertion automatique en fin de contenu — actif uniquement quand la
     * FAQ a été poussée avec "placement": "append" (cf. GSB_Rest::faq_set).
     * Garde-fous : boucle principale uniquement (pas d'effet dans un widget
     * "derniers articles" ou un flux RSS via the_excerpt), et pas de double
     * affichage si le shortcode [graphin_faq] est déjà présent manuellement
     * dans le contenu.
     */
    public static function maybe_append_content(string $content): string
    {
        if (!is_singular() || !in_the_loop() || !is_main_query()) {
            return $content;
        }
        $post_id = get_the_ID();
        if (!$post_id || self::PLACEMENT_APPEND !== self::get_placement($post_id)) {
            return $content;
        }
        if (has_shortcode($content, 'graphin_faq')) {
            return $content;
        }
        $items = self::get_items($post_id);
        if (empty($items)) {
            return $content;
        }
        return $content . self::render_native($items);
    }

    /**
     * Rendu Enfold natif : accordéon av_toggle_container, faq_markup='' —
     * le schema FAQPage vient exclusivement du Bridge, jamais doublé.
     * Attention à l'option Enfold « load assets only when needed » : le
     * shortcode étant généré dynamiquement (absent de post_content), les
     * assets toggle peuvent manquer. Le rendu natif n'a pas ce problème.
     */
    private static function render_enfold(array $items): string
    {
        $sc = "[av_toggle_container faq_markup='' initial='0' mode='accordion' sort='' styling='' colors='' font_color='' background_color='' border_color='' toggle_icon_color='' colors_current='' font_color_current='' toggle_icon_color_current='' background_current='' background_color_current='' background_gradient_current_color1='' background_gradient_current_color2='' background_gradient_current_direction='vertical' hover_colors='' hover_background_color='' hover_font_color='' alb_description='' id='' custom_class='' av_uid='']";
        foreach ($items as $item) {
            /* Règle Graph'in : jamais d'apostrophe droite dans un attribut
               de shortcode Enfold — remplacée par l'apostrophe typographique. */
            $title = str_replace(["'", '"'], ['’', '”'], wp_strip_all_tags($item['q']));
            $sc   .= "[av_toggle title='" . $title . "' tags='' custom_id='' av_uid='']" . wpautop($item['a']) . '[/av_toggle]';
        }
        $sc .= '[/av_toggle_container]';
        return do_shortcode($sc);
    }

    /**
     * Rendu Divi natif : shortcodes et_pb_accordion / et_pb_toggle du
     * Divi Builder — même principe que render_enfold(), le schema FAQPage
     * reste exclusivement porté par le Bridge (jamais doublé par Divi, qui
     * ne génère pas de JSON-LD sur ce module).
     */
    private static function render_divi(array $items): string
    {
        $sc = "[et_pb_accordion _builder_version='4.16' toggle_level='h3']";
        foreach ($items as $i => $item) {
            $title = str_replace(["'", '"'], ['’', '”'], wp_strip_all_tags($item['q']));
            $open  = 0 === $i ? "open='on'" : "open='off'";
            $sc   .= "[et_pb_toggle title='" . $title . "' " . $open . " _builder_version='4.16']" . wpautop($item['a']) . '[/et_pb_toggle]';
        }
        $sc .= '[/et_pb_accordion]';
        return do_shortcode($sc);
    }

    /**
     * Rendu autonome : <details>/<summary>, zéro JS, accessible nativement,
     * stylable via --graphin-faq-accent et --graphin-faq-border.
     */
    private static function render_native(array $items): string
    {
        static $css_done = false;
        $out = '';

        if (!$css_done) {
            $css_done = true;
            $out .= '<style id="graphin-faq-css">'
                . '.graphin-faq{--graphin-faq-accent:#00a199;--graphin-faq-border:#e3e3e3;margin:1.5em 0}'
                . '.graphin-faq details{border:1px solid var(--graphin-faq-border);border-radius:6px;margin-bottom:.6em;background:#fff;overflow:hidden}'
                . '.graphin-faq summary{cursor:pointer;padding:.9em 1.1em;font-weight:600;list-style:none;position:relative;padding-right:2.6em}'
                . '.graphin-faq summary::-webkit-details-marker{display:none}'
                . '.graphin-faq summary::after{content:"+";position:absolute;right:1.1em;top:50%;transform:translateY(-50%);color:var(--graphin-faq-accent);font-size:1.3em;line-height:1}'
                . '.graphin-faq details[open] summary::after{content:"\2212"}'
                . '.graphin-faq details[open] summary{color:var(--graphin-faq-accent)}'
                . '.graphin-faq .graphin-faq__answer{padding:0 1.1em 1em;border-top:1px solid var(--graphin-faq-border)}'
                . '.graphin-faq .graphin-faq__answer>p:first-child{margin-top:.9em}'
                . '</style>';
        }

        $out .= '<div class="graphin-faq">';
        foreach ($items as $item) {
            $out .= '<details><summary>' . esc_html(wp_strip_all_tags($item['q'])) . '</summary>'
                . '<div class="graphin-faq__answer">' . wpautop(wp_kses_post($item['a'])) . '</div>'
                . '</details>';
        }
        $out .= '</div>';
        return $out;
    }

    /* ── Bloc Gutenberg ── */

    /**
     * Bloc dynamique (render_callback PHP, pas de markup sauvegardé dans
     * post_content) — cohérent avec le principe "une donnée, N rendus" :
     * même s'il change de builder ou de thème, le client ne perd jamais
     * sa FAQ. Aperçu live dans l'éditeur via wp.serverSideRender (script
     * vanilla, aucun outil de build requis).
     */
    public static function register_block()
    {
        if (!function_exists('register_block_type')) {
            return;
        }
        wp_register_script(
            'gsb-faq-block-editor',
            GSB_URL . 'assets/js/faq-block.js',
            ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-server-side-render', 'wp-i18n', 'wp-components'],
            GSB_VERSION,
            true
        );
        register_block_type('graphin-seo-bridge/faq', [
            'title'           => "FAQ Graph'in",
            'category'        => 'widgets',
            'icon'            => 'editor-help',
            'attributes'      => [
                'postId' => ['type' => 'number', 'default' => 0],
            ],
            'render_callback' => [__CLASS__, 'render_block'],
            'editor_script'   => 'gsb-faq-block-editor',
        ]);
    }

    public static function render_block($attributes): string
    {
        $post_id = !empty($attributes['postId']) ? (int) $attributes['postId'] : get_the_ID();
        if (!$post_id) {
            return '';
        }
        $items = self::get_items($post_id);
        if (empty($items)) {
            if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
                return '<p style="opacity:.6;font-style:italic;">' . esc_html__('Aucune FAQ enregistrée pour ce contenu — sera poussée par l’agent Graph’in.', 'graphin-seo-bridge') . '</p>';
            }
            return '';
        }
        return self::render_native($items);
    }

    /* ── Widget Elementor ── */

    /**
     * Enregistré uniquement si Elementor est actif — le fichier de classe
     * (qui étend \Elementor\Widget_Base) n'est chargé qu'à cet instant pour
     * ne jamais fataliser un site sans Elementor.
     */
    public static function register_elementor_widget($widgets_manager)
    {
        if (!class_exists('\Elementor\Widget_Base')) {
            return;
        }
        require_once GSB_PATH . 'modules/class-gsb-faq-elementor.php';
        $widgets_manager->register(new GSB_Faq_Elementor_Widget());
    }

    /* ── JSON-LD ── */

    public static function build_jsonld(int $post_id)
    {
        $items = self::get_items($post_id);
        if (empty($items)) {
            return null;
        }
        $main = [];
        foreach ($items as $item) {
            $main[] = [
                '@type'          => 'Question',
                'name'           => wp_strip_all_tags($item['q']),
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text'  => wp_strip_all_tags($item['a']),
                ],
            ];
        }
        return [
            '@context'   => 'https://schema.org',
            '@type'      => 'FAQPage',
            'mainEntity' => $main,
        ];
    }

    /* ── Stockage ── */

    public static function get_items(int $post_id): array
    {
        $data = get_post_meta($post_id, self::META, true);
        if (!is_array($data) || empty($data['items']) || !is_array($data['items'])) {
            return [];
        }
        return $data['items'];
    }

    public static function set_items(int $post_id, array $items, string $placement = self::PLACEMENT_MANUAL)
    {
        if (empty($items)) {
            delete_post_meta($post_id, self::META);
        } else {
            update_post_meta($post_id, self::META, [
                'items'     => $items,
                'placement' => in_array($placement, self::PLACEMENTS, true) ? $placement : self::PLACEMENT_MANUAL,
                'updated'   => current_time('mysql', true),
            ]);
        }
        clean_post_cache($post_id);
    }

    /**
     * "manual" (défaut) : le client place [graphin_faq] lui-même, ou utilise
     * le bloc Gutenberg / widget Elementor / module Divi. "append" : injecté
     * automatiquement en fin de contenu via the_content, sans intervention
     * humaine (cf. maybe_append_content()).
     */
    public static function get_placement(int $post_id): string
    {
        $data = get_post_meta($post_id, self::META, true);
        return (is_array($data) && self::PLACEMENT_APPEND === ($data['placement'] ?? ''))
            ? self::PLACEMENT_APPEND
            : self::PLACEMENT_MANUAL;
    }

    public static function pages_with_faq_count(): int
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
