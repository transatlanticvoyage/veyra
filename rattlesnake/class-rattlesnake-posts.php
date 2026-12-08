<?php
/**
 * Rattlesnake post operations.
 *
 *   posts/list    {post_type?: "post", statuses?: [...], search?, per_page?: 50 (max 200), page?: 1}
 *   posts/get     {post_id, include_content?: false}
 *   posts/create  {title, content?, post_type?: "post", status?: "draft", slug?, date?, excerpt?,
 *                  categories?: [names], tags?: [names]}
 *   posts/update  {post_id, title?, content?, status?, slug?, date?, excerpt?}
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
