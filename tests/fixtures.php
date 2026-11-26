<?php
/**
 * Site de test commun : comptes, contenus, réglages. Utilisé par run.php et
 * par snapshot.php (comparaison avec la version précédente).
 */

function t_site(array $standalone = ['enabled' => true, 'author_noindex' => true])
{
    t_reset();
    update_option('graphin_seo_meta', $standalone + ['separator' => '-', 'attachment_redirect' => true]);
    update_option('graphin_seo_meta_keys_migrated', '1');
    t_user(['ID' => 1, 'user_login' => 'admin7349', 'display_name' => 'admin7349'], ['edit_posts', 'edit_pages', 'edit_others_posts', 'manage_options', 'edit_users']);
    t_user(['ID' => 2, 'user_login' => 'graphin', 'display_name' => 'Graphin', 'user_url' => 'https://www.graph-in.fr'], ['edit_posts', 'edit_pages', 'edit_others_posts', 'manage_options', 'edit_users']);
    t_user(['ID' => 3, 'user_login' => 'melanie', 'display_name' => 'Mélanie Bottineau', 'description' => 'Assistante.', 'user_url' => 'https://www.instagram.com/exemple'], ['edit_posts', 'edit_pages', 'edit_others_posts']);
    t_user(['ID' => 4, 'user_login' => 'brice', 'display_name' => 'Brice Edubois', 'description' => 'Expert en charpente, menuiserie, agencement, isolation thermique et escaliers.'], ['edit_posts']);
    t_user(['ID' => 5, 'user_login' => 'abonne', 'display_name' => 'Abonné'], []);
    t_post(['ID' => 10, 'post_type' => 'page', 'post_title' => 'Accueil', 'post_author' => 3, 'post_name' => 'accueil']);
    t_post(['ID' => 11, 'post_type' => 'page', 'post_title' => 'Escaliers', 'post_author' => 3, 'post_name' => 'escaliers', 'post_content' => '[av_textblock]Escaliers sur mesure.[/av_textblock]']);
    t_post(['ID' => 12, 'post_type' => 'post', 'post_title' => 'Isoler sa charpente', 'post_author' => 2, 'post_name' => 'isoler-sa-charpente', 'post_content' => 'Texte de l\'article.']);
    t_post(['ID' => 13, 'post_type' => 'post', 'post_title' => 'Article de Mélanie', 'post_author' => 3, 'post_name' => 'article-melanie']);
    t_post(['ID' => 14, 'post_type' => 'page', 'post_title' => 'Brice Edubois', 'post_author' => 3, 'post_name' => 'brice-edubois']);
    t_post(['ID' => 15, 'post_type' => 'portfolio', 'post_title' => 'Réalisation', 'post_author' => 3, 'post_name' => 'realisation']);
    t_post(['ID' => 16, 'post_type' => 'page', 'post_title' => 'Brouillon', 'post_author' => 1, 'post_status' => 'draft', 'post_name' => 'brouillon']);
    t_post(['ID' => 17, 'post_type' => 'page', 'post_title' => 'Corbeille', 'post_author' => 1, 'post_status' => 'trash', 'post_name' => 'corbeille']);
    t_post(['ID' => 18, 'post_type' => 'revision', 'post_title' => 'Révision', 'post_author' => 1, 'post_status' => 'inherit', 'post_parent' => 11]);
    update_option('page_on_front', 10);
    $GLOBALS['T']['attach'][50] = ['https://example-brisset.test/wp-content/uploads/escalier.jpg', 1200, 800];
    $GLOBALS['T']['attach'][51] = ['https://example-brisset.test/wp-content/uploads/brice.jpg', 600, 600];
    $GLOBALS['T']['thumbs'][12] = 50;
    $GLOBALS['T']['terms'][12]  = ['category' => [(object) ['slug' => 'isolation', 'name' => 'Isolation']], 'post_tag' => false];
}

/** Rend le head de la vue courante et rend les blocs JSON-LD décodés. */
function t_head(): array
{
    if (class_exists('GSB_Faq') && method_exists('GSB_Faq', 'reset_request_state')) {
        GSB_Faq::reset_request_state();
        GSB_Jsonld::reset_request_state();
        GSB_Standalone::reset_request_state();
    }
    $ref = new ReflectionClass('GSB_Standalone');
    foreach (['settings' => null, 'cache' => []] as $prop => $val) {
        if ($ref->hasProperty($prop)) {
            $p = $ref->getProperty($prop);
            $p->setAccessible(true);
            $p->setValue(null, $val);
        }
    }
    if (class_exists('GSB_Author')) {
        $p = (new ReflectionClass('GSB_Author'))->getProperty('settings');
        $p->setAccessible(true);
        $p->setValue(null, null);
    }
    /* Ordre du head : graphe du mode autonome (priorité 2), puis blocs JSON-LD (priorité 5). */
    ob_start();
    if (GSB_Standalone::active()) {
        GSB_Standalone::print_head();
    }
    GSB_Jsonld::print_head();
    $html = ob_get_clean();
    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m);
    return ['html' => $html, 'blocks' => array_map(static function ($j) {
        return json_decode($j, true);
    }, $m[1])];
}

/** Tous les nœuds JSON-LD d'un rendu (graphe éclaté). */
function t_nodes(array $head): array
{
    $out = [];
    foreach ($head['blocks'] as $b) {
        if (isset($b['@graph'])) {
            foreach ($b['@graph'] as $n) {
                $out[] = $n;
            }
        } else {
            $out[] = $b;
        }
    }
    return $out;
}

function t_of_type(array $nodes, string $type): array
{
    return array_values(array_filter($nodes, static function ($n) use ($type) {
        return in_array($type, (array) ($n['@type'] ?? []), true);
    }));
}
