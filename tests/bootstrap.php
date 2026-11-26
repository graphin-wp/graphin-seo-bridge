<?php
/**
 * Banc de tests en ligne de commande pour Graph'in SEO Bridge.
 *
 * Pas de WordPress ici : les fonctions du cœur utilisées par l'extension
 * sont remplacées par des doubles minimalistes, et la base par SQLite en
 * mémoire (tables posts et postmeta), pour que les requêtes SQL de
 * l'extension tournent vraiment.
 *
 * Usage : php tests/run.php [dossier de l'extension]
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function ($no, $str, $file, $line) {
    throw new ErrorException($str, 0, $no, $file, $line);
});

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);
define('ARRAY_A', 'ARRAY_A');

/* ═══════════════ État du faux WordPress ═══════════════ */

function t_reset(array $over = [])
{
    $GLOBALS['T'] = array_merge([
        'home'       => 'https://example-brisset.test/',
        'options'    => ['blog_public' => 1, 'page_on_front' => 0],
        'users'      => [],
        'usermeta'   => [],
        'terms'      => [],
        'thumbs'     => [],
        'attach'     => [],
        'cond'       => [],
        'queried'    => 0,
        'current'    => 0,
        'caps'       => [],
        'transients' => [],
        'remote'     => [],
        'locale'     => 'fr_FR',
    ], $over);
    $GLOBALS['wpdb'] = new T_Wpdb();
}

final class T_Wpdb
{
    public $posts    = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    /** @var PDO */
    public $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_author INTEGER, post_title TEXT, post_name TEXT, post_content TEXT, post_excerpt TEXT, post_parent INTEGER DEFAULT 0, post_password TEXT DEFAULT "", post_date_gmt TEXT, post_modified_gmt TEXT)');
        $this->pdo->exec('CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
    }

    public function esc_like($t)
    {
        return addcslashes((string) $t, '_%\\');
    }

    public function prepare($sql, ...$args)
    {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $i = 0;
        return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
            $v = $args[$i++];
            return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote((string) $v);
        }, $sql);
    }

    public function get_results($sql, $mode = null)
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function get_col($sql)
    {
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }

    public function get_var($sql)
    {
        $v = $this->pdo->query($sql)->fetchColumn();
        return false === $v ? null : $v;
    }

    public function update($table, $data, $where, $f = null, $wf = null)
    {
        $set = [];
        foreach ($data as $k => $v) {
            $set[] = $k . ' = ' . $this->pdo->quote((string) $v);
        }
        $w = [];
        foreach ($where as $k => $v) {
            $w[] = $k . ' = ' . $this->pdo->quote((string) $v);
        }
        if (!empty($GLOBALS['T']['fail_update'])) {
            return false;
        }
        return $this->pdo->exec('UPDATE ' . $table . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $w));
    }
}

/* ═══════════════ Classes du cœur ═══════════════ */

class WP_Error
{
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = '')
    {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }
    public function get_error_message()
    {
        return $this->message;
    }
    public function get_error_code()
    {
        return $this->code;
    }
}

class WP_Post
{
    public $ID;
    public $post_type = 'post';
    public $post_status = 'publish';
    public $post_author = 0;
    public $post_title = '';
    public $post_name = '';
    public $post_content = '';
    public $post_excerpt = '';
    public $post_parent = 0;
    public $post_password = '';
    public $post_date_gmt = '2026-01-10 10:00:00';
    public $post_modified_gmt = '2026-02-10 10:00:00';
    public function __construct(array $row)
    {
        foreach ($row as $k => $v) {
            $this->$k = $v;
        }
        $this->ID          = (int) $this->ID;
        $this->post_author = (int) $this->post_author;
    }
}

class WP_User
{
    public $ID;
    public $user_login = '';
    public $user_nicename = '';
    public $display_name = '';
    public $first_name = '';
    public $last_name = '';
    public $description = '';
    public $user_url = '';
    public $roles = [];
    public function __construct(array $u)
    {
        foreach ($u as $k => $v) {
            $this->$k = $v;
        }
    }
}

class WP_Term
{
    public $term_id;
    public $name;
    public $slug;
    public $taxonomy;
    public $description = '';
}

class WP_REST_Request implements ArrayAccess
{
    private $params  = [];
    private $headers = [];
    public function __construct($method = 'GET', $route = '')
    {
    }
    public function set_param($k, $v)
    {
        $this->params[$k] = $v;
    }
    public function get_param($k)
    {
        return $this->params[$k] ?? null;
    }
    public function get_params()
    {
        return $this->params;
    }
    public function set_header($k, $v)
    {
        $this->headers[strtolower($k)] = $v;
    }
    public function get_header($k)
    {
        return $this->headers[strtolower($k)] ?? null;
    }
    #[\ReturnTypeWillChange]
    public function offsetExists($o)
    {
        return isset($this->params[$o]);
    }
    #[\ReturnTypeWillChange]
    public function offsetGet($o)
    {
        return $this->params[$o] ?? null;
    }
    #[\ReturnTypeWillChange]
    public function offsetSet($o, $v)
    {
        $this->params[$o] = $v;
    }
    #[\ReturnTypeWillChange]
    public function offsetUnset($o)
    {
        unset($this->params[$o]);
    }
}

/* Fiche d'identité : double (la vraie bibliothèque a son propre cycle de vie). */
class Graphin_Identity
{
    public static function all()
    {
        return ($GLOBALS['T']['identity'] ?? []) + [
            'name' => 'Brisset', 'description' => 'Menuiserie charpente', 'org_name' => 'Établissements Brisset',
            'logo' => '', 'same_as' => [], 'facebook' => '', 'legal_name' => '',
        ];
    }
    public static function manual()
    {
        return [];
    }
    public static function set_manual(array $v)
    {
    }
    public static function fill_manual(array $v)
    {
    }
    public static function schema_properties()
    {
        return [];
    }
}
class Graphin_Identity_Admin
{
    public static function summary(array $k)
    {
        return '<em>fiche</em>';
    }
}
class Graphin_Identity_Scan
{
    public static function host($url)
    {
        $h = wp_parse_url($url, PHP_URL_HOST);
        return $h ? strtolower((string) $h) : '';
    }
}
/* graphin_identity_get() et graphin_identity_use() viennent du vrai load.php de l'extension. */

/* ═══════════════ Fonctions du cœur ═══════════════ */

$GLOBALS['T_hooks'] = [];
function add_filter($h, $cb, $p = 10, $n = 1)
{
    $GLOBALS['T_hooks'][$h][$p][] = [$cb, $n];
    return true;
}
function add_action($h, $cb, $p = 10, $n = 1)
{
    return add_filter($h, $cb, $p, $n);
}
function apply_filters($h, $v, ...$args)
{
    if (empty($GLOBALS['T_hooks'][$h])) {
        return $v;
    }
    ksort($GLOBALS['T_hooks'][$h]);
    foreach ($GLOBALS['T_hooks'][$h] as $list) {
        foreach ($list as [$cb, $n]) {
            $v = call_user_func_array($cb, array_slice(array_merge([$v], $args), 0, $n));
        }
    }
    return $v;
}
function do_action($h, ...$args)
{
    if (empty($GLOBALS['T_hooks'][$h])) {
        return;
    }
    ksort($GLOBALS['T_hooks'][$h]);
    foreach ($GLOBALS['T_hooks'][$h] as $list) {
        foreach ($list as [$cb, $n]) {
            call_user_func_array($cb, array_slice($args, 0, $n));
        }
    }
}
function has_action($h, $cb = false)
{
    return !empty($GLOBALS['T_hooks'][$h]);
}
function remove_action($h, $cb, $p = 10)
{
    return true;
}
function remove_all_actions($h)
{
    unset($GLOBALS['T_hooks'][$h]);
}
function __return_empty_string()
{
    return '';
}
function __return_empty_array()
{
    return [];
}
function __return_false()
{
    return false;
}

function plugin_dir_path($f)
{
    return rtrim(dirname($f), '/') . '/';
}
function plugin_dir_url($f)
{
    return 'https://example-brisset.test/wp-content/plugins/graphin-seo-bridge/';
}
function register_activation_hook($f, $cb)
{
}
function register_deactivation_hook($f, $cb)
{
}
function is_admin()
{
    return !empty($GLOBALS['T']['is_admin']);
}

function home_url($path = '')
{
    return rtrim($GLOBALS['T']['home'], '/') . '/' . ltrim($path, '/');
}
function admin_url($p = '')
{
    return home_url('wp-admin/' . $p);
}
function rest_url($p = '')
{
    return home_url('wp-json/' . $p);
}
function trailingslashit($s)
{
    return rtrim($s, '/\\') . '/';
}
function untrailingslashit($s)
{
    return rtrim($s, '/\\');
}
function user_trailingslashit($s, $t = '')
{
    return trailingslashit($s);
}
function wp_parse_url($url, $c = -1)
{
    return parse_url($url, $c);
}
function add_query_arg($k, $v, $url)
{
    return $url . (false === strpos($url, '?') ? '?' : '&') . $k . '=' . $v;
}

function get_option($k, $d = false)
{
    return array_key_exists($k, $GLOBALS['T']['options']) ? $GLOBALS['T']['options'][$k] : $d;
}
function update_option($k, $v, $a = null)
{
    $GLOBALS['T']['options'][$k] = $v;
    return true;
}
function delete_option($k)
{
    unset($GLOBALS['T']['options'][$k]);
    return true;
}
function get_site_option($k, $d = false)
{
    return $d;
}
function get_transient($k)
{
    return $GLOBALS['T']['transients'][$k] ?? false;
}
function set_transient($k, $v, $e = 0)
{
    $GLOBALS['T']['transients'][$k] = $v;
}
function delete_transient($k)
{
    unset($GLOBALS['T']['transients'][$k]);
}

/* Contenus (SQLite). */
function t_post(array $row)
{
    $row += ['post_type' => 'post', 'post_status' => 'publish', 'post_author' => 1, 'post_title' => 'Titre', 'post_name' => '', 'post_content' => '', 'post_excerpt' => '', 'post_parent' => 0, 'post_password' => '', 'post_date_gmt' => '2026-01-10 10:00:00', 'post_modified_gmt' => '2026-02-10 10:00:00'];
    if ('' === $row['post_name']) {
        $row['post_name'] = 'contenu-' . $row['ID'];
    }
    $pdo  = $GLOBALS['wpdb']->pdo;
    $cols = array_keys($row);
    $st   = $pdo->prepare('INSERT OR REPLACE INTO wp_posts (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
    $st->execute(array_values($row));
    return $row['ID'];
}
function get_post($id = null)
{
    if ($id instanceof WP_Post) {
        return $id;
    }
    $id = (int) ($id ?? $GLOBALS['T']['queried']);
    $st = $GLOBALS['wpdb']->pdo->prepare('SELECT * FROM wp_posts WHERE ID = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? new WP_Post($r) : null;
}
function get_post_field($f, $id, $ctx = 'display')
{
    $p = get_post($id);
    return $p ? $p->$f : '';
}
function get_post_type($id = null)
{
    $p = get_post($id);
    return $p ? $p->post_type : false;
}
function get_permalink($id = 0)
{
    $p = get_post($id instanceof WP_Post ? $id->ID : $id);
    if (!$p) {
        return false;
    }
    if (!empty($GLOBALS['T']['permalink_host'])) {
        return 'https://' . $GLOBALS['T']['permalink_host'] . '/' . $p->post_name . '/';
    }
    return (int) get_option('page_on_front') === $p->ID ? home_url('/') : home_url($p->post_name . '/');
}
function wp_get_canonical_url($id)
{
    return get_permalink($id);
}
function get_the_title($p = 0)
{
    $p = get_post($p);
    return $p ? $p->post_title : '';
}
function get_the_ID()
{
    return (int) $GLOBALS['T']['queried'];
}
function get_post_ancestors($id)
{
    $out = [];
    $p   = get_post($id);
    while ($p && $p->post_parent) {
        $out[] = (int) $p->post_parent;
        $p     = get_post($p->post_parent);
    }
    return $out;
}
function get_post_time($f, $gmt, $p)
{
    return '2026-01-10T10:00:00+00:00';
}
function get_post_modified_time($f, $gmt, $p)
{
    return '2026-02-10T10:00:00+00:00';
}
function get_posts($a = [])
{
    return [];
}
function get_pages($a = [])
{
    $rows = $GLOBALS['wpdb']->get_results("SELECT * FROM wp_posts WHERE post_type = 'page' AND post_status = 'publish' ORDER BY post_title");
    return array_map(static function ($r) {
        return new WP_Post($r);
    }, $rows);
}
function clean_post_cache($id)
{
}
function wp_is_post_revision($id)
{
    return false;
}
function post_password_required($p = null)
{
    return false;
}
function url_to_postid($url)
{
    return 0;
}

function get_post_meta($id, $k = '', $single = false)
{
    $st = $GLOBALS['wpdb']->pdo->prepare('SELECT meta_value FROM wp_postmeta WHERE post_id = ? AND meta_key = ? ORDER BY meta_id LIMIT 1');
    $st->execute([(int) $id, $k]);
    $v = $st->fetchColumn();
    if (false === $v) {
        return $single ? '' : [];
    }
    if (preg_match('/^(a|O|s|i|b|d):/', $v)) {
        $v = unserialize($v);
    }
    return $single ? $v : [$v];
}
function update_post_meta($id, $k, $v)
{
    delete_post_meta($id, $k);
    $st = $GLOBALS['wpdb']->pdo->prepare('INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)');
    $st->execute([(int) $id, $k, is_array($v) ? serialize($v) : (string) $v]);
    return true;
}
function delete_post_meta($id, $k)
{
    $st = $GLOBALS['wpdb']->pdo->prepare('DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?');
    $st->execute([(int) $id, $k]);
    return true;
}
function get_post_thumbnail_id($p = null)
{
    $id = $p instanceof WP_Post ? $p->ID : (int) $p;
    return $GLOBALS['T']['thumbs'][$id] ?? 0;
}
function has_post_thumbnail($p = null)
{
    return (bool) get_post_thumbnail_id($p);
}
function wp_attachment_is_image($id)
{
    return isset($GLOBALS['T']['attach'][(int) $id]);
}
function wp_get_attachment_image_src($id, $size = 'full')
{
    return $GLOBALS['T']['attach'][(int) $id] ?? false;
}
function wp_get_attachment_url($id)
{
    return $GLOBALS['T']['attach'][(int) $id][0] ?? false;
}
function attachment_url_to_postid($url)
{
    foreach ($GLOBALS['T']['attach'] as $id => $a) {
        if ($a[0] === $url) {
            return $id;
        }
    }
    return 0;
}
function get_post_mime_type($id)
{
    return 'image/jpeg';
}

function get_post_types($args = [], $output = 'names')
{
    $types = ['post' => 'Articles', 'page' => 'Pages', 'attachment' => 'Médias', 'portfolio' => 'Portfolio'];
    if ('objects' === $output) {
        $out = [];
        foreach ($types as $n => $l) {
            $out[$n] = (object) ['name' => $n, 'labels' => (object) ['name' => $l]];
        }
        return $out;
    }
    return array_combine(array_keys($types), array_keys($types));
}
function get_post_type_object($t)
{
    $caps = ['post' => 'edit_posts', 'page' => 'edit_pages', 'portfolio' => 'edit_posts'];
    return isset($caps[$t]) ? (object) ['cap' => (object) ['edit_posts' => $caps[$t]]] : null;
}
function post_type_exists($t)
{
    return null !== get_post_type_object($t);
}
function is_post_type_viewable($t)
{
    return true;
}
function wp_count_posts($t)
{
    return (object) ['publish' => 1];
}
function get_post_type_archive_link($t)
{
    return home_url($t . '/');
}
function post_type_archive_title($p = '', $d = true)
{
    return 'Archive';
}

/* Termes. */
function get_the_terms($p, $tax)
{
    $id = $p instanceof WP_Post ? $p->ID : (int) $p;
    return $GLOBALS['T']['terms'][$id][$tax] ?? false;
}
function get_term_link($t)
{
    return home_url('categorie/' . $t->slug . '/');
}
function get_ancestors($id, $tax, $type = '')
{
    return [];
}
function get_term($id, $tax = '')
{
    return null;
}
function term_description($t = 0)
{
    return '';
}
function single_term_title($p = '', $d = true)
{
    return '';
}
function taxonomy_exists($t)
{
    return in_array($t, ['category', 'post_tag'], true);
}
function wp_count_terms($a)
{
    return 0;
}

/* Comptes. */
function t_user(array $u, array $caps = [])
{
    $u += ['user_nicename' => strtolower($u['user_login'] ?? '')];
    $GLOBALS['T']['users'][(int) $u['ID']] = $u;
    $GLOBALS['T']['caps'][(int) $u['ID']]  = $caps;
}
function get_userdata($id)
{
    $id = (int) $id;
    return isset($GLOBALS['T']['users'][$id]) ? new WP_User($GLOBALS['T']['users'][$id]) : false;
}
function get_users($a = [])
{
    $out = [];
    foreach (array_keys($GLOBALS['T']['users']) as $id) {
        $out[] = get_userdata($id);
    }
    return $out;
}
function user_can($user, $cap, ...$args)
{
    $id = $user instanceof WP_User ? $user->ID : (int) $user;
    return in_array($cap, $GLOBALS['T']['caps'][$id] ?? [], true);
}
function current_user_can($cap, ...$args)
{
    $id = (int) $GLOBALS['T']['current'];
    if ('edit_user' === $cap) {
        return $id && ((int) ($args[0] ?? 0) === $id || in_array('edit_users', $GLOBALS['T']['caps'][$id] ?? [], true));
    }
    return $id && user_can($id, $cap);
}
function get_current_user_id()
{
    return (int) $GLOBALS['T']['current'];
}
function is_user_logged_in()
{
    return (bool) $GLOBALS['T']['current'];
}
function get_user_meta($id, $k, $single = false)
{
    return $GLOBALS['T']['usermeta'][(int) $id][$k] ?? '';
}
function update_user_meta($id, $k, $v)
{
    $GLOBALS['T']['usermeta'][(int) $id][$k] = $v;
}
function delete_user_meta($id, $k)
{
    unset($GLOBALS['T']['usermeta'][(int) $id][$k]);
}
function get_the_author_meta($f, $id)
{
    $u = get_userdata($id);
    return $u ? $u->$f : '';
}
function get_author_posts_url($id)
{
    $u = get_userdata($id);
    return home_url('author/' . ($u ? $u->user_nicename : $id) . '/');
}
function get_edit_user_link($id)
{
    return admin_url('user-edit.php?user_id=' . (int) $id);
}
function get_edit_post_link($id)
{
    return admin_url('post.php?post=' . (int) $id);
}
function wp_update_user($data)
{
    $id = (int) $data['ID'];
    foreach ($data as $k => $v) {
        $GLOBALS['T']['users'][$id][$k] = $v;
    }
    return $id;
}
function is_multisite()
{
    return false;
}
function is_user_member_of_blog($id)
{
    return true;
}
function is_email($s)
{
    return (bool) filter_var($s, FILTER_VALIDATE_EMAIL);
}
function wp_hash($s)
{
    return md5('sel|' . $s);
}
function wp_salt($s = '')
{
    return 'sel';
}

/* Requête affichée. */
function t_view(int $id, array $cond = ['singular' => true])
{
    $GLOBALS['T']['queried'] = $id;
    $GLOBALS['T']['cond']    = $cond;
}
function t_c($k)
{
    return !empty($GLOBALS['T']['cond'][$k]);
}
function is_singular($t = '')
{
    return t_c('singular');
}
function is_front_page()
{
    return t_c('front');
}
function is_home()
{
    return t_c('home');
}
function is_category($t = '')
{
    return t_c('category');
}
function is_tag($t = '')
{
    return t_c('tag');
}
function is_tax($t = '', $x = '')
{
    return t_c('tax');
}
function is_author($a = '')
{
    return t_c('author');
}
function is_post_type_archive($t = '')
{
    return t_c('pta');
}
function is_search()
{
    return t_c('search');
}
function is_404()
{
    return t_c('404');
}
function is_attachment($a = '')
{
    return t_c('attachment');
}
function is_feed($f = '')
{
    return false;
}
function is_robots()
{
    return false;
}
function is_trackback()
{
    return false;
}
function is_paged()
{
    return false;
}
function is_preview()
{
    return false;
}
function in_the_loop()
{
    return t_c('loop');
}
function is_main_query()
{
    return true;
}
function get_queried_object_id()
{
    return (int) $GLOBALS['T']['queried'];
}
function get_queried_object()
{
    return $GLOBALS['T']['queried_object'] ?? get_post($GLOBALS['T']['queried']);
}
function get_query_var($v, $d = '')
{
    return $d;
}
function get_locale()
{
    return $GLOBALS['T']['locale'];
}
function get_bloginfo($k = '')
{
    return 'name' === $k ? 'Brisset' : '';
}
function current_time($t, $gmt = 0)
{
    return '2026-11-26 12:00:00';
}

/* Texte, échappement. */
function esc_html($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function esc_attr($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function esc_textarea($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}
function esc_html__($s, $d = '')
{
    return esc_html($s);
}
function esc_url($u)
{
    return esc_attr(esc_url_raw($u));
}
function esc_url_raw($u, $protocols = null)
{
    $u = trim((string) $u);
    if ('' === $u) {
        return '';
    }
    $protocols = $protocols ?: ['http', 'https', 'mailto'];
    $scheme    = strtolower((string) parse_url($u, PHP_URL_SCHEME));
    if ('' !== $scheme && !in_array($scheme, $protocols, true)) {
        return '';
    }
    if (preg_match('/[\s<>"]/', $u)) {
        return '';
    }
    return $u;
}
function sanitize_key($k)
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k));
}
function sanitize_text_field($s)
{
    return trim(preg_replace('/\s+/', ' ', strip_tags((string) $s)));
}
function sanitize_textarea_field($s)
{
    return trim(strip_tags((string) $s));
}
function wp_strip_all_tags($s, $remove_breaks = false)
{
    $s = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s);
    return trim(strip_tags($s));
}
function wp_kses_post($s)
{
    return preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s);
}
function wpautop($s)
{
    return '<p>' . $s . '</p>';
}
function wp_unslash($v)
{
    return $v;
}
function wp_json_encode($d, $o = 0, $depth = 512)
{
    return json_encode($d, $o, $depth);
}
function is_wp_error($v)
{
    return $v instanceof WP_Error;
}
function rest_ensure_response($v)
{
    return $v;
}
function checked($a, $b = true, $echo = true)
{
    $r = ((string) $a === (string) $b) ? ' checked="checked"' : '';
    if ($echo) {
        echo $r;
    }
    return $r;
}
function selected($a, $b = true, $echo = true)
{
    $r = ((string) $a === (string) $b) ? ' selected="selected"' : '';
    if ($echo) {
        echo $r;
    }
    return $r;
}
function wp_nonce_field($a = -1, $n = '_wpnonce')
{
    echo '<input type="hidden" name="' . esc_attr($n) . '" value="nonce-' . esc_attr($a) . '">';
}
function wp_verify_nonce($n, $a = -1)
{
    return 'nonce-' . $a === $n ? 1 : false;
}
function check_admin_referer($a = -1)
{
    return true;
}
function submit_button($t = '', $type = 'primary', $name = 'submit', $wrap = true)
{
    echo '<button>' . esc_html($t) . '</button>';
}
function wp_enqueue_media()
{
}
function wp_enqueue_script(...$a)
{
}
function wp_register_script(...$a)
{
}
function register_block_type(...$a)
{
}
function add_meta_box(...$a)
{
}
function add_options_page(...$a)
{
}
function add_shortcode($t, $cb)
{
    $GLOBALS['T_shortcodes'][$t] = $cb;
}
function shortcode_exists($t)
{
    return isset($GLOBALS['T_shortcodes'][$t]);
}
function has_shortcode($c, $t)
{
    return false !== strpos($c, '[' . $t);
}
function do_shortcode($c)
{
    return $c;
}
function shortcode_atts($d, $a, $s = '')
{
    return array_merge($d, (array) $a);
}
function register_rest_route($ns, $route, $args)
{
    $GLOBALS['T_routes'][$route] = $args;
}
function current_theme_supports($f)
{
    return false;
}
function add_theme_support($f)
{
}
function wp_safe_redirect($u, $s = 302)
{
    throw new RuntimeException('redirect:' . $u);
}
function insert_with_markers(...$a)
{
    return true;
}
function get_home_path()
{
    return sys_get_temp_dir() . '/';
}
function wp_remote_get($url, $args = [])
{
    $GLOBALS['T']['remote_calls'][] = [$url, $args];
    if (!isset($GLOBALS['T']['remote'][$url])) {
        return new WP_Error('http', 'injoignable');
    }
    return ['code' => 200, 'body' => $GLOBALS['T']['remote'][$url]];
}
function wp_remote_retrieve_response_code($r)
{
    return $r['code'];
}
function wp_remote_retrieve_body($r)
{
    return $r['body'];
}
