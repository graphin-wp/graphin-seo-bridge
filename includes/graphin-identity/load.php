<?php
/**
 * Fiche d'identité du site Graph'in : chargeur.
 *
 * Ce dossier est copié à l'identique dans chaque extension Graph'in
 * (Cookies, SEO Bridge, Agent-Ready). Chaque copie s'annonce ici avec son
 * numéro de version ; au chargement des extensions, la copie la plus
 * récente est seule chargée. Aucune extension ne dépend donc d'une autre.
 *
 * Ce fichier ne doit pas changer de forme d'une version à l'autre : seul le
 * numéro de version ci-dessous évolue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$GLOBALS['graphin_identity_copies'][ __DIR__ ] = '1.0.0';

if ( ! function_exists( 'graphin_identity_boot' ) ) {

	/** Charge la copie la plus récente de la bibliothèque (une seule fois). */
	function graphin_identity_boot() {
		if ( class_exists( 'Graphin_Identity', false ) ) {
			return;
		}
		$best = '';
		$dir  = '';
		foreach ( (array) $GLOBALS['graphin_identity_copies'] as $d => $v ) {
			if ( '' === $best || version_compare( $v, $best, '>' ) ) {
				$best = $v;
				$dir  = $d;
			}
		}
		if ( '' === $dir ) {
			return;
		}
		define( 'GRAPHIN_IDENTITY_VERSION', $best );
		require_once $dir . '/class-graphin-identity.php';
		Graphin_Identity::init( $dir );
	}
	add_action( 'plugins_loaded', 'graphin_identity_boot', 1 );

	/** Une extension déclare qu'elle utilise la fiche (sert à reprendre ses anciens réglages une fois). */
	function graphin_identity_use( $consumer ) {
		$GLOBALS['graphin_identity_consumers'][ (string) $consumer ] = true;
	}

	/** Fiche complète : tableau champ => valeur. */
	function graphin_identity() {
		graphin_identity_boot();
		return class_exists( 'Graphin_Identity', false ) ? Graphin_Identity::all() : array();
	}

	/** Une valeur de la fiche. */
	function graphin_identity_get( $key, $default = '' ) {
		$all = graphin_identity();
		return isset( $all[ $key ] ) && '' !== $all[ $key ] && array() !== $all[ $key ] ? $all[ $key ] : $default;
	}

	/** Origine d'une valeur (« Saisie », « Yoast », « Mentions légales »…). */
	function graphin_identity_source( $key ) {
		graphin_identity_boot();
		if ( ! class_exists( 'Graphin_Identity', false ) ) {
			return '';
		}
		$sources = Graphin_Identity::sources();
		return isset( $sources[ $key ] ) ? $sources[ $key ] : '';
	}
}
