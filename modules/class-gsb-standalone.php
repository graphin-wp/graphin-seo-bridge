<?php
/**
 * Graph'in SEO Bridge — Mode autonome.
 *
 * Complète le module Meta pour remplacer entièrement Yoast SEO ou Rank Math :
 * canonical, balises robots, graphe Schema (WebSite, Organization, WebPage,
 * ImageObject, BreadcrumbList, Article et Person sur les articles,
 * CollectionPage sur les archives, FAQPage), sitemaps du core (anciennes adresses
 * redirigées, sitemap des auteurs retiré), pages de fichiers joints redirigées
 * vers le fichier, pages auteurs en noindex, import des valeurs de Yoast.
 *
 * Désactivé par défaut : tant qu'il est éteint, SEO Bridge se comporte comme
 * en 0.5.0 (titre, description, Open Graph, Twitter), Yoast ou Rank Math
 * gardant le reste. Il s'allume dans Réglages → SEO Bridge, après l'import.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Standalone
{
    const OPT          = 'graphin_seo_meta';
    const OPT_MIGRATED = 'graphin_seo_meta_keys_migrated';

    /**
     * Réglages tenus par la fiche d'identité commune aux extensions Graph'in
     * (Réglages > Identité du site) : clé SEO Bridge => champ de la fiche.
     */
    const IDENTITY_KEYS = [
        'site_name'        => 'name',
        'site_description' => 'description',
        'org_name'         => 'org_name',
        'org_logo'         => 'logo',
        'same_as'          => 'same_as',
        'facebook'         => 'facebook',
    ];

    /** @var array|null */
    private static $settings = null;

    /** @var array */
    private static $cache = [];

    /** @var bool */
    private static $printed = false;

    /** Remise à zéro entre deux rendus (tests). */
    public static function reset_request_state()
    {
        self::$printed = false;
    }

    /* ═══════════════════════════ Démarrage ═══════════════════════════ */

    public static function init()
    {
        add_action('init', [__CLASS__, 'migrate_legacy_keys'], 20);
        /* Enfold imprime sa propre balise robots en plus de celle de WordPress : coupée dans tous les modes. */
        add_filter('avf_set_follow', '__return_empty_string', 999);

        if (!self::active()) {
            return;
        }

        add_filter('document_title_separator', [__CLASS__, 'separator'], 99);
        add_filter('wp_robots', [__CLASS__, 'filter_robots'], 15);
        remove_action('wp_head', 'rel_canonical');
        add_action('wp_head', [__CLASS__, 'print_head'], 2);

        add_action('wp', [__CLASS__, 'silence_others'], 99);
        add_filter('wpseo_frontend_presenters', '__return_empty_array', 999);
        add_filter('wpseo_json_ld_output', '__return_false', 999);

        add_filter('wp_sitemaps_add_provider', [__CLASS__, 'sitemap_providers'], 10, 2);
        add_action('template_redirect', [__CLASS__, 'redirects'], 0);
    }

    /* ═══════════════════════════ Réglages ═══════════════════════════ */

    public static function defaults(): array
    {
        return [
            'enabled'             => false,
            'separator'           => '-',
            'author_noindex'      => true,
            'attachment_redirect' => true,
            'imported_from'       => '',
        ];
    }

    public static function settings(): array
    {
        if (null === self::$settings) {
            $stored         = get_option(self::OPT, []);
            self::$settings = array_merge(self::defaults(), is_array($stored) ? array_intersect_key($stored, self::defaults()) : []);
        }
        return self::$settings;
    }

    /**
     * Réglages exposés par l'API REST : ceux de SEO Bridge, les saisies de la
     * fiche d'identité sous les clés historiques (vide = automatique, comme
     * avant) et, en lecture seule, la fiche complète sous « identity ».
     */
    public static function public_settings(): array
    {
        $manual = Graphin_Identity::manual();
        $out    = self::settings();
        foreach (self::IDENTITY_KEYS as $key => $field) {
            $out[$key] = $manual[$field] ?? ('same_as' === $field ? [] : '');
        }
        $out['identity'] = Graphin_Identity::all();
        return $out;
    }

    /** Anciens réglages d'identité de SEO Bridge 0.7, repris une fois par la fiche (filtre graphin_identity_legacy_seo-bridge). */
    public static function legacy_identity(array $values): array
    {
        $stored = get_option(self::OPT, []);
        foreach (self::IDENTITY_KEYS as $key => $field) {
            if (is_array($stored) && isset($stored[$key])) {
                $values[$field] = $stored[$key];
            }
        }
        return $values;
    }

    /**
     * Enregistre les réglages. Nom, description, organisation, logo, profils et
     * page Facebook partent dans la fiche d'identité (une valeur vide rend la
     * main à l'automatique) ; le reste reste propre à SEO Bridge.
     */
    public static function save_settings(array $values): array
    {
        $identity = [];
        foreach (self::IDENTITY_KEYS as $key => $field) {
            if (array_key_exists($key, $values)) {
                $identity[$field] = $values[$key];
                unset($values[$key]);
            }
        }
        if ($identity) {
            Graphin_Identity::set_manual($identity);
        }

        $s     = array_merge(self::settings(), array_intersect_key($values, self::defaults()));
        $clean = [
            'enabled'             => (bool) $s['enabled'],
            'separator'           => mb_substr(sanitize_text_field((string) $s['separator']), 0, 3),
            'author_noindex'      => (bool) $s['author_noindex'],
            'attachment_redirect' => (bool) $s['attachment_redirect'],
            'imported_from'       => sanitize_key((string) $s['imported_from']),
        ];
        if ('' === $clean['separator']) {
            $clean['separator'] = '-';
        }
        update_option(self::OPT, $clean, true);
        self::$settings = null;
        self::$cache    = [];
        return self::public_settings();
    }

    public static function active(): bool
    {
        return (bool) self::settings()['enabled'];
    }

    /** Extension SEO concurrente active ('yoast', 'rankmath' ou ''). */
    public static function other_seo_plugin(): string
    {
        /* Les constantes ne suffisent pas : SEO Bridge se charge avant Yoast (ordre alphabétique). */
        $active = (array) get_option('active_plugins', []);
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        if (defined('WPSEO_VERSION') || in_array('wordpress-seo/wp-seo.php', $active, true) || in_array('wordpress-seo-premium/wp-seo-premium.php', $active, true)) {
            return 'yoast';
        }
        if (defined('RANK_MATH_VERSION') || in_array('seo-by-rank-math/rank-math.php', $active, true)) {
            return 'rankmath';
        }
        return '';
    }

    /* Nom, description et organisation viennent de la fiche d'identité (saisie, Yoast / Rank Math, WordPress, fouille). */

    public static function site_name(): string
    {
        return (string) graphin_identity_get('name');
    }

    public static function site_description(): string
    {
        return (string) graphin_identity_get('description');
    }

    public static function org_name(): string
    {
        return (string) graphin_identity_get('org_name');
    }

    /* ═══════════════════════════ Titres ═══════════════════════════ */

    /** Titre brut du contenu (sans typographie automatique de WordPress), comme le fait Yoast. */
    public static function raw_title(int $post_id): string
    {
        return self::plain(get_post_field('post_title', $post_id, 'raw'));
    }

    /** Texte brut : balises retirées, entités décodées, espaces resserrés. */
    private static function plain($text): string
    {
        return GSB_Meta::clean_text((string) $text, 1000);
    }

    /** Titre automatique en mode autonome : « Titre - Nom du site ». */
    public static function auto_title(int $post_id): string
    {
        return self::with_site(self::raw_title($post_id));
    }

    /** « Nom - Nom du site », ou le nom du site seul si le nom est vide. */
    private static function with_site(string $name): string
    {
        $site = self::site_name();
        return '' === $name ? $site : $name . ' ' . self::settings()['separator'] . ' ' . $site;
    }

    /** Titre effectif d'un contenu : saisi, sinon automatique. */
    public static function title(int $post_id): string
    {
        $custom = (string) get_post_meta($post_id, GSB_Meta::META_TITLE, true);
        return '' !== $custom ? $custom : self::auto_title($post_id);
    }

    public static function separator($sep)
    {
        return self::settings()['separator'];
    }

    /** Identifiant du contenu affiché (y compris page d'accueil statique), ou 0. */
    public static function singular_id(): int
    {
        if (is_singular()) {
            return (int) get_queried_object_id();
        }
        if (is_home() && !is_front_page()) {
            return (int) get_option('page_for_posts');
        }
        return GSB_Helpers::shop_page_id();
    }

    /* ═══════════════════════════ Images ═══════════════════════════ */

    /** Résout un identifiant de fichier joint ou une URL en [url, largeur, hauteur]. */
    public static function image_from(string $ref): array
    {
        $key = 'img:' . $ref;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $out = [];
        $id  = ctype_digit($ref) ? (int) $ref : (int) attachment_url_to_postid($ref);
        if ($id && wp_attachment_is_image($id)) {
            $src = wp_get_attachment_image_src($id, 'full');
            if ($src) {
                $out = [$src[0], (int) $src[1], (int) $src[2]];
            }
        } elseif (!ctype_digit($ref) && '' !== $ref) {
            $out = [$ref, 0, 0];
        }
        self::$cache[$key] = $out;
        return $out;
    }

    /** Image de partage automatique : image à la une, sinon image par défaut du site (identifiant). */
    public static function auto_image_id(int $post_id): int
    {
        $thumb = (int) get_post_thumbnail_id($post_id);
        return $thumb ? $thumb : GSB_Meta::get_default_image_id();
    }

    /* ═══════════════════════════ Robots, canonical ═══════════════════════════ */

    public static function filter_robots(array $robots): array
    {
        if (!get_option('blog_public')) {
            return $robots;
        }
        if ((is_author() && self::settings()['author_noindex']) || is_search() || is_404()) {
            $robots['noindex'] = true;
        }
        if (!empty($robots['noindex'])) {
            unset($robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
            $robots['follow'] = true;
            return $robots;
        }
        unset($robots['index'], $robots['follow'], $robots['max-snippet'], $robots['max-image-preview'], $robots['max-video-preview']);
        return [
            'index'             => true,
            'follow'            => true,
            'max-snippet'       => '-1',
            'max-image-preview' => 'large',
            'max-video-preview' => '-1',
        ] + $robots;
    }

    public static function canonical(): string
    {
        if (is_404() || is_search()) {
            return '';
        }
        $id = self::singular_id();
        /* Page d'accueil statique : chaque langue (Polylang, WPML) a sa propre page,
         * dont le permalien porte déjà la langue. home_url('/') renverrait l'accueil
         * de la langue par défaut pour toutes les traductions. */
        if (is_front_page() && !$id) {
            return home_url('/');
        }
        if ($id) {
            $url = wp_get_canonical_url($id);
            $url = $url ? (string) $url : (string) get_permalink($id);
            /* Page Boutique : l'archive est paginée par « paged », pas par « page ». */
            $shop_paged = GSB_Helpers::shop_page_id() ? max(1, (int) get_query_var('paged')) : 1;
            if ('' !== $url && $shop_paged > 1) {
                $url = trailingslashit($url) . user_trailingslashit('page/' . $shop_paged, 'paged');
            }
            return $url;
        }
        $paged = max(1, (int) get_query_var('paged'));
        $url   = '';
        if (is_category() || is_tag() || is_tax()) {
            $term = get_queried_object();
            $link = $term ? get_term_link($term) : '';
            $url  = is_wp_error($link) ? '' : (string) $link;
        } elseif (is_author()) {
            $url = get_author_posts_url((int) get_queried_object_id());
        } elseif (is_post_type_archive()) {
            $url = (string) get_post_type_archive_link(get_query_var('post_type'));
        }
        if ('' !== $url && $paged > 1) {
            $url = trailingslashit($url) . user_trailingslashit('page/' . $paged, 'paged');
        }
        return $url;
    }

    /* ═══════════════════════════ Head ═══════════════════════════ */

    public static function print_head()
    {
        /* Une seule fois par requête, même si le thème appelle wp_head deux fois. */
        if (self::$printed || is_feed() || is_robots() || is_trackback()) {
            return;
        }
        self::$printed = true;
        $id        = self::singular_id();
        $canonical = self::canonical();
        $out       = [];

        if ('' !== $canonical) {
            $out[] = '<link rel="canonical" href="' . esc_url($canonical) . '">';
        }
        $facebook = (string) graphin_identity_get('facebook');
        if ($id && '' !== $facebook) {
            $out[] = '<meta property="article:publisher" content="' . esc_url($facebook) . '">';
        }

        $graph = self::graph($id, $canonical);
        if ($graph && $id && self::graph_has_type($graph, 'FAQPage')) {
            GSB_Faq::mark_emitted($id);
        }
        if ($graph) {
            $out[] = '<script type="application/ld+json" class="graphin-seo-graph">'
                . wp_json_encode(['@context' => 'https://schema.org', '@graph' => $graph], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
                . '</script>';
        }
        if ($out) {
            echo "<!-- Graph'in SEO Bridge (mode autonome) -->\n" . implode("\n", $out) . "\n<!-- / Graph'in SEO Bridge -->\n";
        }
    }

    private static function iso(string $gmt): string
    {
        if ('' === $gmt || '0000-00-00 00:00:00' === $gmt) {
            return '';
        }
        return gmdate('Y-m-d\TH:i:s', strtotime($gmt . ' UTC')) . '+00:00';
    }

    /* ═══════════════════════════ Graphe Schema ═══════════════════════════ */

    public static function graph(int $id, string $canonical): array
    {
        $home    = home_url('/');
        $lang    = str_replace('_', '-', get_locale());
        $graph   = [];
        $org_id  = $home . '#organization';
        $site_id = $home . '#website';

        if ($id && '' !== $canonical) {
            $post     = get_post($id);
            $resolved = GSB_Meta::resolve_for_post($id);
            /*
             * Auteur unique actif sur ce type de contenu : la page et l'article
             * renvoient au même nœud Person, enrichi (worksFor). Sinon, comme en
             * 0.9.0 : Person seulement sur les articles, d'après l'auteur enregistré.
             */
            $enriched = $post && GSB_Author::active_id() && GSB_Author::applies_to_type($post->post_type);
            $person   = null;
            if ($post && ($enriched || 'post' === $post->post_type)) {
                $person = GSB_Author::person_node(GSB_Author::author_id_for($post), $org_id, $enriched, (bool) self::settings()['author_noindex']);
            }
            $profile  = $enriched && $person && $id === GSB_Author::about_page_id(GSB_Author::author_id_for($post));
            $webpage  = [
                /* Page des articles, page Boutique : listes de contenus, comme Yoast. */
                '@type'    => $profile ? 'ProfilePage' : (is_singular() ? 'WebPage' : 'CollectionPage'),
                '@id'      => $canonical,
                'url'      => $canonical,
                'name'     => self::title($id),
                'isPartOf' => ['@id' => $site_id],
            ];
            if ($enriched && $person) {
                $webpage['author'] = ['@id' => $person['@id']];
            }
            if ($profile) {
                $webpage['mainEntity'] = ['@id' => $person['@id']];
            }
            $thumb   = (int) get_post_thumbnail_id($id);
            $primary = $thumb ? self::image_from((string) $thumb) : [];
            if ($primary) {
                $webpage['primaryImageOfPage'] = ['@id' => $canonical . '#primaryimage'];
                $webpage['image']              = ['@id' => $canonical . '#primaryimage'];
                $webpage['thumbnailUrl']       = $primary[0];
            }
            if ($post) {
                $webpage['datePublished'] = self::iso($post->post_date_gmt);
                $webpage['dateModified']  = self::iso($post->post_modified_gmt);
            }
            if ('' !== $resolved['description']) {
                $webpage['description'] = $resolved['description'];
            }
            $webpage['breadcrumb']      = ['@id' => $canonical . '#breadcrumb'];
            $webpage['inLanguage']      = $lang;
            $webpage['potentialAction'] = [['@type' => 'ReadAction', 'target' => [$canonical]]];
            $graph[] = $webpage;

            if ($primary) {
                $graph[] = [
                    '@type'      => 'ImageObject',
                    'inLanguage' => $lang,
                    '@id'        => $canonical . '#primaryimage',
                    'url'        => $primary[0],
                    'contentUrl' => $primary[0],
                    'width'      => $primary[1],
                    'height'     => $primary[2],
                ];
            }

            $graph[] = self::breadcrumb_list($canonical, self::trail($id));

            if ($post && 'post' === $post->post_type) {
                $graph[] = self::article($post, $canonical, $primary, $org_id, $lang, $person);
            }
            if ($person) {
                $graph[] = $person;
            }
            $faq = GSB_Faq::graph_node($id, $canonical, $lang);
            if ($faq) {
                $graph[] = $faq;
            }
        } elseif ('' !== $canonical && self::is_collection()) {
            $term       = get_queried_object();
            $collection = [
                '@type'    => 'CollectionPage',
                '@id'      => $canonical,
                'url'      => $canonical,
                'name'     => self::with_site(self::archive_name($term)),
                'isPartOf' => ['@id' => $site_id],
            ];
            $desc = $term instanceof WP_Term ? GSB_Meta::term_auto_description($term) : '';
            if ('' !== $desc) {
                $collection['description'] = $desc;
            }
            $collection['breadcrumb'] = ['@id' => $canonical . '#breadcrumb'];
            $collection['inLanguage'] = $lang;
            $graph[] = $collection;
            $graph[] = self::breadcrumb_list($canonical, self::archive_trail($term));
        }

        $website = [
            '@type' => 'WebSite',
            '@id'   => $site_id,
            'url'   => $home,
            'name'  => self::site_name(),
        ];
        if ('' !== self::site_description()) {
            $website['description'] = self::site_description();
        }
        $website['publisher']       = ['@id' => $org_id];
        $website['potentialAction'] = [[
            '@type'       => 'SearchAction',
            'target'      => ['@type' => 'EntryPoint', 'urlTemplate' => $home . '?s={search_term_string}'],
            'query-input' => ['@type' => 'PropertyValueSpecification', 'valueRequired' => true, 'valueName' => 'search_term_string'],
        ]];
        $website['inLanguage'] = $lang;
        $graph[] = $website;

        $org = [
            '@type' => 'Organization',
            '@id'   => $org_id,
            'name'  => self::org_name(),
            'url'   => $home,
        ];
        $logo_ref = (string) graphin_identity_get('logo');
        $logo     = '' !== $logo_ref ? self::image_from($logo_ref) : [];
        if ($logo) {
            $org['logo'] = [
                '@type'      => 'ImageObject',
                'inLanguage' => $lang,
                '@id'        => $home . '#/schema/logo/image/',
                'url'        => $logo[0],
                'contentUrl' => $logo[0],
                'width'      => $logo[1],
                'height'     => $logo[2],
                'caption'    => self::org_name(),
            ];
            $org['image'] = ['@id' => $home . '#/schema/logo/image/'];
        }
        $org     = array_merge($org, Graphin_Identity::schema_properties());
        $same_as = (array) graphin_identity_get('same_as', []);
        if ($same_as) {
            $org['sameAs'] = array_values($same_as);
        }
        $graph[] = $org;

        return self::same_host($graph, $home);
    }

    /** Le graphe contient-il un nœud de ce type ? */
    public static function graph_has_type(array $graph, string $type): bool
    {
        foreach ($graph as $node) {
            if (is_array($node) && in_array($type, (array) ($node['@type'] ?? []), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Cohérence d'hôte : chaque @id, url et item du graphe qui désigne le site
     * lui-même part de la base canonique (home_url), avec ou sans www selon
     * le site. Une adresse du même site écrite avec l'autre forme (www ou
     * non, http ou https) est réécrite ; une adresse externe est laissée.
     * Les adresses de fichiers (url et contentUrl des ImageObject) ne sont
     * pas touchées : elles peuvent venir d'un CDN.
     */
    public static function same_host(array $node, string $home, string $type = '', bool $list_of_urls = false)
    {
        $base = wp_parse_url($home);
        if (empty($base['host'])) {
            return $node;
        }
        $bare = static function ($h) {
            return (string) preg_replace('/^www\./', '', strtolower((string) $h));
        };
        $fix = static function ($value) use ($base, $bare) {
            if (!is_string($value) || !preg_match('#^https?://#i', $value)) {
                return $value;
            }
            $p = wp_parse_url($value);
            if (empty($p['host']) || $bare($p['host']) !== $bare($base['host'])) {
                return $value;
            }
            if (strtolower($p['host']) === strtolower($base['host']) && strtolower((string) ($p['scheme'] ?? '')) === strtolower((string) ($base['scheme'] ?? ''))) {
                return $value;
            }
            return (string) preg_replace('#^https?://[^/?\#]+#i', $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : ''), $value);
        };
        $type = isset($node['@type']) && is_string($node['@type']) ? $node['@type'] : $type;
        foreach ($node as $k => $v) {
            if (is_array($v)) {
                $node[$k] = self::same_host($v, $home, is_int($k) ? '' : $type, 'target' === $k);
            } elseif (($list_of_urls && is_int($k)) || in_array($k, ['@id', 'item', 'target', 'urlTemplate'], true) || ('url' === $k && 'ImageObject' !== $type)) {
                $node[$k] = $fix($v);
            }
        }
        return $node;
    }

    /* ═══════════════════════════ Fil d'Ariane ═══════════════════════════ */

    /** Fil d'Ariane d'un contenu : Accueil, pages parentes, contenu. Étapes [nom, adresse]. */
    private static function trail(int $id): array
    {
        $front = (int) get_option('page_on_front');
        $trail = [['Accueil', home_url('/')]];
        if ($id === $front) {
            return $trail;
        }
        foreach (array_reverse(get_post_ancestors($id)) as $anc) {
            if ((int) $anc !== $front) {
                $trail[] = [self::raw_title((int) $anc), (string) get_permalink($anc)];
            }
        }
        $trail[] = [self::raw_title($id), ''];
        return $trail;
    }

    /** Fil d'Ariane d'une archive : Accueil, termes parents, archive. */
    private static function archive_trail($term): array
    {
        $trail = [['Accueil', home_url('/')]];
        if ($term instanceof WP_Term) {
            foreach (array_reverse(get_ancestors($term->term_id, $term->taxonomy, 'taxonomy')) as $anc_id) {
                $anc  = get_term((int) $anc_id, $term->taxonomy);
                $link = $anc instanceof WP_Term ? get_term_link($anc) : '';
                if ('' !== $link && !is_wp_error($link)) {
                    $trail[] = [self::plain($anc->name), $link];
                }
            }
        }
        $name = self::archive_name($term);
        if ('' !== $name) {
            $trail[] = [$name, ''];
        }
        return $trail;
    }

    /** Nœud BreadcrumbList : une étape [nom, adresse] par ListItem, la dernière sans adresse. */
    private static function breadcrumb_list(string $canonical, array $trail): array
    {
        $items = [];
        foreach ($trail as $i => [$name, $url]) {
            $item = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name];
            if ('' !== $url) {
                $item['item'] = $url;
            }
            $items[] = $item;
        }
        return ['@type' => 'BreadcrumbList', '@id' => $canonical . '#breadcrumb', 'itemListElement' => $items];
    }

    /* ═══════════════════════════ Articles ═══════════════════════════ */

    /**
     * Nœuds Article et Person d'un article, comme Yoast : l'Article pointe vers
     * la page (mainEntityOfPage), l'organisation (publisher), l'image principale
     * et l'auteur.
     */
    private static function article(WP_Post $post, string $canonical, array $primary, string $org_id, string $lang, ?array $person): array
    {
        $article = [
            '@type'            => 'Article',
            '@id'              => $canonical . '#article',
            'isPartOf'         => ['@id' => $canonical],
            'author'           => $person ? ['name' => $person['name'], '@id' => $person['@id']] : ['@id' => $org_id],
            'headline'         => self::raw_title($post->ID),
            'datePublished'    => self::iso($post->post_date_gmt),
            'dateModified'     => self::iso($post->post_modified_gmt),
            'mainEntityOfPage' => ['@id' => $canonical],
            'publisher'        => ['@id' => $org_id],
        ];
        if ($primary) {
            $article['image']        = ['@id' => $canonical . '#primaryimage'];
            $article['thumbnailUrl'] = $primary[0];
        }
        $tags = self::term_names($post, 'post_tag');
        if ($tags) {
            $article['keywords'] = $tags;
        }
        $sections = self::term_names($post, 'category');
        if ($sections) {
            $article['articleSection'] = $sections;
        }
        $article['inLanguage'] = $lang;

        return $article;
    }

    /** Noms des termes d'un article, catégorie par défaut « Non classé » écartée. */
    private static function term_names(WP_Post $post, string $taxonomy): array
    {
        $terms = get_the_terms($post, $taxonomy);
        if (!is_array($terms)) {
            return [];
        }
        $names = [];
        foreach ($terms as $term) {
            if (!in_array($term->slug, ['uncategorized', 'non-classe'], true)) {
                $names[] = self::plain($term->name);
            }
        }
        return $names;
    }

    /* ═══════════════════════════ Archives ═══════════════════════════ */

    /** Archive de contenus : catégorie, étiquette, taxonomie, type de contenu, accueil qui liste les articles. */
    private static function is_collection(): bool
    {
        return is_category() || is_tag() || is_tax() || is_post_type_archive() || (is_front_page() && is_home());
    }

    /** Nom d'une archive : terme ou type de contenu ; '' pour l'accueil qui liste les articles. */
    private static function archive_name($term): string
    {
        if (is_front_page()) {
            return '';
        }
        return self::plain($term instanceof WP_Term ? $term->name : post_type_archive_title('', false));
    }

    /* ═══════════════════════════ Ménage ═══════════════════════════ */

    public static function silence_others()
    {
        $silenced = false;

        if (defined('WPSEO_VERSION')) {
            remove_all_actions('wpseo_head');
            $silenced = true;
        }
        if (has_action('rank_math/head')) {
            remove_all_actions('rank_math/head');
            $silenced = true;
        }

        if (!$silenced) {
            return;
        }

        /* Plus personne n'imprimerait le titre : on reprend celle du cœur. */
        GSB_Helpers::ensure_core_title_tag();
    }

    /** Le sitemap des auteurs du core exposerait les identifiants : on le retire. */
    public static function sitemap_providers($provider, $name)
    {
        return 'users' === $name ? false : $provider;
    }

    public static function redirects()
    {
        $s = self::settings();

        /* Pages de fichiers joints → le fichier lui-même. */
        if ($s['attachment_redirect'] && is_attachment()) {
            $url = wp_get_attachment_url((int) get_queried_object_id());
            if ($url) {
                wp_safe_redirect($url, 301);
                exit;
            }
        }

        /* Anciennes adresses de sitemaps (Yoast, Rank Math) → sitemaps du core. */
        if ('' !== self::other_seo_plugin() || !function_exists('wp_sitemaps_get_server')) {
            return;
        }
        $path = trim((string) wp_parse_url(isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '', PHP_URL_PATH), '/');
        $home = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ('' !== $home && 0 === strpos($path, $home . '/')) {
            $path = substr($path, strlen($home) + 1);
        }
        if (!preg_match('#^([a-z0-9_-]+)\.xml$#i', $path, $m)) {
            return;
        }
        $name = strtolower($m[1]);
        if (0 === strpos($name, 'wp-sitemap')) {
            return; /* Sitemaps du core : servis normalement. */
        }
        $index  = home_url('/wp-sitemap.xml');
        $target = '';
        if (in_array($name, ['sitemap_index', 'sitemap-index', 'sitemap', 'sitemaps'], true)) {
            $target = $index;
        } elseif (preg_match('#^([a-z0-9_-]+?)-sitemap(\d*)$#', $name, $mm)) {
            /* Yoast et Rank Math découpent par 1 000 ou 200 adresses, le core par 2 000 :
               seule la première page a un équivalent sûr. */
            $sub    = $mm[1];
            $first  = ((int) $mm[2]) <= 1;
            $target = $index;
            if ($first && post_type_exists($sub) && is_post_type_viewable($sub) && self::has_published($sub)) {
                $target = home_url('/wp-sitemap-posts-' . $sub . '-1.xml');
            } elseif ($first && taxonomy_exists($sub) && (int) wp_count_terms(['taxonomy' => $sub, 'hide_empty' => true]) > 0) {
                $target = home_url('/wp-sitemap-taxonomies-' . $sub . '-1.xml');
            }
        }
        if ('' !== $target) {
            wp_safe_redirect($target, 301);
            exit;
        }
    }

    private static function has_published(string $type): bool
    {
        $counts = wp_count_posts($type);
        return isset($counts->publish) && (int) $counts->publish > 0;
    }

    /* ═══════════════════════════ Reprises de données ═══════════════════════════ */

    /**
     * Reprise des valeurs enregistrées par la 0.5.0 provisoire installée le
     * 26 octobre 2026 sur un site client (clés _graphin_seo_*), vers les clés du
     * module Meta. Ne tourne qu'une fois par site.
     */
    public static function migrate_legacy_keys()
    {
        if (get_option(self::OPT_MIGRATED)) {
            return;
        }
        $legacy = ['_graphin_seo_title' => GSB_Meta::META_TITLE, '_graphin_seo_description' => GSB_Meta::META_DESC, '_graphin_seo_image' => GSB_Meta::META_IMAGE];
        foreach ($legacy as $old => $new) {
            $ids = get_posts([
                'post_type'      => 'any',
                'post_status'    => 'any',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'meta_key'       => $old,
                'meta_compare'   => 'EXISTS',
            ]);
            foreach ($ids as $pid) {
                $value = trim((string) get_post_meta($pid, $old, true));
                if (GSB_Meta::META_IMAGE === $new && '' !== $value && !ctype_digit($value)) {
                    $value = (string) (int) attachment_url_to_postid($value);
                }
                if ('' !== $value && '0' !== $value && '' === (string) get_post_meta($pid, $new, true)) {
                    update_post_meta($pid, $new, $value);
                }
                delete_post_meta($pid, $old);
                clean_post_cache($pid);
            }
        }
        /* Ancien réglage « image par défaut » (URL ou identifiant) → réglage du module Meta. */
        $stored = get_option(self::OPT, []);
        if (is_array($stored) && !empty($stored['default_image']) && !GSB_Meta::get_default_image_id()) {
            $ref = (string) $stored['default_image'];
            GSB_Meta::set_default_image_id(ctype_digit($ref) ? (int) $ref : (int) attachment_url_to_postid($ref));
        }
        update_option(self::OPT_MIGRATED, '1', false);
    }

    /**
     * Reprend les réglages et, pour chaque contenu, les valeurs finales que Yoast
     * imprime aujourd'hui. Seules les valeurs qui diffèrent de l'automatique sont
     * enregistrées (clés du module Meta) : les autres continuent de suivre le
     * titre, le texte ou l'image de la page. Yoast doit être actif pendant l'import.
     */
    public static function import_yoast(): array
    {
        if (!function_exists('YoastSEO') || !class_exists('WPSEO_Options')) {
            return ['ok' => false, 'error' => 'Yoast SEO doit être actif pendant l\'import.'];
        }

        $report = ['ok' => true, 'settings' => [], 'posts' => 0, 'titles' => 0, 'descriptions' => 0, 'images' => 0, 'errors' => []];

        try {
            $o = static function ($k, $d = '') {
                $v = WPSEO_Options::get($k);
                return (null === $v || false === $v) ? $d : $v;
            };
            $sep_map = [
                'sc-dash' => '-', 'sc-ndash' => '–', 'sc-mdash' => '—', 'sc-colon' => ':', 'sc-middot' => '·',
                'sc-bull' => '•', 'sc-star' => '*', 'sc-smstar' => '⋆', 'sc-pipe' => '|', 'sc-tilde' => '~',
                'sc-laquo' => '«', 'sc-raquo' => '»', 'sc-lt' => '<', 'sc-gt' => '>',
            ];
            $same_as = (array) $o('other_social_urls', []);
            $fb      = (string) $o('facebook_site', '');
            if ('' !== $fb) {
                array_unshift($same_as, $fb);
            }
            $tw = (string) $o('twitter_site', '');
            if ('' !== $tw) {
                $same_as[] = 0 === strpos($tw, 'http') ? $tw : 'https://x.com/' . ltrim($tw, '@');
            }
            $logo    = (string) $o('company_logo', '');
            $logo_id = (int) $o('company_logo_id', 0);
            if ($logo_id && wp_attachment_is_image($logo_id)) {
                $logo = (string) $logo_id;
            }
            $default_id = (int) $o('og_default_image_id', 0);
            if (!$default_id && '' !== (string) $o('og_default_image', '')) {
                $default_id = (int) attachment_url_to_postid((string) $o('og_default_image', ''));
            }
            if ($default_id && !GSB_Meta::get_default_image_id()) {
                GSB_Meta::set_default_image_id($default_id);
            }

            /*
             * Fiche d'identité : la fiche lit déjà Yoast à la volée, mais on fige
             * ses valeurs en saisie (champs encore vides seulement) pour qu'elles
             * survivent à une suppression de Yoast avec effacement de ses données.
             */
            Graphin_Identity::fill_manual([
                'name'     => (string) $o('website_name', ''),
                'org_name' => (string) $o('company_name', ''),
                'logo'     => $logo,
                'same_as'  => $same_as,
                'facebook' => $fb,
            ]);

            self::save_settings([
                'separator'           => $sep_map[(string) $o('separator', 'sc-dash')] ?? '-',
                'author_noindex'      => (bool) $o('noindex-author-wpseo', true) || (bool) $o('disable-author', false),
                'attachment_redirect' => (bool) $o('disable-attachment', true),
                'imported_from'       => 'yoast',
            ]);
            $report['settings'] = self::public_settings();

            $types = get_post_types(['public' => true], 'names');
            unset($types['attachment']);
            $ids = get_posts([
                'post_type'      => array_values($types),
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'fields'         => 'ids',
                'no_found_rows'  => true,
            ]);

            foreach ($ids as $pid) {
                $pid  = (int) $pid;
                $meta = YoastSEO()->meta->for_post($pid);
                if (!$meta) {
                    continue;
                }
                $report['posts']++;
                $post = get_post($pid);

                $y_title = html_entity_decode(wp_strip_all_tags((string) $meta->title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ('' !== $y_title && $y_title !== self::auto_title($pid) && '' === (string) get_post_meta($pid, GSB_Meta::META_TITLE, true)) {
                    update_post_meta($pid, GSB_Meta::META_TITLE, $y_title);
                    $report['titles']++;
                }

                $y_desc = html_entity_decode(wp_strip_all_tags((string) $meta->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ('' !== $y_desc && $y_desc !== GSB_Meta::auto_description($post) && '' === (string) get_post_meta($pid, GSB_Meta::META_DESC, true)) {
                    update_post_meta($pid, GSB_Meta::META_DESC, $y_desc);
                    $report['descriptions']++;
                }

                $y_imgs = $meta->open_graph_images;
                if (is_array($y_imgs) && $y_imgs) {
                    $first = reset($y_imgs);
                    $y_url = is_array($first) && isset($first['url']) ? (string) $first['url'] : '';
                    $y_id  = '' !== $y_url ? (int) attachment_url_to_postid($y_url) : 0;
                    if ($y_id && $y_id !== self::auto_image_id($pid) && !(int) get_post_meta($pid, GSB_Meta::META_IMAGE, true)) {
                        update_post_meta($pid, GSB_Meta::META_IMAGE, (string) $y_id);
                        $report['images']++;
                    }
                }
                clean_post_cache($pid);
            }
        } catch (Throwable $e) {
            $report['ok']       = false;
            $report['errors'][] = $e->getMessage();
        }

        return $report;
    }
}
