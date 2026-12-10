<?php
/**
 * Graph'in SEO Bridge — Module Meta.
 * Balise <title>, meta description, Open Graph et Twitter Card.
 *
 * Sources, par ordre de priorité :
 *   1. Valeurs saisies (encadré « SEO Graph'in » de l'éditeur, ou API /meta).
 *   2. Valeurs automatiques : titre du contenu, extrait ou début du texte,
 *      image à la une, puis image de partage par défaut du site.
 *
 * Si Yoast SEO ou Rank Math est actif, ce module prend la priorité : leurs
 * balises titre, description, Open Graph et Twitter sont coupées, le reste
 * de ces extensions (canonical, schema, sitemaps) continue de fonctionner.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Meta
{
    const META_TITLE = '_graphin_meta_title';
    const META_DESC  = '_graphin_meta_desc';
    const META_IMAGE = '_graphin_og_image';

    const OPT_DEFAULT_IMAGE = 'graphin_meta_default_image';

    const TITLE_MAX = 200;
    const DESC_MAX  = 320;
    const AUTO_DESC = 155;

    const NONCE_ACTION = 'gsb_meta_box';
    const NONCE_FIELD  = 'gsb_meta_nonce';

    public static function init()
    {
        /* Titre : priorité haute pour passer après Yoast / Rank Math. */
        add_filter('pre_get_document_title', [__CLASS__, 'filter_document_title'], 99);
        /* Enfold construit parfois son <title> lui-même. */
        add_filter('avf_title_tag', [__CLASS__, 'filter_enfold_title'], 99, 2);

        /* Balises meta : tout en haut du head. */
        add_action('wp_head', [__CLASS__, 'print_head'], 1);

        /* Mise en retrait des extensions SEO concurrentes. */
        add_action('wp', [__CLASS__, 'silence_competitors'], 1);

        if (is_admin()) {
            add_action('add_meta_boxes', [__CLASS__, 'register_meta_box']);
            add_action('save_post', [__CLASS__, 'save_meta_box'], 10, 2);
            add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin']);
        }
    }

    /* ═══════════════════════════ Stockage ═══════════════════════════ */

    public static function get(int $post_id): array
    {
        return [
            'title'       => (string) get_post_meta($post_id, self::META_TITLE, true),
            'description' => (string) get_post_meta($post_id, self::META_DESC, true),
            'image_id'    => (int) get_post_meta($post_id, self::META_IMAGE, true),
        ];
    }

    /**
     * Enregistre les valeurs fournies. Une clé absente du tableau n'est pas
     * touchée ; une chaîne vide (ou image_id 0) efface la valeur.
     */
    public static function set(int $post_id, array $data)
    {
        if (array_key_exists('title', $data)) {
            self::update_or_delete($post_id, self::META_TITLE, self::clean_text($data['title'], self::TITLE_MAX));
        }
        if (array_key_exists('description', $data)) {
            self::update_or_delete($post_id, self::META_DESC, self::clean_text($data['description'], self::DESC_MAX));
        }
        if (array_key_exists('image_id', $data)) {
            $image_id = (int) $data['image_id'];
            if ($image_id && !wp_attachment_is_image($image_id)) {
                $image_id = 0;
            }
            self::update_or_delete($post_id, self::META_IMAGE, $image_id ? (string) $image_id : '');
        }
        clean_post_cache($post_id);
    }

    private static function update_or_delete(int $post_id, string $key, string $value)
    {
        if ('' === $value) {
            delete_post_meta($post_id, $key);
        } else {
            update_post_meta($post_id, $key, $value);
        }
    }

    public static function clean_text($value, int $max): string
    {
        $value = wp_strip_all_tags((string) $value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = trim(preg_replace('/\s+/u', ' ', $value));
        if (mb_strlen($value) > $max) {
            $value = rtrim(mb_substr($value, 0, $max));
        }
        return $value;
    }

    public static function has_custom(int $post_id): bool
    {
        $m = self::get($post_id);
        return '' !== $m['title'] || '' !== $m['description'] || $m['image_id'] > 0;
    }

    public static function pages_with_meta_count(): int
    {
        return GSB_Helpers::count_posts_with_any_meta([
            self::META_TITLE,
            self::META_DESC,
            self::META_IMAGE,
        ]);
    }

    public static function get_default_image_id(): int
    {
        return (int) get_option(self::OPT_DEFAULT_IMAGE, 0);
    }

    public static function set_default_image_id(int $id)
    {
        if ($id && wp_attachment_is_image($id)) {
            update_option(self::OPT_DEFAULT_IMAGE, $id, false);
        } else {
            delete_option(self::OPT_DEFAULT_IMAGE);
        }
    }

    /* ═══════════════════ Valeurs résolues (saisie → auto) ═══════════════════ */

    /**
     * Toutes les valeurs effectivement imprimées pour un contenu.
     * Sert au front et à l'aperçu renvoyé par l'API.
     */
    public static function resolve_for_post(int $post_id): array
    {
        $post   = get_post($post_id);
        $custom = self::get($post_id);

        if ('' !== $custom['title']) {
            $title = $custom['title'];
        } elseif (GSB_Standalone::active()) {
            $title = GSB_Standalone::auto_title($post->ID);
        } else {
            $title = self::clean_text(get_the_title($post), 200);
        }
        $desc  = '' !== $custom['description'] ? $custom['description'] : self::auto_description($post);

        $image_id = $custom['image_id'];
        if (!$image_id && has_post_thumbnail($post)) {
            $image_id = (int) get_post_thumbnail_id($post);
        }
        if (!$image_id) {
            $image_id = self::get_default_image_id();
        }

        return [
            'title'        => $title,
            'title_custom' => '' !== $custom['title'],
            'description'  => $desc,
            'desc_custom'  => '' !== $custom['description'],
            'image'        => self::image_data($image_id),
            'url'          => get_permalink($post),
            'type'         => 'post' === $post->post_type ? 'article' : 'website',
            'published'    => get_post_time('c', true, $post),
            'modified'     => get_post_modified_time('c', true, $post),
        ];
    }

    /**
     * Description automatique : extrait manuel, sinon début du texte.
     * Les shortcodes de constructeurs (Avia, Divi…) sont retirés en gardant
     * leur texte ; scripts et styles (JSON-LD compris) sont supprimés.
     */
    public static function auto_description($post): string
    {
        if (!$post instanceof WP_Post) {
            return '';
        }
        if ('' !== trim($post->post_excerpt)) {
            return self::truncate(self::clean_text($post->post_excerpt, 1000), self::AUTO_DESC);
        }
        $text = (string) $post->post_content;
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text);
        $text = preg_replace('#<h[1-6]\b[^>]*>.*?</h[1-6]>#is', ' ', $text);
        $text = preg_replace('/\[\/?[A-Za-z0-9_\-]+[^\]]*\]/', ' ', $text);
        $text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES, 'UTF-8');
        return self::truncate(self::clean_text($text, 2000), self::AUTO_DESC);
    }

    /** Description automatique d'une archive de terme : sa description, raccourcie (meta et graphe Schema). */
    public static function term_auto_description($term): string
    {
        return self::truncate(self::clean_text(term_description($term), 1000), self::AUTO_DESC);
    }

    public static function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut   = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');
        if (false !== $space && $space > $max * 0.6) {
            $cut = mb_substr($cut, 0, $space);
        }
        return rtrim($cut, " ,;:.-") . '…';
    }

    private static function image_data(int $image_id)
    {
        if (!$image_id) {
            return null;
        }
        $src = wp_get_attachment_image_src($image_id, 'full');
        if (!$src) {
            return null;
        }
        $alt = trim((string) get_post_meta($image_id, '_wp_attachment_image_alt', true));
        return [
            'id'     => $image_id,
            'url'    => $src[0],
            'width'  => (int) $src[1],
            'height' => (int) $src[2],
            'alt'    => $alt,
            'mime'   => (string) get_post_mime_type($image_id),
        ];
    }

    /**
     * Valeurs pour la page en cours d'affichage (contenus, accueil, archives).
     */
    private static function resolve_current()
    {
        if (is_singular() || GSB_Helpers::shop_page_id()) {
            $id = GSB_Helpers::context_post_id();
            return $id ? self::resolve_for_post($id) : null;
        }

        $site_name = get_bloginfo('name');
        $data = [
            'title'        => '',
            'title_custom' => false,
            'description'  => '',
            'desc_custom'  => false,
            'image'        => self::image_data(self::get_default_image_id()),
            'url'          => '',
            'type'         => 'website',
            'published'    => '',
            'modified'     => '',
        ];

        if (is_front_page() || is_home()) {
            $data['title']       = $site_name;
            $data['description'] = self::clean_text(get_bloginfo('description'), self::DESC_MAX);
            if (is_home() && !is_front_page() && get_option('page_for_posts')) {
                $data['url'] = get_permalink((int) get_option('page_for_posts'));
            } elseif (is_front_page() && is_singular()) {
                /* Accueil statique : le permalien porte la langue (Polylang, WPML). */
                $data['url'] = (string) get_permalink((int) get_queried_object_id());
            } else {
                $data['url'] = home_url('/');
            }
        } elseif (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            $data['title']       = single_term_title('', false);
            $data['description'] = self::term_auto_description($term);
            $link = get_term_link($term);
            $data['url'] = is_wp_error($link) ? '' : $link;
        } elseif (is_author()) {
            $author = get_queried_object();
            $data['title']       = $author ? $author->display_name : '';
            $data['description'] = $author ? self::truncate(self::clean_text(get_the_author_meta('description', $author->ID), 1000), self::AUTO_DESC) : '';
            $data['url']         = $author ? get_author_posts_url($author->ID) : '';
        } else {
            return null;
        }

        if ('' === $data['title']) {
            return null;
        }
        return $data;
    }

    /* ═══════════════════════════ Titre ═══════════════════════════ */

    /** Titre SEO saisi pour la page affichée, en texte brut ('' si aucun). */
    private static function current_custom_title(): string
    {
        $id = GSB_Helpers::context_post_id();
        return $id ? (string) get_post_meta($id, self::META_TITLE, true) : '';
    }

    public static function filter_document_title($title)
    {
        $custom = self::current_custom_title();
        if ('' !== $custom) {
            return esc_html($custom);
        }
        /* Mode autonome : « Titre - Nom du site », comme Yoast. */
        if (GSB_Standalone::active() && !is_paged()) {
            $id = GSB_Standalone::singular_id();
            if ($id) {
                return esc_html(GSB_Standalone::auto_title($id));
            }
        }
        return $title;
    }

    public static function filter_enfold_title($title, $wptitle = '')
    {
        return self::filter_document_title($title);
    }

    /* ═══════════════════════════ Rendu front ═══════════════════════════ */

    public static function print_head()
    {
        if (is_feed() || is_robots() || is_trackback() || is_404() || is_search()) {
            return;
        }
        $d = self::resolve_current();
        if (!$d) {
            return;
        }

        $site_name = get_bloginfo('name');
        $og_title  = $d['title'];
        if (GSB_Standalone::active()) {
            /* Mode autonome : mêmes balises que Yoast (titre complet, type article pour les contenus). */
            $site_name = GSB_Standalone::site_name();
            if (is_singular()) {
                $d['type'] = is_front_page() ? 'website' : 'article';
                if ('post' !== get_post_type()) {
                    $d['published'] = '';
                }
            }
        } elseif (!is_front_page() && !$d['title_custom'] && '' !== $site_name && false === mb_stripos($og_title, $site_name)) {
            $og_title .= ' | ' . $site_name;
        }

        $out = [];
        if ('' !== $d['description']) {
            $out[] = self::tag('name', 'description', $d['description']);
        }

        $out[] = self::tag('property', 'og:locale', get_locale());
        $out[] = self::tag('property', 'og:type', $d['type']);
        $out[] = self::tag('property', 'og:title', $og_title);
        if ('' !== $d['description']) {
            $out[] = self::tag('property', 'og:description', $d['description']);
        }
        if ('' !== $d['url']) {
            $out[] = self::tag('property', 'og:url', $d['url']);
        }
        if ('' !== $site_name) {
            $out[] = self::tag('property', 'og:site_name', $site_name);
        }
        /* Mode autonome : date de modification sur tous les contenus, accueil compris (comme Yoast). */
        if ('article' === $d['type'] || (GSB_Standalone::active() && is_singular())) {
            if ('' !== $d['published']) {
                $out[] = self::tag('property', 'article:published_time', $d['published']);
            }
            if ('' !== $d['modified']) {
                $out[] = self::tag('property', 'article:modified_time', $d['modified']);
            }
        }
        if ($d['image']) {
            $img   = $d['image'];
            $out[] = self::tag('property', 'og:image', $img['url']);
            if ($img['width'] && $img['height']) {
                $out[] = self::tag('property', 'og:image:width', (string) $img['width']);
                $out[] = self::tag('property', 'og:image:height', (string) $img['height']);
            }
            if ('' !== $img['mime']) {
                $out[] = self::tag('property', 'og:image:type', $img['mime']);
            }
            if ('' !== $img['alt']) {
                $out[] = self::tag('property', 'og:image:alt', $img['alt']);
            }
        }

        $out[] = self::tag('name', 'twitter:card', $d['image'] ? 'summary_large_image' : 'summary');
        $out[] = self::tag('name', 'twitter:title', $og_title);
        if ('' !== $d['description']) {
            $out[] = self::tag('name', 'twitter:description', $d['description']);
        }
        if ($d['image']) {
            $out[] = self::tag('name', 'twitter:image', $d['image']['url']);
        }

        echo "<!-- Graph'in SEO Bridge -->\n" . implode("\n", $out) . "\n<!-- / Graph'in SEO Bridge -->\n";
    }

    private static function tag(string $attr, string $key, string $value): string
    {
        return sprintf('<meta %s="%s" content="%s">', $attr, esc_attr($key), esc_attr($value));
    }

    /* ═══════════════════ Priorité sur Yoast / Rank Math ═══════════════════ */

    public static function silence_competitors()
    {
        if (is_admin()) {
            return;
        }

        /* Yoast SEO : retrait des présentateurs titre, description, OG, Twitter. */
        if (defined('WPSEO_VERSION')) {
            add_filter('wpseo_frontend_presenter_classes', static function ($classes) {
                return array_values(array_filter((array) $classes, static function ($class) {
                    return !preg_match('/(Title_Presenter|Meta_Description_Presenter|Open_Graph|Twitter)/', (string) $class);
                }));
            }, 99);
            /* print_head() n'imprime pas de <title> : sans ça, plus aucune balise. */
            GSB_Helpers::ensure_core_title_tag();
        }

        /* Rank Math : notre titre et notre description, plus d'Open Graph ni de Twitter. */
        /* Rank Math garde sa propre balise title, filtrée plus bas : pas de
           garde-fou ici, il ferait doublon. */
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) {
            add_filter('rank_math/frontend/title', [__CLASS__, 'rank_math_title'], 99);
            add_filter('rank_math/frontend/description', '__return_false', 99);
            add_action('rank_math/head', static function () {
                remove_all_actions('rank_math/opengraph/facebook');
                remove_all_actions('rank_math/opengraph/twitter');
            }, 0);
        }
    }

    public static function rank_math_title($title)
    {
        $custom = self::current_custom_title();
        return '' !== $custom ? $custom : $title;
    }

    /* ═══════════════════════════ Encadré d'édition ═══════════════════════════ */

    public static function register_meta_box()
    {
        foreach (get_post_types(['public' => true], 'names') as $type) {
            if ('attachment' === $type) {
                continue;
            }
            add_meta_box('gsb-meta', "SEO Graph'in", [__CLASS__, 'render_meta_box'], $type, 'normal', 'high');
        }
    }

    public static function enqueue_admin($hook)
    {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_script('gsb-meta-box', GSB_URL . 'assets/js/meta-box.js', ['jquery'], GSB_VERSION, true);
    }

    public static function render_meta_box($post)
    {
        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
        $m        = self::get($post->ID);
        $auto     = self::resolve_for_post($post->ID);
        $img      = $m['image_id'] ? wp_get_attachment_image_src($m['image_id'], 'medium') : false;
        $auto_img = $auto['image'] && !$m['image_id'] ? $auto['image']['url'] : '';
        ?>
        <style>
            #gsb-meta .gsb-row{margin:0 0 14px}
            #gsb-meta label{display:block;font-weight:600;margin:0 0 4px}
            #gsb-meta input[type=text],#gsb-meta textarea{width:100%}
            #gsb-meta .gsb-count{float:right;font-weight:normal;color:#646970}
            #gsb-meta .gsb-count.is-over{color:#d63638;font-weight:600}
            #gsb-meta .gsb-help{color:#646970;margin:4px 0 0}
            #gsb-meta .gsb-img-preview img{max-width:300px;height:auto;display:block;margin:6px 0}
            #gsb-meta .gsb-serp{border:1px solid #dcdcde;border-radius:6px;padding:10px 12px;max-width:640px;background:#fff}
            #gsb-meta .gsb-serp-title{color:#1a0dab;font-size:18px;line-height:1.3}
            #gsb-meta .gsb-serp-url{color:#006621;font-size:13px}
            #gsb-meta .gsb-serp-desc{color:#4d5156;font-size:13px}
        </style>

        <div class="gsb-row">
            <label for="gsb_meta_title">Titre SEO <span class="gsb-count" data-for="gsb_meta_title" data-max="60"></span></label>
            <input type="text" id="gsb_meta_title" name="gsb_meta_title" maxlength="<?php echo (int) self::TITLE_MAX; ?>"
                   value="<?php echo esc_attr($m['title']); ?>"
                   placeholder="<?php echo esc_attr(self::clean_text(get_the_title($post), 200)); ?>">
            <p class="gsb-help">Vide : le titre du contenu est utilisé. Visez 50 à 60 caractères.</p>
        </div>

        <div class="gsb-row">
            <label for="gsb_meta_desc">Meta description <span class="gsb-count" data-for="gsb_meta_desc" data-max="155"></span></label>
            <textarea id="gsb_meta_desc" name="gsb_meta_desc" rows="3" maxlength="<?php echo (int) self::DESC_MAX; ?>"
                      placeholder="<?php echo esc_attr($auto['desc_custom'] ? '' : $auto['description']); ?>"><?php echo esc_textarea($m['description']); ?></textarea>
            <p class="gsb-help">Vide : l'extrait, sinon le début du texte, est utilisé (texte grisé ci-dessus). Visez 140 à 155 caractères.</p>
        </div>

        <div class="gsb-row">
            <label>Image de partage (réseaux sociaux)</label>
            <input type="hidden" id="gsb_og_image" name="gsb_og_image" value="<?php echo (int) $m['image_id']; ?>">
            <div class="gsb-img-preview" id="gsb_og_image_preview">
                <?php if ($img) : ?>
                    <img src="<?php echo esc_url($img[0]); ?>" alt="">
                <?php endif; ?>
            </div>
            <button type="button" class="button" id="gsb_og_image_pick">Choisir une image</button>
            <button type="button" class="button-link-delete" id="gsb_og_image_clear" style="margin-left:8px;<?php echo $img ? '' : 'display:none;'; ?>">Retirer</button>
            <p class="gsb-help">
                <?php if ($auto_img) : ?>
                    Vide : l'image à la une (ou l'image par défaut du site) est utilisée.
                <?php else : ?>
                    Vide : aucune image de partage (ni image à la une, ni image par défaut).
                <?php endif; ?>
                Format conseillé : 1200 × 630 px.
            </p>
        </div>

        <div class="gsb-row">
            <label>Aperçu dans Google</label>
            <div class="gsb-serp">
                <div class="gsb-serp-url"><?php echo esc_html(get_permalink($post)); ?></div>
                <div class="gsb-serp-title" id="gsb_serp_title"><?php echo esc_html($auto['title']); ?></div>
                <div class="gsb-serp-desc" id="gsb_serp_desc"><?php echo esc_html($auto['description']); ?></div>
            </div>
        </div>
        <?php
    }

    public static function save_meta_box($post_id, $post)
    {
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
            return;
        }
        if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id)) {
            return;
        }
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }
        self::set($post_id, [
            'title'       => isset($_POST['gsb_meta_title']) ? wp_unslash($_POST['gsb_meta_title']) : '',
            'description' => isset($_POST['gsb_meta_desc']) ? wp_unslash($_POST['gsb_meta_desc']) : '',
            'image_id'    => isset($_POST['gsb_og_image']) ? (int) $_POST['gsb_og_image'] : 0,
        ]);
    }
}
