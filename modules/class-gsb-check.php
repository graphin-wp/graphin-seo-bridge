<?php
/**
 * Graph'in SEO Bridge : contrôle des blocs JSON-LD tiers.
 *
 * Signale, sans jamais les modifier, les blocs JSON-LD publiés par d'autres
 * que SEO Bridge (thème, extension d'insertion de code, bloc écrit à la main
 * dans le texte) :
 * - JSON invalide (ignoré par Google) ;
 * - Organization ou LocalBusiness en doublon de celui du graphe du mode
 *   autonome ;
 * - FAQPage écrit à la main, en particulier quand il apparaît plusieurs fois ;
 * - @id ou url du site écrits avec un autre hôte (www ou non).
 *
 * Le contrôle tourne à la demande (bouton dans Réglages → SEO Bridge ou
 * POST /meta/jsonld-check) : il lit la page d'accueil et une page choisie
 * comme un visiteur anonyme, puis le texte des contenus publiés. Le
 * dernier résultat est gardé et rendu dans /meta/settings (jsonld_check).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Check
{
    const OPT          = 'graphin_seo_jsonld_check';
    const CONTENT_MAX  = 500;
    const EXCERPT_MAX  = 160;

    /** Types de la famille Organization repérés comme doublons possibles. */
    const ORG_TYPES = [
        'Organization', 'LocalBusiness', 'Corporation', 'ProfessionalService', 'HomeAndConstructionBusiness',
        'GeneralContractor', 'Electrician', 'Plumber', 'RoofingContractor', 'HousePainter', 'Locksmith',
        'HVACBusiness', 'MovingCompany', 'Store', 'FoodEstablishment', 'Restaurant', 'LegalService',
        'Attorney', 'Notary', 'AccountingService', 'FinancialService', 'RealEstateAgent', 'AutomotiveBusiness',
        'HealthAndBeautyBusiness', 'MedicalBusiness', 'MedicalOrganization', 'Dentist', 'EducationalOrganization',
        'NGO', 'SportsOrganization', 'SportsActivityLocation', 'OnlineBusiness', 'EntertainmentBusiness',
        'LodgingBusiness', 'TravelAgency', 'EmploymentAgency',
    ];

    public static function is_org_type(string $type): bool
    {
        return in_array($type, self::ORG_TYPES, true) || (bool) preg_match('/(Business|Organization|Organisation|Contractor|Corporation)$/', $type);
    }

    /** Dernier résultat enregistré (tableau vide si le contrôle n'a jamais tourné). */
    public static function last(): array
    {
        $r = get_option(self::OPT, []);
        return is_array($r) ? $r : [];
    }

    /** Résumé court pour /meta/settings. */
    public static function summary(): array
    {
        $r = self::last();
        if (!$r) {
            return ['checked' => '', 'problems' => null];
        }
        return [
            'checked'  => (string) ($r['checked'] ?? ''),
            'problems' => count((array) ($r['findings'] ?? [])),
            'findings' => array_slice((array) ($r['findings'] ?? []), 0, 50),
            'errors'   => (array) ($r['errors'] ?? []),
        ];
    }

    /**
     * Lance le contrôle. $url : page supplémentaire à lire (du même site),
     * en plus de l'accueil. Rend et enregistre le résultat.
     */
    public static function run(string $url = ''): array
    {
        $home     = home_url('/');
        $pages    = [$home];
        $own_host = self::bare_host($home);
        if ('' !== $url) {
            $url = esc_url_raw($url, ['http', 'https']);
            if ('' !== $url && self::bare_host($url) === $own_host && !in_array($url, $pages, true)) {
                $pages[] = $url;
            }
        }

        $findings = [];
        $errors   = [];
        foreach ($pages as $page) {
            $res = wp_remote_get($page, [
                'timeout'     => 15,
                'redirection' => 3,
                'sslverify'   => (bool) apply_filters('https_local_ssl_verify', false),
                'headers'     => ['Cache-Control' => 'no-cache'],
            ]);
            if (is_wp_error($res)) {
                $errors[] = ['url' => $page, 'error' => $res->get_error_message()];
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            if ($code < 200 || $code >= 300) {
                $errors[] = ['url' => $page, 'error' => 'HTTP ' . $code];
                continue;
            }
            foreach (self::analyse_html((string) wp_remote_retrieve_body($res), $page) as $f) {
                $findings[] = $f;
            }
        }
        foreach (self::analyse_contents() as $f) {
            $findings[] = $f;
        }

        $result = [
            'checked'    => current_time('mysql', true),
            'standalone' => class_exists('GSB_Standalone') && GSB_Standalone::active(),
            'pages'      => $pages,
            'findings'   => $findings,
            'errors'     => $errors,
        ];
        update_option(self::OPT, $result, false);
        return $result;
    }

    /**
     * Blocs JSON-LD d'une page rendue. Ceux de SEO Bridge (classes
     * graphin-seo-graph et graphin-seo-block) servent de référence et ne sont
     * pas signalés.
     */
    public static function analyse_html(string $html, string $url): array
    {
        $out     = [];
        $head_end = stripos($html, '</head>');
        $ours_org = false;
        $ours_faq = false;
        $foreign  = [];
        if (!preg_match_all('#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $out;
        }
        foreach ($m as $s) {
            $attrs = $s[1][0];
            if (!preg_match('#type\s*=\s*["\']?application/ld\+json#i', $attrs)) {
                continue;
            }
            $where = (false !== $head_end && $s[0][1] < $head_end) ? 'head' : 'body';
            $types = [];
            $data  = json_decode(trim($s[2][0]), true);
            if (preg_match('/class\s*=\s*["\'][^"\']*graphin-seo-(graph|block)/i', $attrs)) {
                $types = is_array($data) ? self::types($data) : [];
                foreach ($types as $t) {
                    $ours_org = $ours_org || self::is_org_type($t);
                    $ours_faq = $ours_faq || 'FAQPage' === $t;
                }
                continue;
            }
            $foreign[] = [$where, $s[2][0], $data];
        }

        $faq_count = 0;
        foreach ($foreign as [$where, $raw, $data]) {
            $base = ['url' => $url, 'where' => $where, 'length' => strlen($raw)];
            if (!is_array($data)) {
                $out[] = $base + self::invalid($raw);
                continue;
            }
            $types = self::types($data);
            foreach ($types as $t) {
                if (self::is_org_type($t)) {
                    $out[] = $base + [
                        'kind'   => $ours_org ? 'duplicate_organization' : 'organization',
                        'type'   => $t,
                        'note'   => $ours_org ? 'Doublon de l\'Organization du graphe SEO Bridge.' : 'Organisation publiée hors de SEO Bridge.',
                    ];
                }
                if ('FAQPage' === $t) {
                    $faq_count++;
                }
            }
            foreach (self::foreign_host_ids($data) as $bad) {
                $out[] = $base + ['kind' => 'other_host', 'value' => $bad, 'note' => 'Adresse du site écrite avec un autre hôte que ' . home_url('/') . '.'];
            }
        }
        if ($faq_count + ($ours_faq ? 1 : 0) > 1) {
            $out[] = ['url' => $url, 'where' => 'page', 'kind' => 'duplicate_faq', 'count' => $faq_count + ($ours_faq ? 1 : 0), 'note' => 'Plusieurs FAQPage sur la même page.'];
        }
        return $out;
    }

    /**
     * Scripts JSON-LD écrits dans le texte des contenus publiés (bloc de code
     * Enfold av_codeblock, bloc HTML…).
     */
    public static function analyse_contents(): array
    {
        global $wpdb;
        $out  = [];
        $sql  = "SELECT ID, post_type, post_content FROM {$wpdb->posts}
                 WHERE post_status = 'publish' AND post_type NOT IN ('revision', 'attachment', 'nav_menu_item')
                   AND (post_content LIKE %s OR post_content LIKE %s)
                 ORDER BY ID ASC LIMIT %d";
        $rows = $wpdb->get_results($wpdb->prepare($sql, '%' . $wpdb->esc_like('ld+json') . '%', '%' . $wpdb->esc_like('schema.org/FAQPage') . '%', self::CONTENT_MAX), ARRAY_A);
        foreach ((array) $rows as $r) {
            $id      = (int) $r['ID'];
            $content = (string) $r['post_content'];
            $faq     = 0;
            if (preg_match_all('#<script\b[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $content, $m)) {
                foreach ($m[1] as $raw) {
                    $data = json_decode(trim($raw), true);
                    if (!is_array($data)) {
                        $data = json_decode(trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')), true);
                    }
                    $base = ['post_id' => $id, 'where' => 'content', 'length' => strlen($raw)];
                    if (!is_array($data)) {
                        $out[] = $base + self::invalid($raw);
                        continue;
                    }
                    foreach (self::types($data) as $t) {
                        if ('FAQPage' === $t) {
                            $faq++;
                        } elseif (self::is_org_type($t)) {
                            $out[] = $base + ['kind' => 'content_organization', 'type' => $t, 'note' => 'Organisation écrite dans le texte du contenu.'];
                        }
                    }
                    foreach (self::foreign_host_ids($data) as $bad) {
                        $out[] = $base + ['kind' => 'other_host', 'value' => $bad, 'note' => 'Adresse du site écrite avec un autre hôte que ' . home_url('/') . '.'];
                    }
                }
            }
            if (preg_match('#itemtype\s*=\s*["\']?https?://schema\.org/FAQPage#i', $content)) {
                $faq++;
            }
            if ($faq > 0) {
                $out[] = [
                    'post_id'  => $id,
                    'where'    => 'content',
                    'kind'     => $faq > 1 ? 'duplicate_faq' : 'content_faq',
                    'count'    => $faq,
                    'has_api_faq' => (bool) GSB_Faq::get_items($id),
                    'note'     => $faq > 1
                        ? 'FAQPage écrit plusieurs fois dans le texte : un seul doit rester.'
                        : 'FAQPage écrit à la main dans le texte : SEO Bridge n\'émet pas le sien tant qu\'il est là.',
                ];
            }
        }
        return $out;
    }

    /** Constat pour un JSON invalide : message, ligne et colonne approchées, début du texte. */
    private static function invalid(string $raw): array
    {
        json_decode(trim($raw));
        $msg     = function_exists('json_last_error_msg') ? json_last_error_msg() : 'JSON invalide';
        $excerpt = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($raw)));
        return [
            'kind'     => 'invalid_json',
            'error'    => $msg,
            'position' => self::error_position(trim($raw)),
            'excerpt'  => mb_substr($excerpt, 0, self::EXCERPT_MAX),
            'note'     => 'Bloc JSON-LD illisible : les moteurs l\'ignorent.',
        ];
    }

    /**
     * Ligne et colonne approchées de l'erreur : plus long début de texte qui
     * reste un JSON complétable, par recherche dichotomique sur la longueur.
     */
    public static function error_position(string $raw): string
    {
        $len = strlen($raw);
        if (0 === $len) {
            return '';
        }
        $lo = 0;
        $hi = $len;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if (self::prefix_ok(substr($raw, 0, $mid))) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        $before = substr($raw, 0, $lo);
        $line   = substr_count($before, "\n") + 1;
        $col    = $lo - (int) strrpos("\n" . $before, "\n") + 1;
        return 'ligne ' . $line . ', colonne ' . max(1, $col);
    }

    /** Un début de texte JSON est-il encore valide (sans fermeture prématurée ni caractère interdit) ? */
    private static function prefix_ok(string $p): bool
    {
        $stack  = [];
        $in_str = false;
        $esc    = false;
        $prev   = '';
        $n      = strlen($p);
        for ($i = 0; $i < $n; $i++) {
            $c = $p[$i];
            if ($in_str) {
                if ($esc) {
                    $esc = false;
                } elseif ('\\' === $c) {
                    $esc = true;
                } elseif ('"' === $c) {
                    $in_str = false;
                    $prev   = '"';
                }
                continue;
            }
            if (ctype_space($c)) {
                continue;
            }
            if ('"' === $c) {
                $in_str = true;
            } elseif ('{' === $c || '[' === $c) {
                $stack[] = $c;
            } elseif ('}' === $c || ']' === $c) {
                $open = array_pop($stack);
                if (('}' === $c && '{' !== $open) || (']' === $c && '[' !== $open) || ',' === $prev) {
                    return false;
                }
            } elseif (',' === $c && (',' === $prev || '{' === $prev || '[' === $prev || '' === $prev)) {
                return false;
            } elseif (!preg_match('/[,:0-9a-zA-Z.+\-]/', $c)) {
                return false;
            }
            $prev = $c;
        }
        return true;
    }

    /** Types d'un bloc : @type du bloc et de chaque nœud de @graph. */
    public static function types(array $data): array
    {
        $nodes = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : [$data];
        if (array_keys($data) === range(0, count($data) - 1)) {
            $nodes = $data;
        }
        $out = [];
        foreach ($nodes as $node) {
            if (is_array($node) && isset($node['@type'])) {
                foreach ((array) $node['@type'] as $t) {
                    if (is_string($t)) {
                        $out[] = $t;
                    }
                }
            }
        }
        return $out;
    }

    /** @id et url du site écrits avec un autre hôte (www ou non, http ou https). */
    public static function foreign_host_ids(array $data): array
    {
        $home = wp_parse_url(home_url('/'));
        $host = strtolower((string) ($home['host'] ?? ''));
        $out  = [];
        array_walk_recursive($data, static function ($v, $k) use ($host, &$out) {
            if (!in_array($k, ['@id', 'url'], true) || !is_string($v) || !preg_match('#^https?://#i', $v)) {
                return;
            }
            $h = strtolower((string) wp_parse_url($v, PHP_URL_HOST));
            if ('' !== $h && $h !== $host && preg_replace('/^www\./', '', $h) === preg_replace('/^www\./', '', $host)) {
                $out[] = $v;
            }
        });
        return array_values(array_unique($out));
    }

    private static function bare_host(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) wp_parse_url($url, PHP_URL_HOST)));
    }
}
