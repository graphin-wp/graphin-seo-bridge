<?php
/**
 * Graph'in SEO Bridge — Contrôleur REST.
 * Namespace graphin-seo/v1. Auth via GSB_Helpers::check_auth
 * (header X-Graphin-Key ou utilisateur WP capable).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Rest
{
    const BULK_MAX = 200;

    public static function init()
    {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function register_routes()
    {
        $auth = ['GSB_Helpers', 'check_auth'];

        /* Noindex */
        register_rest_route(GSB_REST_NS, '/robots/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'robots_get'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/robots', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'robots_list'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'robots_set'],  'permission_callback' => $auth],
        ]);
        register_rest_route(GSB_REST_NS, '/robots/bulk', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'robots_bulk'], 'permission_callback' => $auth,
        ]);

        /* JSON-LD */
        register_rest_route(GSB_REST_NS, '/jsonld/global', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'jsonld_global_get'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'jsonld_global_set'], 'permission_callback' => $auth],
        ]);
        register_rest_route(GSB_REST_NS, '/jsonld/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'jsonld_get'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/jsonld', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'jsonld_set'], 'permission_callback' => $auth,
        ]);

        /* FAQ */
        register_rest_route(GSB_REST_NS, '/faq/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'faq_get'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/faq', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'faq_set'], 'permission_callback' => $auth,
        ]);
    }

    /* ── Noindex ── */

    public static function robots_get(WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        if (!$post) {
            return new WP_Error('graphin_not_found', 'Contenu introuvable.', ['status' => 404]);
        }
        return rest_ensure_response(GSB_Helpers::format($post));
    }

    public static function robots_list(WP_REST_Request $request)
    {
        $items = array_values(array_filter(array_map(
            static function ($id) {
                return GSB_Helpers::format(get_post($id));
            },
            GSB_Noindex::noindexed_ids()
        )));
        return rest_ensure_response(['count' => count($items), 'items' => $items]);
    }

    public static function robots_set(WP_REST_Request $request)
    {
        $post = GSB_Helpers::resolve_post($request);
        if (is_wp_error($post)) {
            return $post;
        }
        GSB_Noindex::apply($post->ID, filter_var($request->get_param('noindex'), FILTER_VALIDATE_BOOLEAN));
        return rest_ensure_response(GSB_Helpers::format(get_post($post->ID)));
    }

    public static function robots_bulk(WP_REST_Request $request)
    {
        $ids = $request->get_param('ids');
        if (!is_array($ids) || empty($ids)) {
            return new WP_Error('graphin_bad_request', 'Paramètre "ids" attendu (tableau d\'entiers).', ['status' => 400]);
        }
        if (count($ids) > self::BULK_MAX) {
            return new WP_Error('graphin_too_many', sprintf('Maximum %d identifiants par appel.', self::BULK_MAX), ['status' => 400]);
        }

        $noindex   = filter_var($request->get_param('noindex'), FILTER_VALIDATE_BOOLEAN);
        $updated   = [];
        $not_found = [];

        foreach ($ids as $raw_id) {
            $post = get_post((int) $raw_id);
            if (!$post) {
                $not_found[] = (int) $raw_id;
                continue;
            }
            GSB_Noindex::apply($post->ID, $noindex);
            $updated[] = GSB_Helpers::format(get_post($post->ID));
        }

        return rest_ensure_response([
            'updated_count' => count($updated),
            'not_found'     => $not_found,
            'items'         => $updated,
        ]);
    }

    /* ── JSON-LD ── */

    public static function jsonld_global_get(WP_REST_Request $request)
    {
        return rest_ensure_response(['blocks' => GSB_Jsonld::get_global()]);
    }

    public static function jsonld_global_set(WP_REST_Request $request)
    {
        $blocks = GSB_Helpers::validate_blocks($request->get_param('blocks'));
        if (is_wp_error($blocks)) {
            return $blocks;
        }
        GSB_Jsonld::set_global($blocks);
        return rest_ensure_response(['scope' => 'global', 'count' => count($blocks), 'blocks' => $blocks]);
    }

    public static function jsonld_get(WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        if (!$post) {
            return new WP_Error('graphin_not_found', 'Contenu introuvable.', ['status' => 404]);
        }
        return rest_ensure_response([
            'id'     => $post->ID,
            'url'    => get_permalink($post),
            'blocks' => GSB_Jsonld::get_for_post($post->ID),
        ]);
    }

    public static function jsonld_set(WP_REST_Request $request)
    {
        $post = GSB_Helpers::resolve_post($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $blocks = GSB_Helpers::validate_blocks($request->get_param('blocks'));
        if (is_wp_error($blocks)) {
            return $blocks;
        }
        GSB_Jsonld::set_for_post($post->ID, $blocks);
        return rest_ensure_response([
            'id'     => $post->ID,
            'url'    => get_permalink($post),
            'count'  => count($blocks),
            'blocks' => $blocks,
        ]);
    }

    /* ── FAQ ── */

    public static function faq_get(WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        if (!$post) {
            return new WP_Error('graphin_not_found', 'Contenu introuvable.', ['status' => 404]);
        }
        return rest_ensure_response([
            'id'        => $post->ID,
            'url'       => get_permalink($post),
            'items'     => GSB_Faq::get_items($post->ID),
            'placement' => GSB_Faq::get_placement($post->ID),
            'jsonld'    => GSB_Faq::build_jsonld($post->ID),
        ]);
    }

    public static function faq_set(WP_REST_Request $request)
    {
        $post = GSB_Helpers::resolve_post($request);
        if (is_wp_error($post)) {
            return $post;
        }

        $raw = $request->get_param('items');
        if (!is_array($raw)) {
            return new WP_Error('graphin_bad_request', 'Paramètre "items" attendu (tableau de {q, a}).', ['status' => 400]);
        }
        if (count($raw) > GSB_Faq::MAX_ITEMS) {
            return new WP_Error('graphin_too_many', sprintf('Maximum %d questions par page.', GSB_Faq::MAX_ITEMS), ['status' => 400]);
        }

        $items = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || empty($entry['q']) || empty($entry['a'])) {
                return new WP_Error('graphin_bad_request', 'Chaque item doit contenir "q" et "a" non vides.', ['status' => 400]);
            }
            $items[] = [
                'q' => sanitize_text_field($entry['q']),
                'a' => wp_kses_post($entry['a']),
            ];
        }

        /* placement : "manual" (défaut, l'humain ou un builder place le
           bloc/widget/shortcode) ou "append" (insertion auto en fin de
           contenu via the_content, aucune intervention requise). */
        $placement = (string) $request->get_param('placement');
        if ('' === $placement) {
            $placement = GSB_Faq::PLACEMENT_MANUAL;
        }
        if (!in_array($placement, GSB_Faq::PLACEMENTS, true)) {
            return new WP_Error(
                'graphin_bad_request',
                sprintf('Paramètre "placement" attendu : %s.', implode(' ou ', GSB_Faq::PLACEMENTS)),
                ['status' => 400]
            );
        }

        GSB_Faq::set_items($post->ID, $items, $placement);

        return rest_ensure_response([
            'id'        => $post->ID,
            'url'       => get_permalink($post),
            'count'     => count($items),
            'items'     => $items,
            'placement' => $placement,
            'jsonld'    => GSB_Faq::build_jsonld($post->ID),
        ]);
    }
}
