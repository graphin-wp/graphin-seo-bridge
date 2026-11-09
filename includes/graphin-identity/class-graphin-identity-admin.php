<?php
/**
 * Écran Réglages > Identité du site : chaque champ montre sa valeur
 * automatique et sa source ; une saisie la remplace, un champ vidé la rend.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Graphin_Identity_Admin {

	const PAGE  = 'graphin-identite';
	const NONCE = 'graphin_identity';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_graphin_identity_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_graphin_identity_scan', array( __CLASS__, 'scan' ) );
	}

	public static function menu() {
		add_options_page( 'Identité du site', 'Identité du site', 'manage_options', self::PAGE, array( __CLASS__, 'render' ) );
	}

	private static function back( $msg ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'gid_msg' => $msg ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( self::NONCE );
		$in     = isset( $_POST['gid'] ) && is_array( $_POST['gid'] ) ? wp_unslash( $_POST['gid'] ) : array(); // phpcs:ignore
		$values = array();
		foreach ( array_keys( Graphin_Identity::fields() ) as $k ) {
			$values[ $k ] = isset( $in[ $k ] ) ? $in[ $k ] : '';
		}
		Graphin_Identity::set_manual( $values );
		self::back( 'saved' );
	}

	public static function scan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}
		check_admin_referer( self::NONCE );
		Graphin_Identity_Scan::run();
		self::back( 'scanned' );
	}

	/** Valeur lisible pour l'écran. */
	public static function display( $key, $value ) {
		$f = Graphin_Identity::fields();
		if ( Graphin_Identity::is_blank_value( $value ) ) {
			return '';
		}
		$type = isset( $f[ $key ] ) ? $f[ $key ]['type'] : 'text';
		if ( 'page' === $type ) {
			return get_the_title( (int) $value );
		}
		if ( 'urls' === $type ) {
			return implode( ', ', (array) $value );
		}
		if ( 'image' === $type && ctype_digit( (string) $value ) ) {
			$url = wp_get_attachment_image_url( (int) $value, 'full' );
			return $url ? $url : '#' . $value;
		}
		return (string) $value;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$d                = Graphin_Identity::data();
		$manual           = (array) $d['manual'];
		list( $auto, $as ) = Graphin_Identity::resolve( false );
		$msg              = isset( $_GET['gid_msg'] ) ? sanitize_key( wp_unslash( $_GET['gid_msg'] ) ) : ''; // phpcs:ignore
		$logo             = Graphin_Identity::logo_url();
		?>
		<div class="wrap">
			<h1>Identité du site</h1>
			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p>Fiche enregistrée.</p></div>
			<?php elseif ( 'scanned' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p>Fouille terminée : <?php echo (int) count( (array) $d['scanned'] ); ?> valeurs trouvées.</p></div>
			<?php endif; ?>
			<p>Ces informations servent aux extensions Graph’in : bandeau et politique de cookies, balises SEO et données structurées, fichiers pour les IA. Laissez un champ vide pour garder la valeur trouvée automatiquement (indiquée en gris, avec sa source).</p>
			<p>
				Dernière fouille du site :
				<strong><?php echo $d['scanned_at'] ? esc_html( date_i18n( 'j F Y à H:i', (int) $d['scanned_at'] ) ) : 'jamais'; ?></strong>.
				<?php foreach ( (array) $d['scan_notes'] as $note ) : ?>
					<br><span style="color:#b32d2e;"><?php echo esc_html( $note ); ?></span>
				<?php endforeach; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 16px;">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="graphin_identity_scan">
				<?php submit_button( 'Fouiller le site maintenant', 'secondary', 'submit', false ); ?>
				<span class="description">Relit les mentions légales, la page contact et le pied de page de l’accueil.</span>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="action" value="graphin_identity_save">
				<table class="form-table" role="presentation" style="max-width:900px;">
				<?php
				foreach ( Graphin_Identity::fields() as $key => $f ) :
					$id    = 'gid-' . $key;
					$name  = 'gid[' . $key . ']';
					$mine  = isset( $manual[ $key ] ) ? $manual[ $key ] : '';
					$found = self::display( $key, $auto[ $key ] );
					?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $f['label'] ); ?></label></th>
						<td>
						<?php
						if ( 'page' === $f['type'] ) {
							wp_dropdown_pages(
								array(
									'name'              => esc_attr( $name ),
									'id'                => esc_attr( $id ),
									'selected'          => (int) $mine,
									'show_option_none'  => '' !== $found ? '— Automatique : ' . $found . ' —' : '— Automatique (aucune trouvée) —',
									'option_none_value' => 0,
								)
							);
						} elseif ( 'urls' === $f['type'] ) {
							echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text" placeholder="' . esc_attr( implode( "\n", (array) $auto[ $key ] ) ) . '">' . esc_textarea( implode( "\n", (array) $mine ) ) . '</textarea>';
						} else {
							$class = in_array( $f['type'], array( 'digits', 'vat', 'country' ), true ) ? 'regular-text' : 'large-text';
							echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $mine ) . '" placeholder="' . esc_attr( $found ) . '" class="' . esc_attr( $class ) . '">';
						}
						if ( 'image' === $f['type'] && $logo ) {
							echo '<p><img src="' . esc_url( $logo ) . '" alt="" style="max-width:200px;max-height:80px;height:auto;"></p>';
						}
						$info = '' !== $found ? 'Automatique : ' . $found . ( '' !== $as[ $key ] ? ' (' . $as[ $key ] . ')' : '' ) : 'Rien trouvé automatiquement.';
						if ( ! Graphin_Identity::is_blank_value( $mine ) ) {
							$info = 'Saisi à la main. ' . ( '' !== $found ? 'Sans cette saisie : ' . $found . ' (' . $as[ $key ] . ').' : 'Rien trouvé automatiquement.' );
						}
						echo '<p class="description">' . esc_html( $info ) . ( ! empty( $f['help'] ) ? '<br>' . esc_html( $f['help'] ) : '' ) . '</p>';
						?>
						</td>
					</tr>
				<?php endforeach; ?>
				</table>
				<?php submit_button( 'Enregistrer la fiche' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Résumé en lecture seule pour l'écran d'une extension : quelques champs,
	 * leur valeur, leur source et le lien vers la fiche.
	 */
	public static function summary( array $keys ) {
		$all     = Graphin_Identity::all();
		$sources = Graphin_Identity::sources();
		$fields  = Graphin_Identity::fields();
		$out     = '<table class="widefat striped" style="max-width:820px;margin:0 0 8px;"><tbody>';
		foreach ( $keys as $k ) {
			if ( ! isset( $fields[ $k ] ) ) {
				continue;
			}
			$v    = self::display( $k, isset( $all[ $k ] ) ? $all[ $k ] : '' );
			$out .= '<tr><th scope="row" style="width:240px;">' . esc_html( $fields[ $k ]['label'] ) . '</th><td>'
				. ( '' !== $v ? esc_html( $v ) . ' <span class="description">(' . esc_html( $sources[ $k ] ) . ')</span>' : '<span class="description">Non renseigné</span>' )
				. '</td></tr>';
		}
		$out .= '</tbody></table><p><a class="button" href="' . esc_url( Graphin_Identity::admin_url() ) . '">Modifier la fiche d’identité du site</a></p>';
		return $out;
	}
}
