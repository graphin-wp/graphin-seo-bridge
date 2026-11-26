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

        /* Meta (titre, description, image de partage) */
        register_rest_route(GSB_REST_NS, '/meta/(?P<id>\d+)', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'meta_get'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/meta', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'meta_set'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/meta/bulk', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'meta_bulk'], 'permission_callback' => $auth,
        ]);
        register_rest_route(GSB_REST_NS, '/meta/default-image', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'meta_default_image_get'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'meta_default_image_set'], 'permission_callback' => $auth],
        ]);

        /* Mode autonome (remplace Yoast / Rank Math) */
        register_rest_route(GSB_REST_NS, '/meta/settings', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'standalone_settings_get'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'standalone_settings_set'], 'permission_callback' => $auth],
        ]);
        register_rest_route(GSB_REST_NS, '/meta/import-yoast', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'standalone_import_yoast'], 'permission_callback' => $auth,
        ]);

        /* Contrôle des blocs JSON-LD tiers (lecture seule sur le site) */
        register_rest_route(GSB_REST_NS, '/meta/jsonld-check', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'jsonld_check_get'], 'permission_callback' => $auth],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'jsonld_check_run'], 'permission_callback' => $auth],
        ]);

        /* Auteur unique : réattribution, journal, retour arrière, profil Person */
        $admin = ['GSB_Helpers', 'check_admin_auth'];
        register_rest_route(GSB_REST_NS, '/author/reassign', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'author_reassign'], 'permission_callback' => $admin,
        ]);
        register_rest_route(GSB_REST_NS, '/author/undo', [
            'methods' => 'POST', 'callback' => [__CLASS__, 'author_undo'], 'permission_callback' => $admin,
        ]);
        register_rest_route(GSB_REST_NS, '/author/journal', [
            'methods' => 'GET', 'callback' => [__CLASS__, 'author_journal'], 'permission_callback' => $admin,
        ]);
        register_rest_route(GSB_REST_NS, '/author/profile/(?P<id>\d+)', [
            ['methods' => 'GET',  'callback' => [__CLASS__, 'author_profile_get'], 'permission_callback' => [__CLASS__, 'can_edit_profile']],
            ['methods' => 'POST', 'callback' => [__CLASS__, 'author_profile_set'], 'permission_callback' => [__CLASS__, 'can_edit_profile']],
        ]);
    }

    /* ── Auteur unique ── */

    /** Profil d'un compte : la clé, ou le droit de modifier ce compte. */
    public static function can_edit_profile(WP_REST_Request $request): bool
    {
        return GSB_Helpers::key_auth($request) || current_user_can('edit_user', (int) $request['id']);
    }

    public static function author_reassign(WP_REST_Request $request)
    {
        $confirm = filter_var($request->get_param('confirm'), FILTER_VALIDATE_BOOLEAN);
        $report  = GSB_Author::reassign($confirm);
        return is_wp_error($report) ? $report : rest_ensure_response($report);
    }

    public static function author_undo(WP_REST_Request $request)
    {
        $run = sanitize_text_field((string) $request->get_param('run'));
        if ('' === $run) {
            return new WP_Error('graphin_bad_request', 'Paramètre "run" attendu (identifiant donné par /author/reassign ou /author/journal).', ['status' => 400]);
        }
        $report = GSB_Author::undo($run);
        return is_wp_error($report) ? $report : rest_ensure_response($report);
    }

    public static function author_journal(WP_REST_Request $request)
    {
        return rest_ensure_response(['runs' => GSB_Author::journal_summary()]);
    }

    public static function author_profile_get(WP_REST_Request $request)
    {
        $uid  = (int) $request['id'];
        $user = get_userdata($uid);
        if (!$user) {
            return new WP_Error('graphin_not_found', 'Compte introuvable.', ['status' => 404]);
        }
        return rest_ensure_response(self::profile_response($uid));
    }

    /** POST /author/profile/<id> : job_title, knows_about, image, same_as, about_page, description (bio). Clé absente : inchangée. */
    public static function author_profile_set(WP_REST_Request $request)
    {
        $uid  = (int) $request['id'];
        $user = get_userdata($uid);
        if (!$user) {
            return new WP_Error('graphin_not_found', 'Compte introuvable.', ['status' => 404]);
        }
        $values = [];
        foreach (['job_title', 'knows_about', 'image', 'same_as', 'about_page'] as $key) {
            if (null !== $request->get_param($key)) {
                $values[$key] = $request->get_param($key);
            }
        }
        GSB_Author::save_profile($uid, $values);
        $user_data = ['ID' => $uid];
        foreach (['description' => 'description', 'display_name' => 'display_name', 'first_name' => 'first_name', 'last_name' => 'last_name'] as $param => $field) {
            if (null !== $request->get_param($param) && is_scalar($request->get_param($param))) {
                $user_data[$field] = 'description' === $field
                    ? sanitize_textarea_field((string) $request->get_param($param))
                    : sanitize_text_field((string) $request->get_param($param));
            }
        }
        if (count($user_data) > 1) {
            $res = wp_update_user($user_data);
            if (is_wp_error($res)) {
                return $res;
            }
        }
        return rest_ensure_response(self::profile_response($uid));
    }

    private static function profile_response(int $uid): array
    {
        $user = get_userdata($uid);
        return [
            'id'      => $uid,
            'name'    => GSB_Author::person_name($user),
            'profile' => GSB_Author::profile_values($uid) + ['description' => (string) $user->description],
            'person'  => GSB_Author::person_node($uid, home_url('/') . '#organization', $uid === GSB_Author::active_id(), (bool) GSB_Standalone::settings()['author_noindex']),
        ];
    }

    /* ── Contrôle JSON-LD ── */

    public static function jsonld_check_get(WP_REST_Request $request)
    {
        return rest_ensure_response(GSB_Check::last());
    }

    public static function jsonld_check_run(WP_REST_Request $request)
    {
        return rest_ensure_response(GSB_Check::run((string) $request->get_param('url')));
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
            'check'     => GSB_Faq::consistency($post->ID),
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
            'check'     => GSB_Faq::consistency($post->ID),
        ]);
    }

    /* ── Meta ── */

    private static function meta_response(WP_Post $post): array
    {
        return [
            'id'       => $post->ID,
            'url'      => get_permalink($post),
            'saved'    => GSB_Meta::get($post->ID),
            'rendered' => GSB_Meta::resolve_for_post($post->ID),
        ];
    }

    /**
     * Extrait les champs meta présents dans la requête (title, description,
     * image_id ou image_url). Un champ absent n'est pas modifié ; une valeur
     * vide l'efface. Retourne le tableau ou WP_Error.
     */
    private static function meta_fields(array $params)
    {
        $data = [];
        foreach (['title', 'description'] as $key) {
            if (array_key_exists($key, $params)) {
                if (!is_scalar($params[$key]) && null !== $params[$key]) {
                    return new WP_Error('graphin_bad_request', sprintf('"%s" doit être une chaîne.', $key), ['status' => 400]);
                }
                $data[$key] = (string) $params[$key];
            }
        }
        if (array_key_exists('image_id', $params)) {
            $data['image_id'] = (int) $params['image_id'];
        } elseif (array_key_exists('image_url', $params)) {
            $url = (string) $params['image_url'];
            if ('' === $url) {
                $data['image_id'] = 0;
            } else {
                $id = attachment_url_to_postid($url);
                if (!$id) {
                    return new WP_Error('graphin_bad_request', '"image_url" ne correspond à aucune image de la médiathèque.', ['status' => 400]);
                }
                $data['image_id'] = $id;
            }
        }
        if (isset($data['image_id']) && $data['image_id'] && !wp_attachment_is_image($data['image_id'])) {
            return new WP_Error('graphin_bad_request', '"image_id" ne correspond à aucune image de la médiathèque.', ['status' => 400]);
        }
        if (empty($data)) {
            return new WP_Error('graphin_bad_request', 'Fournir au moins "title", "description", "image_id" ou "image_url".', ['status' => 400]);
        }
        return $data;
    }

    public static function meta_get(WP_REST_Request $request)
    {
        $post = get_post((int) $request['id']);
        if (!$post) {
            return new WP_Error('graphin_not_found', 'Contenu introuvable.', ['status' => 404]);
        }
        return rest_ensure_response(self::meta_response($post));
    }

    public static function meta_set(WP_REST_Request $request)
    {
        $post = GSB_Helpers::resolve_post($request);
        if (is_wp_error($post)) {
            return $post;
        }
        $data = self::meta_fields($request->get_params());
        if (is_wp_error($data)) {
            return $data;
        }
        GSB_Meta::set($post->ID, $data);
        return rest_ensure_response(self::meta_response(get_post($post->ID)));
    }

    public static function meta_bulk(WP_REST_Request $request)
    {
        $items = $request->get_param('items');
        if (!is_array($items) || empty($items)) {
            return new WP_Error('graphin_bad_request', 'Paramètre "items" attendu (tableau de { id | url, title, description, image_id | image_url }).', ['status' => 400]);
        }
        if (count($items) > self::BULK_MAX) {
            return new WP_Error('graphin_too_many', sprintf('Maximum %d contenus par appel.', self::BULK_MAX), ['status' => 400]);
        }

        $updated = [];
        $errors  = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                $errors[] = ['index' => $index, 'error' => 'Objet attendu.'];
                continue;
            }
            $sub = new WP_REST_Request('POST');
            $sub->set_param('id', $item['id'] ?? 0);
            $sub->set_param('url', $item['url'] ?? '');
            $post = GSB_Helpers::resolve_post($sub);
            if (is_wp_error($post)) {
                $errors[] = ['index' => $index, 'error' => $post->get_error_message()];
                continue;
            }
            $data = self::meta_fields($item);
            if (is_wp_error($data)) {
                $errors[] = ['index' => $index, 'id' => $post->ID, 'error' => $data->get_error_message()];
                continue;
            }
            GSB_Meta::set($post->ID, $data);
            $updated[] = ['id' => $post->ID, 'url' => get_permalink($post), 'saved' => GSB_Meta::get($post->ID)];
        }

        return rest_ensure_response([
            'updated_count' => count($updated),
            'errors'        => $errors,
            'items'         => $updated,
        ]);
    }

    public static function meta_default_image_get(WP_REST_Request $request)
    {
        $id = GSB_Meta::get_default_image_id();
        return rest_ensure_response(['image_id' => $id, 'url' => $id ? wp_get_attachment_url($id) : null]);
    }

    /* ── Mode autonome ── */

    public static function standalone_settings_get(WP_REST_Request $request)
    {
        return rest_ensure_response(self::settings_response());
    }

    private static function settings_response(): array
    {
        return GSB_Standalone::public_settings()
            + ['other_seo_plugin' => GSB_Standalone::other_seo_plugin()]
            + GSB_Author::public_settings()
            + ['jsonld_check' => GSB_Check::summary()];
    }

    /** POST /meta/settings : champs du mode autonome (enabled, separator, org_name, same_as…). */
    public static function standalone_settings_set(WP_REST_Request $request)
    {
        /* Auteur unique : réglage de niveau administrateur (clé ou manage_options). */
        $author = [];
        foreach (array_keys(GSB_Author::defaults()) as $key) {
            if (null !== $request->get_param($key)) {
                $author[$key] = $request->get_param($key);
            }
        }
        if ($author) {
            if (!GSB_Helpers::check_admin_auth($request)) {
                return new WP_Error('graphin_forbidden', 'Le réglage de l\'auteur unique demande la clé ou un compte administrateur.', ['status' => 403]);
            }
            $saved = GSB_Author::save_settings($author);
            if (is_wp_error($saved)) {
                return $saved;
            }
        }

        $values = [];
        foreach (array_merge(array_keys(GSB_Standalone::defaults()), array_keys(GSB_Standalone::IDENTITY_KEYS)) as $key) {
            if (null !== $request->get_param($key)) {
                $values[$key] = $request->get_param($key);
            }
        }
        if ($values) {
            GSB_Standalone::save_settings($values);
        }
        return rest_ensure_response(self::settings_response());
    }

    public static function standalone_import_yoast(WP_REST_Request $request)
    {
        $report = GSB_Standalone::import_yoast();
        if (empty($report['ok'])) {
            return new WP_Error('graphin_import_failed', implode(' ', (array) ($report['errors'] ?? [$report['error'] ?? 'Import impossible.'])), ['status' => 409]);
        }
        return rest_ensure_response($report);
    }

    public static function meta_default_image_set(WP_REST_Request $request)
    {
        $params = $request->get_params();
        if (array_key_exists('image_url', $params) && !array_key_exists('image_id', $params)) {
            $params['image_id'] = '' === (string) $params['image_url'] ? 0 : attachment_url_to_postid((string) $params['image_url']);
        }
        $id = (int) ($params['image_id'] ?? 0);
        if ($id && !wp_attachment_is_image($id)) {
            return new WP_Error('graphin_bad_request', 'Image introuvable dans la médiathèque.', ['status' => 400]);
        }
        GSB_Meta::set_default_image_id($id);
        return self::meta_default_image_get($request);
    }
}
