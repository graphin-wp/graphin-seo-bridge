<?php
/**
 * Fouille du site pour remplir la fiche d'identité : pages mentions légales,
 * contact et confidentialité repérées par leur titre ou leur adresse, puis
 * lecture de leur texte et du pied de page de l'accueil.
 *
 * Seules les parties qui parlent de l'éditeur du site sont lues : les blocs
 * « Hébergeur », « Conception », « Crédits »… sont écartés, pour ne pas
 * prendre l'adresse d'OVH ou celle de l'agence pour celle du client.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Graphin_Identity_Scan {

	/** Débuts de ligne qui ouvrent un bloc qui ne parle pas de l'éditeur. */
	const OTHER_RE = '/^\W{0,4}(h[ée]berg|hosting|conception|r[ée]alis|cr[ée]ation (du|de ce|des) site|design|d[ée]velopp|webmaster|cr[ée]dits?|propri[ée]t[ée] intellectuelle|liens hypertextes|cookies|traceurs|donn[ée]es personnelles|protection des donn|droit d|limitation|responsabilit[ée]|loi applicable|cnil)/iu';

	/** Débuts de ligne qui ouvrent un bloc sur l'éditeur. */
	const OWNER_RE = '/^\W{0,4}([ée]diteur|[ée]dit[ée] par|propri[ée]taire|si[èe]ge|raison sociale|d[ée]nomination|soci[ée]t[ée]|entreprise|association|identit[ée]|directeur|directrice|responsable (de|du) (la )?(publication|site)|coordonn[ée]es|informations l[ée]gales|pr[ée]sentation)/iu';

	/** Hébergeurs courants : une ligne qui les cite n'est jamais l'adresse du client. */
	const HOSTS_RE = '/\b(ovh|o2switch|ionos|1&1|hostinger|infomaniak|gandi|planethoster|siteground|kinsta|wp ?engine|lws|hostpapa|amazon web services|aws|google cloud|scaleway|online sas|alwaysdata|nuxit|ex2|phpnet|wix|squarespace|shopify|automattic|wordpress\.com)\b/iu';

	/* ═══════════════════════════ Lancement ═══════════════════════════ */

	public static function run() {
		$found = array();
		$notes = array();
		$home  = home_url( '/' );
		$own   = self::host( $home );

		/* 1. Pages repérées. */
		$pages = self::find_pages();
		foreach ( $pages as $k => $id ) {
			$found[ $k ] = array( 'value' => $id, 'source' => 'Titre de la page', 'url' => get_permalink( $id ) );
		}

		/* 2. Textes. */
		$legal   = isset( $pages['legal_page'] ) ? self::page_html( $pages['legal_page'] ) : '';
		$contact = isset( $pages['contact_page'] ) ? self::page_html( $pages['contact_page'] ) : '';
		$front   = self::fetch( $home );
		if ( '' === $front ) {
			$notes[] = 'Page d’accueil illisible : le pied de page n’a pas été fouillé.';
		}
		$footer = '' !== $front ? self::footer_html( $front ) : '';

		$sets = array(
			'Mentions légales' => array( $legal, isset( $pages['legal_page'] ) ? get_permalink( $pages['legal_page'] ) : '' ),
			'Page contact'     => array( $contact, isset( $pages['contact_page'] ) ? get_permalink( $pages['contact_page'] ) : '' ),
			'Pied de page'     => array( $footer, $home ),
		);
		$extracted = array();
		foreach ( $sets as $label => $set ) {
			if ( '' !== $set[0] ) {
				$extracted[ $label ] = self::extract( $set[0], $own );
			}
		}

		/* Identifiants légaux : mentions légales d'abord. Coordonnées : page contact d'abord. */
		$order = array(
			'legal_name' => array( 'Mentions légales', 'Pied de page', 'Page contact' ),
			'siret'      => array( 'Mentions légales', 'Pied de page', 'Page contact' ),
			'vat'        => array( 'Mentions légales', 'Pied de page', 'Page contact' ),
			'address'    => array( 'Page contact', 'Pied de page', 'Mentions légales' ),
			'phone'      => array( 'Page contact', 'Pied de page', 'Mentions légales' ),
			'email'      => array( 'Page contact', 'Pied de page', 'Mentions légales' ),
		);
		foreach ( $order as $key => $labels ) {
			foreach ( $labels as $label ) {
				if ( empty( $extracted[ $label ][ $key ] ) ) {
					continue;
				}
				$v = $extracted[ $label ][ $key ];
				if ( 'address' === $key ) {
					foreach ( $v as $k2 => $v2 ) {
						$found[ $k2 ] = array( 'value' => $v2, 'source' => $label, 'url' => $sets[ $label ][1] );
					}
				} else {
					$found[ $key ] = array( 'value' => $v, 'source' => $label, 'url' => $sets[ $label ][1] );
				}
				break;
			}
		}

		/* SIREN déduit du numéro de TVA si aucun SIRET n'est écrit. */
		if ( empty( $found['siret'] ) && ! empty( $found['vat'] ) && preg_match( '/^FR\d{2}(\d{9})$/', $found['vat']['value'], $m ) ) {
			$found['siret'] = array( 'value' => $m[1], 'source' => 'N° de TVA', 'url' => $found['vat']['url'] );
		}

		/* 3. Profils sociaux : pied de page, sinon toute la page d'accueil. */
		if ( '' !== $front ) {
			$profiles = self::filter_profiles( self::links( $footer ), $own );
			$label    = 'Pied de page';
			if ( ! $profiles ) {
				$profiles = self::filter_profiles( self::links( $front ), $own );
				$label    = 'Page d’accueil';
			}
			if ( $profiles ) {
				$found['same_as'] = array( 'value' => $profiles, 'source' => $label, 'url' => $home );
			}
		}

		if ( ! $pages ) {
			$notes[] = 'Aucune page mentions légales ni contact repérée par son titre.';
		}
		Graphin_Identity::set_scanned( $found, $notes );
		return $found;
	}

	/* ═══════════════════════════ Pages ═══════════════════════════ */

	/** 'legal_page', 'privacy_page', 'contact_page' ou '' selon le titre et l'adresse d'une page. */
	public static function page_kind( $title, $slug ) {
		$t = strtolower( remove_accents( (string) $title . ' ' . str_replace( '-', ' ', (string) $slug ) ) );
		if ( preg_match( '/cookie/', $t ) ) {
			return '';
		}
		if ( preg_match( '/mentions? legales?|legal notice|informations legales|notice legale|^mentions\b|imprint|impressum/', $t ) ) {
			return 'legal_page';
		}
		if ( preg_match( '/confidentialite|privacy|donnees personnelles|vie privee|rgpd/', $t ) ) {
			return 'privacy_page';
		}
		if ( preg_match( '/\bcontact|nous (joindre|trouver|ecrire)|acces et contact/', $t ) ) {
			return 'contact_page';
		}
		return '';
	}

	/** Pages publiées repérées : le titre le plus court gagne (« Contact » plutôt que « Formulaire de contact pro »). */
	public static function find_pages() {
		$ids  = get_posts(
			array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'menu_order',
				'order'          => 'ASC',
			)
		);
		$best = array();
		foreach ( (array) $ids as $id ) {
			$title = (string) get_post_field( 'post_title', $id, 'raw' );
			$kind  = self::page_kind( $title, (string) get_post_field( 'post_name', $id, 'raw' ) );
			if ( '' === $kind ) {
				continue;
			}
			if ( ! isset( $best[ $kind ] ) || mb_strlen( $title ) < $best[ $kind ][1] ) {
				$best[ $kind ] = array( (int) $id, mb_strlen( $title ) );
			}
		}
		$out = array();
		foreach ( $best as $kind => $b ) {
			$out[ $kind ] = $b[0];
		}
		return $out;
	}

	/** HTML d'une page : son contenu en base, sinon la page affichée (constructeurs qui stockent ailleurs). */
	private static function page_html( $id ) {
		$html = (string) get_post_field( 'post_content', $id, 'raw' );
		if ( mb_strlen( trim( self::text( $html ) ) ) < 150 ) {
			$live = self::fetch( get_permalink( $id ) );
			if ( '' !== $live ) {
				$html = self::main_html( $live );
			}
		}
		return $html;
	}

	/** Lecture d'une page du site par une requête locale. */
	private static function fetch( $url ) {
		if ( ! $url ) {
			return '';
		}
		$r = wp_remote_get(
			$url,
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'sslverify'   => false,
				'user-agent'  => 'Graphin-Identity/' . ( defined( 'GRAPHIN_IDENTITY_VERSION' ) ? GRAPHIN_IDENTITY_VERSION : '1' ),
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return '';
		}
		return (string) wp_remote_retrieve_body( $r );
	}

	/** Partie principale d'une page affichée (sans en-tête ni pied de page quand on sait les repérer). */
	private static function main_html( $html ) {
		if ( preg_match( '#<main\b.*?</main>#is', $html, $m ) ) {
			return $m[0];
		}
		$cut = self::footer_pos( $html );
		return false !== $cut ? substr( $html, 0, $cut ) : $html;
	}

	private static function footer_pos( $html ) {
		$pos = false;
		foreach ( array( '<footer', 'id="footer"', "id='footer'", 'id="socket"', 'site-footer', 'elementor-location-footer', 'footer-widgets' ) as $needle ) {
			$p = stripos( $html, $needle );
			if ( false !== $p && ( false === $pos || $p < $pos ) ) {
				$pos = $p;
			}
		}
		return $pos;
	}

	/** Pied de page de l'accueil ; à défaut, le dernier quart de la page. */
	public static function footer_html( $html ) {
		$html = preg_replace( '#<(script|style|noscript|template)\b.*?</\1>#is', ' ', $html );
		$pos  = self::footer_pos( $html );
		if ( false === $pos ) {
			$pos = (int) floor( strlen( $html ) * 0.75 );
		}
		return substr( $html, $pos );
	}

	/* ═══════════════════════════ Texte ═══════════════════════════ */

	/** HTML (ou contenu à shortcodes) → texte, une ligne par bloc. */
	public static function text( $html ) {
		$html = preg_replace( '#<(script|style|noscript|template)\b.*?</\1>#is', ' ', (string) $html );
		$html = preg_replace( '/\[\/?[a-zA-Z_][\w\-]*(\s[^\]]*)?\]/', "\n", $html );
		$html = preg_replace( '#<br\s*/?>|</(p|div|li|h[1-6]|tr|td|th|section|article|address|dd|dt)>#i', "\n", $html );
		$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", "\t" ), ' ', $text );
		$out  = array();
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$line = trim( preg_replace( '/ {2,}/', ' ', $line ) );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return implode( "\n", $out );
	}

	/** Lignes qui parlent de l'éditeur du site. */
	public static function owner_lines( $text, $own_host = '' ) {
		$state  = 'owner';
		$out    = array();
		$agency = self::agency_re( $own_host );
		foreach ( explode( "\n", $text ) as $line ) {
			if ( preg_match( self::OTHER_RE, $line ) || preg_match( self::HOSTS_RE, $line ) ) {
				$state = 'other';
				continue;
			}
			if ( preg_match( self::OWNER_RE, $line ) ) {
				$state = 'owner';
			}
			if ( 'owner' === $state && ( '' === $agency || ! preg_match( $agency, $line ) ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Agences web dont le nom figure dans les crédits : leurs lignes sont
	 * écartées, sauf sur leur propre site. Filtre graphin_identity_agencies.
	 */
	private static function agency_re( $own_host ) {
		$agencies = (array) apply_filters( 'graphin_identity_agencies', array( 'graph-in.fr' => 'graph[\'’ -]?in' ) );
		$parts    = array();
		foreach ( $agencies as $host => $re ) {
			if ( '' !== $own_host && false !== strpos( $own_host, (string) $host ) ) {
				continue;
			}
			$parts[] = '(?:' . $re . ')';
		}
		return $parts ? '/' . implode( '|', $parts ) . '/iu' : '';
	}

	/* ═══════════════════════════ Extraction ═══════════════════════════ */

	/** Valeurs trouvées dans un bloc HTML : legal_name, siret, vat, address, phone, email. */
	public static function extract( $html, $own_host = '' ) {
		$lines = self::owner_lines( self::text( $html ), $own_host );
		$text  = implode( "\n", $lines );
		$owner = self::owner_html( $html, $own_host );
		$out   = array();

		$siret = self::siret( $text );
		if ( '' !== $siret ) {
			$out['siret'] = $siret;
		}
		$vat = self::vat( $text );
		if ( '' !== $vat ) {
			$out['vat'] = $vat;
		}
		$name = self::legal_name( $lines );
		if ( '' !== $name ) {
			$out['legal_name'] = $name;
		}
		$addr = self::address( $lines );
		if ( $addr ) {
			$out['address'] = $addr;
		}
		$phone = self::phone( $owner, $text );
		if ( '' !== $phone ) {
			$out['phone'] = $phone;
		}
		$email = self::email( $owner, $text, $own_host );
		if ( '' !== $email ) {
			$out['email'] = $email;
		}
		return $out;
	}

	/** Le HTML privé des blocs hébergeur et crédits (pour lire les liens tel: et mailto:). */
	private static function owner_html( $html, $own_host ) {
		$keep = array();
		$all  = preg_split( '#(?=<(?:p|div|li|h[1-6]|tr|section|address|br)\b)#i', (string) $html );
		$agency = self::agency_re( $own_host );
		$state  = 'owner';
		foreach ( $all as $chunk ) {
			$t = trim( self::text( $chunk ) );
			if ( '' !== $t ) {
				if ( preg_match( self::OTHER_RE, $t ) || preg_match( self::HOSTS_RE, $t ) ) {
					$state = 'other';
					continue;
				}
				if ( preg_match( self::OWNER_RE, $t ) ) {
					$state = 'owner';
				}
				if ( '' !== $agency && preg_match( $agency, $t ) ) {
					continue;
				}
			}
			if ( 'owner' === $state ) {
				$keep[] = $chunk;
			}
		}
		return implode( '', $keep );
	}

	public static function siret( $text ) {
		if ( preg_match_all( '/\bSIRE([TN])\b[^0-9\n]{0,20}((?:\d[ .\-]?){9,14})/iu', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$d = preg_replace( '/\D/', '', $hit[2] );
				$d = strtoupper( $hit[1] ) === 'T' ? substr( $d, 0, 14 ) : substr( $d, 0, 9 );
				if ( ( 14 === strlen( $d ) || 9 === strlen( $d ) ) && self::luhn( $d ) ) {
					return $d;
				}
			}
		}
		if ( preg_match( '/\bR\.?\s?C\.?\s?S\.?\b[^0-9\n]{0,40}?((?:\d ?){9})\b/iu', $text, $m ) ) {
			$d = preg_replace( '/\D/', '', $m[1] );
			if ( self::luhn( $d ) ) {
				return $d;
			}
		}
		return '';
	}

	/** Clé de Luhn (SIREN et SIRET ; La Poste fait exception, acceptée). */
	public static function luhn( $digits ) {
		if ( 0 === strpos( $digits, '356000000' ) ) {
			return true;
		}
		$sum = 0;
		$len = strlen( $digits );
		for ( $i = 0; $i < $len; $i++ ) {
			$n = (int) $digits[ $len - 1 - $i ];
			if ( $i % 2 ) {
				$n *= 2;
				if ( $n > 9 ) {
					$n -= 9;
				}
			}
			$sum += $n;
		}
		return 0 === $sum % 10;
	}

	public static function vat( $text ) {
		if ( preg_match_all( '/\bFR[ .]?([0-9A-Z]{2})[ .]?(\d{3})[ .]?(\d{3})[ .]?(\d{3})\b/u', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$siren = $hit[2] . $hit[3] . $hit[4];
				$key   = $hit[1];
				if ( ctype_digit( $key ) && (int) $key !== ( 12 + 3 * ( (int) $siren % 97 ) ) % 97 ) {
					continue;
				}
				return 'FR' . $key . $siren;
			}
		}
		return '';
	}

	public static function legal_name( array $lines ) {
		$labels = array(
			'/^\W{0,4}(?:raison sociale|d[ée]nomination(?: sociale)?|nom de (?:la soci[ée]t[ée]|l[\'’]entreprise|l[\'’]association|la structure))\s*:?\s*(.*)$/iu',
			'/(?:site (?:est )?)?(?:[ée]dit[ée]|publi[ée]) par\s*:?\s*(?:la soci[ée]t[ée]|l[\'’]entreprise|l[\'’]association)?\s*(.*)$/iu',
			'/^\W{0,4}(?:[ée]diteur|propri[ée]taire)(?: du site)?\s*:\s*(.*)$/iu',
			'/^\W{0,4}(?:[ée]diteur|propri[ée]taire)(?: du site)?\s*$/iu',
		);
		foreach ( $labels as $re ) {
			foreach ( $lines as $i => $line ) {
				if ( ! preg_match( $re, $line, $m ) ) {
					continue;
				}
				$cand = isset( $m[1] ) ? trim( $m[1] ) : '';
				if ( '' === self::clean_name( $cand ) && isset( $lines[ $i + 1 ] ) ) {
					$cand = $lines[ $i + 1 ];
				}
				$cand = self::clean_name( $cand );
				if ( '' !== $cand ) {
					return $cand;
				}
			}
		}
		return '';
	}

	/** Coupe ce qui suit le nom : capital, SIRET, adresse… */
	private static function clean_name( $s ) {
		$s = preg_split( '/\s*(?:,|;|\(|\s[-–—]\s|\bau capital\b|\bimmatricul|\bSIRE[TN]\b|\bRCS\b|\bdont le si[èe]ge|\bsi[èe]ge social|\bdomicili|\bsitu[ée]e?\b|\brepr[ée]sent[ée]e?\b|\bn°|\b\d{5}\b|\bsis\b)/iu', $s );
		$s = trim( $s[0], " \t.:-–«»\"'" );
		if ( mb_strlen( $s ) < 2 || mb_strlen( $s ) > 80 || preg_match( '/^(www\.|https?:)|\b(site|pr[ée]sent|internet)\b/iu', $s ) || preg_match( '/@|\d{4,}/', $s ) ) {
			return '';
		}
		return $s;
	}

	/** Adresse : la première ligne avec un code postal et une ville, et la rue sur la même ligne ou juste avant. */
	public static function address( array $lines ) {
		$street_re = '/\b(\d{1,4}\s?(bis|ter)?\b|rue|avenue|av\.|boulevard|bd|place|chemin|route|all[ée]e|impasse|quai|cours|square|zone|za|zi|zac|lieu[- ]dit|rond[- ]point|parc|esplanade|faubourg|passage|r[ée]sidence|b[âa]timent|bp\s?\d|cs\s?\d|le bourg|la )\b/iu';
		foreach ( $lines as $i => $line ) {
			if ( ! preg_match( '/(?<![\d\w])((?:0[1-9]|[1-8]\d|9[0-5]|97[1-8]|98[46-9])\d{3})\s+([A-ZÀ-Ý][\p{L}\'’\- ]{1,40}?(?:\s+(?i:cedex)(?:\s*\d{1,3})?)?)(?=\s*(?:$|,|\.|;|\||\(|\s[-–—]\s|\s(?:t[ée]l|tel|t[ée]l[ée]phone|france|email|e-mail|mail|siret|siren|rcs|fax|portable)\b))/u', $line, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			$postal = $m[1][0];
			$city   = trim( $m[2][0] );
			$before = trim( substr( $line, 0, $m[1][1] ), " ,-–:" );
			$before = preg_replace( '/^.*?(?:adresse|si[èe]ge(?: social)?|situ[ée]e? (?:au|à)|domicili[ée]e? (?:au|à)|sis)\s*:?\s*/iu', '', $before );
			$street = self::street_part( $before, $street_re );
			if ( '' === $street && $i > 0 && mb_strlen( $lines[ $i - 1 ] ) < 90 ) {
				$prev   = preg_replace( '/^.*?(?:adresse|si[èe]ge(?: social)?)\s*:?\s*/iu', '', $lines[ $i - 1 ] );
				$street = self::street_part( $prev, $street_re );
			}
			$city = preg_replace( '/\bcedex\b/iu', 'Cedex', $city );
			return array_filter(
				array(
					'street'      => $street,
					'postal_code' => $postal,
					'city'        => $city,
					'country'     => 'FR',
				)
			);
		}
		return array();
	}

	/** Garde la partie rue d'un morceau de ligne (« Graph'in, 12 rue X » → « 12 rue X »). */
	private static function street_part( $s, $street_re ) {
		$s     = preg_replace( '/^.*:\s*/u', '', trim( $s ) );
		$parts = preg_split( '/\s*(?:,|\s[-–—|]\s)\s*/u', $s );
		foreach ( $parts as $j => $p ) {
			if ( preg_match( '/^\d/u', $p ) || preg_match( $street_re, $p ) ) {
				$street = trim( implode( ', ', array_slice( $parts, $j ) ), " ,-–:" );
				return mb_strlen( $street ) <= 90 && ! preg_match( '/@|\d{6,}/', $street ) ? $street : '';
			}
		}
		return '';
	}

	/** Téléphone : lien tel: d'abord, sinon un numéro français écrit en clair. */
	public static function phone( $html, $text ) {
		if ( preg_match_all( '/href\s*=\s*["\']tel:([^"\']+)["\']/i', (string) $html, $m ) ) {
			foreach ( $m[1] as $raw ) {
				$p = self::format_phone( rawurldecode( $raw ) );
				if ( '' !== $p ) {
					return $p;
				}
			}
		}
		if ( preg_match_all( '/(?<![\d\w])(?:\+33\s?(?:\(0\)\s?)?|0033\s?|0)[1-9](?:[\s.\-]?\d{2}){4}(?!\d)/u', (string) $text, $m ) ) {
			foreach ( $m[0] as $raw ) {
				$p = self::format_phone( $raw );
				if ( '' !== $p ) {
					return $p;
				}
			}
		}
		return '';
	}

	/** « +33240123456 » ou « 02.40.12.34.56 » → « 02 40 12 34 56 ». Numéros étrangers gardés tels quels. */
	public static function format_phone( $raw ) {
		$raw    = trim( $raw );
		$digits = preg_replace( '/\D/', '', $raw );
		if ( preg_match( '/^(?:33|0033)0?([1-9]\d{8})$/', $digits, $m ) ) {
			$digits = '0' . $m[1];
		}
		if ( preg_match( '/^0[1-9]\d{8}$/', $digits ) ) {
			return trim( chunk_split( $digits, 2, ' ' ) );
		}
		return ( 0 === strpos( $raw, '+' ) && strlen( $digits ) >= 8 && strlen( $digits ) <= 15 ) ? $raw : '';
	}

	/** E-mail : lien mailto: d'abord, de préférence sur le domaine du site. */
	public static function email( $html, $text, $own_host ) {
		$cands = array();
		if ( preg_match_all( '/href\s*=\s*["\']mailto:([^"\'?]+)/i', (string) $html, $m ) ) {
			$cands = array_map( 'rawurldecode', $m[1] );
		}
		if ( preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $text, $m ) ) {
			$cands = array_merge( $cands, $m[0] );
		}
		$ok = array();
		foreach ( $cands as $c ) {
			$c = strtolower( trim( $c ) );
			if ( ! is_email( $c ) || preg_match( '/\.(png|jpe?g|gif|webp|svg|avif)$|@(example|exemple|domain|domaine|sentry|wixpress|email)\.|^(noreply|no-reply|wordpress)@/i', $c ) ) {
				continue;
			}
			$ok[] = $c;
		}
		$base = preg_replace( '/^www\./', '', (string) $own_host );
		foreach ( $ok as $c ) {
			if ( '' !== $base && substr( $c, -strlen( '@' . $base ) ) === '@' . $base ) {
				return $c;
			}
		}
		return $ok ? $ok[0] : '';
	}

	/* ═══════════════════════════ Profils sociaux ═══════════════════════════ */

	/** Liens d'un bloc HTML. */
	public static function links( $html ) {
		if ( ! preg_match_all( '/href\s*=\s*["\']([^"\']+)["\']/i', (string) $html, $m ) ) {
			return array();
		}
		return array_map( 'html_entity_decode', $m[1] );
	}

	/**
	 * Garde les liens vers des profils (page Facebook, compte Instagram,
	 * page LinkedIn, chaîne YouTube, fiche Google…), sans les liens de partage.
	 */
	public static function filter_profiles( array $urls, $own_host = '' ) {
		$rules = array(
			'#^(?:www\.|m\.|fr-fr\.)?facebook\.com/(?!sharer|share|dialog|plugins|tr\b|events|hashtag|groups|login|watch)(profile\.php\?id=\d+|[\w.\-]+(?:/[\w.\-]+)?)/?$#i',
			'#^(?:www\.)?instagram\.com/(?!p/|reel|explore|stories|share)([\w.]+)/?$#i',
			'#^(?:[a-z]{2,3}\.|www\.)?linkedin\.com/(company|school|in|showcase)/[^/?\#]+/?$#i',
			'#^(?:www\.)?(?:x|twitter)\.com/(?!intent|share|hashtag|i/|search|home)(\w{1,30})/?$#i',
			'#^(?:www\.|m\.)?youtube\.com/(@[\w.\-]+|channel/[\w\-]+|c/[\w.\-]+|user/[\w.\-]+)/?$#i',
			'#^(?:www\.)?tiktok\.com/@[\w.\-]+/?$#i',
			'#^(?:[a-z]{2}\.|www\.)?pinterest\.(?:com|fr)/(?!pin/)[\w\-]+/?$#i',
			'#^(?:www\.)?threads\.(?:net|com)/@[\w.]+/?$#i',
			'#^bsky\.app/profile/[\w.\-]+/?$#i',
			'#^(?:g\.page/[\w\-]+|maps\.app\.goo\.gl/\w+|goo\.gl/maps/\w+|g\.co/kgs/\w+|(?:www\.)?google\.[a-z.]+/maps/place/[^?\#]+|maps\.google\.[a-z.]+/\?cid=\d+)/?$#i',
		);
		$agency = self::agency_re( $own_host );
		$out    = array();
		$seen   = array();
		foreach ( $urls as $u ) {
			$u = trim( (string) $u );
			if ( ! preg_match( '#^(?:https?:)?//([^/]+)(/[^\#]*)?#i', $u, $m ) ) {
				continue;
			}
			$host = strtolower( $m[1] );
			$path = isset( $m[2] ) ? $m[2] : '/';
			/* Seul l'identifiant numérique de profile.php et le cid de Maps gardent leur requête. */
			if ( ! preg_match( '#^/profile\.php\?id=\d+|^/\?cid=\d+#', $path ) ) {
				$path = preg_replace( '/\?.*$/', '', $path );
			}
			$path  = rtrim( $path, '/' );
			$probe = $host . $path;
			$keep  = false;
			foreach ( $rules as $re ) {
				if ( preg_match( $re, $probe ) ) {
					$keep = true;
					break;
				}
			}
			if ( ! $keep || ( '' !== $agency && preg_match( $agency, $probe ) ) ) {
				continue;
			}
			$clean = 'https://' . $host . $path;
			$key   = strtolower( preg_replace( '/^(www\.|m\.)/', '', $host ) . $path );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $clean;
			}
		}
		return array_slice( $out, 0, 12 );
	}

	public static function host( $url ) {
		$h = wp_parse_url( $url, PHP_URL_HOST );
		return $h ? strtolower( (string) $h ) : '';
	}
}
