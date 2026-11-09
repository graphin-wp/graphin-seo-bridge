<?php
/**
 * Fiche d'identité du site : nom, organisation, raison sociale, SIRET, TVA,
 * adresse, téléphone, e-mail, logo, profils sociaux, pages légales.
 *
 * Chaque champ prend la première valeur non vide, dans cet ordre de confiance :
 * 1. saisie manuelle (Réglages > Identité du site) ;
 * 2. Yoast SEO ou Rank Math (lus à la volée dans leurs réglages, jamais copiés) ;
 * 3. WordPress et le thème (nom, slogan, logo, page de confidentialité, Enfold) ;
 * 4. fouille du site (mentions légales, page contact, pied de page), stockée.
 *
 * Une seule option en base : graphin_identity.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-graphin-identity-scan.php';
require_once __DIR__ . '/class-graphin-identity-admin.php';

class Graphin_Identity {

	const OPTION    = 'graphin_identity';
	const SCAN_HOOK = 'graphin_identity_scan';

	/** Slogans posés par l'installation de WordPress : ce n'est pas une description. */
	const DEFAULT_TAGLINES = array( 'just another wordpress site', 'un site utilisant wordpress', 'juste un autre site wordpress', 'un nouveau site wordpress' );

	private static $resolved = null;
	private static $sources  = array();

	/* ═══════════════════════════ Démarrage ═══════════════════════════ */

	public static function init( $dir ) {
		add_action( self::SCAN_HOOK, array( 'Graphin_Identity_Scan', 'run' ) );
		add_action( 'save_post_page', array( __CLASS__, 'on_save_page' ), 20, 2 );
		add_action( 'update_option_blogname', array( __CLASS__, 'flush' ) );
		add_action( 'update_option_blogdescription', array( __CLASS__, 'flush' ) );
		if ( is_admin() ) {
			Graphin_Identity_Admin::init();
		}
		self::adopt();
	}

	/* ═══════════════════════════ Champs ═══════════════════════════ */

	/** Définition des champs, dans l'ordre de l'écran de réglage. */
	public static function fields() {
		return array(
			'name'         => array( 'label' => 'Nom du site', 'type' => 'text' ),
			'description'  => array( 'label' => 'Description du site', 'type' => 'text', 'help' => 'Une phrase qui dit ce que fait la structure.' ),
			'org_name'     => array( 'label' => 'Nom de l’organisation', 'type' => 'text', 'help' => 'Nom commercial, tel qu’il doit apparaître dans Google.' ),
			'legal_name'   => array( 'label' => 'Raison sociale', 'type' => 'text' ),
			'siret'        => array( 'label' => 'SIRET ou SIREN', 'type' => 'digits' ),
			'vat'          => array( 'label' => 'N° de TVA intracommunautaire', 'type' => 'vat' ),
			'street'       => array( 'label' => 'Adresse', 'type' => 'text' ),
			'postal_code'  => array( 'label' => 'Code postal', 'type' => 'text' ),
			'city'         => array( 'label' => 'Ville', 'type' => 'text' ),
			'country'      => array( 'label' => 'Pays (code à deux lettres)', 'type' => 'country' ),
			'phone'        => array( 'label' => 'Téléphone', 'type' => 'text' ),
			'email'        => array( 'label' => 'E-mail de contact', 'type' => 'email' ),
			'logo'         => array( 'label' => 'Logo', 'type' => 'image', 'help' => 'URL ou identifiant du fichier dans la médiathèque.' ),
			'same_as'      => array( 'label' => 'Profils (sameAs)', 'type' => 'urls', 'help' => 'Une URL par ligne : Facebook, Instagram, LinkedIn, fiche Google…' ),
			'facebook'     => array( 'label' => 'Page Facebook', 'type' => 'url', 'help' => 'Sert à la balise article:publisher.' ),
			'legal_page'   => array( 'label' => 'Page mentions légales', 'type' => 'page' ),
			'privacy_page' => array( 'label' => 'Page politique de confidentialité', 'type' => 'page' ),
			'contact_page' => array( 'label' => 'Page contact', 'type' => 'page' ),
		);
	}

	/** Valeur vide selon le type du champ. */
	private static function blank( $key ) {
		$f = self::fields();
		if ( ! isset( $f[ $key ] ) ) {
			return '';
		}
		if ( 'urls' === $f[ $key ]['type'] ) {
			return array();
		}
		return 'page' === $f[ $key ]['type'] ? 0 : '';
	}

	public static function is_blank_value( $v ) {
		return null === $v || '' === $v || 0 === $v || '0' === $v || array() === $v;
	}

	/** Nettoie une valeur selon le type de son champ. */
	public static function sanitize( $key, $value ) {
		$f = self::fields();
		if ( ! isset( $f[ $key ] ) ) {
			return null;
		}
		switch ( $f[ $key ]['type'] ) {
			case 'urls':
				if ( is_string( $value ) ) {
					$value = preg_split( '/\s+/', trim( $value ) );
				}
				$out = array();
				foreach ( (array) $value as $u ) {
					$u = esc_url_raw( trim( (string) $u ) );
					if ( '' !== $u && ! in_array( $u, $out, true ) ) {
						$out[] = $u;
					}
				}
				return $out;
			case 'page':
				return absint( $value );
			case 'url':
				return esc_url_raw( trim( (string) $value ) );
			case 'image':
				$value = trim( (string) $value );
				return ctype_digit( $value ) ? $value : esc_url_raw( $value );
			case 'email':
				return sanitize_email( (string) $value );
			case 'digits':
				return preg_replace( '/\D/', '', (string) $value );
			case 'vat':
				return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $value ) );
			case 'country':
				return strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) $value ), 0, 2 ) );
			default:
				return trim( sanitize_text_field( (string) $value ) );
		}
	}

	/* ═══════════════════════════ Stockage ═══════════════════════════ */

	public static function data() {
		$d = get_option( self::OPTION, array() );
		if ( ! is_array( $d ) ) {
			$d = array();
		}
		return array_merge(
			array(
				'manual'     => array(),
				'scanned'    => array(),
				'scanned_at' => 0,
				'scan_notes' => array(),
				'adopted'    => array(),
			),
			$d
		);
	}

	private static function save( array $d ) {
		update_option( self::OPTION, $d, true );
		self::flush();
	}

	public static function flush() {
		self::$resolved = null;
		self::$sources  = array();
	}

	/** Saisies manuelles seules. */
	public static function manual() {
		$d = self::data();
		return (array) $d['manual'];
	}

	/**
	 * Enregistre des saisies manuelles. Une valeur vide retire la saisie : le
	 * champ reprend sa valeur automatique.
	 */
	public static function set_manual( array $values ) {
		$d = self::data();
		foreach ( $values as $k => $v ) {
			$clean = self::sanitize( $k, $v );
			if ( null === $clean ) {
				continue;
			}
			if ( self::is_blank_value( $clean ) ) {
				unset( $d['manual'][ $k ] );
			} else {
				$d['manual'][ $k ] = $clean;
			}
		}
		self::save( $d );
	}

	/** Résultat d'une fouille : champ => array( value, source, url ). */
	public static function set_scanned( array $found, array $notes ) {
		$d               = self::data();
		$d['scanned']    = $found;
		$d['scanned_at'] = time();
		$d['scan_notes'] = $notes;
		self::save( $d );
	}

	/* ═══════════════════════════ Reprise des anciens réglages ═══════════════════════════ */

	/**
	 * Chaque extension qui embarque la fiche apporte ses anciens réglages une
	 * seule fois : ils deviennent des saisies manuelles, sauf si le champ en a
	 * déjà une. Rien ne change donc à ce qui est publié.
	 */
	public static function adopt() {
		$first     = false === get_option( self::OPTION, false );
		$d         = self::data();
		$consumers = isset( $GLOBALS['graphin_identity_consumers'] ) ? array_keys( (array) $GLOBALS['graphin_identity_consumers'] ) : array();
		$changed   = $first;
		foreach ( $consumers as $c ) {
			if ( ! empty( $d['adopted'][ $c ] ) ) {
				continue;
			}
			foreach ( self::legacy( $c ) as $k => $v ) {
				$clean = self::sanitize( $k, $v );
				if ( null !== $clean && ! self::is_blank_value( $clean ) && ! isset( $d['manual'][ $k ] ) ) {
					$d['manual'][ $k ] = $clean;
				}
			}
			$d['adopted'][ $c ] = time();
			$changed            = true;
		}
		if ( $changed ) {
			self::save( $d );
		}
		if ( $first ) {
			self::schedule_scan( 5 );
		}
	}

	/** Anciens réglages de chaque extension Graph'in, lus directement en base. */
	public static function legacy( $consumer ) {
		$out = array();
		if ( 'seo-bridge' === $consumer ) {
			$o = get_option( 'graphin_seo_meta', array() );
			if ( is_array( $o ) ) {
				$map = array( 'site_name' => 'name', 'site_description' => 'description', 'org_name' => 'org_name', 'org_logo' => 'logo', 'same_as' => 'same_as', 'facebook' => 'facebook' );
				foreach ( $map as $old => $new ) {
					if ( isset( $o[ $old ] ) ) {
						$out[ $new ] = $o[ $old ];
					}
				}
			}
		} elseif ( 'cookies' === $consumer ) {
			$o = get_option( 'gcook_settings', array() );
			if ( is_array( $o ) && ! empty( $o['privacy_page'] ) && (int) $o['privacy_page'] !== (int) get_option( 'wp_page_for_privacy_policy', 0 ) ) {
				$out['privacy_page'] = (int) $o['privacy_page'];
			}
		} elseif ( 'agent-ready' === $consumer ) {
			$o = get_option( 'graphin_ar_options', array() );
			if ( is_array( $o ) ) {
				foreach ( array( 'org_name' => 'org_name', 'org_logo' => 'logo', 'org_phone' => 'phone' ) as $old => $new ) {
					if ( isset( $o[ $old ] ) ) {
						$out[ $new ] = $o[ $old ];
					}
				}
				if ( ! empty( $o['org_address'] ) ) {
					$out = array_merge( $out, self::split_address( (string) $o['org_address'] ) );
				}
			}
		}
		return $out;
	}

	/** « 12 rue des Lilas, 44150 Ancenis » → rue, code postal, ville. */
	public static function split_address( $text ) {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		if ( preg_match( '/^(.*?)[,\s]+(\d{5})\s+([^,\d]+?)(?:\s*,\s*(?:France))?\s*$/iu', $text, $m ) ) {
			return array( 'street' => trim( $m[1], " ,-" ), 'postal_code' => $m[2], 'city' => trim( $m[3] ), 'country' => 'FR' );
		}
		return array( 'street' => $text );
	}

	/* ═══════════════════════════ Sources automatiques ═══════════════════════════ */

	/** Yoast SEO et Rank Math, actif en premier ; leurs réglages restent en base même désactivés. */
	private static function seo_layers() {
		$active = (array) get_option( 'active_plugins', array() );
		$yoast  = defined( 'WPSEO_VERSION' ) || in_array( 'wordpress-seo/wp-seo.php', $active, true ) || in_array( 'wordpress-seo-premium/wp-seo-premium.php', $active, true );
		$rm     = self::rank_math();
		$yo     = self::yoast();
		return $yoast || ! ( defined( 'RANK_MATH_VERSION' ) || in_array( 'seo-by-rank-math/rank-math.php', $active, true ) ) ? array( $yo, $rm ) : array( $rm, $yo );
	}

	private static function no_vars( $s ) {
		$s = trim( (string) $s );
		return ( false !== strpos( $s, '%%' ) || preg_match( '/%[a-z_]+%/', $s ) ) ? '' : $s;
	}

	private static function yoast() {
		$t = get_option( 'wpseo_titles', array() );
		$s = get_option( 'wpseo_social', array() );
		$t = is_array( $t ) ? $t : array();
		$s = is_array( $s ) ? $s : array();
		$g = function ( $a, $k ) {
			return isset( $a[ $k ] ) && is_scalar( $a[ $k ] ) ? trim( (string) $a[ $k ] ) : '';
		};
		$out     = array();
		$company = 'person' !== $g( $t, 'company_or_person' );
		$out['name']        = $g( $t, 'website_name' );
		$out['description'] = self::no_vars( $g( $t, 'metadesc-home-wpseo' ) );
		if ( $company ) {
			$out['org_name'] = $g( $t, 'company_name' );
			$logo_id         = (int) $g( $t, 'company_logo_id' );
			$out['logo']     = $logo_id ? (string) $logo_id : $g( $t, 'company_logo' );
		}
		$fb      = $g( $s, 'facebook_site' );
		$same    = array();
		if ( '' !== $fb ) {
			$same[] = $fb;
		}
		$tw = $g( $s, 'twitter_site' );
		if ( '' !== $tw ) {
			$same[] = 0 === strpos( $tw, 'http' ) ? $tw : 'https://x.com/' . ltrim( $tw, '@' );
		}
		if ( ! empty( $s['other_social_urls'] ) && is_array( $s['other_social_urls'] ) ) {
			$same = array_merge( $same, $s['other_social_urls'] );
		}
		$out['same_as']  = $same;
		$out['facebook'] = $fb;
		return array( 'label' => 'Yoast', 'values' => $out );
	}

	private static function rank_math() {
		$t = get_option( 'rank-math-options-titles', array() );
		$t = is_array( $t ) ? $t : array();
		$g = function ( $k ) use ( $t ) {
			return isset( $t[ $k ] ) && is_scalar( $t[ $k ] ) ? trim( (string) $t[ $k ] ) : '';
		};
		$out                = array();
		$out['name']        = $g( 'website_name' );
		$out['description'] = self::no_vars( $g( 'homepage_description' ) );
		if ( 'person' !== $g( 'knowledgegraph_type' ) ) {
			$out['org_name'] = $g( 'knowledgegraph_name' );
			$logo_id         = (int) $g( 'knowledgegraph_logo_id' );
			$out['logo']     = $logo_id ? (string) $logo_id : $g( 'knowledgegraph_logo' );
		}
		$out['email'] = $g( 'email' );
		if ( ! empty( $t['phone_numbers'] ) && is_array( $t['phone_numbers'] ) ) {
			$first        = reset( $t['phone_numbers'] );
			$out['phone'] = is_array( $first ) && isset( $first['number'] ) ? trim( (string) $first['number'] ) : '';
		} else {
			$out['phone'] = $g( 'phone' );
		}
		if ( ! empty( $t['local_address'] ) && is_array( $t['local_address'] ) ) {
			$a                  = $t['local_address'];
			$out['street']      = isset( $a['streetAddress'] ) ? trim( (string) $a['streetAddress'] ) : '';
			$out['postal_code'] = isset( $a['postalCode'] ) ? trim( (string) $a['postalCode'] ) : '';
			$out['city']        = isset( $a['addressLocality'] ) ? trim( (string) $a['addressLocality'] ) : '';
			$out['country']     = isset( $a['addressCountry'] ) && 2 === strlen( trim( (string) $a['addressCountry'] ) ) ? trim( (string) $a['addressCountry'] ) : '';
		}
		$fb   = $g( 'social_url_facebook' );
		$same = '' !== $fb ? array( $fb ) : array();
		$tw   = $g( 'twitter_author_names' );
		if ( '' !== $tw ) {
			$same[] = 'https://x.com/' . ltrim( $tw, '@' );
		}
		$extra = $g( 'social_additional_profiles' );
		if ( '' !== $extra ) {
			$same = array_merge( $same, preg_split( '/\s+/', $extra ) );
		}
		$out['same_as']  = $same;
		$out['facebook'] = $fb;
		return array( 'label' => 'Rank Math', 'values' => $out );
	}

	/** Réglages de WordPress et du thème. Chaque valeur porte sa propre étiquette. */
	private static function wp_layer() {
		$out  = array();
		$name = wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
		if ( '' !== trim( $name ) ) {
			$out['name'] = array( trim( $name ), 'WordPress' );
		}
		$desc = trim( wp_specialchars_decode( (string) get_option( 'blogdescription', '' ), ENT_QUOTES ) );
		if ( '' !== $desc && ! in_array( strtolower( $desc ), self::DEFAULT_TAGLINES, true ) ) {
			$out['description'] = array( $desc, 'WordPress' );
		}

		$enfold = self::enfold();
		$logo   = (int) get_theme_mod( 'custom_logo' );
		if ( $logo ) {
			$out['logo'] = array( (string) $logo, 'Logo du thème' );
		} elseif ( ! empty( $enfold['logo'] ) && is_string( $enfold['logo'] ) ) {
			$out['logo'] = array( $enfold['logo'], 'Enfold' );
		} elseif ( (int) get_option( 'site_icon' ) ) {
			$out['logo'] = array( (string) (int) get_option( 'site_icon' ), 'Icône du site' );
		}

		$privacy = (int) get_option( 'wp_page_for_privacy_policy', 0 );
		if ( $privacy && 'publish' === get_post_status( $privacy ) ) {
			$out['privacy_page'] = array( $privacy, 'WordPress' );
		}

		if ( ! empty( $enfold['social_icons'] ) && is_array( $enfold['social_icons'] ) ) {
			$urls = array();
			foreach ( $enfold['social_icons'] as $icon ) {
				if ( is_array( $icon ) && ! empty( $icon['social_icon_link'] ) && 0 === strpos( (string) $icon['social_icon_link'], 'http' ) ) {
					$urls[] = (string) $icon['social_icon_link'];
				}
			}
			$urls = Graphin_Identity_Scan::filter_profiles( $urls, Graphin_Identity_Scan::host( home_url( '/' ) ) );
			if ( $urls ) {
				$out['same_as'] = array( $urls, 'Enfold' );
			}
		}
		return $out;
	}

	/** Réglages d'Enfold (logo, icônes sociales), s'il est le thème parent. */
	private static function enfold() {
		if ( 'enfold' !== strtolower( (string) get_template() ) ) {
			return array();
		}
		foreach ( array( 'avia_options_enfold', 'avia_options_enfold_child' ) as $opt ) {
			$o = get_option( $opt );
			if ( is_array( $o ) && isset( $o['avia'] ) && is_array( $o['avia'] ) ) {
				return $o['avia'];
			}
		}
		return array();
	}

	/* ═══════════════════════════ Résolution ═══════════════════════════ */

	/**
	 * Calcule la fiche. $with_manual = false donne ce que serait chaque champ
	 * sans saisie manuelle (affiché à côté du champ dans les réglages).
	 */
	public static function resolve( $with_manual = true ) {
		$d      = self::data();
		$layers = array();
		if ( $with_manual ) {
			$manual = array();
			foreach ( (array) $d['manual'] as $k => $v ) {
				$manual[ $k ] = array( $v, 'Saisie' );
			}
			$layers[] = $manual;
		}
		foreach ( self::seo_layers() as $seo ) {
			$l = array();
			foreach ( $seo['values'] as $k => $v ) {
				$l[ $k ] = array( $v, $seo['label'] );
			}
			$layers[] = $l;
		}
		$layers[] = self::wp_layer();
		$scan     = array();
		foreach ( (array) $d['scanned'] as $k => $item ) {
			if ( is_array( $item ) && isset( $item['value'] ) ) {
				$scan[ $k ] = array( $item['value'], isset( $item['source'] ) ? $item['source'] : 'Fouille' );
			}
		}
		$layers[] = $scan;

		$values  = array();
		$sources = array();
		foreach ( array_keys( self::fields() ) as $key ) {
			$values[ $key ]  = self::blank( $key );
			$sources[ $key ] = '';
			if ( 'same_as' === $key ) {
				continue;
			}
			foreach ( $layers as $layer ) {
				if ( isset( $layer[ $key ] ) ) {
					$clean = self::sanitize( $key, $layer[ $key ][0] );
					if ( ! self::is_blank_value( $clean ) && ( 'page' !== self::fields()[ $key ]['type'] || 'publish' === get_post_status( $clean ) ) ) {
						$values[ $key ]  = $clean;
						$sources[ $key ] = $layer[ $key ][1];
						break;
					}
				}
			}
		}

		/* Profils : la saisie manuelle remplace tout, sinon on réunit les sources. */
		$labels = array();
		foreach ( $layers as $i => $layer ) {
			if ( ! isset( $layer['same_as'] ) ) {
				continue;
			}
			$urls = self::sanitize( 'same_as', $layer['same_as'][0] );
			if ( ! $urls ) {
				continue;
			}
			if ( $with_manual && 0 === $i ) {
				$values['same_as'] = $urls;
				$labels            = array( 'Saisie' );
				break;
			}
			$before            = count( $values['same_as'] );
			$values['same_as'] = self::merge_urls( $values['same_as'], $urls );
			if ( count( $values['same_as'] ) > $before ) {
				$labels[] = $layer['same_as'][1];
			}
		}
		$sources['same_as'] = implode( ' + ', array_unique( $labels ) );

		/* Valeurs déduites. */
		if ( '' === $values['org_name'] && '' !== $values['name'] ) {
			$values['org_name']  = $values['name'];
			$sources['org_name'] = 'Nom du site';
		}
		if ( '' === $values['facebook'] ) {
			foreach ( $values['same_as'] as $u ) {
				if ( preg_match( '#^https?://([a-z]+\.)?facebook\.com/#i', $u ) ) {
					$values['facebook']  = $u;
					$sources['facebook'] = 'Profils';
					break;
				}
			}
		}
		if ( '' === $values['country'] && ( '' !== $values['postal_code'] || '' !== $values['city'] ) ) {
			$values['country']  = 'FR';
			$sources['country'] = 'Par défaut';
		}
		return array( $values, $sources );
	}

	private static function merge_urls( array $a, array $b ) {
		$seen = array();
		foreach ( $a as $u ) {
			$seen[ self::url_key( $u ) ] = true;
		}
		foreach ( $b as $u ) {
			$k = self::url_key( $u );
			if ( ! isset( $seen[ $k ] ) ) {
				$seen[ $k ] = true;
				$a[]        = $u;
			}
		}
		return $a;
	}

	private static function url_key( $u ) {
		$u = strtolower( preg_replace( '#^https?://(www\.)?#i', '', (string) $u ) );
		return rtrim( $u, '/' );
	}

	/** Fiche complète, filtrable par le filtre graphin_identity. */
	public static function all() {
		if ( null === self::$resolved ) {
			list( $values, $sources ) = self::resolve( true );
			self::$sources            = $sources;
			self::$resolved           = (array) apply_filters( 'graphin_identity', $values, $sources );
		}
		return self::$resolved;
	}

	public static function get( $key, $default = '' ) {
		$all = self::all();
		return isset( $all[ $key ] ) && ! self::is_blank_value( $all[ $key ] ) ? $all[ $key ] : $default;
	}

	public static function sources() {
		self::all();
		return self::$sources;
	}

	/* ═══════════════════════════ Aides pour les extensions ═══════════════════════════ */

	/** Adresse publique d'une page de la fiche (legal_page, privacy_page, contact_page). */
	public static function page_url( $key ) {
		$id = (int) self::get( $key, 0 );
		return $id && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : '';
	}

	/** Logo : array( url, largeur, hauteur ) ou array() ; largeur et hauteur à 0 si inconnues. */
	public static function logo_image() {
		$ref = (string) self::get( 'logo' );
		if ( '' === $ref ) {
			return array();
		}
		if ( ctype_digit( $ref ) ) {
			$img = wp_get_attachment_image_src( (int) $ref, 'full' );
			return $img ? array( (string) $img[0], (int) $img[1], (int) $img[2] ) : array();
		}
		return array( $ref, 0, 0 );
	}

	public static function logo_url() {
		$img = self::logo_image();
		return $img ? $img[0] : '';
	}

	/** Adresse sur une ligne : « 12 rue des Lilas, 44150 Ancenis ». */
	public static function address_text() {
		$a    = self::all();
		$city = trim( $a['postal_code'] . ' ' . $a['city'] );
		return implode( ', ', array_filter( array( $a['street'], $city ) ) );
	}

	/** Adresse au format schema.org PostalAddress, ou array() si incomplète. */
	public static function postal_address() {
		$a = self::all();
		if ( '' === $a['street'] && '' === $a['city'] ) {
			return array();
		}
		return array_filter(
			array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => $a['street'],
				'postalCode'      => $a['postal_code'],
				'addressLocality' => $a['city'],
				'addressCountry'  => $a['country'],
			)
		);
	}

	/** Téléphone au format international (+33 2 40 12 34 56) pour les données structurées. */
	public static function phone_international() {
		$p      = (string) self::get( 'phone' );
		$digits = preg_replace( '/\D/', '', $p );
		if ( preg_match( '/^0([1-9])(\d{8})$/', $digits, $m ) ) {
			return '+33 ' . $m[1] . ' ' . trim( chunk_split( $m[2], 2, ' ' ) );
		}
		if ( preg_match( '/^(?:0033|33)([1-9])(\d{8})$/', $digits, $m ) && 0 !== strpos( ltrim( $p ), '0' ) ) {
			return '+33 ' . $m[1] . ' ' . trim( chunk_split( $m[2], 2, ' ' ) );
		}
		return $p;
	}

	/**
	 * Propriétés d'identité pour un nœud schema.org Organization : raison
	 * sociale, SIRET, TVA, adresse, téléphone, e-mail. Seules les valeurs
	 * connues sont rendues.
	 */
	public static function schema_properties() {
		$a   = self::all();
		$out = array();
		if ( '' !== $a['legal_name'] ) {
			$out['legalName'] = $a['legal_name'];
		}
		if ( '' !== $a['vat'] ) {
			$out['vatID'] = $a['vat'];
		}
		if ( '' !== $a['siret'] ) {
			$out['identifier'] = array(
				'@type'      => 'PropertyValue',
				'propertyID' => 14 === strlen( $a['siret'] ) ? 'SIRET' : 'SIREN',
				'value'      => $a['siret'],
			);
		}
		$address = self::postal_address();
		if ( $address ) {
			$out['address'] = $address;
		}
		if ( '' !== $a['phone'] ) {
			$out['telephone'] = self::phone_international();
		}
		if ( '' !== $a['email'] ) {
			$out['email'] = $a['email'];
		}
		return $out;
	}

	public static function admin_url() {
		return admin_url( 'options-general.php?page=' . Graphin_Identity_Admin::PAGE );
	}

	/* ═══════════════════════════ Fouille ═══════════════════════════ */

	/** Programme une fouille (hors visite, par le cron de WordPress). */
	public static function schedule_scan( $delay = 0 ) {
		if ( ! wp_next_scheduled( self::SCAN_HOOK ) ) {
			wp_schedule_single_event( time() + (int) $delay, self::SCAN_HOOK );
		}
	}

	/** Une page repérée (ou qui ressemble à une page légale ou de contact) est enregistrée : nouvelle fouille. */
	public static function on_save_page( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post || 'publish' !== $post->post_status ) {
			return;
		}
		$d     = self::data();
		$known = array();
		foreach ( array( 'legal_page', 'privacy_page', 'contact_page' ) as $k ) {
			$known[] = isset( $d['manual'][ $k ] ) ? (int) $d['manual'][ $k ] : 0;
			$known[] = isset( $d['scanned'][ $k ]['value'] ) ? (int) $d['scanned'][ $k ]['value'] : 0;
		}
		if ( in_array( (int) $post_id, $known, true ) || '' !== Graphin_Identity_Scan::page_kind( $post->post_title, $post->post_name ) ) {
			self::schedule_scan( 30 );
		}
	}
}
