<?php
/**
 * Plugin Name:       Graph'in SEO Bridge
 * Description:       Pont REST entre la plateforme SEO/GEO Graph'in et WordPress. Titre et meta SEO, Open Graph, mode autonome qui remplace Yoast / Rank Math (canonical, robots, graphe Schema, sitemaps), noindex, injection JSON-LD (par page et site-wide), auteur unique, profil Person, contrôle des blocs JSON-LD tiers et FAQ multi-builder (bloc Gutenberg natif, widget Elementor natif, module Divi, shortcode accordéon universel + FAQPage JSON-LD synchrone, insertion automatique en fin de contenu), sans dépendance à Yoast, Rank Math ou WPCode.
 * Version:           0.10.2
 * Author:            Graph'in
 * Author URI:        https://www.graph-in.fr
 * Requires at least: 5.7
 * Requires PHP:      7.4
 * License:           GPL-2.0+
 * Text Domain:       graphin-seo-bridge
 * Update URI:        https://github.com/graphin-wp/graphin-seo-bridge
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GSB_VERSION', '0.10.2');
define('GSB_PATH', plugin_dir_path(__FILE__));
define('GSB_URL', plugin_dir_url(__FILE__));
define('GSB_REST_NS', 'graphin-seo/v1');

require_once GSB_PATH . 'includes/class-graphin-gh-updater.php';

Graphin_GH_Updater_V1::boot( array(
    'repo'         => 'graphin-wp/graphin-seo-bridge',
    'slug'         => 'graphin-seo-bridge',
    'basename'     => 'graphin-seo-bridge/graphin-seo-bridge.php',
    'version'      => GSB_VERSION,
    'name'         => "Graph'in SEO Bridge",
    'description'  => "Pont REST entre la plateforme SEO/GEO Graph'in et WordPress.",
    'requires_php' => '7.4',
    'requires_wp'  => '5.7',
) );

/* ── Chargement ────────────────────────────────────────────────────────── */

require_once GSB_PATH . 'includes/graphin-identity/load.php';
graphin_identity_use('seo-bridge');
add_filter('graphin_identity_legacy_seo-bridge', ['GSB_Standalone', 'legacy_identity']);
require_once GSB_PATH . 'includes/class-gsb-helpers.php';
require_once GSB_PATH . 'includes/class-gsb-rest.php';
require_once GSB_PATH . 'modules/class-gsb-noindex.php';
require_once GSB_PATH . 'modules/class-gsb-jsonld.php';
require_once GSB_PATH . 'modules/class-gsb-faq.php';
require_once GSB_PATH . 'modules/class-gsb-meta.php';
require_once GSB_PATH . 'modules/class-gsb-standalone.php';
require_once GSB_PATH . 'modules/class-gsb-cache.php';
require_once GSB_PATH . 'modules/class-gsb-author.php';
require_once GSB_PATH . 'modules/class-gsb-check.php';

if (is_admin()) {
    require_once GSB_PATH . 'admin/class-gsb-admin.php';
    GSB_Admin::init();
}

GSB_Noindex::init();
GSB_Jsonld::init();
GSB_Faq::init();
GSB_Meta::init();
GSB_Standalone::init();
GSB_Cache::init();
GSB_Author::init();
GSB_Rest::init();

/**
 * À l'activation : purge OPcache (pattern Agent-Ready — OVH/LiteSpeed
 * servent parfois une version en cache des fichiers fraîchement déposés).
 */
register_activation_hook(__FILE__, static function () {
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
});

/** À la désactivation : retire le bloc de cache du .htaccess. */
register_deactivation_hook(__FILE__, static function () {
    if (GSB_Cache::enabled()) {
        GSB_Cache::remove_htaccess();
    }
});
