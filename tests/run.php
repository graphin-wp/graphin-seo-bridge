<?php
/**
 * Tests de Graph'in SEO Bridge 0.10.0 (auteur unique, Person, FAQ, hôte,
 * contrôle JSON-LD). Usage : php tests/run.php
 * Sortie : une ligne par test, code de retour 1 si un test échoue.
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fixtures.php';

t_site();
$GLOBALS['T']['is_admin'] = true;
require dirname(__DIR__) . '/graphin-seo-bridge.php';
do_action('plugins_loaded');

$GLOBALS['T_results'] = ['ok' => 0, 'ko' => 0];
function check($label, $cond, $detail = '')
{
    if ($cond) {
        $GLOBALS['T_results']['ok']++;
        echo "  ok   $label\n";
    } else {
        $GLOBALS['T_results']['ko']++;
        echo "  ÉCHEC $label" . ('' !== $detail ? ' : ' . $detail : '') . "\n";
    }
}
function section($t)
{
    echo "\n== $t ==\n";
}
function settings_reset()
{
    foreach (['GSB_Author' => 'settings', 'GSB_Standalone' => 'settings'] as $c => $p) {
        $r = (new ReflectionClass($c))->getProperty($p);
        $r->setAccessible(true);
        $r->setValue(null, null);
    }
}
function author_on($uid = 4, $types = ['post', 'page'])
{
    settings_reset();
    $r = GSB_Author::save_settings(['single_author' => $uid, 'single_author_types' => $types]);
    settings_reset();
    return $r;
}
/** Parcourt un graphe : rend les chemins des valeurs vides (chaîne vide, tableau vide, null). */
function empty_values($node, $path = '')
{
    $out = [];
    foreach ((array) $node as $k => $v) {
        if (is_array($v)) {
            if ([] === $v) {
                $out[] = $path . '/' . $k;
            }
            $out = array_merge($out, empty_values($v, $path . '/' . $k));
        } elseif ('' === $v || null === $v) {
            $out[] = $path . '/' . $k;
        }
    }
    return $out;
}
/** Tous les @id et url (hors fichiers des ImageObject) d'un graphe. */
function ids_and_urls($node, $type = '')
{
    $out  = [];
    $type = isset($node['@type']) && is_string($node['@type']) ? $node['@type'] : $type;
    foreach ((array) $node as $k => $v) {
        if (is_array($v)) {
            $out = array_merge($out, ids_and_urls($v, is_int($k) ? '' : $type));
        } elseif ('@id' === $k || 'item' === $k || ('url' === $k && 'ImageObject' !== $type)) {
            $out[] = (string) $v;
        }
    }
    return $out;
}
/** Échoue si un @id ou url du graphe sort avec un autre hôte que home_url. */
function assert_same_host(array $head, $label)
{
    $host = parse_url(home_url('/'), PHP_URL_HOST);
    $bad  = [];
    foreach ($head['blocks'] as $b) {
        if (isset($b['@graph'])) {
            foreach (ids_and_urls($b['@graph']) as $u) {
                if (preg_match('#^https?://#', $u) && parse_url($u, PHP_URL_HOST) !== $host && preg_replace('/^www\./', '', (string) parse_url($u, PHP_URL_HOST)) === preg_replace('/^www\./', '', $host)) {
                    $bad[] = $u;
                }
                if (0 === strpos($u, 'http') && preg_replace('/^www\./', '', (string) parse_url($u, PHP_URL_HOST)) === preg_replace('/^www\./', '', $host) && 0 !== strpos($u, home_url('/'))) {
                    $bad[] = $u;
                }
            }
        }
    }
    check($label, !$bad, implode(', ', array_unique($bad)));
}

/* ═══════════════════════════════════════════════════════════════ */
section('Auteur unique : réglage');

t_site();
settings_reset();
check('éteint par défaut', 0 === GSB_Author::active_id() && false === GSB_Author::public_settings()['single_author_active']);
$data = GSB_Author::force_author(['post_type' => 'page', 'post_status' => 'publish', 'post_author' => 3], []);
check('éteint : wp_insert_post_data inchangé', 3 === $data['post_author']);

$r = author_on(5);
check('compte abonné refusé', is_wp_error($r) && 'graphin_bad_author' === $r->get_error_code());
$r = author_on(99);
check('compte inexistant refusé', is_wp_error($r));
check('après refus, toujours éteint', 0 === GSB_Author::active_id());

$r = author_on(4, ['post', 'page', 'attachment', 'inconnu']);
check('compte auteur accepté', is_array($r) && 4 === $r['single_author']);
check('types inconnus et fichiers joints écartés', ['post', 'page'] === GSB_Author::settings()['single_author_types'], json_encode(GSB_Author::settings()['single_author_types']));
check('rôle Auteur sur les pages : signalé « partial » mais actif', 'partial' === $r['single_author_issue'] && 4 === GSB_Author::active_id());

section('Auteur unique : contenus créés ou enregistrés');
$cases = [
    ['nouvelle page (éditeur / Enfold)', ['post_type' => 'page', 'post_status' => 'publish', 'post_author' => 3], 4],
    ['nouvel article par l\'API REST', ['post_type' => 'post', 'post_status' => 'draft', 'post_author' => 2], 4],
    ['article en attente', ['post_type' => 'post', 'post_status' => 'pending', 'post_author' => 1], 4],
    ['programmé', ['post_type' => 'post', 'post_status' => 'future', 'post_author' => 1], 4],
    ['révision : laissée', ['post_type' => 'revision', 'post_status' => 'inherit', 'post_author' => 3], 3],
    ['brouillon automatique : laissé', ['post_type' => 'page', 'post_status' => 'auto-draft', 'post_author' => 3], 3],
    ['corbeille : laissée', ['post_type' => 'page', 'post_status' => 'trash', 'post_author' => 3], 3],
    ['type non coché (portfolio) : laissé', ['post_type' => 'portfolio', 'post_status' => 'publish', 'post_author' => 3], 3],
    ['fichier joint : laissé', ['post_type' => 'attachment', 'post_status' => 'inherit', 'post_author' => 3], 3],
];
foreach ($cases as [$label, $in, $expected]) {
    $out = apply_filters('wp_insert_post_data', $in, []);
    check($label, $expected === (int) $out['post_author'], 'auteur ' . $out['post_author']);
}
define('WP_IMPORTING', true);
$out = apply_filters('wp_insert_post_data', ['post_type' => 'post', 'post_status' => 'publish', 'post_author' => 3], []);
check('importeur (WP_IMPORTING) : auteur unique imposé aussi', 4 === (int) $out['post_author']);
add_filter('gsb_single_author_apply', '__return_false');
$out = apply_filters('wp_insert_post_data', ['post_type' => 'post', 'post_status' => 'publish', 'post_author' => 3], []);
check('filtre gsb_single_author_apply à false : auteur laissé', 3 === (int) $out['post_author']);
unset($GLOBALS['T_hooks']['gsb_single_author_apply']);

/* Compte devenu abonné après coup. */
$GLOBALS['T']['caps'][4] = [];
settings_reset();
$out = apply_filters('wp_insert_post_data', ['post_type' => 'post', 'post_status' => 'publish', 'post_author' => 3], []);
check('compte rétrogradé abonné : plus imposé, problème signalé', 3 === (int) $out['post_author'] && 'cannot_write' === GSB_Author::public_settings()['single_author_issue']);
$GLOBALS['T']['caps'][4] = ['edit_posts'];
/* Compte supprimé. */
do_action('deleted_user', 4);
settings_reset();
check('compte supprimé : réglage remis à zéro', 0 === GSB_Author::configured_id());

section('Auteur unique : réattribution des contenus existants');
t_site();
author_on(4);
$dry = GSB_Author::reassign(false);
check('aperçu sans écriture', true === $dry['dry_run'] && 0 === $dry['changed'] && 3 === (int) get_post(11)->post_author);
/* Contenus visés : pages 10, 11, 14, 16 (brouillon), articles 12, 13. Laissés : 15 (portfolio), 17 (corbeille), 18 (révision). */
check('aperçu : 6 contenus (4 pages, 2 articles)', 6 === $dry['count'] && ['page' => 4, 'post' => 2] == $dry['by_type'], json_encode($dry));
$GLOBALS['T']['current'] = 1;
$run = GSB_Author::reassign(true);
check('réattribution appliquée', 6 === $run['changed'] && !empty($run['run']));
$authors = [];
foreach ([10, 11, 12, 13, 14, 15, 16, 17, 18] as $id) {
    $authors[$id] = (int) get_post($id)->post_author;
}
check('contenus visés passés à Brice', 4 === $authors[10] && 4 === $authors[11] && 4 === $authors[12] && 4 === $authors[13] && 4 === $authors[14] && 4 === $authors[16], json_encode($authors));
check('portfolio, corbeille et révision laissés', 3 === $authors[15] && 1 === $authors[17] && 1 === $authors[18], json_encode($authors));
$j = GSB_Author::journal_summary();
check('journal : une entrée de 6 contenus', 1 === count($j) && 6 === $j[0]['count'] && 1 === $j[0]['by']);
check('nouvel appel : plus rien à faire', 0 === GSB_Author::reassign(true)['count'] && 1 === count(GSB_Author::journal()));
/* Un contenu change d'auteur à la main après la réattribution. */
$GLOBALS['wpdb']->update('wp_posts', ['post_author' => 2], ['ID' => 13]);
$undo = GSB_Author::undo($run['run']);
check('retour arrière : 5 rendus, 1 laissé (changé depuis)', 5 === $undo['restored'] && 1 === $undo['skipped'], json_encode($undo));
check('anciens auteurs retrouvés', 3 === (int) get_post(10)->post_author && 2 === (int) get_post(12)->post_author && 1 === (int) get_post(16)->post_author && 2 === (int) get_post(13)->post_author);
check('retour arrière impossible deux fois', is_wp_error(GSB_Author::undo($run['run'])));
check('identifiant inconnu refusé', is_wp_error(GSB_Author::undo('inconnu')));
settings_reset();
update_option('graphin_seo_author', ['single_author' => 0]);
settings_reset();
check('réattribution refusée si éteint', is_wp_error(GSB_Author::reassign(true)));
/* Journal limité aux 5 dernières réattributions. */
author_on(4);
for ($i = 0; $i < 7; $i++) {
    $GLOBALS['wpdb']->update('wp_posts', ['post_author' => 3], ['ID' => 11]);
    GSB_Author::reassign(true);
}
check('journal limité à 5 entrées', 5 === count(GSB_Author::journal()));

section('REST : droits');
t_site();
$req = new WP_REST_Request('POST');
$GLOBALS['T']['current'] = 3; /* Mélanie : éditrice (edit_others_posts), pas administratrice */
check('éditrice : routes habituelles autorisées', GSB_Helpers::check_auth($req));
check('éditrice : réattribution refusée', !GSB_Helpers::check_admin_auth($req));
$req->set_param('single_author', 4);
$res = GSB_Rest::standalone_settings_set($req);
check('éditrice : réglage auteur unique refusé (403)', is_wp_error($res) && 403 === $res->data['status']);
$GLOBALS['T']['current'] = 1;
$res = GSB_Rest::standalone_settings_set($req);
check('administrateur : réglage accepté et rendu dans /meta/settings', is_array($res) && 4 === $res['single_author'] && isset($res['jsonld_check']) && isset($res['enabled']));
$GLOBALS['T']['current'] = 0;
$req2 = new WP_REST_Request('POST');
check('anonyme sans clé : refusé', !GSB_Helpers::check_admin_auth($req2) && !GSB_Helpers::check_auth($req2));
GSB_Helpers::store_key(str_repeat('a', 64));
$req2->set_header('X-Graphin-Key', str_repeat('a', 64));
check('clé X-Graphin-Key : acceptée', GSB_Helpers::check_admin_auth($req2));
$req2->set_header('X-Graphin-Key', str_repeat('b', 64));
check('mauvaise clé : refusée', !GSB_Helpers::check_admin_auth($req2));
$preq = new WP_REST_Request('GET');
$preq['id'] = 4;
$GLOBALS['T']['current'] = 3;
check('profil d\'un autre compte : refusé sans edit_user', !GSB_Rest::can_edit_profile($preq));
$GLOBALS['T']['current'] = 4;
check('son propre profil : autorisé', GSB_Rest::can_edit_profile($preq));
do_action('rest_api_init');
check('routes enregistrées', isset($GLOBALS['T_routes']['/author/reassign'], $GLOBALS['T_routes']['/author/undo'], $GLOBALS['T_routes']['/meta/jsonld-check'], $GLOBALS['T_routes']['/author/profile/(?P<id>\d+)']));

section('Profil Person : saisie');
t_site();
$p = GSB_Author::save_profile(4, [
    'job_title'   => '  <b>Charpentier</b> menuisier ',
    'knows_about' => "Charpente, Menuiserie\nAgencement; Isolation thermique\nEscalier\nCharpente",
    'same_as'     => "https://www.instagram.com/brice\njavascript:alert(1)\nhttps://example-brisset.test/brice-edubois/",
    'image'       => '51',
    'about_page'  => 14,
]);
check('fonction nettoyée', 'Charpentier menuisier' === $p['job_title'], $p['job_title']);
check('domaines : virgules, points-virgules, lignes, sans doublon', ['Charpente', 'Menuiserie', 'Agencement', 'Isolation thermique', 'Escalier'] === $p['knows_about'], json_encode($p['knows_about'], JSON_UNESCAPED_UNICODE));
check('profils : javascript: refusé', !in_array('javascript:alert(1)', $p['same_as'], true) && in_array('https://www.instagram.com/brice', $p['same_as'], true));
check('image : identifiant de médiathèque gardé', '51' === $p['image']);
$p = GSB_Author::save_profile(4, ['image' => '999']);
check('image inexistante : effacée', '' === $p['image']);
$p = GSB_Author::save_profile(4, ['about_page' => 999]);
check('page de présentation inexistante : effacée', 0 === $p['about_page']);
$_POST = ['gsb_person_nonce' => 'nonce-' . GSB_Author::NONCE_PROFILE, 'gsb_person_job' => 'Expert', 'gsb_person_knows' => 'Charpente', 'gsb_person_image' => '', 'gsb_person_same_as' => '', 'gsb_person_about' => '14'];
$GLOBALS['T']['current'] = 3;
GSB_Author::save_profile_fields(4);
check('écran du compte : refusé sans edit_user', 'Charpentier menuisier' === get_user_meta(4, GSB_Author::META_JOB));
$GLOBALS['T']['current'] = 1;
$_POST['gsb_person_nonce'] = 'faux';
GSB_Author::save_profile_fields(4);
check('écran du compte : nonce faux refusé', 'Charpentier menuisier' === get_user_meta(4, GSB_Author::META_JOB));
$_POST['gsb_person_nonce'] = 'nonce-' . GSB_Author::NONCE_PROFILE;
GSB_Author::save_profile_fields(4);
check('écran du compte : administrateur avec nonce, enregistré', 'Expert' === get_user_meta(4, GSB_Author::META_JOB) && '14' === get_user_meta(4, GSB_Author::META_ABOUT));
$_POST = [];
ob_start();
$GLOBALS['T']['users'][4]['display_name'] = 'Brice <script>x</script>';
GSB_Author::render_profile_fields(get_userdata(4));
$html = ob_get_clean();
check('écran du compte : rendu et valeurs échappées', false !== strpos($html, 'gsb_person_job') && false === strpos($html, '<script>x'));

section('Profil Person : graphe');
t_site();
author_on(4);
GSB_Author::save_profile(4, ['job_title' => 'Charpentier menuisier', 'knows_about' => "Charpente\nMenuiserie\nAgencement\nIsolation thermique\nEscalier", 'same_as' => 'https://www.instagram.com/brice', 'image' => '51', 'about_page' => 14]);
t_view(12);
$h       = t_head();
$nodes   = t_nodes($h);
$persons = t_of_type($nodes, 'Person');
$article = t_of_type($nodes, 'Article')[0] ?? [];
$webpage = t_of_type($nodes, 'WebPage')[0] ?? [];
$org     = t_of_type($nodes, 'Organization')[0] ?? [];
check('un seul nœud Person', 1 === count($persons), (string) count($persons));
$person = $persons[0] ?? [];
check('Person : Brice même si l\'article est enregistré au nom de Graphin', 'Brice Edubois' === ($person['name'] ?? ''));
check('Person : @id stable (calcul 0.9.0)', ($person['@id'] ?? '') === home_url('/') . '#/schema/person/' . wp_hash('brice4'));
check('Person : description = bio du compte', 0 === strpos($person['description'] ?? '', 'Expert en charpente'));
check('Person : jobTitle, knowsAbout, sameAs', 'Charpentier menuisier' === ($person['jobTitle'] ?? '') && 5 === count($person['knowsAbout'] ?? []) && ['https://www.instagram.com/brice'] === ($person['sameAs'] ?? null));
check('Person : image', 'https://example-brisset.test/wp-content/uploads/brice.jpg' === ($person['image']['url'] ?? '') && 600 === ($person['image']['width'] ?? 0));
check('Person : url = page de présentation (pages auteurs en noindex)', home_url('brice-edubois/') === ($person['url'] ?? ''));
check('Person : worksFor -> @id de l\'Organization', ($person['worksFor']['@id'] ?? 'x') === ($org['@id'] ?? 'y'));
check('Article.author -> @id du Person', ($article['author']['@id'] ?? 'x') === $person['@id']);
check('WebPage.author -> @id du Person', ($webpage['author']['@id'] ?? 'x') === $person['@id']);
check('aucune valeur vide dans le graphe', !empty_values($h['blocks']), implode(', ', empty_values($h['blocks'])));
assert_same_host($h, 'hôte : tous les @id et url du graphe sur home_url');

/* Page : Person et WebPage.author aussi. */
t_view(11);
$nodes = t_nodes(t_head());
check('page : WebPage.author et un Person', 1 === count(t_of_type($nodes, 'Person')) && isset(t_of_type($nodes, 'WebPage')[0]['author']));
/* Page de présentation : ProfilePage. */
t_view(14);
$nodes = t_nodes(t_head());
$pp    = t_of_type($nodes, 'ProfilePage');
check('page de présentation : ProfilePage avec mainEntity = Person', 1 === count($pp) && ($pp[0]['mainEntity']['@id'] ?? '') === (t_of_type($nodes, 'Person')[0]['@id'] ?? 'x'));
/* Type non coché : pas de Person sur le portfolio. */
t_view(15);
$nodes = t_nodes(t_head());
check('type non coché : pas de Person ni WebPage.author', !t_of_type($nodes, 'Person') && !isset(t_of_type($nodes, 'WebPage')[0]['author']));

/* Champs vides : jamais émis. */
GSB_Author::save_profile(4, ['job_title' => '', 'knows_about' => '', 'same_as' => '', 'image' => '', 'about_page' => 0]);
$GLOBALS['T']['users'][4]['description'] = '';
t_view(12);
$h      = t_head();
$person = t_of_type(t_nodes($h), 'Person')[0] ?? [];
check('profil vide : seulement @type, @id, name, worksFor', ['@type', '@id', 'name', 'worksFor'] === array_keys($person), json_encode(array_keys($person)));
check('profil vide : aucune valeur vide', !empty_values($h['blocks']), implode(', ', empty_values($h['blocks'])));
/* Page de présentation en noindex : url omise. */
GSB_Author::save_profile(4, ['about_page' => 14]);
update_post_meta(14, '_graphin_noindex', '1');
$person = t_of_type(t_nodes(t_head()), 'Person')[0] ?? [];
check('page de présentation en noindex : url omise', !isset($person['url']));
delete_post_meta(14, '_graphin_noindex');
/* Pages auteurs indexables, sans page de présentation : url = page auteur. */
GSB_Author::save_profile(4, ['about_page' => 0]);
update_option('graphin_seo_meta', ['enabled' => true, 'author_noindex' => false]);
$person = t_of_type(t_nodes(t_head()), 'Person')[0] ?? [];
check('pages auteurs indexables : url = page auteur', home_url('author/brice/') === ($person['url'] ?? ''));
/* Nom non publiable : article signé par l'organisation. */
t_site();
author_on(4);
$GLOBALS['T']['users'][4]['display_name'] = 'brice';
t_view(12);
$nodes = t_nodes(t_head());
check('nom = identifiant de connexion : pas de Person, article signé par l\'organisation', !t_of_type($nodes, 'Person') && (t_of_type($nodes, 'Article')[0]['author']['@id'] ?? '') === home_url('/') . '#organization');

section('Sécurité du graphe');
t_site();
author_on(4);
$GLOBALS['T']['users'][4]['description'] = '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;';
GSB_Author::save_profile(4, ['job_title' => '&lt;/script&gt;&lt;img src=x onerror=alert(1)&gt;']);
t_view(12);
$h = t_head();
check('bio et fonction piégées : pas de sortie du script JSON-LD', false === stripos($h['html'], '</script><script>alert') && false === stripos($h['html'], '<img src=x') && 1 === substr_count($h['html'], '<script type="application/ld+json" class="graphin-seo-graph">'));
$person = t_of_type(t_nodes($h), 'Person')[0] ?? [];
check('le texte reste lisible une fois décodé', false !== strpos($person['description'] ?? '', 'alert(1)'));

section('FAQ');
t_site();
$items = [
    ['q' => 'Quel bois pour une charpente ?', 'a' => '<p>Du chêne ou du douglas.</p><p>Selon la portée &amp; le budget.</p>'],
    ['q' => 'Faut-il un permis ?', 'a' => 'Au-delà de 20 m², oui.'],
];
GSB_Faq::set_items(11, $items);
t_view(11);
$h    = t_head();
$faqs = t_of_type(t_nodes($h), 'FAQPage');
check('mode autonome : un seul FAQPage, dans le graphe', 1 === count($faqs) && 1 === count($h['blocks']), count($faqs) . ' FAQPage, ' . count($h['blocks']) . ' blocs');
check('FAQPage : @id et url de la page', ($faqs[0]['@id'] ?? '') === home_url('escaliers/') . '#faq' && ($faqs[0]['url'] ?? '') === home_url('escaliers/'));
check('FAQPage : textes = /faq en texte brut (paragraphes séparés, entités décodées)', 'Du chêne ou du douglas. Selon la portée & le budget.' === ($faqs[0]['mainEntity'][0]['acceptedAnswer']['text'] ?? ''), $faqs[0]['mainEntity'][0]['acceptedAnswer']['text'] ?? '');
check('FAQPage : 2 questions dans l\'ordre', 'Faut-il un permis ?' === ($faqs[0]['mainEntity'][1]['name'] ?? ''));
assert_same_host($h, 'hôte : FAQPage sur home_url');

/* Rendu deux fois (Enfold, thème qui appelle wp_head deux fois). */
GSB_Faq::reset_request_state();
GSB_Standalone::reset_request_state();
GSB_Jsonld::reset_request_state();
ob_start();
GSB_Standalone::print_head();
GSB_Jsonld::print_head();
GSB_Standalone::print_head();
GSB_Jsonld::print_head();
$twice = ob_get_clean();
check('head rendu deux fois : FAQPage une seule fois', 1 === substr_count($twice, '"FAQPage"'), (string) substr_count($twice, '"FAQPage"'));

/* Insertion en fin de texte : une seule fois même si the_content passe deux fois. */
GSB_Faq::set_items(11, $items, 'append');
GSB_Faq::reset_request_state();
t_view(11, ['singular' => true, 'loop' => true]);
$c1 = GSB_Faq::maybe_append_content('<p>Texte</p>');
$c2 = GSB_Faq::maybe_append_content('<p>Texte</p>');
check('placement append : accordéon ajouté une seule fois par requête', false !== strpos($c1, 'graphin-faq') && false === strpos($c2, 'graphin-faq'));

/* Mode normal (autonome éteint) : FAQPage séparé, une fois. */
update_option('graphin_seo_meta', ['enabled' => false]);
t_view(11);
$h = t_head();
check('mode normal : un FAQPage séparé', 1 === count(t_of_type(t_nodes($h), 'FAQPage')) && false !== strpos($h['html'], 'class="graphin-seo-block"'));
update_option('graphin_seo_meta', ['enabled' => true, 'author_noindex' => true]);

/* Protection anti-doublon : script FAQPage écrit à la main dans le texte. */
$hand = '[av_codeblock wrapper_element=\'\' codeblock_type=\'\' alb_description=\'\' id=\'\' custom_class=\'\' av_uid=\'av-1\']<script type="application/ld+json">{"@context":"https://schema.org","@type":"FAQPage","mainEntity":[]}</script>[/av_codeblock]';
t_post(['ID' => 20, 'post_type' => 'post', 'post_title' => 'Article 2053', 'post_name' => 'article-2053', 'post_author' => 3, 'post_content' => '[av_toggle_container faq_markup=\'\'][av_toggle title=\'Quel bois pour une charpente ?\']Du chêne ou du douglas. Selon la portée & le budget.[/av_toggle][av_toggle title=\'Faut-il un permis ?\']Au-delà de 20 m², oui.[/av_toggle][/av_toggle_container]' . $hand . $hand]);
GSB_Faq::set_items(20, $items);
t_view(20);
$h = t_head();
check('FAQPage écrit à la main : SEO Bridge n\'en émet pas (mode autonome)', 0 === count(t_of_type(t_nodes($h), 'FAQPage')));
check('raison : content_jsonld', 'content_jsonld' === GSB_Faq::foreign_faq(20));
update_option('graphin_seo_meta', ['enabled' => false]);
$h = t_head();
check('FAQPage écrit à la main : rien non plus en mode normal', 0 === count(t_of_type(t_nodes($h), 'FAQPage')));
update_option('graphin_seo_meta', ['enabled' => true, 'author_noindex' => true]);
$cons = GSB_Faq::consistency(20);
check('cohérence : bloc Avia et /faq identiques (apostrophes et espaces tolérés)', true === $cons['identical'] && 2 === $cons['avia_toggles'], json_encode($cons, JSON_UNESCAPED_UNICODE));
GSB_Faq::set_items(20, [['q' => 'Autre question ?', 'a' => 'Autre.'], $items[1]]);
$cons = GSB_Faq::consistency(20);
check('cohérence : écart signalé à la bonne position', false === $cons['identical'] && 1 === count($cons['differences']) && 1 === $cons['differences'][0]['position']);
/* Accordéon Enfold avec balisage FAQ activé. */
t_post(['ID' => 21, 'post_type' => 'page', 'post_title' => 'FAQ Enfold', 'post_name' => 'faq-enfold', 'post_content' => '[av_toggle_container faq_markup=\'faq_markup\'][av_toggle title=\'Q ?\']R.[/av_toggle][/av_toggle_container]']);
GSB_Faq::set_items(21, [['q' => 'Q ?', 'a' => 'R.']]);
check('accordéon Enfold avec faq_markup : pas de second FAQPage', 'enfold_faq_markup' === GSB_Faq::foreign_faq(21) && !GSB_Faq::should_emit(21));
/* FAQPage poussé par /jsonld. */
t_post(['ID' => 22, 'post_type' => 'page', 'post_title' => 'P', 'post_name' => 'p22']);
GSB_Faq::set_items(22, [['q' => 'Q ?', 'a' => 'R.']]);
GSB_Jsonld::set_for_post(22, [['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => []]]);
t_view(22);
check('FAQPage poussé par /jsonld : un seul au total', 1 === count(t_of_type(t_nodes(t_head()), 'FAQPage')));

section('Cohérence d\'hôte');
t_site();
author_on(4);
GSB_Author::save_profile(4, ['about_page' => 14]);
GSB_Faq::set_items(11, $items);
$GLOBALS['T']['permalink_host'] = 'www.example-brisset.test';
t_view(11);
$h = t_head();
assert_same_host($h, 'permaliens en www alors que le site est sans www : graphe ramené sur home_url');
unset($GLOBALS['T']['permalink_host']);
check('adresse externe laissée telle quelle', 'https://www.instagram.com/x' === GSB_Standalone::same_host(['url' => 'https://www.instagram.com/x'], home_url('/'))['url']);
check('fichier d\'ImageObject laissé (CDN possible)', 'https://www.example-brisset.test/a.jpg' === GSB_Standalone::same_host(['@type' => 'ImageObject', 'url' => 'https://www.example-brisset.test/a.jpg'], home_url('/'))['url']);
check('http ramené en https', 'https://example-brisset.test/x/#a' === GSB_Standalone::same_host(['@id' => 'http://example-brisset.test/x/#a'], home_url('/'))['@id']);
$GLOBALS['T']['home'] = 'https://www.example-brisset.test/';
check('site en www : sans www ramené en www', 'https://www.example-brisset.test/x/' === GSB_Standalone::same_host(['item' => 'https://example-brisset.test/x/'], home_url('/'))['item']);
$GLOBALS['T']['home'] = 'https://example-brisset.test/';
/* Le test d'hôte sait échouer. */
$fake = ['blocks' => [['@graph' => [['@type' => 'Organization', '@id' => 'https://www.example-brisset.test/#business']]]]];
$before = $GLOBALS['T_results'];
ob_start();
assert_same_host($fake, 'contrôle');
ob_end_clean();
$failed = $GLOBALS['T_results']['ko'] > $before['ko'];
$GLOBALS['T_results'] = $before;
check('le test d\'hôte échoue bien sur un @id en www', $failed);

section('Contrôle des blocs JSON-LD tiers');
t_site();
$bad_local = "{\n  \"@context\": \"https://schema.org\",\n  \"@type\": \"LocalBusiness\",\n  \"@id\": \"https://www.example-brisset.test/#business\",\n  \"name\": \"Brisset\",\n}\n";
$good_local = '{"@context":"https://schema.org","@type":"HomeAndConstructionBusiness","@id":"https://www.example-brisset.test/#business","name":"Brisset"}';
t_view(10, ['singular' => true, 'front' => true]);
$ours = t_head()['html'];
$GLOBALS['T']['remote'][home_url('/')] = '<html><head>' . $ours . '<script type="application/ld+json">' . $bad_local . '</script><script type="application/ld+json">' . $good_local . '</script></head><body></body></html>';
t_post(['ID' => 30, 'post_type' => 'post', 'post_title' => 'Doublon', 'post_name' => 'doublon', 'post_content' => $hand . $hand]);
t_post(['ID' => 31, 'post_type' => 'page', 'post_title' => 'Cassé', 'post_name' => 'casse', 'post_content' => '<script type="application/ld+json">{"@type": "FAQPage",</script>']);
$r     = GSB_Check::run('https://autre-site.test/');
$kinds = array_count_values(array_map(static function ($f) {
    return $f['kind'];
}, $r['findings']));
check('page externe ignorée : seul l\'accueil est lu', [home_url('/')] === $r['pages']);
check('JSON invalide du head signalé avec sa position', 2 <= ($kinds['invalid_json'] ?? 0), json_encode($kinds));
$inv = array_values(array_filter($r['findings'], static function ($f) {
    return 'invalid_json' === $f['kind'] && 'head' === ($f['where'] ?? '');
}))[0] ?? [];
check('position de l\'erreur : ligne 6', 0 === strpos($inv['position'] ?? '', 'ligne 6'), $inv['position'] ?? '');
check('LocalBusiness tiers : doublon de l\'Organization', 1 === ($kinds['duplicate_organization'] ?? 0));
check('@id en www signalé', 1 <= ($kinds['other_host'] ?? 0));
$dup = array_values(array_filter($r['findings'], static function ($f) {
    return 'duplicate_faq' === $f['kind'] && 30 === ($f['post_id'] ?? 0);
}));
check('FAQPage écrit deux fois dans un article : signalé', 1 === count($dup) && 2 === $dup[0]['count']);
check('nos propres blocs non signalés', !array_filter($r['findings'], static function ($f) {
    return 'Organization' === ($f['type'] ?? '');
}));
check('résultat gardé et rendu dans /meta/settings', GSB_Check::summary()['problems'] === count($r['findings']) && '' !== GSB_Check::summary()['checked']);
check('rien n\'est écrit dans les contenus', false !== strpos(get_post(30)->post_content, 'FAQPage') && $hand . $hand === get_post(30)->post_content);
$GLOBALS['T']['remote'] = [];
$r = GSB_Check::run();
check('accueil injoignable : erreur rendue, pas de plantage', 1 === count($r['errors']));

section('Écran de réglages');
t_site();
author_on(4);
$GLOBALS['T']['current'] = 1;
ob_start();
GSB_Admin::render_page();
$html = ob_get_clean();
check('section Auteur unique rendue', false !== strpos($html, 'id="gsb-author"') && false !== strpos($html, 'Réattribuer les contenus existants'));
check('section Contrôle JSON-LD rendue', false !== strpos($html, 'id="gsb-check"'));
check('confirmation obligatoire (case à cocher + confirm)', false !== strpos($html, 'gsb_reassign_confirm') && false !== strpos($html, 'confirm('));
$GLOBALS['T']['current'] = 3;
ob_start();
GSB_Admin::render_page();
check('écran fermé sans manage_options', '' === ob_get_clean());
$GLOBALS['T']['current'] = 1;
$_POST = ['gsb_action' => 'author_reassign'];
try {
    GSB_Admin::handle_actions();
} catch (RuntimeException $e) {
}
check('réattribution par l\'écran : refusée sans la case de confirmation', 3 === (int) get_post(11)->post_author);
$_POST = ['gsb_action' => 'author_reassign', 'gsb_reassign_confirm' => '1'];
try {
    GSB_Admin::handle_actions();
} catch (RuntimeException $e) {
}
check('réattribution par l\'écran : faite avec la case', 4 === (int) get_post(11)->post_author);
$_POST = [];

echo "\nRésultat : {$GLOBALS['T_results']['ok']} réussis, {$GLOBALS['T_results']['ko']} en échec\n";
exit($GLOBALS['T_results']['ko'] ? 1 : 0);
