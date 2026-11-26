<?php
/**
 * Graph'in SEO Bridge — Helpers partagés.
 * Auth, stockage chiffré de la clé d'API, résolution id/url,
 * validation des blocs JSON-LD, formatage des réponses.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Helpers
{
    const JSONLD_MAX = 10;
    const OPT_KEY    = 'graphin_seo_bridge_key';

    /* ═══════════════════ Contenu affiché ═══════════════════ */

    /**
     * Identifiant de la page Boutique WooCommerce quand l'archive des produits
     * est affichée, sinon 0. WooCommerce sert cette page comme une archive
     * (is_singular() est faux, l'objet interrogé est le type de contenu) : sans
     * ce relais, ses réglages SEO saisis dans l'éditeur seraient ignorés.
     */
    public static function shop_page_id(): int
    {
        if (!function_exists('is_shop') || !function_exists('wc_get_page_id') || !is_shop()) {
            return 0;
        }
        $id = (int) wc_get_page_id('shop');
        return $id > 0 ? $id : 0;
    }

    /** Contenu dont les réglages SEO s'appliquent à la page affichée : le contenu lui-même, ou la page Boutique. 0 sinon. */
    public static function context_post_id(): int
    {
        if (is_singular()) {
            return (int) get_queried_object_id();
        }
        return self::shop_page_id();
    }

    /* ═══════════════════ Balise title ═══════════════════ */

    /**
     * Garantit qu'une balise <title> sera bien imprimée.
     *
     * Yoast et Rank Math retirent la balise du cœur de WordPress pour
     * imprimer la leur, et des thèmes comme Enfold cessent d'imprimer la leur
     * dès qu'ils détectent une extension SEO active. Quand SEO Bridge met ces
     * extensions en retrait, plus personne n'imprime le titre et les pages
     * partent sans <title>.
     *
     * On remet donc la balise du cœur, en déclarant au besoin le support
     * title-tag qu'Enfold n'annonce pas. À n'appeler qu'après avoir
     * effectivement mis une extension concurrente en retrait, sinon on crée un
     * doublon sur un thème qui imprime encore la sienne.
     *
     * Le titre affiché reste celui de GSB_Meta::filter_document_title(),
     * accroché à pre_get_document_title.
     */
    public static function ensure_core_title_tag()
    {
        if (!current_theme_supports('title-tag')) {
            add_theme_support('title-tag');
        }
        if (!has_action('wp_head', '_wp_render_title_tag')) {
            add_action('wp_head', '_wp_render_title_tag', 1);
        }
    }

    /* ═══════════════════ Comptage par méta ═══════════════════ */

    /**
     * Identifiants des contenus portant une méta donnée.
     *
     * Requête directe sur wp_postmeta : l'index meta_key suffit, là où un
     * WP_Query en post_type/post_status 'any' avec posts_per_page -1 oblige
     * MySQL à parcourir wp_posts en entier. Les révisions et les brouillons
     * automatiques sont écartés côté SQL.
     *
     * @param string      $key   Clé de méta.
     * @param string|null $value Valeur attendue, ou null pour « la clé existe ».
     * @return int[]
     */
    public static function post_ids_with_meta(string $key, ?string $value = null): array
    {
        global $wpdb;

        $sql    = "SELECT DISTINCT pm.post_id
                   FROM {$wpdb->postmeta} pm
                   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                   WHERE pm.meta_key = %s
                     AND p.post_type <> 'revision'
                     AND p.post_status <> 'auto-draft'";
        $params = [$key];

        if (null !== $value) {
            $sql     .= ' AND pm.meta_value = %s';
            $params[] = $value;
        }

        return array_map('intval', $wpdb->get_col($wpdb->prepare($sql, $params)));
    }

    /**
     * Nombre de contenus portant au moins une des métas listées.
     *
     * Un seul parcours d'index via IN (...), au lieu d'une jointure par clé.
     *
     * @param string[] $keys
     */
    public static function count_posts_with_any_meta(array $keys): int
    {
        global $wpdb;

        $keys = array_values(array_filter(array_map('strval', $keys), 'strlen'));
        if (empty($keys)) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));
        $sql          = "SELECT COUNT(DISTINCT pm.post_id)
                         FROM {$wpdb->postmeta} pm
                         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                         WHERE pm.meta_key IN ($placeholders)
                           AND p.post_type <> 'revision'
                           AND p.post_status <> 'auto-draft'";

        return (int) $wpdb->get_var($wpdb->prepare($sql, $keys));
    }

    /* ═══════════════════════════ Auth ═══════════════════════════ */

    /**
     * Auth REST : clé partagée en header X-Graphin-Key (comparaison à temps
     * constant), sinon repli sur un utilisateur WP capable (Application Passwords).
     *
     * Ordre de priorité de la clé attendue :
     *   1. Constante GRAPHIN_SEO_BRIDGE_KEY dans wp-config.php (facultative)
     *   2. Clé enregistrée via Réglages → SEO Bridge (chiffrée AES-256-GCM en base)
     */
    public static function check_auth(WP_REST_Request $request): bool
    {
        return self::key_auth($request) || current_user_can('edit_others_posts');
    }

    /** La requête porte-t-elle la bonne clé X-Graphin-Key ? */
    public static function key_auth(WP_REST_Request $request): bool
    {
        $expected = self::get_active_key();
        if ($expected !== '') {
            $provided = (string) $request->get_header('x-graphin-key');
            if ($provided !== '' && hash_equals($expected, $provided)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Actions de niveau administrateur (auteur unique, réattribution des
     * contenus, retour arrière) : la clé, ou un compte qui gère le site.
     */
    public static function check_admin_auth(WP_REST_Request $request): bool
    {
        return self::key_auth($request) || current_user_can('manage_options');
    }

    /**
     * Clé effectivement utilisée pour l'auth (constante prioritaire).
     */
    public static function get_active_key(): string
    {
        if (self::has_constant_key()) {
            return (string) GRAPHIN_SEO_BRIDGE_KEY;
        }
        return self::get_stored_key();
    }

    public static function has_constant_key(): bool
    {
        return defined('GRAPHIN_SEO_BRIDGE_KEY')
            && is_string(GRAPHIN_SEO_BRIDGE_KEY)
            && GRAPHIN_SEO_BRIDGE_KEY !== '';
    }

    /* ═══════════════ Stockage chiffré de la clé (admin) ═══════════════ */

    public static function generate_key(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function store_key(string $key)
    {
        update_option(self::OPT_KEY, self::encrypt($key), false);
    }

    public static function get_stored_key(): string
    {
        $enc = get_option(self::OPT_KEY, '');
        return (is_string($enc) && $enc !== '') ? self::decrypt($enc) : '';
    }

    public static function delete_key()
    {
        delete_option(self::OPT_KEY);
    }

    /**
     * Clé de chiffrement dérivée des salts WordPress — pattern Agent-Ready :
     * rien à configurer, unique par site, jamais stockée elle-même en base.
     */
    private static function crypto_key(): string
    {
        return hash('sha256', wp_salt('auth') . '|graphin-seo-bridge', true);
    }

    private static function encrypt(string $plain): string
    {
        if (!function_exists('openssl_encrypt')) {
            /* Repli très improbable sur un hébergement WP moderne. */
            return 'plain:' . base64_encode($plain);
        }
        $iv     = random_bytes(12);
        $tag    = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::crypto_key(), OPENSSL_RAW_DATA, $iv, $tag);
        if (false === $cipher) {
            return 'plain:' . base64_encode($plain);
        }
        return 'gcm:' . base64_encode($iv . $tag . $cipher);
    }

    private static function decrypt(string $stored): string
    {
        if (0 === strpos($stored, 'plain:')) {
            $plain = base64_decode(substr($stored, 6), true);
            return is_string($plain) ? $plain : '';
        }
        if (0 !== strpos($stored, 'gcm:')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 4), true);
        if (!is_string($raw) || strlen($raw) < 29) {
            return '';
        }
        $iv     = substr($raw, 0, 12);
        $tag    = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain  = openssl_decrypt($cipher, 'aes-256-gcm', self::crypto_key(), OPENSSL_RAW_DATA, $iv, $tag);
        return (false === $plain) ? '' : $plain;
    }

    /* ═══════════════════════════ REST utils ═══════════════════════════ */

    /**
     * Résout un contenu depuis "id" (entier) ou "url" (fallback anti-cms_id
     * incohérent, cf. le cas /naming/ de Doowy).
     */
    public static function resolve_post(WP_REST_Request $request)
    {
        $id = (int) $request->get_param('id');

        if (!$id) {
            $url = (string) $request->get_param('url');
            if ($url !== '') {
                $id = url_to_postid($url);
            }
        }
        if (!$id) {
            return new WP_Error('graphin_bad_request', 'Fournir "id" (entier) ou "url" (résolvable).', ['status' => 400]);
        }

        $post = get_post($id);
        if (!$post) {
            return new WP_Error('graphin_not_found', 'Contenu introuvable.', ['status' => 404]);
        }
        return $post;
    }

    /**
     * Valide un tableau de blocs JSON-LD : chaque bloc doit être un objet
     * avec @context et @type. Retourne le tableau normalisé ou WP_Error.
     */
    public static function validate_blocks($blocks)
    {
        if (null === $blocks || [] === $blocks) {
            return [];
        }
        if (!is_array($blocks)) {
            return new WP_Error('graphin_bad_request', 'Paramètre "blocks" attendu (tableau d\'objets JSON-LD).', ['status' => 400]);
        }
        if (count($blocks) > self::JSONLD_MAX) {
            return new WP_Error('graphin_too_many', sprintf('Maximum %d blocs JSON-LD.', self::JSONLD_MAX), ['status' => 400]);
        }
        $clean = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || empty($block['@context']) || empty($block['@type'])) {
                return new WP_Error('graphin_bad_request', 'Chaque bloc doit être un objet JSON-LD avec "@context" et "@type".', ['status' => 400]);
            }
            $clean[] = $block;
        }
        return $clean;
    }

    /**
     * Représentation standard d'un contenu dans les réponses REST.
     */
    public static function format($post)
    {
        if (!$post instanceof WP_Post) {
            return null;
        }
        return [
            'id'         => $post->ID,
            'type'       => $post->post_type,
            'status'     => $post->post_status,
            'url'        => get_permalink($post),
            'title'      => get_the_title($post),
            'noindex'    => GSB_Noindex::is_noindexed($post->ID),
            'has_jsonld' => (bool) get_post_meta($post->ID, GSB_Jsonld::META, true),
            'has_faq'    => (bool) GSB_Faq::get_items($post->ID),
            'has_meta'   => GSB_Meta::has_custom($post->ID),
        ];
    }
}
