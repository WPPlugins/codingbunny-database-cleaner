<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_OE_DB_CHUNK') || define('CBDC_OE_DB_CHUNK', 1000);
defined('CBDC_OE_CACHE_TTL') || define('CBDC_OE_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_OE_DELETE_BATCH') || define('CBDC_OE_DELETE_BATCH', 200);
defined('CBDC_OE_BATCH_DELAY') || define('CBDC_OE_BATCH_DELAY', 0);
defined('CBDC_OE_MAX_IDS_PER_OPERATION') || define('CBDC_OE_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_OE_CACHE_KEY_PREFIX') || define('CBDC_OE_CACHE_KEY_PREFIX', 'cbdc_oembed_');
defined('CBDC_OE_PER_PAGE_DEFAULT') || define('CBDC_OE_PER_PAGE_DEFAULT', 50);
defined('CBDC_OE_META_KEY_PREFIX') || define('CBDC_OE_META_KEY_PREFIX', '_oembed_');

function cbdc_oembed_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_OE_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_oembed_cache_get($suffix)
{
    $key = cbdc_oembed_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_oembed_cache_set($suffix, $data)
{
    $key = cbdc_oembed_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_OE_CACHE_TTL);
}

function cbdc_flush_oembed_cache()
{
    wp_cache_delete(cbdc_oembed_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_oembed_site_ids()
{
    $cached = cbdc_oembed_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_oembed_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_oembed_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_oembed_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_oembed_count_raw($site_id)
{
    global $wpdb;
    cbdc_oembed_switch($site_id);
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%'));
    cbdc_oembed_restore();
    return $n;
}

function cbdc_oembed_get_meta_ids($site_id, $search = '')
{
    global $wpdb;

    $cache_suffix = 'meta_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_oembed_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_oembed_switch($site_id);
    $like_prefix = $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%';

    if ('' !== $search) {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_key LIKE %s", $like_prefix, '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%'));
    } else {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like_prefix));
    }

    cbdc_oembed_restore();
    $ids = array_map('intval', (array) $ids);
    cbdc_oembed_cache_set($cache_suffix, $ids);
    return $ids;
}

function cbdc_oembed_get_ttl_expired_ids($site_id, $search = '')
{
    global $wpdb;

    $cache_suffix = 'ttl_expired_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_oembed_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_oembed_switch($site_id);
    $ttl_prefix = $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX . 'ttl_') . '%';

    if ('' !== $search) {
        $ttl_ids = $wpdb->get_col(
            $wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_key LIKE %s AND CAST(meta_value AS UNSIGNED) < %d", $ttl_prefix, '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%', time())
        );
    } else {
        $ttl_ids = $wpdb->get_col($wpdb->prepare("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND CAST(meta_value AS UNSIGNED) < %d", $ttl_prefix, time()));
    }

    cbdc_oembed_restore();
    $ttl_ids = array_map('intval', (array) $ttl_ids);
    cbdc_oembed_cache_set($cache_suffix, $ttl_ids);
    return $ttl_ids;
}

function cbdc_oembed_build_where($search)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    $parts[] = 'pm.meta_key LIKE %s';
    $params[] = $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%';

    if ('' !== $search) {
        $parts[] = 'pm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_oembed_build_where_with_ids($search, array $meta_ids)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    $parts[] = 'pm.meta_key LIKE %s';
    $params[] = $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%';

    if ('' !== $search) {
        $parts[] = 'pm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    if (!empty($meta_ids)) {
        $placeholders = implode(',', array_fill(0, count($meta_ids), '%d'));
        $parts[] = "pm.meta_id IN ({$placeholders})";
        $params = array_merge($params, $meta_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_oembed_count_filtered($site_id, $search, $filter)
{
    global $wpdb;
    cbdc_oembed_switch($site_id);

    if ('expired' === $filter) {
        $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, $search);
        cbdc_oembed_restore();
        return count($expired_ids);
    }

    $w = cbdc_oembed_build_where($search);
    $sql = "SELECT COUNT(*) FROM {$wpdb->postmeta} pm WHERE {$w['sql']}";
    $n = (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));

    cbdc_oembed_restore();
    return $n;
}

function cbdc_oembed_fetch_page($site_id, $limit, $offset, $orderby, $order, $search, $filter)
{
    global $wpdb;
    cbdc_oembed_switch($site_id);

    $allowed_cols = ['meta_key', 'post_id', 'meta_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'meta_key';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';

    $w = cbdc_oembed_build_where($search);

    if ('size_bytes' === $orderby) {
        $sql = "SELECT pm.meta_id, pm.post_id, pm.meta_key,
                          LENGTH(pm.meta_value) AS val_len
                   FROM {$wpdb->postmeta} pm
                   WHERE {$w['sql']}
                   ORDER BY val_len {$order_sql}
                   LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [(int) $limit, (int) $offset]);
    } else {
        $sql = "SELECT pm.meta_id, pm.post_id, pm.meta_key,
                          LENGTH(pm.meta_value) AS val_len
                   FROM {$wpdb->postmeta} pm
                   WHERE {$w['sql']}
                   ORDER BY %i {$order_sql}
                   LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [$orderby, (int) $limit, (int) $offset]);
    }

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    cbdc_oembed_restore();
    return $rows;
}

function cbdc_oembed_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    global $wpdb;

    if (empty($meta_ids)) {
        return [];
    }

    cbdc_oembed_switch($site_id);

    $allowed_cols = ['meta_key', 'post_id', 'meta_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'meta_key';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';
    $col_order = 'size_bytes' === $orderby ? "val_len {$order_sql}" : "pm.{$orderby} {$order_sql}";

    $w = cbdc_oembed_build_where_with_ids($search, $meta_ids);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = "SELECT pm.meta_id, pm.post_id, pm.meta_key,
                   LENGTH(pm.meta_value) AS val_len
            FROM {$wpdb->postmeta} pm
            WHERE {$w['sql']}
            ORDER BY {$col_order}
            LIMIT %d OFFSET %d";

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    cbdc_oembed_restore();
    return $rows;
}

function cbdc_oembed_count_by_ids($site_id, array $meta_ids, $search = '')
{
    global $wpdb;

    if (empty($meta_ids)) {
        return 0;
    }

    cbdc_oembed_switch($site_id);
    $w = cbdc_oembed_build_where_with_ids($search, $meta_ids);
    $sql = "SELECT COUNT(*) FROM {$wpdb->postmeta} pm WHERE {$w['sql']}";
    $n = empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
    cbdc_oembed_restore();
    return $n;
}

function cbdc_oembed_enrich_rows(array $raw_rows, $site_id, array $expired_id_map = [])
{
    $enriched = [];
    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        $enriched[] = [
            'meta_id' => $meta_id,
            'post_id' => $post_id,
            'meta_key' => $meta_key,
            'size_bytes' => $val_len,
            'site_id' => $site_id,
        ];
    }
    return $enriched;
}

function cbdc_get_oembed_summary()
{
    $cached = cbdc_oembed_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $total = 0;
    foreach (cbdc_get_oembed_site_ids() as $site_id) {
        $total += cbdc_oembed_count_raw($site_id);
    }

    $summary = ['total' => $total];
    cbdc_oembed_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_oembed_count()
{
    $s = cbdc_get_oembed_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_oembed_info()
{
    $all = [];
    foreach (cbdc_get_oembed_site_ids() as $site_id) {
        $total = cbdc_oembed_count_raw($site_id);
        $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id);
        $expired_id_map = array_flip($expired_ids);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_oembed_fetch_page($site_id, CBDC_OE_DB_CHUNK, $offset, 'meta_key', 'asc', '', 'all');
            if (empty($raw)) {
                break;
            }
            $all = array_merge($all, cbdc_oembed_enrich_rows($raw, $site_id, $expired_id_map));
            $offset += CBDC_OE_DB_CHUNK;
        }
    }
    return $all;
}

function cbdc_delete_oembed_by_ids($meta_ids_with_site)
{
    if (empty($meta_ids_with_site)) {
        return 0;
    }

    global $wpdb;
    $multisite = is_multisite();
    $deleted = 0;
    $by_site = [];

    foreach ($meta_ids_with_site as $row) {
        $site = isset($row['site_id']) ? intval($row['site_id']) : get_current_blog_id();
        $mid = isset($row['meta_id']) ? intval($row['meta_id']) : 0;
        if ($mid > 0) {
            $by_site[$site][] = $mid;
        }
    }

    foreach ($by_site as $site_id => $meta_ids) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));
        $max = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);
        if (count($ids) > $max) {
            $ids = array_slice($ids, 0, $max);
        }

        $batch = max(1, (int) apply_filters('cbdc_oe_delete_batch', CBDC_OE_DELETE_BATCH));
        $delay = (int) apply_filters('cbdc_oe_batch_delay', CBDC_OE_BATCH_DELAY);

        foreach (array_chunk($ids, $batch) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $sql = $wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$placeholders})", $chunk);
            $res = $wpdb->query($sql);

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0) {
                sleep($delay);
            }
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($deleted > 0) {
        cbdc_flush_oembed_cache();
    }

    return $deleted;
}

trait CBDC_Admin_OembedCache
{
    protected function is_oembed_row_deletable(array $row)
    {
        return true;
    }

    protected function get_oembed_tab_counts($site_id_filter = 'all', $search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter . '|' . $search);
        $cached = cbdc_oembed_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $site_ids = cbdc_get_oembed_site_ids();
        if ('all' !== (string) $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = ['all' => 0, 'expired' => 0];

        foreach ($site_ids as $site_id) {
            $counts['all'] += cbdc_oembed_count_filtered($site_id, $search, 'all');
            $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, $search);
            $counts['expired'] += count($expired_ids);
        }

        cbdc_oembed_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_oembed_total_count()
    {
        $cached = cbdc_oembed_cache_get('total_count');
        if (false !== $cached) {
            return (int) $cached;
        }

        $count = 0;
        foreach (cbdc_get_oembed_site_ids() as $site_id) {
            $count += cbdc_oembed_count_raw($site_id);
        }

        cbdc_oembed_cache_set('total_count', $count);
        return $count;
    }

    protected function get_expired_oembed_count()
    {
        $cached = cbdc_oembed_cache_get('expired_count');
        if (false !== $cached) {
            return (int) $cached;
        }

        $count = 0;
        foreach (cbdc_get_oembed_site_ids() as $site_id) {
            $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, '');
            $count += count($expired_ids);
        }

        cbdc_oembed_cache_set('expired_count', $count);
        return $count;
    }

    protected function collect_all_oembed()
    {
        $result = [];
        foreach (cbdc_get_oembed_site_ids() as $site_id) {
            $all_ids = cbdc_oembed_get_meta_ids($site_id, '');
            if (empty($all_ids)) {
                continue;
            }
            $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, '');
            $expired_id_map = array_flip($expired_ids);
            $total = count($all_ids);
            $offset = 0;

            while ($offset < $total) {
                $chunk_ids = array_slice($all_ids, $offset, CBDC_OE_DB_CHUNK);
                $raw = cbdc_oembed_fetch_page_by_ids($site_id, CBDC_OE_DB_CHUNK, 0, 'meta_key', 'asc', $chunk_ids);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_oembed_enrich_rows($raw, $site_id, $expired_id_map) as $row) {
                    $result[] = $row;
                }
                $offset += CBDC_OE_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function collect_expired_oembed()
    {
        $result = [];
        foreach (cbdc_get_oembed_site_ids() as $site_id) {
            $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, '');
            if (empty($expired_ids)) {
                continue;
            }
            $expired_id_map = array_flip($expired_ids);
            $total = count($expired_ids);
            $offset = 0;

            while ($offset < $total) {
                $chunk_ids = array_slice($expired_ids, $offset, CBDC_OE_DB_CHUNK);
                $raw = cbdc_oembed_fetch_page_by_ids($site_id, CBDC_OE_DB_CHUNK, 0, 'meta_key', 'asc', $chunk_ids);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_oembed_enrich_rows($raw, $site_id, $expired_id_map) as $row) {
                    $result[] = $row;
                }
                $offset += CBDC_OE_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function find_oembed_row($meta_id, $site_id = null)
    {
        global $wpdb;
        $target_sites = is_null($site_id) ? cbdc_get_oembed_site_ids() : [absint($site_id)];

        foreach ($target_sites as $sid) {
            cbdc_oembed_switch($sid);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT meta_id, post_id, meta_key,
                            LENGTH(meta_value) AS val_len
                     FROM {$wpdb->postmeta}
                     WHERE meta_id = %d AND meta_key LIKE %s",
                    (int) $meta_id,
                    $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%'
                ),
                ARRAY_A
            );
            cbdc_oembed_restore();

            if (!empty($row)) {
                $expired_ids = cbdc_oembed_get_ttl_expired_ids($sid, '');
                $expired_id_map = array_flip($expired_ids);
                $enriched = cbdc_oembed_enrich_rows([$row], $sid, $expired_id_map);
                return !empty($enriched) ? $enriched[0] : false;
            }
        }
        return false;
    }

    protected function get_site_filter_options_oembed()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $site_id = (int) $site_id;
            $site_obj = get_site($site_id);
            $options[$site_id] = $site_obj ? sprintf('Site %d — %s', $site_id, $site_obj->blogname) : sprintf('Site %d', $site_id);
        }
        return $options;
    }

    protected function render_oembed_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'post_id', 'size_bytes', 'site_id', 'meta_id'];
        $allowed_filters = ['all', 'expired'];
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'meta_key');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'meta_key';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = CBDC_OE_PER_PAGE_DEFAULT;

        $site_ids = cbdc_get_oembed_site_ids();
        if ('all' !== $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = $this->get_oembed_tab_counts($site_id_filter, $search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = [];
        foreach ($site_ids as $site_id) {
            if (count($page_rows) >= $per_page) {
                break;
            }
            $needed = $per_page - count($page_rows);
            $expired_ids = cbdc_oembed_get_ttl_expired_ids($site_id, $search);
            $expired_id_map = array_flip($expired_ids);

            if ('expired' === $filter) {
                $chunk_ids = array_slice($expired_ids, $offset, $needed);
                $raw = cbdc_oembed_fetch_page_by_ids($site_id, $needed, 0, $orderby, $order, $chunk_ids, $search);
            } else {
                $raw = cbdc_oembed_fetch_page($site_id, $needed, $offset, $orderby, $order, $search, 'all');
            }

            $page_rows = array_merge($page_rows, cbdc_oembed_enrich_rows($raw, $site_id, $expired_id_map));
        }

        $count_all = $this->get_oembed_total_count();
        $count_expired = $this->get_expired_oembed_count();
        $site_opts = $this->get_site_filter_options_oembed();

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About oEmbed caches', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are oEmbed caches?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'To speed up loading times, WordPress automatically caches data when you embed third-party media like YouTube videos, tweets, or Instagram posts. These temporary files, known as oEmbed caches, are saved directly in your wp_postmeta table under the _oembed_* and _oembed_time_* metadata keys.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'If your site features a lot of embedded content, these cache records will accumulate rapidly over time. The problem arises when posts are deleted or the external links change: WordPress does not automatically clean them up. This leaves behind obsolete data that clutters the wp_postmeta table, eventually slowing down database performance.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('oembed');

        $filter_options = [
            'all' => __('All oEmbed caches', 'codingbunny-database-cleaner'),
            'expired' => __('Expired oEmbed caches', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'oembed',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter oEmbed Caches', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $flabel) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($flabel) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search oEmbed Caches', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' .
            ' value="' .
            esc_attr($search) .
            '"' .
            ' placeholder="' .
            esc_attr__('Search by meta key…', 'codingbunny-database-cleaner') .
            '"' .
            ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(['status' => $filter, 'orderby' => $orderby, 'order' => $order], remove_query_arg('cbdc_site_id'));
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-oembed" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $slabel) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('oembed');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-oembed-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_oembed_bulk" />';
        wp_nonce_field('cbdc_delete_oembed_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-oembed" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected oEmbed caches', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected oEmbed caches?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected oEmbed caches', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-oembed-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_all > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_all" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all oEmbed caches? WordPress will regenerate them as needed. This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_all" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: total number of oEmbed cache entries */
        echo esc_html(sprintf(__('Delete all oEmbed caches (%d)', 'codingbunny-database-cleaner'), $count_all));
        echo '</button>';

        if ($count_expired > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_expired" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete only expired oEmbed caches? This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_expired" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: number of expired oEmbed cache entries */
        echo esc_html(sprintf(__('Delete expired oEmbed caches (%d)', 'codingbunny-database-cleaner'), $count_expired));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'oembed', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 7 : 6;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-oembed');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'oembed', $filter);
        $this->print_sortable_header('meta_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'oembed', $filter);
        $this->print_sortable_header('post_id', __('Post ID', 'codingbunny-database-cleaner'), $orderby, $order, 'oembed', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'oembed', $filter);
        if (is_multisite()) {
            $this->print_sortable_header('site_id', __('Site', 'codingbunny-database-cleaner'), $orderby, $order, 'oembed', $filter);
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No oEmbed caches found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_oembed_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'oembed', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_oembed_row(array $row)
    {
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_current_blog_id();
        $is_deletable = $this->is_oembed_row_deletable($row);

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-oembed" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['meta_id' => $meta_id, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-oembed-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($meta_key) . '</td>';
        echo '<td>' . esc_html((string) $meta_id) . '</td>';
        echo '<td>' . esc_html((string) $post_id) . '</td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_oembed_single',
                    'meta_id' => $meta_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_oembed_single_' . $meta_id . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '"' .
                ' class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Confirm deletion of this oEmbed cache entry?', 'codingbunny-database-cleaner')) .
                '\');">' .
                '<span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled>' . '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
        echo '</div></td>';
        echo '</tr>';
    }

    public function handle_delete_oembed_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_oembed_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_all', 'delete_expired'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('oembed', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_all' === $bulk_action) {
            $all_rows = $this->collect_all_oembed();
            $seen = [];
            foreach ($all_rows as $row) {
                $k = (int) $row['meta_id'] . '_' . $row['site_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = [
                        'meta_id' => (int) $row['meta_id'],
                        'site_id' => sanitize_text_field((string) $row['site_id']),
                    ];
                }
            }
        } elseif ('delete_expired' === $bulk_action) {
            $expired_rows = $this->collect_expired_oembed();
            $seen = [];
            foreach ($expired_rows as $row) {
                $k = (int) $row['meta_id'] . '_' . $row['site_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = [
                        'meta_id' => (int) $row['meta_id'],
                        'site_id' => sanitize_text_field((string) $row['site_id']),
                    ];
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];

            foreach ($items_raw as $json) {
                $decoded = json_decode((string) $json, true);
                if (is_array($decoded) && isset($decoded['meta_id'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'meta_id' => (int) $decoded['meta_id'],
                        'site_id' => sanitize_text_field((string) $decoded['site_id']),
                    ];
                }
            }
        }

        $to_delete = array_values(
            array_filter($to_delete, static function ($item) {
                return (int) $item['meta_id'] > 0;
            })
        );

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('oembed', 'invalid_request'));
            exit();
        }

        cbdc_delete_oembed_by_ids($to_delete);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('oembed', 'oembed_deleted'));
        exit();
    }

    public function handle_delete_oembed_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $meta_id = isset($_GET['meta_id']) ? absint(wp_unslash($_GET['meta_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        check_admin_referer('cbdc_delete_oembed_single_' . $meta_id . '_' . $site_id, 'cbdc_nonce');

        if ($meta_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('oembed', 'invalid_request'));
            exit();
        }

        $row = $this->find_oembed_row($meta_id, $site_id);
        if (!$row || !$this->is_oembed_row_deletable($row)) {
            wp_safe_redirect($this->get_admin_redirect_url('oembed', 'invalid_request'));
            exit();
        }

        cbdc_delete_oembed_by_ids([['meta_id' => $meta_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('oembed', 'oembed_deleted'));
        exit();
    }
}