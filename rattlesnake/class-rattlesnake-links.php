<?php
/**
 * Rattlesnake link operations on post_content.
 *
 * All parsing happens here on the server; tregnar only gets counts and short
 * samples back, which is what keeps remote edits cheap.
 *
 * Shared params (all optional unless noted):
 *   domains          string[]  match link host = domain or any subdomain (www ignored)
 *   url_contains     string[]  match if href contains any of these (case-insensitive)
 *   all_external     bool      match every link to another host
 *   exclude_domains  string[]  never match these hosts (+ subdomains)
 *   anchor_contains  string[]  additionally require anchor text to contain one of these
 *   post_ids         int[]     only these posts
 *   post_types       string[]  default ["post","page"]
 *   statuses         string[]  default publish, future, draft, pending, private
 *   max_items        int       cap on sample rows returned (default 50, max 2000)
 *
 * links/rel and links/unlink need at least one of domains / url_contains /
 * all_external, and are DRY RUNS unless "dry_run": false is sent.
 *
 * Only the opening <a> tag is rewritten (rel) or the <a>…</a> wrapper removed
 * (unlink, inner HTML kept); every other byte of the post stays as it was.
 *
 * Elementor-built posts are reported but never changed: their front end comes
 * from _elementor_data, not post_content.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Rattlesnake_Links {

    const A_REGEX = '#(<a\b[^>]*>)(.*?)(</a\s*>)#is';
    const REL_TOKENS = array('nofollow', 'sponsored', 'ugc', 'noopener', 'noreferrer', 'external');

    // ------------------------------------------------------------------
    // ops
    // ------------------------------------------------------------------

    /** links/scan  + {detail?: "summary"|"links"|"posts"} */
    public static function op_scan($p) {
        $m = self::matcher($p, false);
        if (is_wp_error($m)) {
            return $m;
        }
        $detail = in_array($p['detail'] ?? 'summary', array('summary', 'links', 'posts'), true) ? $p['detail'] : 'summary';
        $max = self::max_items($p);

        $hosts = array();
        $items = array();
        $posts = array();
        $tot = array('posts_scanned' => 0, 'posts_matched' => 0, 'links_matched' => 0, 'elementor_posts_matched' => 0);

        self::each_post($p, function ($row, $is_elementor) use ($m, $detail, $max, &$hosts, &$items, &$posts, &$tot) {
            $tot['posts_scanned']++;
            if (!preg_match_all(self::A_REGEX, $row->post_content, $all, PREG_SET_ORDER)) {
                return;
            }
            $n = 0;
            foreach ($all as $a) {
                $info = self::parse_open_tag($a[1]);
                if (!self::matches($m, $info, $a[2])) {
                    continue;
                }
                $n++;
                $h = $info['host'] !== '' ? $info['host'] : '(relative/other)';
                $hosts[$h] = ($hosts[$h] ?? 0) + 1;
                if ($detail === 'links' && count($items) < $max) {
                    $items[] = array(
                        'post_id' => (int) $row->ID,
                        'href'    => $info['href'],
                        'rel'     => $info['rel'],
                        'anchor'  => rattlesnake_trunc($a[2], 80),
                    );
                }
            }
            if ($n) {
                $tot['posts_matched']++;
                $tot['links_matched'] += $n;
                if ($is_elementor) {
                    $tot['elementor_posts_matched']++;
                }
                if ($detail === 'posts' && count($posts) < $max) {
                    $posts[] = self::post_row($row, $n, $is_elementor);
                }
            }
        });

        arsort($hosts);
        $out = $tot + array('hosts' => array_slice($hosts, 0, $max, true));
        if ($detail === 'links') {
            $out['links'] = $items;
        }
        if ($detail === 'posts') {
            $out['posts'] = $posts;
        }
        return $out;
    }

    /** links/rel  + {add?: ["nofollow"], remove?: []} */
    public static function op_rel($p) {
        $add = array_values(array_intersect(array_map('strtolower', rattlesnake_str_list($p['add'] ?? array('nofollow'))), self::REL_TOKENS));
        $remove = array_values(array_intersect(array_map('strtolower', rattlesnake_str_list($p['remove'] ?? array())), self::REL_TOKENS));
        if (!$add && !$remove) {
            return new WP_Error('rattlesnake_bad_params', 'add/remove must contain one of: ' . implode(', ', self::REL_TOKENS), array('status' => 400));
        }
        $note = 'rel +' . implode(',', $add) . ' -' . implode(',', $remove);
        return self::mutate($p, 'links/rel', $note, function ($open, $inner, $info, $close) use ($add, $remove) {
            $tokens = preg_split('/\s+/', strtolower(trim((string) $info['rel'])), -1, PREG_SPLIT_NO_EMPTY);
            $before = $tokens;
            $tokens = array_values(array_diff($tokens, $remove));
            foreach ($add as $t) {
                if (!in_array($t, $tokens, true)) {
                    $tokens[] = $t;
                }
            }
            if ($tokens === $before) {
                return null; // already as wanted
            }
            return self::set_rel($open, implode(' ', $tokens)) . $inner . $close;
        });
    }

    /** links/unlink — remove the <a> wrapper, keep the anchor text/HTML. */
    public static function op_unlink($p) {
        return self::mutate($p, 'links/unlink', 'unlink', function ($open, $inner, $info, $close) {
            return $inner;
        });
    }

    // ------------------------------------------------------------------
    // core
    // ------------------------------------------------------------------

    /**
     * Run $rewrite($open, $inner, $info, $close) over every matching link. It
     * returns the full replacement for "<a …>inner</a>", or null to leave it alone.
     */
    private static function mutate($p, $op, $note, callable $rewrite) {
        $m = self::matcher($p, true);
        if (is_wp_error($m)) {
            return $m;
        }
        $dry = !(isset($p['dry_run']) && $p['dry_run'] === false);
        $max = self::max_items($p);
        $batch = $dry ? null : Rattlesnake_Log::new_batch_id();
        $note = substr($note . ' | ' . self::matcher_note($m), 0, 255);

        $tot = array('posts_scanned' => 0, 'posts_matched' => 0, 'links_changed' => 0, 'links_already_ok' => 0,
                     'posts_changed' => 0, 'elementor_posts_skipped' => 0, 'errors' => array());
        $posts = array();
        $samples = array();

        self::each_post($p, function ($row, $is_elementor) use ($m, $dry, $max, $op, $note, $batch, $rewrite, &$tot, &$posts, &$samples) {
            $tot['posts_scanned']++;
            $changed = 0;
            $already = 0;
            $new = preg_replace_callback(self::A_REGEX, function ($a) use ($m, $rewrite, $row, $max, &$changed, &$already, &$samples) {
                $info = self::parse_open_tag($a[1]);
                if (!self::matches($m, $info, $a[2])) {
                    return $a[0];
                }
                $rep = $rewrite($a[1], $a[2], $info, $a[3]);
                if ($rep === null) {
                    $already++;
                    return $a[0];
                }
                $changed++;
                if (count($samples) < $max) {
                    $samples[] = array('post_id' => (int) $row->ID, 'href' => $info['href'], 'anchor' => rattlesnake_trunc($a[2], 60));
                }
                return $rep;
            }, $row->post_content);

            if ($new === null) {
                $tot['errors'][] = array('post_id' => (int) $row->ID, 'error' => 'regex failure (post too large?)');
                return;
            }
            if (!$changed && !$already) {
                return;
            }
            $tot['posts_matched']++;
            $tot['links_already_ok'] += $already;
            if (!$changed) {
                return;
            }
            if ($is_elementor) {
                $tot['elementor_posts_skipped']++;
                if (count($posts) < $max) {
                    $posts[] = self::post_row($row, $changed, true) + array('skipped' => 'elementor');
                }
                return;
            }
            $tot['links_changed'] += $changed;
            $tot['posts_changed']++;
            if (count($posts) < $max) {
                $posts[] = self::post_row($row, $changed, false);
            }
            if ($dry) {
                return;
            }
            $before = $row->post_content;
            $res = Rattlesnake_Log::write_post($row->ID, array('post_content' => $new));
            if (is_wp_error($res)) {
                $tot['errors'][] = array('post_id' => (int) $row->ID, 'error' => $res->get_error_message());
                return;
            }
            Rattlesnake_Log::record($batch, $op, $note, $row->ID, $before, null, $changed);
        });

        if ($dry) {
            $tot['links_would_change'] = $tot['links_changed'];
            $tot['posts_would_change'] = $tot['posts_changed'];
            unset($tot['links_changed'], $tot['posts_changed']);
        }
        return array('dry_run' => $dry, 'batch_id' => $batch) + $tot + array('posts' => $posts, 'samples' => $samples);
    }

    /** Iterate matching posts in ID order, 200 at a time. $fn($row, $is_elementor). */
    private static function each_post($p, callable $fn) {
        global $wpdb;
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $types = rattlesnake_str_list($p['post_types'] ?? array('post', 'page'));
        $stats = rattlesnake_str_list($p['statuses'] ?? array('publish', 'future', 'draft', 'pending', 'private'));
        $ids = array_values(array_filter(array_map('intval', (array) ($p['post_ids'] ?? array()))));
        if (!$types || !$stats) {
            return;
        }
        $where = 'post_type IN (' . implode(',', array_fill(0, count($types), '%s')) . ')'
               . ' AND post_status IN (' . implode(',', array_fill(0, count($stats), '%s')) . ')'
               . " AND post_content LIKE '%%<a%%'";
        $args = array_merge($types, $stats);
        if ($ids) {
            $where .= ' AND ID IN (' . implode(',', $ids) . ')';
        }
        $last = 0;
        while (true) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_type, post_status, post_title, post_content FROM {$wpdb->posts}
                  WHERE ID > %d AND {$where} ORDER BY ID ASC LIMIT 200",
                array_merge(array($last), $args)
            ));
            if (!$rows) {
                break;
            }
            $chunk_ids = wp_list_pluck($rows, 'ID');
            $el = $wpdb->get_col(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_edit_mode' AND meta_value = 'builder'
                  AND post_id IN (" . implode(',', array_map('intval', $chunk_ids)) . ')'
            );
            $el = array_flip(array_map('intval', $el));
            foreach ($rows as $row) {
                $fn($row, isset($el[(int) $row->ID]));
                $last = (int) $row->ID;
            }
            if (count($rows) < 200) {
                break;
            }
        }
    }

    private static function post_row($row, $n, $is_elementor) {
        return array(
            'post_id'   => (int) $row->ID,
            'type'      => $row->post_type,
            'status'    => $row->post_status,
            'title'     => rattlesnake_trunc($row->post_title, 60),
            'n'         => $n,
            'elementor' => $is_elementor,
        );
    }

    private static function max_items($p) {
        return max(0, min(2000, (int) ($p['max_items'] ?? 50)));
    }

    // ------------------------------------------------------------------
    // matching
    // ------------------------------------------------------------------

    public static function norm_host($s) {
        $s = strtolower(trim((string) $s));
        if ($s === '') {
            return '';
        }
        if (strpos($s, '//') === false) {
            $s = 'http://' . $s;
        } elseif (strpos($s, '//') === 0) {
            $s = 'http:' . $s;
        }
        $h = parse_url($s, PHP_URL_HOST);
        if (!$h) {
            return '';
        }
        $h = rtrim($h, '.');
        return strpos($h, 'www.') === 0 ? substr($h, 4) : $h;
    }

    private static function host_in($host, array $set) {
        if ($host === '') {
            return false;
        }
        $parts = explode('.', $host);
        for ($i = 0; $i < count($parts) - 1; $i++) {
            if (isset($set[implode('.', array_slice($parts, $i))])) {
                return true;
            }
        }
        return false;
    }

    private static function matcher($p, $require_target) {
        $m = array(
            'domains'  => array(),
            'exclude'  => array(),
            'contains' => array_map('strtolower', rattlesnake_str_list($p['url_contains'] ?? array())),
            'anchor'   => array_map('strtolower', rattlesnake_str_list($p['anchor_contains'] ?? array())),
            'all_ext'  => !empty($p['all_external']),
            'self'     => self::norm_host(home_url('/')),
        );
        foreach (rattlesnake_str_list($p['domains'] ?? array()) as $d) {
            $h = self::norm_host($d);
            if ($h !== '') {
                $m['domains'][$h] = true;
            }
        }
        foreach (rattlesnake_str_list($p['exclude_domains'] ?? array()) as $d) {
            $h = self::norm_host($d);
            if ($h !== '') {
                $m['exclude'][$h] = true;
            }
        }
        $m['any_target'] = $m['domains'] || $m['contains'] || $m['all_ext'];
        if ($require_target && !$m['any_target']) {
            return new WP_Error('rattlesnake_bad_params', 'give domains, url_contains or all_external', array('status' => 400));
        }
        return $m;
    }

    private static function matcher_note($m) {
        $bits = array();
        if ($m['domains']) {
            $bits[] = 'domains=' . implode(',', array_keys($m['domains']));
        }
        if ($m['contains']) {
            $bits[] = 'url~' . implode(',', $m['contains']);
        }
        if ($m['all_ext']) {
            $bits[] = 'all_external';
        }
        if ($m['exclude']) {
            $bits[] = 'except=' . implode(',', array_keys($m['exclude']));
        }
        if ($m['anchor']) {
            $bits[] = 'anchor~' . implode(',', $m['anchor']);
        }
        return implode(' ', $bits);
    }

    private static function matches($m, $info, $inner) {
        $host = $info['host'];
        if ($m['exclude'] && self::host_in($host, $m['exclude'])) {
            return false;
        }
        if ($m['any_target']) {
            $hit = false;
            if ($m['domains'] && self::host_in($host, $m['domains'])) {
                $hit = true;
            }
            if (!$hit && $m['contains']) {
                $href = strtolower($info['href']);
                foreach ($m['contains'] as $c) {
                    if (strpos($href, $c) !== false) {
                        $hit = true;
                        break;
                    }
                }
            }
            if (!$hit && $m['all_ext'] && $host !== '' && $host !== $m['self']) {
                $hit = true;
            }
            if (!$hit) {
                return false;
            }
        }
        if ($m['anchor']) {
            $text = strtolower(wp_strip_all_tags($inner));
            foreach ($m['anchor'] as $c) {
                if (strpos($text, $c) !== false) {
                    return true;
                }
            }
            return false;
        }
        return true;
    }

    // ------------------------------------------------------------------
    // tag parsing / rewriting
    // ------------------------------------------------------------------

    /** @return array{href:string, rel:string, host:string} */
    public static function parse_open_tag($open) {
        $href = '';
        $rel = '';
        if (class_exists('WP_HTML_Tag_Processor')) {
            $tp = new WP_HTML_Tag_Processor($open);
            if ($tp->next_tag('a')) {
                $h = $tp->get_attribute('href');
                $r = $tp->get_attribute('rel');
                $href = is_string($h) ? $h : '';
                $rel = is_string($r) ? $r : '';
            }
        } else {
            $href = self::regex_attr($open, 'href');
            $rel = self::regex_attr($open, 'rel');
        }
        $href = trim($href);
        $host = '';
        if (preg_match('#^(https?:)?//#i', $href)) {
            $host = self::norm_host($href);
        }
        return array('href' => $href, 'rel' => $rel, 'host' => $host);
    }

    private static function regex_attr($open, $name) {
        if (preg_match('/\s' . $name . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $open, $mm)) {
            $v = isset($mm[4]) && $mm[4] !== '' ? $mm[4] : (isset($mm[3]) && $mm[3] !== '' ? $mm[3] : ($mm[2] ?? ''));
            return html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return '';
    }

    private static function set_rel($open, $rel) {
        if (class_exists('WP_HTML_Tag_Processor')) {
            $tp = new WP_HTML_Tag_Processor($open);
            if ($tp->next_tag('a')) {
                if ($rel === '') {
                    $tp->remove_attribute('rel');
                } else {
                    $tp->set_attribute('rel', $rel);
                }
                return $tp->get_updated_html();
            }
            return $open;
        }
        $pattern = '/\srel\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i';
        if (preg_match($pattern, $open)) {
            return preg_replace($pattern, $rel === '' ? '' : ' rel="' . esc_attr($rel) . '"', $open, 1);
        }
        if ($rel === '') {
            return $open;
        }
        return preg_replace('#\s*(/?)>$#', ' rel="' . esc_attr($rel) . '"$1>', $open, 1);
    }
}
