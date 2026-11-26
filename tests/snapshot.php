<?php
/**
 * Rend le JSON-LD de quelques vues avec les réglages par défaut (rien de la
 * 0.10.0 activé) pour comparer deux versions de l'extension.
 * Usage : php tests/snapshot.php <dossier de l'extension>
 */
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/fixtures.php';
t_reset();
require rtrim($argv[1], '/') . '/graphin-seo-bridge.php';
do_action('plugins_loaded');

$out = [];
foreach ([[true, 'standalone-noindex'], [false, 'standalone-index']] as [$noindex, $label]) {
    foreach ([[10, ['singular' => true, 'front' => true]], [11, ['singular' => true]], [12, ['singular' => true]], [13, ['singular' => true]], [15, ['singular' => true]]] as [$id, $cond]) {
        t_site(['enabled' => true, 'author_noindex' => $noindex]);
        t_view($id, $cond);
        $out[$label . '-' . $id] = t_head()['blocks'];
    }
}
/* Mode normal (autonome éteint) avec une FAQ poussée par /faq. */
t_site(['enabled' => false]);
update_post_meta(11, '_graphin_faq', ['items' => [['q' => 'Quel bois ?', 'a' => 'Du chêne.']], 'placement' => 'manual']);
t_view(11);
$out['normal-faq-11'] = t_head()['blocks'];
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
