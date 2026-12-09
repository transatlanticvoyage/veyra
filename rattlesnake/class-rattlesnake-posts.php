<?php
/**
 * Rattlesnake post operations.
 *
 *   posts/list    {post_type?: "post", statuses?: [...], search?, per_page?: 50 (max 200), page?: 1}
 *   posts/get     {post_id, include_content?: false}
 *   posts/create  {title, content?, post_type?: "post", status?: "draft", slug?, date?, excerpt?,
 *                  categories?: [names], tags?: [names]}
 *   posts/update  {post_id, title?, content?, status?, slug?, date?, excerpt?}
 *   posts/export  {post_types?, statuses?, after_id?, limit?, max_bytes?}  full wp_posts rows, read-only
 *   posts/trash   {post_ids, post_types?: ["post"], dry_run?: true}  move to Trash, undoable
 *
 * create + update are logged, so batches/undo can trash a created post or
 * restore an updated one.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rattlesnake_Posts {

    const STATUSES = array('publish', 'draft', 'pending', 'private', 'future');

    private static function row(WP_Post $p) {
        return array(
            'post_id' => (int) $p->ID,
            'type'    => $p->post_type,
            'status'  => $p->post_status,
            'date'    => $p->post_date,
            'slug'    => $p->post_name,
            'title'   => $p->post_title,
            'link'    => get_permalink($p),
        );
    }

    public static function op_list($p) {
        $per = max(1, min(200, (int) ($p['per_page'] ?? 50)));
        $stats = array_values(array_intersect(rattlesnake_str_list($p['statuses'] ?? array('publish')), self::STATUSES));
        $q = new WP_Query(array(
            'post_type'           => sanitize_key($p['post_type'] ?? 'post'),
            'post_status'         => $stats ?: array('publish'),
            's'                   => isset($p['search']) ? (string) $p['search'] : '',
            'posts_per_page'      => $per,
            'paged'               => max(1, (int) ($p['page'] ?? 1)),
            'orderby'             => 'ID',
            'order'               => 'DESC',
            'no_found_rows'       => false,
            'ignore_sticky_posts' => true,
        ));
        return array(
            'total' => (int) $q->found_posts,
            'posts' => array_map(array(__CLASS__, 'row'), $q->posts),
        );
    }

    /**
     * posts/export — full wp_posts rows (every column, read-only) for snapshots.
     *   {post_types?: ["post"], statuses?: [publish, draft, future, pending, private],
     *    after_id?: 0, limit?: 50 (max 200), max_bytes?: 3000000}
     * Returns rows in ID order plus next_after_id / done for paging. Each row also
     * carries permalink, post_author_login and is_elementor.
     */
    public static function op_export($p) {
        global $wpdb;
        $types = rattlesnake_str_list($p['post_types'] ?? array('post'));
        $stats = array_values(array_intersect(rattlesnake_str_list($p['statuses'] ?? self::STATUSES), self::STATUSES));
        $after = max(0, (int) ($p['after_id'] ?? 0));
        $limit = max(1, min(200, (int) ($p['limit'] ?? 50)));
        $budget = max(100000, min(8000000, (int) ($p['max_bytes'] ?? 3000000)));
        if (!$types || !$stats) {
            return new WP_Error('rattlesnake_bad_params', 'post_types and statuses required', array('status' => 400));
        }
        $sql = "SELECT * FROM {$wpdb->posts} WHERE ID > %d"
             . ' AND post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ')'
             . ' AND post_status IN (' . implode(',', array_fill(0, count($stats), '%s')) . ')'
             . ' ORDER BY ID ASC LIMIT %d';
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($after), $types, $stats, array($limit))), ARRAY_A);
        $out = array();
        $bytes = 0;
        $logins = array();
        foreach ($rows as $r) {
            $size = strlen((string) $r['post_content']) + strlen((string) $r['post_content_filtered']) + 2000;
            if ($out && $bytes + $size > $budget) {
                break;
            }
            $bytes += $size;
            $aid = (int) $r['post_author'];
            if (!isset($logins[$aid])) {
                $u = $aid ? get_userdata($aid) : null;
                $logins[$aid] = $u ? $u->user_login : null;
            }
            $r['permalink'] = get_permalink((int) $r['ID']);
            $r['post_author_login'] = $logins[$aid];
            $r['is_elementor'] = get_post_meta((int) $r['ID'], '_elementor_edit_mode', true) === 'builder';
            $out[] = $r;
        }
        $last = $out ? (int) end($out)['ID'] : $after;
        return array(
            'rows'          => $out,
            'next_after_id' => $last,
            'done'          => count($out) === count($rows) && count($rows) < $limit,
        );
    }

    /**
     * posts/trash — move posts to the WordPress Trash (recoverable), logged so
     * batches/undo can restore them with their previous status.
     *   {post_ids: int[], post_types?: ["post"], dry_run?: true}
     * DRY RUN unless "dry_run": false. Only the listed IDs, only the allowed
     * post types (default posts only), never anything already in the trash.
     */
    public static function op_trash($p) {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($p['post_ids'] ?? array())))));
        if (!$ids) {
            return new WP_Error('rattlesnake_bad_params', 'post_ids required', array('status' => 400));
        }
        if (count($ids) > 500) {
            return new WP_Error('rattlesnake_bad_params', 'max 500 post_ids per call', array('status' => 400));
        }
        $types = rattlesnake_str_list($p['post_types'] ?? array('post'));
        $dry = !(isset($p['dry_run']) && $p['dry_run'] === false);
        $batch = $dry ? null : Rattlesnake_Log::new_batch_id();
        $done = array();
        $skipped = array();
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post) {
                $skipped[] = array('post_id' => $id, 'reason' => 'not found');
                continue;
            }
            if (!in_array($post->post_type, $types, true)) {
                $skipped[] = array('post_id' => $id, 'reason' => 'post_type ' . $post->post_type . ' not allowed');
                continue;
            }
            if ($post->post_status === 'trash') {
                $skipped[] = array('post_id' => $id, 'reason' => 'already in trash');
                continue;
            }
            $row = array('post_id' => $id, 'type' => $post->post_type, 'status' => $post->post_status, 'title' => rattlesnake_trunc($post->post_title, 60));
            if (!$dry) {
                $before = array('post_status' => $post->post_status);
                $content = $post->post_content;
                if (!wp_trash_post($id)) {
                    $skipped[] = array('post_id' => $id, 'reason' => 'wp_trash_post failed');
                    continue;
                }
                Rattlesnake_Log::record($batch, 'posts/trash', 'trash: ' . rattlesnake_trunc($post->post_title, 80), $id, $content, $before, 1);
            }
            $done[] = $row;
        }
        return array('dry_run' => $dry, 'batch_id' => $batch, ($dry ? 'would_trash' : 'trashed') => $done, 'skipped' => $skipped);
    }

    public static function op_get($p) {
        $post = get_post((int) ($p['post_id'] ?? 0));
        if (!$post) {
            return new WP_Error('rattlesnake_not_found', 'post not found', array('status' => 404));
        }
        $out = self::row($post) + array(
            'excerpt'   => $post->post_excerpt,
            'elementor' => get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder',
            'content_length' => strlen($post->post_content),
        );
        if (!empty($p['include_content'])) {
            $out['content'] = $post->post_content;
        }
        return array('post' => $out);
    }

    public static function op_create($p) {
        $title = trim((string) ($p['title'] ?? ''));
        if ($title === '') {
            return new WP_Error('rattlesnake_bad_params', 'title required', array('status' => 400));
        }
        $type = sanitize_key($p['post_type'] ?? 'post');
        if (!post_type_exists($type)) {
            return new WP_Error('rattlesnake_bad_params', 'unknown post_type', array('status' => 400));
        }
        $status = in_array($p['status'] ?? 'draft', self::STATUSES, true) ? $p['status'] : 'draft';
        $arr = array(
            'post_type'    => $type,
            'post_title'   => $title,
            'post_content' => (string) ($p['content'] ?? ''),
            'post_status'  => $status,
        );
        if (!empty($p['slug'])) {
            $arr['post_name'] = sanitize_title($p['slug']);
        }
        if (!empty($p['excerpt'])) {
            $arr['post_excerpt'] = (string) $p['excerpt'];
        }
        if (!empty($p['date'])) {
            $arr['post_date'] = gmdate('Y-m-d H:i:s', strtotime((string) $p['date']));
        }

        $kses = (bool) has_filter('content_save_pre', 'wp_filter_post_kses');
        if ($kses) {
            kses_remove_filters();
        }
        $id = wp_insert_post(wp_slash($arr), true);
        if ($kses) {
            kses_init_filters();
        }
        if (is_wp_error($id)) {
            return $id;
        }

        if ($type === 'post') {
            $cats = rattlesnake_str_list($p['categories'] ?? array());
            if ($cats) {
                $cat_ids = array();
                foreach ($cats as $name) {
                    $term = term_exists($name, 'category');
                    if (!$term) {
                        $term = wp_insert_term($name, 'category');
                    }
                    if (!is_wp_error($term)) {
                        $cat_ids[] = (int) (is_array($term) ? $term['term_id'] : $term);
                    }
                }
                wp_set_post_categories($id, $cat_ids);
            }
            $tags = rattlesnake_str_list($p['tags'] ?? array());
            if ($tags) {
                wp_set_post_tags($id, $tags);
            }
        }

        $batch = Rattlesnake_Log::new_batch_id();
        Rattlesnake_Log::record($batch, 'posts/create', 'create: ' . $title, $id, null, null, 1);
        return array('batch_id' => $batch, 'post' => self::row(get_post($id)));
    }

    public static function op_update($p) {
        $post = get_post((int) ($p['post_id'] ?? 0));
        if (!$post) {
            return new WP_Error('rattlesnake_not_found', 'post not found', array('status' => 404));
        }
        $map = array('title' => 'post_title', 'status' => 'post_status', 'slug' => 'post_name', 'excerpt' => 'post_excerpt', 'date' => 'post_date');
        $fields = array();
        $before = array();
        foreach ($map as $in => $col) {
            if (!array_key_exists($in, $p)) {
                continue;
            }
            $v = (string) $p[$in];
            if ($in === 'status' && !in_array($v, self::STATUSES, true)) {
                return new WP_Error('rattlesnake_bad_params', 'bad status', array('status' => 400));
            }
            if ($in === 'slug') {
                $v = sanitize_title($v);
            }
            if ($in === 'date') {
                $v = gmdate('Y-m-d H:i:s', strtotime($v));
            }
            $fields[$col] = $v;
            $before[$col] = $post->$col;
        }
        if (array_key_exists('content', $p)) {
            $fields['post_content'] = (string) $p['content'];
        }
        if (!$fields) {
            return new WP_Error('rattlesnake_bad_params', 'nothing to update', array('status' => 400));
        }
        $res = Rattlesnake_Log::write_post($post->ID, $fields);
        if (is_wp_error($res)) {
            return $res;
        }
        $batch = Rattlesnake_Log::new_batch_id();
        Rattlesnake_Log::record($batch, 'posts/update', 'update: ' . implode(',', array_keys($fields)), $post->ID,
            $post->post_content, $before ?: null, count($fields));
        return array('batch_id' => $batch, 'post' => self::row(get_post($post->ID)));
    }
}
