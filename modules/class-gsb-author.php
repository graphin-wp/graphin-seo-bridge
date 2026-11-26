<?php
/**
 * Graph'in SEO Bridge : auteur unique et profil Person.
 *
 * 1. Auteur unique (éteint par défaut) : un compte WordPress choisi signe
 *    tous les contenus des types cochés, quel que soit l'utilisateur qui les
 *    crée ou les enregistre (éditeur classique, Enfold, API REST, importeur).
 *    Le filtre wp_insert_post_data remplace post_author avant l'écriture.
 *    Une action « réattribuer les contenus existants » passe les contenus
 *    déjà publiés au même compte, avec un journal qui permet le retour
 *    arrière.
 * 2. Profil Person : champs ajoutés à l'écran du compte (fonction, domaines
 *    d'expertise, image, profils, page de présentation) et nœud Person du
 *    graphe Schema construit à partir du compte. Un champ vide n'est jamais
 *    publié.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Author
{
    const OPT         = 'graphin_seo_author';
    const OPT_JOURNAL = 'graphin_seo_author_journal';
    const JOURNAL_MAX = 5;

    /* Champs du profil (méta utilisateur). */
    const META_JOB      = 'graphin_person_job_title';
    const META_KNOWS    = 'graphin_person_knows_about';
    const META_IMAGE    = 'graphin_person_image';
    const META_SAME_AS  = 'graphin_person_same_as';
    const META_ABOUT    = 'graphin_person_about_page';

    const NONCE_PROFILE  = 'gsb_person_profile';
    const KNOWS_MAX      = 20;
    const SAME_AS_MAX    = 20;
    const FIELD_MAX      = 200;

    /** @var array|null */
    private static $settings = null;

    public static function init()
    {
        /* Priorité haute : passe après les extensions qui touchent aussi l'auteur. */
        add_filter('wp_insert_post_data', [__CLASS__, 'force_author'], 99, 2);
        add_action('deleted_user', [__CLASS__, 'on_deleted_user'], 10, 1);
        add_action('remove_user_from_blog', [__CLASS__, 'on_deleted_user'], 10, 1);

        if (is_admin()) {
            add_action('show_user_profile', [__CLASS__, 'render_profile_fields']);
            add_action('edit_user_profile', [__CLASS__, 'render_profile_fields']);
            add_action('personal_options_update', [__CLASS__, 'save_profile_fields']);
            add_action('edit_user_profile_update', [__CLASS__, 'save_profile_fields']);
            add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_profile']);
        }
    }

    /* ═══════════════════════════ Réglages ═══════════════════════════ */

    public static function defaults(): array
    {
        return [
            'single_author'       => 0,
            'single_author_types' => ['post', 'page'],
        ];
    }

    public static function settings(): array
    {
        if (null === self::$settings) {
            $stored         = get_option(self::OPT, []);
            self::$settings = array_merge(self::defaults(), is_array($stored) ? array_intersect_key($stored, self::defaults()) : []);
            self::$settings['single_author']       = (int) self::$settings['single_author'];
            self::$settings['single_author_types'] = array_values(array_filter(array_map('sanitize_key', (array) self::$settings['single_author_types'])));
        }
        return self::$settings;
    }

    /**
     * Enregistre l'auteur unique (0 = éteint) et les types de contenus visés.
     * Un compte qui ne peut pas écrire est refusé (WP_Error), pour ne jamais
     * signer un contenu avec un compte abonné ou supprimé.
     *
     * @return array|WP_Error
     */
    public static function save_settings(array $values)
    {
        $s = self::settings();
        if (array_key_exists('single_author', $values)) {
            $uid = (int) $values['single_author'];
            if ($uid > 0) {
                $check = self::user_problem($uid, $s['single_author_types']);
                if ('missing' === $check || 'cannot_write' === $check) {
                    return new WP_Error('graphin_bad_author', self::problem_label($check), ['status' => 400]);
                }
            }
            $s['single_author'] = max(0, $uid);
        }
        if (array_key_exists('single_author_types', $values)) {
            $types = array_values(array_filter(array_map('sanitize_key', (array) $values['single_author_types'])));
            $s['single_author_types'] = array_values(array_intersect($types, array_keys(self::eligible_types())));
        }
        update_option(self::OPT, $s, true);
        self::$settings = null;
        return self::public_settings();
    }

    /** Types de contenus proposés : publics, hors fichiers joints. Nom => libellé. */
    public static function eligible_types(): array
    {
        $out = [];
        foreach (get_post_types(['public' => true], 'objects') as $name => $obj) {
            if ('attachment' === $name) {
                continue;
            }
            $out[$name] = isset($obj->labels->name) ? (string) $obj->labels->name : (string) $name;
        }
        return $out;
    }

    /** Compte auteur unique configuré (0 si éteint). */
    public static function configured_id(): int
    {
        return (int) self::settings()['single_author'];
    }

    /**
     * Compte auteur unique utilisable (0 si éteint, supprimé, hors du site ou
     * incapable d'écrire). Dans ces cas, WordPress garde son comportement
     * normal et l'écran de réglages signale le problème.
     */
    public static function active_id(): int
    {
        $uid = self::configured_id();
        if (!$uid) {
            return 0;
        }
        $problem = self::user_problem($uid, self::settings()['single_author_types']);
        return ('' === $problem || 'partial' === $problem) ? $uid : 0;
    }

    public static function applies_to_type(string $type): bool
    {
        return in_array($type, self::settings()['single_author_types'], true);
    }

    /**
     * Problème éventuel d'un compte : '' (aucun), 'missing' (introuvable ou
     * retiré du site), 'cannot_write' (ne peut écrire aucun des types),
     * 'partial' (peut écrire certains types seulement).
     */
    public static function user_problem(int $uid, array $types): string
    {
        $user = $uid ? get_userdata($uid) : false;
        if (!$user || (function_exists('is_multisite') && is_multisite() && !is_user_member_of_blog($uid))) {
            return 'missing';
        }
        $ok = 0;
        $types = $types ? $types : ['post'];
        foreach ($types as $type) {
            if (self::user_can_write_type($user, $type)) {
                $ok++;
            }
        }
        if (0 === $ok) {
            return 'cannot_write';
        }
        return $ok < count($types) ? 'partial' : '';
    }

    private static function user_can_write_type($user, string $type): bool
    {
        $obj = get_post_type_object($type);
        $cap = ($obj && isset($obj->cap->edit_posts)) ? $obj->cap->edit_posts : 'edit_posts';
        return user_can($user, $cap);
    }

    public static function problem_label(string $problem): string
    {
        switch ($problem) {
            case 'missing':
                return 'Le compte choisi comme auteur unique est introuvable (supprimé ou retiré du site) : WordPress garde l\'auteur habituel.';
            case 'cannot_write':
                return 'Le compte choisi comme auteur unique ne peut pas écrire de contenus (rôle Abonné ou sans rôle) : donnez-lui le rôle Auteur, Éditeur ou Administrateur.';
            case 'partial':
                return 'Le compte choisi ne peut pas écrire tous les types cochés (par exemple les pages avec le rôle Auteur) : il les signe quand même, mais ne pourra pas les modifier lui-même.';
        }
        return '';
    }

    /** Réglages exposés dans /meta/settings. */
    public static function public_settings(): array
    {
        $s       = self::settings();
        $problem = $s['single_author'] ? self::user_problem($s['single_author'], $s['single_author_types']) : '';
        $user    = $s['single_author'] ? get_userdata($s['single_author']) : false;
        return [
            'single_author'        => $s['single_author'],
            'single_author_types'  => $s['single_author_types'],
            'single_author_active' => (bool) self::active_id(),
            'single_author_name'   => $user ? self::person_name($user) : '',
            'single_author_issue'  => $problem,
        ];
    }

    /** Le compte auteur unique est supprimé ou retiré du site : réglage remis à zéro. */
    public static function on_deleted_user($user_id)
    {
        if ((int) $user_id > 0 && (int) $user_id === self::configured_id()) {
            $s                  = self::settings();
            $s['single_author'] = 0;
            update_option(self::OPT, $s, true);
            self::$settings = null;
        }
    }

    /* ═══════════════════════════ Auteur imposé ═══════════════════════════ */

    /**
     * Filtre wp_insert_post_data : impose l'auteur unique sur tout contenu
     * d'un type coché, à la création comme à l'enregistrement. Passe par
     * wp_insert_post(), donc par l'éditeur classique, Gutenberg, Enfold,
     * l'API REST, la modification rapide et les importeurs.
     *
     * Laissés tels quels : révisions et sauvegardes automatiques (elles
     * gardent la trace de qui a modifié), brouillons automatiques (pas
     * encore un contenu), corbeille, types non cochés, et tout contenu
     * quand le compte n'est pas utilisable.
     */
    public static function force_author($data, $postarr = [])
    {
        if (!is_array($data)) {
            return $data;
        }
        $uid = self::active_id();
        if (!$uid) {
            return $data;
        }
        $type   = isset($data['post_type']) ? (string) $data['post_type'] : 'post';
        $status = isset($data['post_status']) ? (string) $data['post_status'] : '';
        if ('revision' === $type || 'auto-draft' === $status || 'trash' === $status || 'inherit' === $status) {
            return $data;
        }
        if (!self::applies_to_type($type)) {
            return $data;
        }
        /**
         * Filtre gsb_single_author_apply : false pour laisser un contenu à son
         * auteur (par exemple pendant un import précis).
         */
        if (!apply_filters('gsb_single_author_apply', true, $data, $postarr)) {
            return $data;
        }
        $data['post_author'] = $uid;
        return $data;
    }

    /**
     * Auteur à publier pour un contenu : l'auteur unique quand il s'applique
     * au type du contenu, sinon l'auteur enregistré.
     */
    public static function author_id_for($post): int
    {
        if (!$post instanceof WP_Post) {
            return 0;
        }
        $uid = self::active_id();
        if ($uid && self::applies_to_type($post->post_type)) {
            return $uid;
        }
        return (int) $post->post_author;
    }

    /* ═══════════════════════════ Réattribution ═══════════════════════════ */

    /** Statuts réattribués : tout contenu réel, hors corbeille et brouillons automatiques. */
    public static function reassign_statuses(): array
    {
        return ['publish', 'future', 'draft', 'pending', 'private'];
    }

    /**
     * Contenus des types cochés dont l'auteur n'est pas l'auteur unique.
     * Retourne [[id, type, ancien auteur], ...].
     */
    public static function reassign_candidates(int $uid, array $types): array
    {
        global $wpdb;
        if (!$uid || !$types) {
            return [];
        }
        $statuses = self::reassign_statuses();
        $tp       = implode(', ', array_fill(0, count($types), '%s'));
        $sp       = implode(', ', array_fill(0, count($statuses), '%s'));
        $sql      = "SELECT ID, post_type, post_author FROM {$wpdb->posts}
                     WHERE post_type IN ($tp) AND post_status IN ($sp) AND post_author <> %d
                     ORDER BY ID ASC";
        $rows     = $wpdb->get_results($wpdb->prepare($sql, array_merge($types, $statuses, [$uid])), ARRAY_A);
        $out      = [];
        foreach ((array) $rows as $r) {
            $out[] = [(int) $r['ID'], (string) $r['post_type'], (int) $r['post_author']];
        }
        return $out;
    }

    /**
     * Réattribue les contenus existants à l'auteur unique.
     *
     * Sans $confirm, rien n'est écrit : le retour donne ce qui changerait.
     * Avec $confirm, post_author est mis à jour directement en base (comme le
     * fait WordPress quand on supprime un compte en réattribuant ses
     * contenus) : pas de révision, date de modification inchangée, aucun
     * filtre d'enregistrement déclenché, donc les données d'Enfold
     * (_aviaLayoutBuilderCleanData) ne sont pas touchées. Chaque contenu
     * modifié est inscrit au journal avec son ancien auteur.
     *
     * @return array|WP_Error
     */
    public static function reassign(bool $confirm)
    {
        global $wpdb;
        $s   = self::settings();
        $uid = self::active_id();
        if (!$uid) {
            $issue = $s['single_author'] ? self::user_problem($s['single_author'], $s['single_author_types']) : '';
            return new WP_Error('graphin_no_author', $issue ? self::problem_label($issue) : 'Choisir d\'abord un auteur unique.', ['status' => 409]);
        }
        $types      = $s['single_author_types'];
        $candidates = self::reassign_candidates($uid, $types);
        $by_type    = [];
        foreach ($candidates as $c) {
            $by_type[$c[1]] = ($by_type[$c[1]] ?? 0) + 1;
        }
        $report = [
            'dry_run' => !$confirm,
            'author'  => $uid,
            'types'   => $types,
            'count'   => count($candidates),
            'by_type' => $by_type,
        ];
        if (!$confirm || !$candidates) {
            $report['changed'] = 0;
            return $report;
        }

        $run = [
            'id'      => gmdate('Ymd-His') . '-' . substr(md5(wp_json_encode($candidates) . microtime()), 0, 6),
            'time'    => current_time('mysql', true),
            'by'      => (int) get_current_user_id(),
            'author'  => $uid,
            'items'   => [],
            'undone'  => '',
        ];
        $changed = 0;
        foreach (array_chunk($candidates, 200) as $chunk) {
            foreach ($chunk as $c) {
                $ok = $wpdb->update($wpdb->posts, ['post_author' => $uid], ['ID' => $c[0]], ['%d'], ['%d']);
                if (false !== $ok) {
                    $run['items'][] = [$c[0], $c[2]];
                    $changed++;
                    clean_post_cache($c[0]);
                }
            }
        }
        self::journal_add($run);
        $report['changed'] = $changed;
        $report['run']     = $run['id'];
        return $report;
    }

    /**
     * Retour arrière d'une réattribution : chaque contenu du journal retrouve
     * son ancien auteur, sauf s'il a changé d'auteur depuis (il est alors
     * laissé tel quel et compté dans « skipped »). Penser à éteindre l'auteur
     * unique avant, sinon le prochain enregistrement réimposera l'auteur.
     *
     * @return array|WP_Error
     */
    public static function undo(string $run_id)
    {
        global $wpdb;
        $journal = self::journal();
        $index   = null;
        foreach ($journal as $i => $run) {
            if (($run['id'] ?? '') === $run_id) {
                $index = $i;
                break;
            }
        }
        if (null === $index) {
            return new WP_Error('graphin_not_found', 'Réattribution introuvable dans le journal.', ['status' => 404]);
        }
        $run = $journal[$index];
        if ('' !== (string) ($run['undone'] ?? '')) {
            return new WP_Error('graphin_already_undone', 'Cette réattribution a déjà été annulée.', ['status' => 409]);
        }
        $restored = 0;
        $skipped  = 0;
        foreach ((array) $run['items'] as $item) {
            $pid = (int) $item[0];
            $old = (int) $item[1];
            $cur = (int) $wpdb->get_var($wpdb->prepare("SELECT post_author FROM {$wpdb->posts} WHERE ID = %d", $pid));
            if ($cur !== (int) $run['author']) {
                $skipped++;
                continue;
            }
            if (false !== $wpdb->update($wpdb->posts, ['post_author' => $old], ['ID' => $pid], ['%d'], ['%d'])) {
                clean_post_cache($pid);
                $restored++;
            }
        }
        $journal[$index]['undone'] = current_time('mysql', true);
        update_option(self::OPT_JOURNAL, $journal, false);
        return ['run' => $run_id, 'restored' => $restored, 'skipped' => $skipped, 'single_author_active' => (bool) self::active_id()];
    }

    public static function journal(): array
    {
        $j = get_option(self::OPT_JOURNAL, []);
        return is_array($j) ? array_values($j) : [];
    }

    /** Résumé du journal (sans la liste des contenus). */
    public static function journal_summary(): array
    {
        $out = [];
        foreach (self::journal() as $run) {
            $out[] = [
                'id'     => (string) ($run['id'] ?? ''),
                'time'   => (string) ($run['time'] ?? ''),
                'by'     => (int) ($run['by'] ?? 0),
                'author' => (int) ($run['author'] ?? 0),
                'count'  => count((array) ($run['items'] ?? [])),
                'undone' => (string) ($run['undone'] ?? ''),
            ];
        }
        return $out;
    }

    private static function journal_add(array $run)
    {
        $journal   = self::journal();
        array_unshift($journal, $run);
        $journal = array_slice($journal, 0, self::JOURNAL_MAX);
        update_option(self::OPT_JOURNAL, $journal, false);
    }

    /* ═══════════════════════════ Nœud Person ═══════════════════════════ */

    /**
     * Nom publiable d'un compte : nom affiché, sinon prénom et nom. Un nom qui
     * reprend l'identifiant de connexion ou une adresse e-mail est écarté.
     * Rend '' si aucun nom ne convient.
     */
    public static function person_name($user): string
    {
        if (!$user instanceof WP_User) {
            return '';
        }
        $hidden = [strtolower((string) $user->user_login), strtolower((string) $user->user_nicename)];
        foreach ([$user->display_name, $user->first_name . ' ' . $user->last_name] as $name) {
            $name = GSB_Meta::clean_text((string) $name, 1000);
            if ('' !== $name && !is_email($name) && !in_array(strtolower($name), $hidden, true)) {
                return $name;
            }
        }
        return '';
    }

    /** @id stable du nœud Person (même calcul que Yoast, inchangé depuis la 0.9.0). */
    public static function person_id($user): string
    {
        return home_url('/') . '#/schema/person/' . wp_hash($user->user_login . $user->ID);
    }

    /**
     * Nœud Person d'un compte, ou null sans nom publiable.
     *
     * $enriched : ajoute worksFor (lien vers l'Organization). Les champs du
     * profil (fonction, domaines, image, profils, page de présentation) sont
     * publiés dès qu'ils sont remplis ; un champ vide n'est jamais émis.
     *
     * url : la page de présentation si elle est publiée et indexable, sinon
     * la page auteur seulement si les pages auteurs sont indexables, sinon
     * rien.
     */
    public static function person_node(int $user_id, string $org_id, bool $enriched, bool $author_noindex): ?array
    {
        $user = $user_id ? get_userdata($user_id) : false;
        $name = $user ? self::person_name($user) : '';
        if ('' === $name) {
            return null;
        }
        $pid    = self::person_id($user);
        $person = ['@type' => 'Person', '@id' => $pid, 'name' => $name];

        $bio = GSB_Meta::clean_text((string) $user->description, 1000);
        if ('' !== $bio) {
            $person['description'] = $bio;
        }

        $image = self::profile_image($user->ID);
        if ($image) {
            $person['image'] = [
                '@type'      => 'ImageObject',
                '@id'        => home_url('/') . '#/schema/person/image/' . wp_hash($user->user_login . $user->ID),
                'url'        => $image[0],
                'contentUrl' => $image[0],
                'caption'    => $name,
            ];
            if ($image[1] && $image[2]) {
                $person['image']['width']  = $image[1];
                $person['image']['height'] = $image[2];
            }
        }

        $same_as = self::same_as($user);
        if ($same_as) {
            $person['sameAs'] = $same_as;
        }

        $url = self::about_url($user->ID);
        if ('' === $url && !$author_noindex) {
            $url = (string) get_author_posts_url($user->ID);
        }
        if ('' !== $url) {
            $person['url'] = $url;
        }

        $job = GSB_Meta::clean_text((string) get_user_meta($user->ID, self::META_JOB, true), self::FIELD_MAX);
        if ('' !== $job) {
            $person['jobTitle'] = $job;
        }
        $knows = self::list_meta($user->ID, self::META_KNOWS);
        if ($knows) {
            $person['knowsAbout'] = $knows;
        }

        if ($enriched && '' !== $org_id) {
            $person['worksFor'] = ['@id' => $org_id];
        }
        return $person;
    }

    /** Profils publics : ceux du profil Graph'in, puis le site web du compte s'il est externe. Sans doublon. */
    public static function same_as($user): array
    {
        $own  = self::bare_host(home_url('/'));
        $urls = self::list_meta($user->ID, self::META_SAME_AS);
        $site = esc_url_raw((string) $user->user_url);
        if ('' !== $site) {
            $urls[] = $site;
        }
        $out  = [];
        $seen = [];
        foreach ($urls as $u) {
            $u = esc_url_raw($u, ['http', 'https']);
            if ('' === $u || self::bare_host($u) === $own) {
                continue;
            }
            $k = strtolower(untrailingslashit($u));
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[]    = $u;
        }
        return $out;
    }

    private static function bare_host(string $url): string
    {
        $h = (string) wp_parse_url($url, PHP_URL_HOST);
        return (string) preg_replace('/^www\./', '', strtolower($h));
    }

    /** Image du profil : [url, largeur, hauteur] ou []. */
    public static function profile_image(int $user_id): array
    {
        $ref = trim((string) get_user_meta($user_id, self::META_IMAGE, true));
        if ('' === $ref) {
            return [];
        }
        if (ctype_digit($ref)) {
            $id = (int) $ref;
            if ($id && wp_attachment_is_image($id)) {
                $src = wp_get_attachment_image_src($id, 'full');
                if ($src) {
                    return [(string) $src[0], (int) $src[1], (int) $src[2]];
                }
            }
            return [];
        }
        $url = esc_url_raw($ref, ['http', 'https']);
        return '' !== $url ? [$url, 0, 0] : [];
    }

    /** Adresse de la page de présentation si elle est publiée, publique et indexable ; '' sinon. */
    public static function about_url(int $user_id): string
    {
        $pid = self::about_page_id($user_id);
        return $pid ? (string) get_permalink($pid) : '';
    }

    public static function about_page_id(int $user_id): int
    {
        $pid  = (int) get_user_meta($user_id, self::META_ABOUT, true);
        $post = $pid ? get_post($pid) : null;
        if (!$post || 'publish' !== $post->post_status || '' !== (string) $post->post_password) {
            return 0;
        }
        if (class_exists('GSB_Noindex') && GSB_Noindex::is_noindexed($pid)) {
            return 0;
        }
        return $pid;
    }

    /** Liste rangée dans une méta (une valeur par ligne). */
    public static function list_meta(int $user_id, string $key): array
    {
        $raw = (string) get_user_meta($user_id, $key, true);
        if ('' === trim($raw)) {
            return [];
        }
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = GSB_Meta::clean_text($line, self::FIELD_MAX);
            if ('' !== $line && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        return $out;
    }

    /* ═══════════════════════════ Écran du compte ═══════════════════════════ */

    public static function enqueue_profile($hook)
    {
        if (in_array($hook, ['profile.php', 'user-edit.php'], true)) {
            wp_enqueue_media();
        }
    }

    /** Valeurs du profil telles que saisies (pour l'écran et l'API). */
    public static function profile_values(int $user_id): array
    {
        return [
            'job_title'   => (string) get_user_meta($user_id, self::META_JOB, true),
            'knows_about' => self::list_meta($user_id, self::META_KNOWS),
            'image'       => (string) get_user_meta($user_id, self::META_IMAGE, true),
            'same_as'     => self::list_meta($user_id, self::META_SAME_AS),
            'about_page'  => (int) get_user_meta($user_id, self::META_ABOUT, true),
        ];
    }

    /**
     * Enregistre les champs du profil. Clé absente : inchangée ; valeur vide :
     * effacée. Les listes acceptent un tableau ou un texte (une valeur par
     * ligne ou séparées par des virgules).
     */
    public static function save_profile(int $user_id, array $values): array
    {
        if (array_key_exists('job_title', $values)) {
            self::update_or_delete($user_id, self::META_JOB, GSB_Meta::clean_text((string) $values['job_title'], self::FIELD_MAX));
        }
        if (array_key_exists('knows_about', $values)) {
            $list = self::to_list($values['knows_about'], true);
            self::update_or_delete($user_id, self::META_KNOWS, implode("\n", array_slice($list, 0, self::KNOWS_MAX)));
        }
        if (array_key_exists('same_as', $values)) {
            $urls = [];
            foreach (self::to_list($values['same_as'], false) as $u) {
                $u = esc_url_raw($u, ['http', 'https']);
                if ('' !== $u) {
                    $urls[] = $u;
                }
            }
            self::update_or_delete($user_id, self::META_SAME_AS, implode("\n", array_slice(array_values(array_unique($urls)), 0, self::SAME_AS_MAX)));
        }
        if (array_key_exists('image', $values)) {
            $ref = trim((string) $values['image']);
            if (ctype_digit($ref)) {
                $ref = ((int) $ref && wp_attachment_is_image((int) $ref)) ? (string) (int) $ref : '';
            } else {
                $ref = esc_url_raw($ref, ['http', 'https']);
            }
            self::update_or_delete($user_id, self::META_IMAGE, $ref);
        }
        if (array_key_exists('about_page', $values)) {
            $pid  = (int) $values['about_page'];
            $post = $pid ? get_post($pid) : null;
            self::update_or_delete($user_id, self::META_ABOUT, ($post && in_array($post->post_type, array_keys(self::eligible_types()), true)) ? (string) $pid : '');
        }
        return self::profile_values($user_id);
    }

    private static function to_list($value, bool $split_commas): array
    {
        if (is_array($value)) {
            $parts = $value;
        } else {
            $parts = preg_split($split_commas ? '/\r\n|\r|\n|,|;/' : '/\r\n|\r|\n|\s+/', (string) $value);
        }
        $out = [];
        foreach ((array) $parts as $p) {
            $p = trim((string) $p);
            if ('' !== $p) {
                $out[] = $p;
            }
        }
        return $out;
    }

    private static function update_or_delete(int $user_id, string $key, string $value)
    {
        if ('' === $value) {
            delete_user_meta($user_id, $key);
        } else {
            update_user_meta($user_id, $key, $value);
        }
    }

    public static function render_profile_fields($user)
    {
        if (!$user instanceof WP_User || !current_user_can('edit_user', $user->ID)) {
            return;
        }
        $v     = self::profile_values($user->ID);
        $img   = self::profile_image($user->ID);
        $pages = get_pages(['post_status' => 'publish', 'sort_column' => 'post_title']);
        wp_nonce_field(self::NONCE_PROFILE, 'gsb_person_nonce');
        ?>
        <h2 id="gsb-person">Profil public (données structurées Graph'in)</h2>
        <p class="description">Ces champs décrivent l'auteur dans le graphe Schema (nœud Person) publié par Graph'in SEO Bridge. Un champ vide n'est pas publié. La biographie vient du champ « Renseignements biographiques » ci-dessus.</p>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="gsb_person_job">Fonction</label></th>
                <td><input type="text" class="regular-text" id="gsb_person_job" name="gsb_person_job" maxlength="<?php echo (int) self::FIELD_MAX; ?>" value="<?php echo esc_attr($v['job_title']); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="gsb_person_knows">Domaines d'expertise</label></th>
                <td><textarea class="large-text" rows="4" id="gsb_person_knows" name="gsb_person_knows"><?php echo esc_textarea(implode("\n", $v['knows_about'])); ?></textarea>
                    <p class="description">Un domaine par ligne.</p></td>
            </tr>
            <tr>
                <th scope="row">Image</th>
                <td>
                    <input type="hidden" id="gsb_person_image" name="gsb_person_image" value="<?php echo esc_attr($v['image']); ?>">
                    <div id="gsb_person_image_preview"><?php if ($img) : ?><img src="<?php echo esc_url($img[0]); ?>" alt="" style="max-width:150px;height:auto;display:block;margin:0 0 6px"><?php endif; ?></div>
                    <button type="button" class="button" id="gsb_person_image_pick">Choisir une image</button>
                    <button type="button" class="button-link-delete" id="gsb_person_image_clear" style="margin-left:8px;<?php echo $img ? '' : 'display:none;'; ?>">Retirer</button>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="gsb_person_same_as">Profils publics</label></th>
                <td><textarea class="large-text" rows="3" id="gsb_person_same_as" name="gsb_person_same_as"><?php echo esc_textarea(implode("\n", $v['same_as'])); ?></textarea>
                    <p class="description">Une adresse par ligne (Instagram, LinkedIn…). Le site web du compte s'y ajoute s'il est externe.</p></td>
            </tr>
            <tr>
                <th scope="row"><label for="gsb_person_about">Page de présentation</label></th>
                <td><select id="gsb_person_about" name="gsb_person_about">
                        <option value="0">Aucune</option>
                        <?php foreach ((array) $pages as $p) : ?>
                            <option value="<?php echo (int) $p->ID; ?>" <?php selected($v['about_page'], (int) $p->ID); ?>><?php echo esc_html(get_the_title($p)); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description">Adresse publiée pour l'auteur. Sans page de présentation indexable, aucune adresse n'est publiée quand les pages auteurs sont en noindex.</p></td>
            </tr>
        </table>
        <script>
        jQuery(function ($) {
            var frame;
            $('#gsb_person_image_pick').on('click', function (e) {
                e.preventDefault();
                if (!frame) {
                    frame = wp.media({ title: 'Image de l\'auteur', button: { text: 'Utiliser cette image' }, library: { type: 'image' }, multiple: false });
                    frame.on('select', function () {
                        var att = frame.state().get('selection').first().toJSON();
                        var url = (att.sizes && att.sizes.thumbnail) ? att.sizes.thumbnail.url : att.url;
                        $('#gsb_person_image').val(att.id);
                        $('#gsb_person_image_preview').html($('<img>', { src: url, alt: '', css: { maxWidth: '150px', height: 'auto', display: 'block', margin: '0 0 6px' } }));
                        $('#gsb_person_image_clear').show();
                    });
                }
                frame.open();
            });
            $('#gsb_person_image_clear').on('click', function (e) {
                e.preventDefault();
                $('#gsb_person_image').val('');
                $('#gsb_person_image_preview').empty();
                $(this).hide();
            });
        });
        </script>
        <?php
    }

    public static function save_profile_fields($user_id)
    {
        $user_id = (int) $user_id;
        if (!isset($_POST['gsb_person_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['gsb_person_nonce'])), self::NONCE_PROFILE)
            || !current_user_can('edit_user', $user_id)) {
            return;
        }
        self::save_profile($user_id, [
            'job_title'   => isset($_POST['gsb_person_job']) ? wp_unslash($_POST['gsb_person_job']) : '',
            'knows_about' => isset($_POST['gsb_person_knows']) ? wp_unslash($_POST['gsb_person_knows']) : '',
            'image'       => isset($_POST['gsb_person_image']) ? wp_unslash($_POST['gsb_person_image']) : '',
            'same_as'     => isset($_POST['gsb_person_same_as']) ? wp_unslash($_POST['gsb_person_same_as']) : '',
            'about_page'  => isset($_POST['gsb_person_about']) ? (int) $_POST['gsb_person_about'] : 0,
        ]);
    }
}
