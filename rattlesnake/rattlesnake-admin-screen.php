<?php
/**
 * Veyra Hub 1 → Rattlesnake (admin screen)
 *
 * URL: /wp-admin/admin.php?page=veyra_rattlesnake
 *
 * Generate / copy / delete this site's Rattlesnake secret, choose the user
 * remote edits run as, and see recent remote batches. Paste the secret into
 * tregnar /rattlesnake_manager. No secret = Rattlesnake refuses all requests.
 */

if (!defined('ABSPATH')) {
    exit;
}

function rattlesnake_icon_svg($size = 16) {
    $size = (int) $size;
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" aria-hidden="true" style="display:inline-block;vertical-align:-3px;margin-right:6px;">'
        . '<circle cx="12" cy="12" r="12" fill="#5c8a1e"/>'
        . '<path d="M6 16c2 0 2-3 4-3s2 3 4 3 2-6 4-6" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/>'
        . '<circle cx="18" cy="9" r="1.2" fill="#fff"/></svg>';
}

add_action('admin_menu', 'rattlesnake_register_menu', 20);
function rattlesnake_register_menu() {
    $hook = add_submenu_page(
        'veyra-hub-1',
        'Rattlesnake',
        rattlesnake_icon_svg() . 'Rattlesnake',
        'manage_options',
        'veyra_rattlesnake',
        'rattlesnake_render_page'
    );
    if ($hook) {
        add_action('load-' . $hook, 'rattlesnake_handle_post');
    }
}

function rattlesnake_handle_post() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['rattlesnake_action'])) {
        return;
    }
    check_admin_referer('rattlesnake_admin');
    if (!current_user_can('manage_options')) {
        wp_die('forbidden');
    }
    $action = sanitize_key($_POST['rattlesnake_action']);
    $msg = '';
    if ($action === 'generate') {
        Rattlesnake_Auth::generate_secret();
        if (!(int) get_option(RATTLESNAKE_OPT_RUN_AS, 0)) {
            update_option(RATTLESNAKE_OPT_RUN_AS, get_current_user_id(), false);
        }
        $msg = 'generated';
    } elseif ($action === 'delete') {
        Rattlesnake_Auth::delete_secret();
        $msg = 'deleted';
    } elseif ($action === 'run_as') {
        update_option(RATTLESNAKE_OPT_RUN_AS, (int) ($_POST['run_as'] ?? 0), false);
        $msg = 'saved';
    }
    wp_safe_redirect(add_query_arg(array('page' => 'veyra_rattlesnake', 'rs_msg' => $msg), admin_url('admin.php')));
    exit;
}

function rattlesnake_render_page() {
    $secret = Rattlesnake_Auth::get_secret();
    $run_as = Rattlesnake_Auth::run_as_user_id();
    $admins = get_users(array('capability' => 'edit_others_posts', 'orderby' => 'login', 'fields' => array('ID', 'user_login')));
    $batches = Rattlesnake_Log::op_list(array('limit' => 20));
    $msg = isset($_GET['rs_msg']) ? sanitize_key($_GET['rs_msg']) : '';
    $wpjson = rest_url(RATTLESNAKE_NAMESPACE . '/ping');
    $restroute = add_query_arg('rest_route', '/' . RATTLESNAKE_NAMESPACE . '/ping', home_url('/'));
    ?>
    <div class="wrap">
        <h1><?php echo rattlesnake_icon_svg(22); ?>Rattlesnake <span style="font-size:13px;color:#777;">v<?php echo esc_html(RATTLESNAKE_VERSION); ?></span></h1>
        <p>Remote control for tregnar <code>/rattlesnake_manager</code>. Signed requests only (HMAC). Every content change is logged and can be undone.</p>

        <?php if ($msg) : ?>
            <div class="notice notice-success is-dismissible"><p>Rattlesnake: <?php echo esc_html($msg); ?>.</p></div>
        <?php endif; ?>

        <h2>Site secret</h2>
        <?php if ($secret) : ?>
            <p><strong style="color:#2e7d32;">ON</strong> — paste this into tregnar for this domain:</p>
            <p>
                <input type="password" id="rs-secret" readonly value="<?php echo esc_attr($secret); ?>" style="width:460px;font-family:monospace;">
                <button type="button" class="button" onclick="var i=document.getElementById('rs-secret');i.type=i.type==='password'?'text':'password';">show</button>
                <button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById('rs-secret').value);this.textContent='copied';">copy</button>
            </p>
        <?php else : ?>
            <p><strong style="color:#b00;">OFF</strong> — no secret, so every remote request is refused.</p>
        <?php endif; ?>
        <form method="post" style="display:inline-block;margin-right:8px;">
            <?php wp_nonce_field('rattlesnake_admin'); ?>
            <input type="hidden" name="rattlesnake_action" value="generate">
            <button class="button button-primary"><?php echo $secret ? 'Regenerate secret (old one stops working)' : 'Generate secret'; ?></button>
        </form>
        <?php if ($secret) : ?>
            <form method="post" style="display:inline-block;">
                <?php wp_nonce_field('rattlesnake_admin'); ?>
                <input type="hidden" name="rattlesnake_action" value="delete">
                <button class="button">Delete secret (turn Rattlesnake off)</button>
            </form>
        <?php endif; ?>

        <h2>Run remote edits as</h2>
        <form method="post">
            <?php wp_nonce_field('rattlesnake_admin'); ?>
            <input type="hidden" name="rattlesnake_action" value="run_as">
            <select name="run_as">
                <?php foreach ($admins as $u) : ?>
                    <option value="<?php echo (int) $u->ID; ?>" <?php selected((int) $u->ID, $run_as); ?>><?php echo esc_html($u->user_login); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="button">Save</button>
        </form>

        <h2>Endpoints</h2>
        <p><code><?php echo esc_html($wpjson); ?></code> (mode <code>wp_json</code>)<br>
           <code><?php echo esc_html($restroute); ?></code> (mode <code>rest_route</code>, for hosts that block /wp-json/)</p>

        <h2>Recent remote batches</h2>
        <table class="widefat striped" style="max-width:1100px;">
            <thead><tr><th>batch_id</th><th>op</th><th>note</th><th>posts</th><th>changes</th><th>created (UTC)</th><th>undone</th></tr></thead>
            <tbody>
            <?php if (empty($batches['batches'])) : ?>
                <tr><td colspan="7">none yet</td></tr>
            <?php else : foreach ($batches['batches'] as $b) : ?>
                <tr>
                    <td><code><?php echo esc_html($b['batch_id']); ?></code></td>
                    <td><?php echo esc_html($b['op']); ?></td>
                    <td><?php echo esc_html($b['note']); ?></td>
                    <td><?php echo (int) $b['posts']; ?></td>
                    <td><?php echo (int) $b['changes']; ?></td>
                    <td><?php echo esc_html($b['created_at']); ?></td>
                    <td><?php echo (int) $b['undone_posts']; ?></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
    <?php
}
