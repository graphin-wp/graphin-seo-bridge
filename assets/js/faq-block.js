/**
 * Graph'in SEO Bridge — Bloc Gutenberg "FAQ Graph'in".
 * Vanilla JS (pas de JSX, pas d'outil de build) : wp.element.createElement
 * directement, cohérent avec le reste du plugin (zéro dépendance).
 * Rendu dynamique côté serveur (render_callback PHP dans GSB_Faq::render_block) —
 * save() retourne null, aperçu live dans l'éditeur via wp.serverSideRender.
 */
( function ( blocks, element, serverSideRender, i18n, components ) {
	'use strict';

	var el = element.createElement;
	var Fragment = element.Fragment;
	var __ = i18n.__;
	var ServerSideRender = serverSideRender;
	var PanelBody = components.PanelBody;
	var TextControl = components.TextControl;

	/* wp-block-editor expose InspectorControls ; chargé en dépendance du script. */
	var InspectorControls = ( window.wp.blockEditor || window.wp.editor ).InspectorControls;

	blocks.registerBlockType( 'graphin-seo-bridge/faq', {
		title: __( "FAQ Graph'in", 'graphin-seo-bridge' ),
		description: __(
			"Affiche la FAQ poussée par l'agent Graph'in pour ce contenu (accordéon natif + FAQPage JSON-LD synchrone, sans intervention manuelle).",
			'graphin-seo-bridge'
		),
		icon: 'editor-help',
		category: 'widgets',
		keywords: [ 'faq', 'accordion', "graph'in", 'seo' ],
		attributes: {
			postId: { type: 'number', default: 0 },
		},

		edit: function ( props ) {
			var attributes = props.attributes;

			return el(
				Fragment,
				{},
				el(
					InspectorControls,
					{},
					el(
						PanelBody,
						{ title: __( 'Réglages', 'graphin-seo-bridge' ) },
						el( TextControl, {
							label: __( 'ID du contenu (0 = ce contenu)', 'graphin-seo-bridge' ),
							type: 'number',
							value: attributes.postId,
							onChange: function ( value ) {
								props.setAttributes( { postId: parseInt( value, 10 ) || 0 } );
							},
						} )
					)
				),
				el(
					'div',
					{ className: 'gsb-faq-block-preview' },
					el( ServerSideRender, {
						block: 'graphin-seo-bridge/faq',
						attributes: attributes,
					} )
				)
			);
		},

		save: function () {
			return null;
		},
	} );
} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.serverSideRender,
	window.wp.i18n,
	window.wp.components
);
