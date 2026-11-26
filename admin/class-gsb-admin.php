<?php
/**
 * Graph'in SEO Bridge — Page d'administration.
 * Réglages → SEO Bridge : gestion de la clé d'API directement dans l'interface
 * (générer / coller / révoquer), statut, compteurs, endpoints, shortcode.
 * La clé est stockée chiffrée (AES-256-GCM, clé dérivée des salts WordPress).
 * Si GRAPHIN_SEO_BRIDGE_KEY est définie dans wp-config.php, elle reste
 * prioritaire et la gestion via l'interface est désactivée.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Admin
{
    const PAGE_SLUG    = 'graphin-seo-bridge';
    const NONCE_ACTION = 'gsb_key_action';

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'register_page']);
        add_action('admin_init', [__CLASS__, 'handle_actions']);
        add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue']);
    }

    public static function enqueue($hook)
    {
        if ('settings_page_' . self::PAGE_SLUG === $hook) {
            wp_enqueue_media();
        }
    }

    public static function register_page()
    {
        add_options_page(
            "Graph'in SEO Bridge",
            'SEO Bridge',
            'manage_options',
            self::PAGE_SLUG,
            [__CLASS__, 'render_page']
        );
    }

    /* ── Traitement des actions du formulaire ── */

    public static function handle_actions()
    {
        if (!isset($_POST['gsb_action']) || !current_user_can('manage_options')) {
            return;
        }
        check_admin_referer(self::NONCE_ACTION);

        $action   = sanitize_key(wp_unslash($_POST['gsb_action']));
        $redirect = admin_url('options-general.php?page=' . self::PAGE_SLUG);

        switch ($action) {
            case 'generate':
                $key = GSB_Helpers::generate_key();
                GSB_Helpers::store_key($key);
                /* Affichage une seule fois, pour l'utilisateur courant, 5 minutes max. */
                set_transient('gsb_new_key_' . get_current_user_id(), $key, 5 * MINUTE_IN_SECONDS);
                $redirect = add_query_arg('gsb_msg', 'generated', $redirect);
                break;

            case 'save':
                $key = isset($_POST['gsb_key']) ? trim((string) wp_unslash($_POST['gsb_key'])) : '';
                if (!preg_match('/^\S{32,128}$/', $key)) {
                    $redirect = add_query_arg('gsb_msg', 'invalid', $redirect);
                    break;
                }
                GSB_Helpers::store_key($key);
                $redirect = add_query_arg('gsb_msg', 'saved', $redirect);
                break;

            case 'default_image':
                $id = isset($_POST['gsb_default_image']) ? (int) $_POST['gsb_default_image'] : 0;
                GSB_Meta::set_default_image_id($id);
                $redirect = add_query_arg('gsb_msg', 'image', $redirect);
                break;

            case 'standalone_save':
                GSB_Standalone::save_settings([
                    'separator'           => isset($_POST['gsb_separator']) ? wp_unslash($_POST['gsb_separator']) : '-',
                    'author_noindex'      => !empty($_POST['gsb_author_noindex']),
                    'attachment_redirect' => !empty($_POST['gsb_attachment_redirect']),
                ]);
                $redirect = add_query_arg('gsb_msg', 'standalone_saved', $redirect);
                break;

            case 'standalone_import':
                $report = GSB_Standalone::import_yoast();
                set_transient('gsb_import_' . get_current_user_id(), $report, 5 * MINUTE_IN_SECONDS);
                $redirect = add_query_arg('gsb_msg', !empty($report['ok']) ? 'standalone_imported' : 'standalone_import_failed', $redirect);
                break;

            case 'standalone_enable':
            case 'standalone_disable':
                GSB_Standalone::save_settings(['enabled' => 'standalone_enable' === $action]);
                $redirect = add_query_arg('gsb_msg', $action, $redirect);
                break;

            case 'cache_enable':
            case 'cache_disable':
                $ok = GSB_Cache::set_enabled('cache_enable' === $action);
                $redirect = add_query_arg('gsb_msg', $action . ($ok ? '' : '_manual'), $redirect);
                break;

            case 'author_save':
                $types = isset($_POST['gsb_author_types']) ? array_map('sanitize_key', (array) wp_unslash($_POST['gsb_author_types'])) : [];
                $saved = GSB_Author::save_settings([
                    'single_author'       => isset($_POST['gsb_single_author']) ? (int) $_POST['gsb_single_author'] : 0,
                    'single_author_types' => $types,
                ]);
                if (is_wp_error($saved)) {
                    set_transient('gsb_author_error_' . get_current_user_id(), $saved->get_error_message(), 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_error', $redirect);
                } else {
                    $redirect = add_query_arg('gsb_msg', 'author_saved', $redirect);
                }
                $redirect .= '#gsb-author';
                break;

            case 'author_reassign':
                if (empty($_POST['gsb_reassign_confirm'])) {
                    set_transient('gsb_author_error_' . get_current_user_id(), 'Cochez la case de confirmation avant de réattribuer les contenus.', 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_error', $redirect) . '#gsb-author';
                    break;
                }
                $report = GSB_Author::reassign(true);
                if (is_wp_error($report)) {
                    set_transient('gsb_author_error_' . get_current_user_id(), $report->get_error_message(), 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_error', $redirect);
                } else {
                    set_transient('gsb_author_report_' . get_current_user_id(), $report, 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_reassigned', $redirect);
                }
                $redirect .= '#gsb-author';
                break;

            case 'author_undo':
                $run    = isset($_POST['gsb_run']) ? sanitize_text_field(wp_unslash($_POST['gsb_run'])) : '';
                $report = GSB_Author::undo($run);
                if (is_wp_error($report)) {
                    set_transient('gsb_author_error_' . get_current_user_id(), $report->get_error_message(), 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_error', $redirect);
                } else {
                    set_transient('gsb_author_report_' . get_current_user_id(), $report, 5 * MINUTE_IN_SECONDS);
                    $redirect = add_query_arg('gsb_msg', 'author_undone', $redirect);
                }
                $redirect .= '#gsb-author';
                break;

            case 'jsonld_check':
                $url = isset($_POST['gsb_check_url']) ? esc_url_raw(wp_unslash($_POST['gsb_check_url'])) : '';
                GSB_Check::run($url);
                $redirect = add_query_arg('gsb_msg', 'jsonld_checked', $redirect) . '#gsb-check';
                break;

            case 'revoke':
                GSB_Helpers::delete_key();
                delete_transient('gsb_new_key_' . get_current_user_id());
                $redirect = add_query_arg('gsb_msg', 'revoked', $redirect);
                break;
        }

        wp_safe_redirect($redirect);
        exit;
    }

    /* ── Rendu ── */

    public static function render_page()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $constant_key = GSB_Helpers::has_constant_key();
        $stored_key   = GSB_Helpers::get_stored_key();
        $active_key   = GSB_Helpers::get_active_key();
        $new_key      = get_transient('gsb_new_key_' . get_current_user_id());
        if ($new_key) {
            delete_transient('gsb_new_key_' . get_current_user_id());
        }

        $noindexed    = count(GSB_Noindex::noindexed_ids());
        $jsonld_pages = GSB_Jsonld::pages_with_jsonld_count();
        $jsonld_glob  = count(GSB_Jsonld::get_global());
        $faq_pages    = GSB_Faq::pages_with_faq_count();
        $meta_pages   = GSB_Meta::pages_with_meta_count();
        $default_img  = GSB_Meta::get_default_image_id();
        $default_src  = $default_img ? wp_get_attachment_image_src($default_img, 'medium') : false;
        $competitor   = defined('WPSEO_VERSION') ? 'Yoast SEO' : ((defined('RANK_MATH_VERSION') || class_exists('RankMath')) ? 'Rank Math' : '');
        $rest_base    = esc_url(rest_url(GSB_REST_NS));
        $msg          = isset($_GET['gsb_msg']) ? sanitize_key(wp_unslash($_GET['gsb_msg'])) : '';
        ?>
        <div class="wrap">
            <h1>Graph'in SEO Bridge <small style="font-weight:normal;color:#808080;">v<?php echo esc_html(GSB_VERSION); ?></small></h1>

            <?php if ('saved' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Clé enregistrée (chiffrée en base).</p></div>
            <?php elseif ('revoked' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Clé révoquée. Les appels de la plateforme seront refusés jusqu'à l'enregistrement d'une nouvelle clé.</p></div>
            <?php elseif ('image' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Image de partage par défaut enregistrée.</p></div>
            <?php elseif ('standalone_saved' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Réglages du mode autonome enregistrés.</p></div>
            <?php elseif ('standalone_enable' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Mode autonome activé : SEO Bridge gère aussi canonical, robots, graphe Schema et sitemaps. Yoast ou Rank Math peut être désactivé puis supprimé.</p></div>
            <?php elseif ('standalone_disable' === $msg) : ?>
                <div class="notice notice-warning is-dismissible"><p>Mode autonome désactivé.</p></div>
            <?php elseif ('cache_enable' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Cache navigateur activé : bloc ajouté au .htaccess et en-tête sur les pages publiques.</p></div>
            <?php elseif ('cache_enable_manual' === $msg) : ?>
                <div class="notice notice-warning is-dismissible"><p>En-tête des pages activé, mais le .htaccess n'a pas pu être modifié (serveur non Apache ou fichier protégé en écriture). Les images, polices, CSS et JS n'ont pas de durée de cache.</p></div>
            <?php elseif ('cache_disable' === $msg || 'cache_disable_manual' === $msg) : ?>
                <div class="notice notice-warning is-dismissible"><p>Cache navigateur désactivé.<?php echo 'cache_disable_manual' === $msg ? ' Le bloc du .htaccess n\'a pas pu être retiré : supprimez-le à la main entre les lignes BEGIN et END Graph\'in SEO Bridge cache.' : ''; ?></p></div>
            <?php elseif ('standalone_imported' === $msg || 'standalone_import_failed' === $msg) : ?>
                <?php $rep = get_transient('gsb_import_' . get_current_user_id()); delete_transient('gsb_import_' . get_current_user_id()); ?>
                <?php if (is_array($rep) && !empty($rep['ok'])) : ?>
                    <div class="notice notice-success is-dismissible"><p>Import Yoast terminé : <?php echo (int) $rep['posts']; ?> contenus lus, <?php echo (int) $rep['titles']; ?> titres, <?php echo (int) $rep['descriptions']; ?> descriptions et <?php echo (int) $rep['images']; ?> images repris (les autres suivent la valeur automatique, identique).</p></div>
                <?php else : ?>
                    <div class="notice notice-error is-dismissible"><p>Import impossible : <?php echo esc_html(is_array($rep) ? implode(' ', (array) ($rep['errors'] ?? [$rep['error'] ?? ''])) : ''); ?></p></div>
                <?php endif; ?>
            <?php elseif ('author_saved' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Réglage de l'auteur unique enregistré.</p></div>
            <?php elseif ('author_error' === $msg) : ?>
                <?php $err = get_transient('gsb_author_error_' . get_current_user_id()); delete_transient('gsb_author_error_' . get_current_user_id()); ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html((string) $err); ?></p></div>
            <?php elseif ('author_reassigned' === $msg || 'author_undone' === $msg) : ?>
                <?php $rep = get_transient('gsb_author_report_' . get_current_user_id()); delete_transient('gsb_author_report_' . get_current_user_id()); ?>
                <div class="notice notice-success is-dismissible"><p>
                    <?php if ('author_reassigned' === $msg) : ?>
                        Réattribution terminée : <?php echo (int) ($rep['changed'] ?? 0); ?> contenus passés à l'auteur unique (journal <?php echo esc_html((string) ($rep['run'] ?? '')); ?>).
                    <?php else : ?>
                        Retour arrière terminé : <?php echo (int) ($rep['restored'] ?? 0); ?> contenus rendus à leur ancien auteur, <?php echo (int) ($rep['skipped'] ?? 0); ?> laissés (auteur changé depuis).
                    <?php endif; ?>
                </p></div>
            <?php elseif ('jsonld_checked' === $msg) : ?>
                <div class="notice notice-success is-dismissible"><p>Contrôle JSON-LD terminé (résultat plus bas).</p></div>
            <?php elseif ('invalid' === $msg) : ?>
                <div class="notice notice-error is-dismissible"><p>Clé invalide : 32 à 128 caractères, sans espace.</p></div>
            <?php endif; ?>

            <?php if ($new_key) : ?>
                <div class="notice notice-success" style="padding:14px 16px;">
                    <p style="margin:0 0 6px;"><strong>Nouvelle clé générée.</strong> Copiez-la maintenant et collez-la dans la plateforme Graph'in — elle ne sera plus jamais affichée en clair :</p>
                    <input type="text" readonly value="<?php echo esc_attr($new_key); ?>" onclick="this.select();" style="width:100%;max-width:640px;font-family:monospace;font-size:13px;padding:6px 8px;">
                </div>
            <?php endif; ?>

            <h2 class="title">Clé d'API</h2>
            <?php if ($constant_key) : ?>
                <p>
                    <span style="color:#00a199;font-weight:600;">&#10004; Définie dans wp-config.php</span>
                    — cette constante est prioritaire : la gestion via cette page est désactivée.
                    Supprimez la ligne <code>define('GRAPHIN_SEO_BRIDGE_KEY', …);</code> pour gérer la clé ici.
                </p>
            <?php else : ?>
                <table class="form-table" style="max-width:720px;">
                    <tr>
                        <th scope="row">Statut</th>
                        <td>
                            <?php if ($stored_key !== '') : ?>
                                <span style="color:#00a199;font-weight:600;">&#10004; Configurée</span>
                                <code style="margin-left:8px;"><?php echo esc_html(substr($stored_key, 0, 6) . '…' . substr($stored_key, -4)); ?></code>
                            <?php else : ?>
                                <span style="color:#e73e4f;font-weight:600;">&#10008; Aucune clé</span>
                                — générez-en une ci-dessous ou collez celle fournie par la plateforme.
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>

                <form method="post" style="margin:0 0 10px;">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <input type="hidden" name="gsb_action" value="generate">
                    <?php submit_button($stored_key !== '' ? 'Régénérer une clé' : 'Générer une clé', 'primary', 'submit', false); ?>
                    <span class="description" style="margin-left:8px;">Crée une clé aléatoire de 64 caractères, affichée une seule fois.</span>
                </form>

                <form method="post" style="margin:0 0 10px;">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <input type="hidden" name="gsb_action" value="save">
                    <input type="text" name="gsb_key" placeholder="…ou coller une clé existante" autocomplete="off" style="width:420px;max-width:100%;font-family:monospace;">
                    <?php submit_button('Enregistrer', 'secondary', 'submit', false); ?>
                </form>

                <?php if ($stored_key !== '') : ?>
                    <form method="post" onsubmit="return confirm('Révoquer la clé ? Les appels de la plateforme seront refusés.');">
                        <?php wp_nonce_field(self::NONCE_ACTION); ?>
                        <input type="hidden" name="gsb_action" value="revoke">
                        <?php submit_button('Révoquer la clé', 'delete', 'submit', false); ?>
                    </form>
                <?php endif; ?>
            <?php endif; ?>

            <h2 class="title">Statut</h2>
            <table class="widefat striped" style="max-width:720px;">
                <tbody>
                    <tr>
                        <td><strong>Authentification</strong></td>
                        <td>
                            <?php if ($active_key !== '') : ?>
                                <span style="color:#00a199;font-weight:600;">&#10004; Active</span>
                                (<?php echo $constant_key ? 'wp-config.php' : 'clé enregistrée, chiffrée AES-256-GCM'; ?>)
                            <?php else : ?>
                                <span style="color:#e73e4f;font-weight:600;">&#10008; Inactive</span> — aucune clé configurée
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr><td><strong>Contenus en noindex</strong></td><td><?php echo (int) $noindexed; ?></td></tr>
                    <tr><td><strong>Blocs JSON-LD globaux</strong></td><td><?php echo (int) $jsonld_glob; ?></td></tr>
                    <tr><td><strong>Pages avec JSON-LD dédié</strong></td><td><?php echo (int) $jsonld_pages; ?></td></tr>
                    <tr><td><strong>Pages avec FAQ</strong></td><td><?php echo (int) $faq_pages; ?></td></tr>
                    <tr><td><strong>Contenus avec meta saisies</strong></td><td><?php echo (int) $meta_pages; ?> <span class="description">(les autres reçoivent des valeurs automatiques)</span></td></tr>
                    <tr><td><strong>Extension SEO concurrente</strong></td><td><?php echo $competitor ? esc_html($competitor) . ' détectée : SEO Bridge prend la priorité sur le titre, la description, Open Graph et Twitter.' : 'Aucune'; ?></td></tr>
                </tbody>
            </table>

            <h2 class="title">Partage sur les réseaux</h2>
            <p>Image utilisée quand un contenu n'a ni image de partage ni image à la une. Format conseillé : 1200 × 630 px.</p>
            <form method="post" style="margin:0 0 10px;">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <input type="hidden" name="gsb_action" value="default_image">
                <input type="hidden" id="gsb_default_image" name="gsb_default_image" value="<?php echo (int) $default_img; ?>">
                <div id="gsb_default_image_preview" style="margin:0 0 8px;">
                    <?php if ($default_src) : ?><img src="<?php echo esc_url($default_src[0]); ?>" alt="" style="max-width:300px;height:auto;display:block;"><?php endif; ?>
                </div>
                <button type="button" class="button" id="gsb_default_image_pick">Choisir une image</button>
                <button type="button" class="button-link-delete" id="gsb_default_image_clear" style="margin:0 8px;<?php echo $default_src ? '' : 'display:none;'; ?>">Retirer</button>
                <?php submit_button('Enregistrer', 'primary', 'submit', false); ?>
            </form>
            <script>
            jQuery(function ($) {
                var frame;
                $('#gsb_default_image_pick').on('click', function (e) {
                    e.preventDefault();
                    if (!frame) {
                        frame = wp.media({ title: 'Image de partage par défaut', button: { text: 'Utiliser cette image' }, library: { type: 'image' }, multiple: false });
                        frame.on('select', function () {
                            var att = frame.state().get('selection').first().toJSON();
                            var url = (att.sizes && att.sizes.medium) ? att.sizes.medium.url : att.url;
                            $('#gsb_default_image').val(att.id);
                            $('#gsb_default_image_preview').html($('<img>', { src: url, alt: '', css: { maxWidth: '300px', height: 'auto', display: 'block' } }));
                            $('#gsb_default_image_clear').show();
                        });
                    }
                    frame.open();
                });
                $('#gsb_default_image_clear').on('click', function (e) {
                    e.preventDefault();
                    $('#gsb_default_image').val('0');
                    $('#gsb_default_image_preview').empty();
                    $(this).hide();
                });
            });
            </script>

            <?php
            $ss    = GSB_Standalone::settings();
            $other = GSB_Standalone::other_seo_plugin();
            ?>
            <h2 class="title" id="gsb-standalone">Mode autonome (remplace Yoast / Rank Math)</h2>
            <p>
                <?php if (GSB_Standalone::active()) : ?>
                    <span style="color:#00a199;font-weight:600;">&#10004; Actif</span> : SEO Bridge gère aussi canonical, robots, graphe Schema, sitemaps et pages de fichiers joints.
                    <?php if ($other) : ?><br><span style="color:#b32d2e;">Yoast / Rank Math est encore actif : ses balises sont coupées, il peut être désactivé puis supprimé.</span><?php endif; ?>
                <?php else : ?>
                    <span style="color:#646970;font-weight:600;">&#9675; Éteint</span> : SEO Bridge gère le titre, la description, Open Graph et Twitter ; le reste est laissé à <?php echo $other ? esc_html('yoast' === $other ? 'Yoast SEO' : 'Rank Math') : 'WordPress'; ?>.
                    <?php if ('yoast' === $other) : ?><br>Pour remplacer Yoast : 1. Importer depuis Yoast, 2. Activer le mode autonome, 3. vérifier, puis désactiver et supprimer Yoast.<?php endif; ?>
                <?php endif; ?>
                <?php if ('' !== $ss['imported_from']) : ?><br>Réglages repris depuis : <?php echo esc_html($ss['imported_from']); ?>.<?php endif; ?>
            </p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin:0 0 12px;">
                <?php if ('yoast' === $other) : ?>
                    <form method="post"><?php wp_nonce_field(self::NONCE_ACTION); ?><input type="hidden" name="gsb_action" value="standalone_import"><?php submit_button('Importer depuis Yoast', 'secondary', 'submit', false); ?></form>
                <?php endif; ?>
                <form method="post"><?php wp_nonce_field(self::NONCE_ACTION); ?><input type="hidden" name="gsb_action" value="<?php echo GSB_Standalone::active() ? 'standalone_disable' : 'standalone_enable'; ?>"><?php submit_button(GSB_Standalone::active() ? 'Désactiver le mode autonome' : 'Activer le mode autonome', GSB_Standalone::active() ? 'delete' : 'primary', 'submit', false); ?></form>
            </div>
            <form method="post">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <input type="hidden" name="gsb_action" value="standalone_save">
                <table class="form-table" style="max-width:820px;">
                    <tr><th scope="row"><label for="gsb_separator">Séparateur du titre</label></th><td><input type="text" id="gsb_separator" name="gsb_separator" value="<?php echo esc_attr($ss['separator']); ?>" style="width:60px"> <span class="description">« Titre de la page <?php echo esc_html($ss['separator']); ?> <?php echo esc_html(GSB_Standalone::site_name()); ?> »</span></td></tr>
                    <tr><th scope="row">Identité du site</th><td><?php echo Graphin_Identity_Admin::summary(['name', 'description', 'org_name', 'legal_name', 'logo', 'same_as', 'facebook']); // phpcs:ignore ?><p class="description">Nom, description, organisation, logo et profils du graphe Schema viennent de la fiche commune aux extensions Graph’in. Raison sociale, SIRET, TVA, adresse, téléphone et e-mail y sont aussi publiés quand ils sont connus.</p></td></tr>
                    <tr><th scope="row">Options</th><td>
                        <label><input type="checkbox" name="gsb_author_noindex" value="1" <?php checked($ss['author_noindex']); ?>> Pages auteurs en noindex</label><br>
                        <label><input type="checkbox" name="gsb_attachment_redirect" value="1" <?php checked($ss['attachment_redirect']); ?>> Pages de fichiers joints redirigées vers le fichier</label>
                    </td></tr>
                </table>
                <?php submit_button('Enregistrer les réglages du mode autonome', 'secondary'); ?>
            </form>

            <?php self::render_author_section(); ?>
            <?php self::render_check_section(); ?>

            <h2 class="title" id="gsb-cache">Cache navigateur</h2>
            <p>Donne une durée de cache aux images (6 mois), polices (1 an), CSS et JS (30 jours) via le <code>.htaccess</code>, et ajoute un en-tête <code>Cache-Control</code> aux pages publiques des visiteurs anonymes (revalidation + ETag, réponse 304 si la page n\'a pas changé, aucune page périmée). Ce n'est pas un cache de pages : WordPress génère toujours la page.</p>
            <p>État : <strong><?php echo GSB_Cache::enabled() ? 'activé' : 'désactivé'; ?></strong>
                — bloc .htaccess : <strong><?php echo 'present' === GSB_Cache::htaccess_status() ? 'présent' : 'absent'; ?></strong></p>
            <form method="post" style="margin:0 0 10px;">
                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                <input type="hidden" name="gsb_action" value="<?php echo GSB_Cache::enabled() ? 'cache_disable' : 'cache_enable'; ?>">
                <?php submit_button(GSB_Cache::enabled() ? 'Désactiver le cache navigateur' : 'Activer le cache navigateur', GSB_Cache::enabled() ? 'delete' : 'primary', 'submit', false); ?>
            </form>

            <h2 class="title">Endpoints REST</h2>
            <p>Base : <code><?php echo $rest_base; ?></code> — auth via header <code>X-Graphin-Key</code>.</p>
            <table class="widefat striped" style="max-width:720px;">
                <thead><tr><th>Route</th><th>Méthodes</th><th>Rôle</th></tr></thead>
                <tbody>
                    <tr><td><code>/robots</code>, <code>/robots/&lt;id&gt;</code>, <code>/robots/bulk</code></td><td>GET · POST</td><td>Noindex (unitaire, liste, lot de 200 max)</td></tr>
                    <tr><td><code>/jsonld/global</code></td><td>GET · POST</td><td>Blocs JSON-LD site-wide (ex. LocalBusiness)</td></tr>
                    <tr><td><code>/jsonld</code>, <code>/jsonld/&lt;id&gt;</code></td><td>GET · POST</td><td>Blocs JSON-LD propres à une page</td></tr>
                    <tr><td><code>/meta</code>, <code>/meta/&lt;id&gt;</code>, <code>/meta/bulk</code></td><td>GET · POST</td><td>Titre SEO, meta description, image de partage (unitaire ou lot de 200 max)</td></tr>
                    <tr><td><code>/meta/default-image</code></td><td>GET · POST</td><td>Image de partage par défaut du site</td></tr>
                    <tr><td><code>/meta/settings</code>, <code>/meta/import-yoast</code></td><td>GET · POST</td><td>Réglages du mode autonome, import depuis Yoast</td></tr>
                    <tr><td><code>/meta/jsonld-check</code></td><td>GET · POST</td><td>Contrôle des blocs JSON-LD tiers (lecture seule)</td></tr>
                    <tr><td><code>/author/reassign</code>, <code>/author/undo</code>, <code>/author/journal</code></td><td>GET · POST</td><td>Auteur unique : réattribution des contenus existants, retour arrière, journal (clé ou administrateur)</td></tr>
                    <tr><td><code>/author/profile/&lt;id&gt;</code></td><td>GET · POST</td><td>Profil Person d'un compte (fonction, domaines, image, profils, page de présentation, bio)</td></tr>
                    <tr><td><code>/faq</code>, <code>/faq/&lt;id&gt;</code></td><td>GET · POST</td><td>FAQ d'une page (accordéon + FAQPage JSON-LD synchrones). Paramètre <code>placement</code> : <code>manual</code> (défaut) ou <code>append</code> (insertion automatique).</td></tr>
                </tbody>
            </table>

            <h2 class="title">Intégrations FAQ</h2>
            <p>Une seule donnée poussée par l'API, quatre façons de l'afficher — le client choisit celle qui correspond à son builder, sans jamais perdre la FAQ en changeant de méthode :</p>
            <table class="widefat striped" style="max-width:720px;">
                <thead><tr><th>Méthode</th><th>Détail</th></tr></thead>
                <tbody>
                    <tr>
                        <td><strong>Bloc Gutenberg</strong></td>
                        <td>« FAQ Graph'in » dans l'inserteur de blocs, aperçu live dans l'éditeur, réglage de l'ID de contenu en barre latérale.</td>
                    </tr>
                    <tr>
                        <td><strong>Widget Elementor</strong></td>
                        <td>« FAQ Graph'in » dans le panneau Elementor (catégorie Général), rendu avec les classes <code>.elementor-accordion</code> natives.</td>
                    </tr>
                    <tr>
                        <td><strong>Module Divi</strong></td>
                        <td>Shortcode <code>[graphin_faq style='divi']</code> — génère un <code>et_pb_accordion</code> natif.</td>
                    </tr>
                    <tr>
                        <td><strong>Shortcode universel</strong></td>
                        <td><code>[graphin_faq]</code> à placer une fois dans la page (onglet Texte). Rendu autonome <code>&lt;details&gt;/&lt;summary&gt;</code>, zéro JS, couleurs via <code>--graphin-faq-accent</code> / <code>--graphin-faq-border</code>. Variante <code>[graphin_faq style='enfold']</code> pour un accordéon Enfold natif.</td>
                    </tr>
                    <tr>
                        <td><strong>Insertion automatique</strong></td>
                        <td>Si l'agent pousse la FAQ avec <code>"placement":"append"</code>, elle est ajoutée en fin de contenu sans aucune action manuelle sur la page.</td>
                    </tr>
                </tbody>
            </table>
            <p>Dans tous les cas, les questions/réponses se mettent à jour uniquement via l'API — le JSON-LD <code>FAQPage</code> suit automatiquement.</p>
        </div>
        <?php
    }

    /* ── Auteur unique ── */

    private static function render_author_section()
    {
        $as      = GSB_Author::settings();
        $pub     = GSB_Author::public_settings();
        $types   = GSB_Author::eligible_types();
        $users   = get_users(['fields' => 'all', 'number' => 500, 'orderby' => 'display_name']);
        $preview = GSB_Author::active_id() ? GSB_Author::reassign(false) : null;
        $journal = GSB_Author::journal_summary();
        ?>
        <h2 class="title" id="gsb-author">Auteur unique</h2>
        <p>Un seul compte signe tous les contenus des types cochés, quel que soit l'utilisateur qui les crée ou les modifie (éditeur, Enfold, API, importeur). Éteint quand aucun compte n'est choisi. Le profil public de l'auteur (fonction, domaines d'expertise, image, profils, page de présentation) se remplit dans l'écran de son compte.</p>
        <?php if ('' !== $pub['single_author_issue']) : ?>
            <p style="color:#b32d2e;"><?php echo esc_html(GSB_Author::problem_label($pub['single_author_issue'])); ?></p>
        <?php endif; ?>
        <form method="post">
            <?php wp_nonce_field(self::NONCE_ACTION); ?>
            <input type="hidden" name="gsb_action" value="author_save">
            <table class="form-table" style="max-width:820px;">
                <tr><th scope="row"><label for="gsb_single_author">Compte auteur</label></th><td>
                    <select id="gsb_single_author" name="gsb_single_author">
                        <option value="0">Éteint (chaque contenu garde son auteur)</option>
                        <?php foreach ((array) $users as $u) : ?>
                            <?php if (!user_can($u, 'edit_posts') && (int) $u->ID !== (int) $as['single_author']) { continue; } ?>
                            <option value="<?php echo (int) $u->ID; ?>" <?php selected((int) $as['single_author'], (int) $u->ID); ?>><?php echo esc_html($u->display_name . ' (id ' . $u->ID . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($as['single_author']) : ?><a href="<?php echo esc_url(get_edit_user_link((int) $as['single_author']) . '#gsb-person'); ?>" style="margin-left:8px;">Profil public de l'auteur</a><?php endif; ?>
                </td></tr>
                <tr><th scope="row">Types de contenus</th><td>
                    <?php foreach ($types as $name => $label) : ?>
                        <label style="margin-right:14px;"><input type="checkbox" name="gsb_author_types[]" value="<?php echo esc_attr($name); ?>" <?php checked(in_array($name, $as['single_author_types'], true)); ?>> <?php echo esc_html($label); ?></label>
                    <?php endforeach; ?>
                </td></tr>
            </table>
            <?php submit_button('Enregistrer l\'auteur unique', 'secondary'); ?>
        </form>

        <?php if (is_array($preview)) : ?>
            <h3>Contenus existants</h3>
            <?php if (0 === (int) $preview['count']) : ?>
                <p>Tous les contenus des types cochés sont déjà signés par l'auteur unique.</p>
            <?php else : ?>
                <p><?php echo (int) $preview['count']; ?> contenus des types cochés (publiés, programmés, brouillons, en attente, privés) ont un autre auteur
                    (<?php echo esc_html(implode(', ', array_map(static function ($t, $n) { return $t . ' : ' . $n; }, array_keys($preview['by_type']), $preview['by_type']))); ?>).
                    La réattribution change seulement l'auteur : ni la date de modification, ni le texte, ni les données d'Enfold. Chaque changement est inscrit au journal et peut être annulé.</p>
                <form method="post" onsubmit="return confirm('Réattribuer <?php echo (int) $preview['count']; ?> contenus à l\'auteur unique ?');">
                    <?php wp_nonce_field(self::NONCE_ACTION); ?>
                    <input type="hidden" name="gsb_action" value="author_reassign">
                    <label><input type="checkbox" name="gsb_reassign_confirm" value="1"> Je confirme la réattribution de ces <?php echo (int) $preview['count']; ?> contenus</label><br>
                    <?php submit_button('Réattribuer les contenus existants', 'primary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($journal) : ?>
            <h3>Journal des réattributions</h3>
            <table class="widefat striped" style="max-width:820px;">
                <thead><tr><th>Date (UTC)</th><th>Contenus</th><th>Auteur imposé</th><th>État</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($journal as $run) : ?>
                    <tr>
                        <td><?php echo esc_html($run['time']); ?></td>
                        <td><?php echo (int) $run['count']; ?></td>
                        <td><?php echo esc_html('id ' . $run['author']); ?></td>
                        <td><?php echo '' !== $run['undone'] ? esc_html('annulée le ' . $run['undone']) : 'appliquée'; ?></td>
                        <td><?php if ('' === $run['undone']) : ?>
                            <form method="post" onsubmit="return confirm('Rendre ces contenus à leur ancien auteur ? Pensez à éteindre l\'auteur unique avant, sinon il sera réimposé au prochain enregistrement.');">
                                <?php wp_nonce_field(self::NONCE_ACTION); ?>
                                <input type="hidden" name="gsb_action" value="author_undo">
                                <input type="hidden" name="gsb_run" value="<?php echo esc_attr($run['id']); ?>">
                                <?php submit_button('Annuler', 'small', 'submit', false); ?>
                            </form>
                        <?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php
    }

    /* ── Contrôle JSON-LD ── */

    private static function render_check_section()
    {
        $last = GSB_Check::last();
        ?>
        <h2 class="title" id="gsb-check">Contrôle des blocs JSON-LD tiers</h2>
        <p>Lit l'accueil (et la page indiquée) comme un visiteur, puis le texte des contenus publiés, et signale les blocs JSON-LD ajoutés hors de SEO Bridge : JSON invalide, Organization ou LocalBusiness en doublon, FAQPage écrit à la main, adresse du site avec un autre hôte. Rien n'est modifié.</p>
        <form method="post" style="margin:0 0 10px;">
            <?php wp_nonce_field(self::NONCE_ACTION); ?>
            <input type="hidden" name="gsb_action" value="jsonld_check">
            <input type="url" name="gsb_check_url" placeholder="<?php echo esc_attr(home_url('/') . '…'); ?>" style="width:420px;max-width:100%;">
            <?php submit_button('Contrôler le JSON-LD', 'secondary', 'submit', false); ?>
        </form>
        <?php if ($last) : ?>
            <p>Dernier contrôle : <?php echo esc_html((string) $last['checked']); ?> UTC, <?php echo count((array) $last['findings']); ?> constat(s).</p>
            <?php foreach ((array) ($last['errors'] ?? []) as $e) : ?>
                <p style="color:#b32d2e;">Lecture impossible de <?php echo esc_html((string) $e['url']); ?> : <?php echo esc_html((string) $e['error']); ?></p>
            <?php endforeach; ?>
            <?php if (!empty($last['findings'])) : ?>
                <table class="widefat striped" style="max-width:980px;">
                    <thead><tr><th>Où</th><th>Constat</th><th>Détail</th></tr></thead>
                    <tbody>
                    <?php foreach ((array) $last['findings'] as $f) : ?>
                        <tr>
                            <td><?php
                                if (!empty($f['post_id'])) {
                                    $link = get_edit_post_link((int) $f['post_id']);
                                    echo $link ? '<a href="' . esc_url($link) . '">' . esc_html(get_the_title((int) $f['post_id']) . ' (id ' . (int) $f['post_id'] . ')') . '</a>' : esc_html('id ' . (int) $f['post_id']);
                                } else {
                                    echo esc_html((string) ($f['url'] ?? '') . ' (' . (string) ($f['where'] ?? '') . ')');
                                }
                            ?></td>
                            <td><?php echo esc_html((string) ($f['note'] ?? $f['kind'])); ?></td>
                            <td><?php echo esc_html(trim(implode(' ', array_filter([
                                isset($f['type']) ? (string) $f['type'] : '',
                                isset($f['error']) ? (string) $f['error'] : '',
                                isset($f['position']) ? (string) $f['position'] : '',
                                isset($f['value']) ? (string) $f['value'] : '',
                                isset($f['count']) ? 'x' . (int) $f['count'] : '',
                                isset($f['length']) ? (int) $f['length'] . ' caractères' : '',
                            ])))); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        <?php endif; ?>
        <?php
    }
}
