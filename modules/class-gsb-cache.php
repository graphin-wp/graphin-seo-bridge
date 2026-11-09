<?php
/**
 * Graph'in SEO Bridge : en-têtes de cache navigateur.
 *
 * Éteint par défaut. Une fois activé (Réglages → SEO Bridge) :
 * - bloc .htaccess (Apache) qui donne une durée de cache aux images, polices, CSS et JS ;
 * - pages publiques des visiteurs anonymes : Cache-Control avec revalidation et ETag ;
 *   si la page n'a pas changé, réponse 304 sans corps (aucune page n'est servie périmée).
 * Ce n'est pas un cache de pages : le serveur génère toujours la page.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GSB_Cache
{
    const OPT    = 'graphin_seo_cache';
    const MARKER = "Graph'in SEO Bridge cache";

    public static function init()
    {
        if (self::enabled()) {
            add_filter('wp_headers', [__CLASS__, 'page_headers'], 20);
            add_action('template_redirect', [__CLASS__, 'start_etag'], 0);
        }
    }

    public static function enabled(): bool
    {
        return (bool) get_option(self::OPT, false);
    }

    /** Active ou coupe le module. Retourne true si le .htaccess a pu être écrit. */
    public static function set_enabled(bool $on): bool
    {
        update_option(self::OPT, $on, true);
        return $on ? self::write_htaccess() : self::remove_htaccess();
    }

    /* ═══════════════════════════ Pages publiques ═══════════════════════════ */

    public static function page_headers(array $headers): array
    {
        foreach ($headers as $name => $_) {
            if (0 === strcasecmp($name, 'Cache-Control')) {
                return $headers;
            }
        }
        if (self::anonymous_page_request()) {
            $headers['Cache-Control'] = 'max-age=0, must-revalidate';
        }
        return $headers;
    }

    /** Page publique demandée en GET par un visiteur anonyme, sans contenu personnalisé. */
    private static function anonymous_page_request(): bool
    {
        if (is_admin() || is_user_logged_in() || is_preview() || is_search() || is_404() || is_feed()
            || post_password_required() || (defined('DONOTCACHEPAGE') && DONOTCACHEPAGE)
            || !isset($_SERVER['REQUEST_METHOD']) || 'GET' !== $_SERVER['REQUEST_METHOD']) {
            return false;
        }
        foreach (array_keys($_COOKIE) as $cookie) {
            if (preg_match('/^(wordpress_logged_in|comment_author|wp-postpass|woocommerce_|wp_woocommerce_)/', (string) $cookie)) {
                return false;
            }
        }
        return true;
    }

    /* ═══════════════════════════ ETag et réponse 304 ═══════════════════════════ */

    public static function start_etag()
    {
        if (self::anonymous_page_request()) {
            ob_start([__CLASS__, 'etag_callback']);
        }
    }

    /**
     * Signe la page avec un ETag (empreinte du HTML). Si le navigateur la connaît déjà
     * et que rien n'a changé, répond 304 sans renvoyer le corps. Jamais de page périmée.
     */
    public static function etag_callback($html)
    {
        if ('' === $html || 200 !== http_response_code()) {
            return $html;
        }
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'ETag:')) {
                return $html;
            }
        }
        $etag = 'W/"' . md5($html) . '"';
        header('ETag: ' . $etag);
        $sent = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string) wp_unslash($_SERVER['HTTP_IF_NONE_MATCH']) : '';
        foreach (explode(',', $sent) as $candidate) {
            /* Apache (mod_deflate) ajoute -gzip ou -br à l'ETag. */
            if (preg_replace('/-(gzip|br)"$/', '"', trim($candidate)) === $etag) {
                http_response_code(304);
                return '';
            }
        }
        return $html;
    }

    /* ═══════════════════════════ .htaccess ═══════════════════════════ */

    public static function rules(): array
    {
        return [
            '<IfModule mod_headers.c>',
            '<FilesMatch "\.(?i:jpe?g|png|gif|webp|avif|svg|ico)$">',
            'Header set Cache-Control "public, max-age=15552000"',
            '</FilesMatch>',
            '<FilesMatch "\.(?i:woff2?|ttf|otf|eot)$">',
            'Header set Cache-Control "public, max-age=31536000"',
            '</FilesMatch>',
            '<FilesMatch "\.(?i:css|js)$">',
            'Header set Cache-Control "public, max-age=2592000"',
            '</FilesMatch>',
            '</IfModule>',
        ];
    }

    private static function htaccess_path(): string
    {
        return trailingslashit(get_home_path()) . '.htaccess';
    }

    private static function load_wp_files()
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/misc.php';
    }

    private static function can_write(): bool
    {
        global $is_apache;
        if (!$is_apache) {
            return false;
        }
        $file = self::htaccess_path();
        return file_exists($file) ? is_writable($file) : is_writable(dirname($file));
    }

    public static function write_htaccess(): bool
    {
        self::load_wp_files();
        if (!self::can_write()) {
            return false;
        }
        return (bool) insert_with_markers(self::htaccess_path(), self::MARKER, self::rules());
    }

    public static function remove_htaccess(): bool
    {
        self::load_wp_files();
        if (!file_exists(self::htaccess_path()) || !self::can_write()) {
            return true;
        }
        return (bool) insert_with_markers(self::htaccess_path(), self::MARKER, []);
    }

    public static function htaccess_status(): string
    {
        $file = self::htaccess_path();
        if (!file_exists($file)) {
            return 'absent';
        }
        $txt = (string) file_get_contents($file);
        return false !== strpos($txt, 'max-age=15552000') ? 'present' : 'absent';
    }
}
