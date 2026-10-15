<?php
/**
 * Graph'in SEO Bridge — Widget Elementor natif pour la FAQ.
 * Ce fichier n'est require_once que si \Elementor\Widget_Base existe déjà
 * (cf. GSB_Faq::register_elementor_widget) — jamais chargé sur un site sans
 * Elementor, donc jamais de fatal error par classe parente manquante.
 *
 * ⚠️ Handles d'assets ('accordion' / 'widget-accordion') et structure de
 * markup alignés sur le widget Accordion natif d'Elementor (classes
 * .elementor-accordion-item / .elementor-tab-title / .elementor-tab-content)
 * à confirmer visuellement sur un site client réel — non testable dans cet
 * environnement (Elementor absent du sandbox). En cas de handle obsolète,
 * l'accordéon reste fonctionnel et accessible (rôles ARIA corrects) même
 * sans le JS de toggle d'Elementor, simplement non animé.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Faq_Elementor_Widget extends \Elementor\Widget_Base
{
    public function get_name()
    {
        return 'graphin_faq';
    }

    public function get_title()
    {
        return "FAQ Graph'in";
    }

    public function get_icon()
    {
        return 'eicon-accordion';
    }

    public function get_categories()
    {
        return ['general'];
    }

    public function get_keywords()
    {
        return ['faq', 'accordion', 'accordéon', 'graphin', 'seo'];
    }

    /**
     * Déclare les assets natifs Elementor déjà enregistrés par le core pour
     * son propre widget Accordion — hérite du style/thème du client au lieu
     * d'embarquer du CSS maison. Elementor n'enqueue ces handles que si le
     * widget est effectivement présent sur la page (asset loading v3).
     */
    public function get_style_depends()
    {
        return ['widget-accordion'];
    }

    public function get_script_depends()
    {
        return ['accordion'];
    }

    protected function register_controls()
    {
        $this->start_controls_section('gsb_faq_content', [
            'label' => "FAQ Graph'in",
            'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
        ]);

        $this->add_control('post_id', [
            'label'       => 'ID du contenu',
            'type'        => \Elementor\Controls_Manager::NUMBER,
            'default'     => 0,
            'description' => 'Laisser à 0 pour afficher la FAQ de la page en cours.',
        ]);

        $this->end_controls_section();
    }

    protected function render()
    {
        $settings = $this->get_settings_for_display();
        $post_id  = !empty($settings['post_id']) ? (int) $settings['post_id'] : get_the_ID();
        if (!$post_id) {
            return;
        }

        $items = GSB_Faq::get_items($post_id);
        if (empty($items)) {
            if (\Elementor\Plugin::$instance->editor->is_edit_mode()) {
                echo '<p style="opacity:.6;font-style:italic;">Aucune FAQ enregistrée pour ce contenu — sera poussée par l’agent Graph’in.</p>';
            }
            return;
        }

        echo '<div class="elementor-accordion">';
        foreach ($items as $i => $item) {
            $idx = $i + 1;
            printf(
                '<div class="elementor-accordion-item">'
                    . '<div id="elementor-tab-title-%1$d" class="elementor-tab-title" data-tab="%1$d" role="button" aria-controls="elementor-tab-content-%1$d" aria-expanded="false" tabindex="0">'
                    . '<a class="elementor-accordion-title">%2$s</a>'
                    . '</div>'
                    . '<div id="elementor-tab-content-%1$d" class="elementor-tab-content elementor-clearfix" data-tab="%1$d" role="region" aria-labelledby="elementor-tab-title-%1$d">%3$s</div>'
                    . '</div>',
                $idx,
                esc_html(wp_strip_all_tags($item['q'])),
                wp_kses_post(wpautop($item['a']))
            );
        }
        echo '</div>';
    }
}
