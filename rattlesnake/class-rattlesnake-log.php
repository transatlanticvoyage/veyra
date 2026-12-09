<?php
/**
 * Rattlesnake change log + undo.
 *
 * Every post Rattlesnake changes gets one row in {prefix}veyra_rattlesnake_log
 * holding its content (and changed fields) from BEFORE the change, plus a hash
 * of the content AFTER. Undo restores a post only while its content still
 * matches that hash, so later hand edits are never overwritten.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rattlesnake_Log {

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'veyra_rattlesnake_log';
    }

    public static function maybe_create_table() {
        if (get_option(RATTLESNAKE_OPT_DB_VERSION) === RATTLESNAKE_DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$t} (
            log_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            batch_id varchar(40) NOT NULL,
            op varchar(40) NOT NULL,
            note varchar(255) NOT NULL DEFAULT '',
            post_id bigint(20) unsigned NOT NULL,
            before_content longtext NULL,
            before_fields longtext NULL,
            after_hash char(64) NOT NULL DEFAULT '',
            changes int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            undone_at datetime NULL,
            PRIMARY KEY  (log_id),
            KEY batch_id (batch_id),
            KEY post_id (post_id)
        ) {$charset};");
        update_option(RATTLESNAKE_OPT_DB_VERSION, RATTLESNAKE_DB_VERSION, false);
    }

    public static function new_batch_id() {
        return 'rs_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
    }

    public static function content_hash($post_id) {
        clean_post_cache($post_id);
        return hash('sha256', (string) get_post_field('post_content', $post_id, 'raw'));
    }

    /**
     * Save fields on a post via wp_update_post (so revisions, caches and hooks
     * behave normally) with kses switched off, so the HTML we wrote is stored
     * exactly as written.
     */
    public static function write_post($post_id, array $fields) {
        $kses = (bool) has_filter('content_save_pre', 'wp_filter_post_kses');
        if ($kses) {
            kses_remove_filters();
        }
        $res = wp_update_post(array_merge(array('ID' => (int) $post_id), wp_slash($fields)), true);
        if ($kses) {
            kses_init_filters();
        }
        return $res;
    }

    public static function record($batch_id, $op, $note, $post_id, $before_content, $before_fields, $changes) {
        global $wpdb;
        $wpdb->insert(self::table(), array(
            'batch_id'       => $batch_id,
            'op'             => $op,
            'note'           => substr((string) $note, 0, 255),
            'post_id'        => (int) $post_id,
            'before_content' => $before_content,
            'before_fields'  => $before_fields ? wp_json_encode($before_fields) : null,
            'after_hash'     => self::content_hash($post_id),
            'changes'        => (int) $changes,
            'created_at'     => current_time('mysql', true),
        ));
    }

    /** batches/list  {limit?: 20} */
    public static function op_list($p) {
        global $wpdb;
        $t = self::table();
        $limit = max(1, min(200, (int) ($p['limit'] ?? 20)));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT batch_id, MIN(op) AS op, MIN(note) AS note, COUNT(*) AS posts, SUM(changes) AS changes,
                    MIN(created_at) AS created_at, SUM(undone_at IS NOT NULL) AS undone_posts
               FROM {$t} GROUP BY batch_id ORDER BY MIN(log_id) DESC LIMIT %d", $limit
        ), ARRAY_A);
        foreach ($rows as &$r) {
            $r['posts'] = (int) $r['posts'];
            $r['changes'] = (int) $r['changes'];
            $r['undone_posts'] = (int) $r['undone_posts'];
        }
        return array('batches' => $rows);
    }

    /** batches/undo  {batch_id, dry_run?: false} */
    public static function op_undo($p) {
        global $wpdb;
        $batch = preg_replace('/[^a-z0-9_]/i', '', (string) ($p['batch_id'] ?? ''));
        if ($batch === '') {
            return new WP_Error('rattlesnake_bad_params', 'batch_id required', array('status' => 400));
        }
        $dry = !empty($p['dry_run']);
        $t = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE batch_id = %s AND undone_at IS NULL ORDER BY log_id DESC", $batch
        ), ARRAY_A);

        $restored = 0;
        $conflicts = array();
        foreach ($rows as $r) {
            $pid = (int) $r['post_id'];
            $post = get_post($pid);
            if (!$post) {
                $conflicts[] = array('post_id' => $pid, 'reason' => 'post no longer exists');
                continue;
            }
            if ($r['op'] === 'posts/create') {
                if (!$dry && $post->post_status !== 'trash') {
                    wp_trash_post($pid);
                }
            } elseif ($r['op'] === 'posts/trash') {
                if ($post->post_status !== 'trash') {
                    $conflicts[] = array('post_id' => $pid, 'reason' => 'not in trash any more (status ' . $post->post_status . '); left alone');
                    continue;
                }
                if (!$dry) {
                    $bf = $r['before_fields'] ? json_decode($r['before_fields'], true) : array();
                    $prev = is_array($bf) && !empty($bf['post_status']) ? $bf['post_status'] : 'draft';
                    $keep = function () use ($prev) { return $prev; };
                    add_filter('wp_untrash_post_status', $keep, 99);
                    $ok = wp_untrash_post($pid);
                    remove_filter('wp_untrash_post_status', $keep, 99);
                    if (!$ok) {
                        $conflicts[] = array('post_id' => $pid, 'reason' => 'wp_untrash_post failed');
                        continue;
                    }
                }
            } else {
                if (self::content_hash($pid) !== $r['after_hash']) {
                    $conflicts[] = array('post_id' => $pid, 'reason' => 'content changed since this batch; left alone');
                    continue;
                }
                if (!$dry) {
                    $fields = array('post_content' => (string) $r['before_content']);
                    $bf = $r['before_fields'] ? json_decode($r['before_fields'], true) : null;
                    if (is_array($bf)) {
                        $fields = array_merge($bf, $fields);
                    }
                    $res = self::write_post($pid, $fields);
                    if (is_wp_error($res)) {
                        $conflicts[] = array('post_id' => $pid, 'reason' => $res->get_error_message());
                        continue;
                    }
                }
            }
            if (!$dry) {
                $wpdb->update($t, array('undone_at' => current_time('mysql', true)), array('log_id' => (int) $r['log_id']));
            }
            $restored++;
        }
        return array(
            'batch_id'  => $batch,
            'dry_run'   => $dry,
            'restored'  => $restored,
            'conflicts' => $conflicts,
        );
    }
}
