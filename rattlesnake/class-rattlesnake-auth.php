<?php
/**
 * Rattlesnake request signing.
 *
 * Verification runs inside `determine_current_user`, the same hook WordPress
 * uses for Application Passwords. A correctly signed request becomes the
 * configured run-as user before any other plugin decides whether REST is
 * allowed, so security plugins that only allow logged-in REST users still let
 * Rattlesnake through. Unsigned or badly signed requests are left untouched and
 * then refused by permission_callback.
 *
 * Headers (custom names on purpose: many shared hosts strip Authorization):
 *   X-Rattlesnake-Timestamp  unix seconds, must be within ±300 s of server time
 *   X-Rattlesnake-Nonce      16–64 lowercase hex chars, single use (15 min)
 *   X-Rattlesnake-Signature  hex HMAC-SHA256(secret, canonical)
 *
 * canonical = "v1\n{ts}\n{nonce}\n{METHOD}\n{route}\n{sha256_hex(raw body)}"
 *   route = REST route without trailing slash, e.g. /rattlesnake/v1/links/scan
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rattlesnake_Auth {
    const MAX_SKEW = 300;
    const NONCE_TTL = 900;

    private static $checked = false;
    private static $verified = false;
    private static $route = null;
    private static $error = null;

    public static function init() {
        add_filter('determine_current_user', array(__CLASS__, 'filter_user'), 30);
    }

    public static function get_secret() {
        $s = get_option(RATTLESNAKE_OPT_SECRET, '');
        return is_string($s) ? $s : '';
    }

    public static function generate_secret() {
        $secret = 'rsk_' . bin2hex(random_bytes(24));
        update_option(RATTLESNAKE_OPT_SECRET, $secret, false);
        return $secret;
    }

    public static function delete_secret() {
        delete_option(RATTLESNAKE_OPT_SECRET);
    }

    /** User that signed requests act as: the configured one, else the first administrator. */
    public static function run_as_user_id() {
        $id = (int) get_option(RATTLESNAKE_OPT_RUN_AS, 0);
        if ($id > 0) {
            $u = get_userdata($id);
            if ($u && $u->has_cap('edit_others_posts')) {
                return $id;
            }
        }
        $admins = get_users(array('role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID'));
        return $admins ? (int) $admins[0] : 0;
    }

    /** The REST route this HTTP request is aimed at, or null if it is not a REST request. */
    private static function requested_route() {
        if (isset($_GET['rest_route'])) {
            $r = '/' . ltrim((string) wp_unslash($_GET['rest_route']), '/');
            return untrailingslashit($r);
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
        $prefix = '/' . trim(rest_get_url_prefix(), '/') . '/';
        $pos = strpos($path, $prefix);
        if ($pos === false) {
            return null;
        }
        return untrailingslashit('/' . substr($path, $pos + strlen($prefix)));
    }

    public static function verify_current_request() {
        if (self::$checked) {
            return self::$verified;
        }
        self::$checked = true;

        $sig = isset($_SERVER['HTTP_X_RATTLESNAKE_SIGNATURE']) ? strtolower(trim((string) $_SERVER['HTTP_X_RATTLESNAKE_SIGNATURE'])) : '';
        if ($sig === '') {
            self::$error = 'unsigned request';
            return false;
        }
        $route = self::requested_route();
        if ($route === null || strpos($route, '/' . RATTLESNAKE_NAMESPACE . '/') !== 0) {
            self::$error = 'not a rattlesnake route';
            return false;
        }
        $secret = self::get_secret();
        if ($secret === '') {
            self::$error = 'rattlesnake is off on this site (no secret set in Veyra Hub 1 → Rattlesnake)';
            return false;
        }
        $ts = isset($_SERVER['HTTP_X_RATTLESNAKE_TIMESTAMP']) ? (string) $_SERVER['HTTP_X_RATTLESNAKE_TIMESTAMP'] : '';
        if (!ctype_digit($ts) || abs(time() - (int) $ts) > self::MAX_SKEW) {
            self::$error = 'timestamp missing or outside ±' . self::MAX_SKEW . 's (server time ' . time() . ')';
            return false;
        }
        $nonce = isset($_SERVER['HTTP_X_RATTLESNAKE_NONCE']) ? strtolower((string) $_SERVER['HTTP_X_RATTLESNAKE_NONCE']) : '';
        if (!preg_match('/^[a-f0-9]{16,64}$/', $nonce)) {
            self::$error = 'bad nonce';
            return false;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $body = (string) file_get_contents('php://input');
        $canonical = "v1\n{$ts}\n{$nonce}\n{$method}\n{$route}\n" . hash('sha256', $body);
        $expected = hash_hmac('sha256', $canonical, $secret);
        if (!hash_equals($expected, $sig)) {
            self::$error = 'bad signature (wrong secret, or the request was altered in transit)';
            return false;
        }
        $nkey = 'rattlesnake_n_' . $nonce;
        if (get_transient($nkey)) {
            self::$error = 'nonce already used (replay)';
            return false;
        }
        set_transient($nkey, 1, self::NONCE_TTL);

        self::$verified = true;
        self::$route = $route;
        return true;
    }

    public static function filter_user($user_id) {
        if (empty($_SERVER['HTTP_X_RATTLESNAKE_SIGNATURE'])) {
            return $user_id;
        }
        if (!self::verify_current_request()) {
            return $user_id;
        }
        $run_as = self::run_as_user_id();
        return $run_as > 0 ? $run_as : $user_id;
    }

    public static function permission_callback(WP_REST_Request $req) {
        if (!self::verify_current_request()) {
            return new WP_Error('rattlesnake_unauthorized', self::$error ?: 'unauthorized', array('status' => 401));
        }
        if (untrailingslashit(self::$route) !== untrailingslashit($req->get_route())) {
            return new WP_Error('rattlesnake_route_mismatch', 'signed route does not match', array('status' => 401));
        }
        if (!current_user_can('edit_others_posts')) {
            return new WP_Error('rattlesnake_no_user', 'no administrator found to run as (set one in Veyra Hub 1 → Rattlesnake)', array('status' => 403));
        }
        return true;
    }
}
