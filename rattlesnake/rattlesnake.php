<?php
/**
 * Rattlesnake — remote control layer for Veyra.
 *
 * Lets tregnar (/rattlesnake_manager + scripts/rattlesnake) run bulk WP
 * operations on this site over REST, under its own namespace so it never
 * mixes with Veyra's older veyra/v1 routes:
 *
 *     /wp-json/rattlesnake/v1/<op>          (endpoint mode "wp_json")
 *     /?rest_route=/rattlesnake/v1/<op>     (endpoint mode "rest_route")
 *
 * Every route is POST with a JSON body, and every request must be signed.
 *
 * AUTH (see class-rattlesnake-auth.php):
 *   Per-site random secret, generated on Veyra Hub 1 → Rattlesnake and pasted
 *   into tregnar. Requests carry X-Rattlesnake-Timestamp / -Nonce / -Signature;
 *   signature = HMAC-SHA256(secret, "v1\n{ts}\n{nonce}\n{METHOD}\n{route}\n{sha256(body)}").
 *   No secret → Rattlesnake refuses everything. Delete the secret to switch it off.
 *
 * Everything that edits content is logged to {prefix}veyra_rattlesnake_log with
 * the previous content, so each batch can be undone (batches/undo).
 *
 * NOTHING SENSITIVE IN THIS FILE TREE: the veyra repo is public.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('RATTLESNAKE_VERSION', '0.4.0');
define('RATTLESNAKE_DB_VERSION', '1');
define('RATTLESNAKE_NAMESPACE', 'rattlesnake/v1');
define('RATTLESNAKE_OPT_SECRET', 'veyra_rattlesnake_secret');
define('RATTLESNAKE_OPT_RUN_AS', 'veyra_rattlesnake_run_as_user');
define('RATTLESNAKE_OPT_DB_VERSION', 'veyra_rattlesnake_db_version');
define('RATTLESNAKE_PATH', plugin_dir_path(__FILE__));

require_once RATTLESNAKE_PATH . 'class-rattlesnake-auth.php';
require_once RATTLESNAKE_PATH . 'class-rattlesnake-log.php';
require_once RATTLESNAKE_PATH . 'class-rattlesnake-links.php';
require_once RATTLESNAKE_PATH . 'class-rattlesnake-posts.php';
require_once RATTLESNAKE_PATH . 'rattlesnake-admin-screen.php';

Rattlesnake_Auth::init();

add_action('rest_api_init', 'rattlesnake_register_routes');
add_action('admin_init', array('Rattlesnake_Log', 'maybe_create_table'));

function rattlesnake_register_routes() {
    Rattlesnake_Log::maybe_create_table();

    $routes = array(
        'ping'          => 'rattlesnake_op_ping',
        'links/scan'    => array('Rattlesnake_Links', 'op_scan'),
        'links/rel'     => array('Rattlesnake_Links', 'op_rel'),
        'links/unlink'  => array('Rattlesnake_Links', 'op_unlink'),
        'posts/list'    => array('Rattlesnake_Posts', 'op_list'),
        'posts/get'     => array('Rattlesnake_Posts', 'op_get'),
        'posts/export'  => array('Rattlesnake_Posts', 'op_export'),
        'posts/trash'   => array('Rattlesnake_Posts', 'op_trash'),
        'posts/create'  => array('Rattlesnake_Posts', 'op_create'),
        'posts/update'  => array('Rattlesnake_Posts', 'op_update'),
        'batches/list'  => array('Rattlesnake_Log', 'op_list'),
        'batches/undo'  => array('Rattlesnake_Log', 'op_undo'),
    );

    foreach ($routes as $path => $cb) {
        register_rest_route(RATTLESNAKE_NAMESPACE, '/' . $path, array(
            'methods'             => 'POST',
            'callback'            => function (WP_REST_Request $req) use ($cb) {
                $params = $req->get_json_params();
                if (!is_array($params)) {
                    $params = array();
                }
                try {
                    $out = call_user_func($cb, $params);
                } catch (Throwable $e) {
                    return new WP_Error('rattlesnake_error', $e->getMessage(), array('status' => 500));
                }
                if (is_wp_error($out)) {
                    return $out;
                }
                return rest_ensure_response(array('ok' => true) + $out);
            },
            'permission_callback' => array('Rattlesnake_Auth', 'permission_callback'),
        ));
    }
}

function rattlesnake_op_ping($params) {
    global $wp_version;
    $user = wp_get_current_user();
    return array(
        'rattlesnake_version' => RATTLESNAKE_VERSION,
        'veyra_version'       => defined('VEYRA_PLUGIN_VERSION') ? VEYRA_PLUGIN_VERSION : null,
        'wp_version'          => $wp_version,
        'php_version'         => PHP_VERSION,
        'home_url'            => home_url('/'),
        'run_as_user'         => $user && $user->ID ? $user->user_login : null,
        'has_tag_processor'   => class_exists('WP_HTML_Tag_Processor'),
        'counts'              => array(
            'post' => (int) wp_count_posts('post')->publish,
            'page' => (int) wp_count_posts('page')->publish,
        ),
        'server_time'         => time(),
    );
}

/** Truncate for compact responses (multibyte safe). */
function rattlesnake_trunc($s, $n) {
    $s = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $s)));
    if (function_exists('mb_strlen') && mb_strlen($s) > $n) {
        return mb_substr($s, 0, $n - 1) . '…';
    }
    if (strlen($s) > $n) {
        return substr($s, 0, $n - 1) . '…';
    }
    return $s;
}

/** Coerce a param to a clean string array. */
function rattlesnake_str_list($v) {
    if (is_string($v)) {
        $v = preg_split('/[\r\n,]+/', $v);
    }
    if (!is_array($v)) {
        return array();
    }
    $out = array();
    foreach ($v as $s) {
        $s = trim((string) $s);
        if ($s !== '') {
            $out[] = $s;
        }
    }
    return array_values(array_unique($out));
}
