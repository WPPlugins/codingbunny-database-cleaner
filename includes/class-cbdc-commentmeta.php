<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_COMMENTMETA_DB_CHUNK') || define('CBDC_COMMENTMETA_DB_CHUNK', 1000);
defined('CBDC_COMMENTMETA_CACHE_TTL') || define('CBDC_COMMENTMETA_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_COMMENTMETA_DELETE_BATCH') || define('CBDC_COMMENTMETA_DELETE_BATCH', 200);
defined('CBDC_COMMENTMETA_BATCH_DELAY') || define('CBDC_COMMENTMETA_BATCH_DELAY', 0);
defined('CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION') || define('CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_COMMENTMETA_CACHE_KEY_PREFIX') || define('CBDC_COMMENTMETA_CACHE_KEY_PREFIX', 'cbdc_commentmeta_');
defined('CBDC_COMMENTMETA_PER_PAGE_DEFAULT') || define('CBDC_COMMENTMETA_PER_PAGE_DEFAULT', 50);

function cbdc_commentmeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_COMMENTMETA_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_commentmeta_cache_get($suffix)
{
    $key = cbdc_commentmeta_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_commentmeta_cache_set($suffix, $data)
{
    $key = cbdc_commentmeta_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_COMMENTMETA_CACHE_TTL);
}

function cbdc_flush_commentmeta_cache()
{
    wp_cache_delete(cbdc_commentmeta_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_commentmeta_site_ids()
{
    $cached = cbdc_commentmeta_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];
    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );
    cbdc_commentmeta_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_commentmeta_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_commentmeta_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_commentmeta_count_raw($site_id)
{
    global $wpdb;
    cbdc_commentmeta_switch($site_id);
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->commentmeta}");
    cbdc_commentmeta_restore();
    return $n;
}

function cbdc_commentmeta_get_distinct_keys($site_id, $search = '')
{
    global $wpdb;
    cbdc_commentmeta_switch($site_id);
    if ('' !== $search) {
        $keys = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->commentmeta} WHERE meta_key LIKE %s", '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%'));
    } else {
        $keys = $wpdb->get_col("SELECT DISTINCT meta_key FROM {$wpdb->commentmeta}");
    }
    cbdc_commentmeta_restore();
    return (array) $keys;
}

function cbdc_commentmeta_get_orphaned_meta_ids($site_id, $search = '')
{
    global $wpdb;
    $cache_suffix = 'orphaned_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    cbdc_commentmeta_switch($site_id);
    if ('' !== $search) {
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT cm.meta_id FROM {$wpdb->commentmeta} cm
             LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
             WHERE c.comment_ID IS NULL AND cm.meta_key LIKE %s",
                '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%'
            )
        );
    } else {
        $ids = $wpdb->get_col(
            "SELECT cm.meta_id FROM {$wpdb->commentmeta} cm
             LEFT JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
             WHERE c.comment_ID IS NULL"
        );
    }
    cbdc_commentmeta_restore();
    $ids = array_map('intval', (array) $ids);
    cbdc_commentmeta_cache_set($cache_suffix, $ids);
    return $ids;
}

function cbdc_commentmeta_classify_keys($site_id, $search = '')
{
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, $search);
    $orphaned_id_map = array_flip($orphaned_ids);

    $buckets = ['used' => [], 'not-used' => [], 'unknown' => [], 'orphaned' => []];

    foreach (cbdc_commentmeta_get_distinct_keys($site_id, $search) as $meta_key) {
        $oc = cbdc_commentmeta_resolve_origin($meta_key);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));

        $is_unknown = empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);

        if ($is_unknown) {
            $buckets['unknown'][] = $meta_key;
            continue;
        }

        $installed = false;
        if (function_exists('cbdc_is_origin_installed')) {
            foreach ($origins as $o) {
                if (cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'commentmeta'])) {
                    $installed = true;
                    break;
                }
            }
        }

        $buckets[$installed ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_commentmeta_cache_set($cache_suffix, $buckets);
    return $buckets;
}

function cbdc_commentmeta_build_where($search)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_commentmeta_build_where_with_keys($search, array $meta_keys)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    if (!empty($meta_keys)) {
        $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
        $parts[] = "cm.meta_key IN ({$placeholders})";
        $params = array_merge($params, $meta_keys);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_commentmeta_build_where_with_ids($search, array $meta_ids)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    if (!empty($meta_ids)) {
        $placeholders = implode(',', array_fill(0, count($meta_ids), '%d'));
        $parts[] = "cm.meta_id IN ({$placeholders})";
        $params = array_merge($params, $meta_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_commentmeta_count_filtered($site_id, $search)
{
    global $wpdb;
    cbdc_commentmeta_switch($site_id);
    $w = cbdc_commentmeta_build_where($search);
    $sql = "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm WHERE {$w['sql']}";
    if (empty($w['params'])) {
        $n = (int) $wpdb->get_var($sql);
    } else {
        $n = (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
    }
    cbdc_commentmeta_restore();
    return $n;
}

function cbdc_commentmeta_count_by_keys($site_id, array $meta_keys, $search = '')
{
    global $wpdb;
    if (empty($meta_keys)) {
        return 0;
    }
    cbdc_commentmeta_switch($site_id);
    $w = cbdc_commentmeta_build_where_with_keys($search, $meta_keys);
    $sql = "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm WHERE {$w['sql']}";

    if (empty($w['params'])) {
        $n = (int) $wpdb->get_var($sql);
    } else {
        $n = (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
    }

    cbdc_commentmeta_restore();
    return $n;
}

function cbdc_commentmeta_count_by_ids($site_id, array $meta_ids, $search = '')
{
    global $wpdb;
    if (empty($meta_ids)) {
        return 0;
    }
    cbdc_commentmeta_switch($site_id);
    $w = cbdc_commentmeta_build_where_with_ids($search, $meta_ids);
    $sql = "SELECT COUNT(*) FROM {$wpdb->commentmeta} cm WHERE {$w['sql']}";
    $n = empty($w['params']) ? (int) $wpdb->get_var($sql) : (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
    cbdc_commentmeta_restore();
    return $n;
}

function cbdc_commentmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;
    cbdc_commentmeta_switch($site_id);

    $allowed_cols = ['meta_key', 'comment_id', 'meta_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'meta_key';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';

    $w = cbdc_commentmeta_build_where($search);

    if ('size_bytes' === $orderby) {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                       LENGTH(cm.meta_value)         AS val_len,
                       SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                       c.comment_ID                  AS comment_exists
                FROM {$wpdb->commentmeta} cm
                LEFT JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID
                WHERE {$w['sql']}
                ORDER BY val_len {$order_sql}
                LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [(int) $limit, (int) $offset]);
    } else {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                       LENGTH(cm.meta_value)         AS val_len,
                       SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                       c.comment_ID                  AS comment_exists
                FROM {$wpdb->commentmeta} cm
                LEFT JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID
                WHERE {$w['sql']}
                ORDER BY %i {$order_sql}
                LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [$orderby, (int) $limit, (int) $offset]);
    }

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    cbdc_commentmeta_restore();
    return $rows;
}

function cbdc_commentmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    global $wpdb;
    if (empty($meta_keys)) {
        return [];
    }
    cbdc_commentmeta_switch($site_id);

    $allowed_cols = ['meta_key', 'comment_id', 'meta_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'meta_key';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';

    $w = cbdc_commentmeta_build_where_with_keys($search, $meta_keys);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    if ('size_bytes' === $orderby) {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                   LENGTH(cm.meta_value)         AS val_len,
                   SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                   c.comment_ID                  AS comment_exists
            FROM {$wpdb->commentmeta} cm
            LEFT JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID
            WHERE {$w['sql']}
            ORDER BY val_len {$order_sql}
            LIMIT %d OFFSET %d";
    } else {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                   LENGTH(cm.meta_value)         AS val_len,
                   SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                   c.comment_ID                  AS comment_exists
            FROM {$wpdb->commentmeta} cm
            LEFT JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID
            WHERE {$w['sql']}
            ORDER BY %i {$order_sql}
            LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [$orderby, (int) $limit, (int) $offset]);
    }

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    cbdc_commentmeta_restore();
    return $rows;
}

function cbdc_commentmeta_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    global $wpdb;
    if (empty($meta_ids)) {
        return [];
    }
    cbdc_commentmeta_switch($site_id);

    $allowed_cols = ['meta_key', 'comment_id', 'meta_id'];
    $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'meta_key';
    $order_sql = 'desc' === strtolower($order) ? 'DESC' : 'ASC';

    $w = cbdc_commentmeta_build_where_with_ids($search, $meta_ids);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    if ('size_bytes' === $orderby) {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                   LENGTH(cm.meta_value)         AS val_len,
                   SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                   NULL                          AS comment_exists
            FROM {$wpdb->commentmeta} cm
            WHERE {$w['sql']}
            ORDER BY val_len {$order_sql}
            LIMIT %d OFFSET %d";
    } else {
        $sql = "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                   LENGTH(cm.meta_value)         AS val_len,
                   SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                   NULL                          AS comment_exists
            FROM {$wpdb->commentmeta} cm
            WHERE {$w['sql']}
            ORDER BY %i {$order_sql}
            LIMIT %d OFFSET %d";
        $params = array_merge($w['params'], [$orderby, (int) $limit, (int) $offset]);
    }

    $rows = (array) $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
    cbdc_commentmeta_restore();
    return $rows;
}

function cbdc_commentmeta_resolve_origin($meta_key)
{
    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($meta_key, 'commentmeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $meta_key, 'type' => 'commentmeta']);
    }

    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin, ['needle' => $meta_key, 'type' => 'commentmeta']) : false;
    return [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_commentmeta_enrich_rows(array $raw_rows, $site_id, array $orphaned_id_map = [])
{
    $origin_cache = [];
    $enriched = [];

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';
        $comment_exists = isset($row['comment_exists']) ? $row['comment_exists'] : null;

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        if (!isset($origin_cache[$meta_key])) {
            $origin_cache[$meta_key] = cbdc_commentmeta_resolve_origin($meta_key);
        }
        $oc = $origin_cache[$meta_key];

        $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

        $enriched[] = [
            'meta_id' => $meta_id,
            'comment_id' => $comment_id,
            'meta_key' => $meta_key,
            'value' => $preview,
            'size_bytes' => $val_len,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'comment_exists' => $comment_exists,
            'orphaned' => isset($orphaned_id_map[$meta_id]) ? 1 : 0,
            'site_id' => $site_id,
        ];
    }
    return $enriched;
}

function cbdc_get_commentmeta_summary()
{
    $cached = cbdc_commentmeta_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $total = 0;
    foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
        $total += cbdc_commentmeta_count_raw($site_id);
    }
    $summary = ['total' => $total];
    cbdc_commentmeta_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_commentmeta_count()
{
    $s = cbdc_get_commentmeta_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_commentmeta_info()
{
    $all = [];
    foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
        $total = cbdc_commentmeta_count_raw($site_id);
        $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id);
        $orphaned_id_map = array_flip($orphaned_ids);
        $offset = 0;
        while ($offset < $total) {
            $raw = cbdc_commentmeta_fetch_page($site_id, CBDC_COMMENTMETA_DB_CHUNK, $offset, 'meta_key', 'asc', '');
            if (empty($raw)) {
                break;
            }
            $all = array_merge($all, cbdc_commentmeta_enrich_rows($raw, $site_id, $orphaned_id_map));
            $offset += CBDC_COMMENTMETA_DB_CHUNK;
        }
    }
    return $all;
}

function cbdc_delete_commentmeta_by_ids($meta_ids_with_site)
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
        $max = (int) apply_filters('cbdc_commentmeta_max_ids_per_operation', CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION);
        if (count($ids) > $max) {
            $ids = array_slice($ids, 0, $max);
        }
        $batch = max(1, (int) apply_filters('cbdc_commentmeta_delete_batch', CBDC_COMMENTMETA_DELETE_BATCH));
        $delay = (int) apply_filters('cbdc_commentmeta_batch_delay', CBDC_COMMENTMETA_BATCH_DELAY);

        foreach (array_chunk($ids, $batch) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $sql = $wpdb->prepare("DELETE FROM {$wpdb->commentmeta} WHERE meta_id IN ({$placeholders})", $chunk);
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
        cbdc_flush_commentmeta_cache();
    }
    return $deleted;
}

trait CBDC_Admin_Commentmeta
{
    protected function resolve_commentmeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    /**
     * Returns true when at least one of the given origins is currently installed
     * (active plugin or active theme) for the given meta_key.
     *
     * @param string[]             $origins List of origin labels.
     * @param array<string, mixed> $row     Enriched commentmeta row (used for meta_key lookup).
     *
     * @return bool
     */
    protected function is_any_commentmeta_origin_installed(array $origins, array $row)
    {
        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }
        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'commentmeta'])) {
                return true;
            }
        }
        return false;
    }

    protected function is_commentmeta_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_commentmeta_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_commentmeta_row_deletable(array $origins, array $row)
    {
        if ($this->is_commentmeta_row_orphaned($row)) {
            return true;
        }
        if ($this->is_any_commentmeta_origin_installed($origins, $row)) {
            return false;
        }
        foreach ($origins as $o) {
            if (in_array($o, ['Core', 'WordPress'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function get_commentmeta_tab_counts($site_id_filter = 'all', $search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter . '|' . $search);
        $cached = cbdc_commentmeta_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $site_ids = cbdc_get_commentmeta_site_ids();
        if ('all' !== (string) $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($site_ids as $site_id) {
            $counts['all'] += cbdc_commentmeta_count_filtered($site_id, $search);
            $buckets = cbdc_commentmeta_classify_keys($site_id, $search);
            $counts['used'] += cbdc_commentmeta_count_by_keys($site_id, $buckets['used'], $search);
            $counts['not-used'] += cbdc_commentmeta_count_by_keys($site_id, $buckets['not-used'], $search);
            $counts['unknown'] += cbdc_commentmeta_count_by_keys($site_id, $buckets['unknown'], $search);
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, $search);
            $counts['orphaned'] += count($orphaned_ids);
        }

        cbdc_commentmeta_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_commentmeta_count()
    {
        $cached = cbdc_commentmeta_cache_get('unused_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = 0;
        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $buckets = cbdc_commentmeta_classify_keys($site_id, '');
            $count += cbdc_commentmeta_count_by_keys($site_id, $buckets['not-used']);
        }
        cbdc_commentmeta_cache_set('unused_count', $count);
        return $count;
    }

    protected function get_orphaned_commentmeta_count()
    {
        $cached = cbdc_commentmeta_cache_get('orphaned_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = 0;
        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, '');
            $count += count($orphaned_ids);
        }
        cbdc_commentmeta_cache_set('orphaned_count', $count);
        return $count;
    }

    protected function collect_deletable_unused_commentmeta()
    {
        $result = [];
        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $buckets = cbdc_commentmeta_classify_keys($site_id, '');
            $meta_keys = $buckets['not-used'];
            if (empty($meta_keys)) {
                continue;
            }
            $total = cbdc_commentmeta_count_by_keys($site_id, $meta_keys);
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, '');
            $orphaned_id_map = array_flip($orphaned_ids);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_commentmeta_fetch_page_by_keys($site_id, CBDC_COMMENTMETA_DB_CHUNK, $offset, 'meta_key', 'asc', $meta_keys);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id, $orphaned_id_map) as $row) {
                    if ($this->is_commentmeta_row_deletable($this->resolve_commentmeta_origins($row), $row)) {
                        $result[] = $row;
                    }
                }
                $offset += CBDC_COMMENTMETA_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function collect_deletable_orphaned_commentmeta()
    {
        $result = [];
        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, '');
            if (empty($orphaned_ids)) {
                continue;
            }
            $orphaned_id_map = array_flip($orphaned_ids);
            $total = count($orphaned_ids);
            $offset = 0;
            while ($offset < $total) {
                $chunk_ids = array_slice($orphaned_ids, $offset, CBDC_COMMENTMETA_DB_CHUNK);
                $raw = cbdc_commentmeta_fetch_page_by_ids($site_id, CBDC_COMMENTMETA_DB_CHUNK, 0, 'meta_key', 'asc', $chunk_ids);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id, $orphaned_id_map) as $row) {
                    $result[] = $row;
                }
                $offset += CBDC_COMMENTMETA_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function filter_deletable_commentmeta_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }
        $index = [];
        foreach ($items as $item) {
            $index[(int) $item['meta_id'] . '_' . $item['site_id']] = true;
        }

        $allowed = [];
        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $total = cbdc_commentmeta_count_raw($site_id);
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, '');
            $orphaned_id_map = array_flip($orphaned_ids);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_commentmeta_fetch_page($site_id, CBDC_COMMENTMETA_DB_CHUNK, $offset, 'meta_key', 'asc', '');
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id, $orphaned_id_map) as $row) {
                    $k = (int) $row['meta_id'] . '_' . $row['site_id'];
                    if (isset($index[$k]) && $this->is_commentmeta_row_deletable($this->resolve_commentmeta_origins($row), $row)) {
                        $allowed[] = ['meta_id' => $row['meta_id'], 'site_id' => $row['site_id']];
                    }
                }
                $offset += CBDC_COMMENTMETA_DB_CHUNK;
            }
        }
        return $allowed;
    }

    protected function find_commentmeta_row($meta_id, $site_id = null)
    {
        global $wpdb;
        $target_sites = is_null($site_id) ? cbdc_get_commentmeta_site_ids() : [absint($site_id)];
        foreach ($target_sites as $sid) {
            cbdc_commentmeta_switch($sid);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT cm.meta_id, cm.comment_id, cm.meta_key,
                            LENGTH(cm.meta_value)         AS val_len,
                            SUBSTRING(cm.meta_value,1,81) AS meta_preview,
                            c.comment_ID                  AS comment_exists
                     FROM {$wpdb->commentmeta} cm
                     LEFT JOIN {$wpdb->comments} c ON cm.comment_id = c.comment_ID
                     WHERE cm.meta_id = %d",
                    (int) $meta_id
                ),
                ARRAY_A
            );
            cbdc_commentmeta_restore();
            if (!empty($row)) {
                $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($sid, '');
                $orphaned_id_map = array_flip($orphaned_ids);
                $enriched = cbdc_commentmeta_enrich_rows([$row], $sid, $orphaned_id_map);
                return !empty($enriched) ? $enriched[0] : false;
            }
        }
        return false;
    }

    protected function get_site_filter_options_commentmeta()
    {
        if (!is_multisite()) {
            return [];
        }
        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info ? sprintf('Site %d — %s', $site_id, $info->blogname) : sprintf('Site %d', $site_id);
        }
        return $options;
    }

    protected function render_commentmeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'comment_id', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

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

        $per_page = CBDC_COMMENTMETA_PER_PAGE_DEFAULT;

        $site_ids = cbdc_get_commentmeta_site_ids();
        if ('all' !== $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = $this->get_commentmeta_tab_counts($site_id_filter, $search);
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
            $orphaned_ids = cbdc_commentmeta_get_orphaned_meta_ids($site_id, $search);
            $orphaned_id_map = array_flip($orphaned_ids);

            if ('orphaned' === $filter) {
                $chunk_ids = array_slice($orphaned_ids, $offset, $needed);
                $raw = cbdc_commentmeta_fetch_page_by_ids($site_id, $needed, 0, $orderby, $order, $chunk_ids, $search);
            } elseif (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                $buckets = cbdc_commentmeta_classify_keys($site_id, $search);
                $meta_keys = $buckets[$filter];
                $raw = cbdc_commentmeta_fetch_page_by_keys($site_id, $needed, $offset, $orderby, $order, $meta_keys, $search);
            } else {
                $raw = cbdc_commentmeta_fetch_page($site_id, $needed, $offset, $orderby, $order, $search);
            }

            $page_rows = array_merge($page_rows, cbdc_commentmeta_enrich_rows($raw, $site_id, $orphaned_id_map));
        }

        $count_unused = $this->get_unused_commentmeta_count();
        $count_orphaned = $this->get_orphaned_commentmeta_count();
        $count_enhanced = $count_unused + $count_orphaned;
        $site_opts = $this->get_site_filter_options_commentmeta();

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Comment Meta', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is Comment Meta?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'While standard comment details like names and emails are kept in the main comments table, WordPress uses comment meta to store extra data. Saved in the wp_commentmeta table, this includes background information like spam filtration scores, Akismet logs, rating stars from reviews, or custom fields added by discussion plugins.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'When spam comments are bulk-deleted or old reviews are removed, their related metadata entries are frequently left behind. These orphaned rows accumulate over time, bloat the wp_commentmeta table, and force your server to work harder when rendering product reviews or blog discussions, dragging down page speed.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $filter_options = [
            'all' => __('All comment meta', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused comment meta', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned comment meta', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'commentmeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );
        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Comment Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n((int) $count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Comment Meta', 'codingbunny-database-cleaner') . '</span>';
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
            echo '<select id="cbdc-site-filter-commentmeta" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('commentmeta');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-commentmeta-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_commentmeta_bulk" />';
        wp_nonce_field('cbdc_delete_commentmeta_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-commentmeta" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected comment meta', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected comment meta?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected comment meta', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-commentmeta-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_enhanced > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all comment meta? This will delete all unused and orphaned comment meta. This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: total number of unused and orphaned comment meta entries */
        echo esc_html(sprintf(__('Delete unused & orphaned comment meta (%d)', 'codingbunny-database-cleaner'), $count_enhanced));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'commentmeta', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-commentmeta');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'commentmeta', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'commentmeta', $filter);
        $this->print_sortable_header('comment_id', __('Comment ID', 'codingbunny-database-cleaner'), $orderby, $order, 'commentmeta', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No comment meta found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_commentmeta_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'commentmeta', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_commentmeta_row(array $row)
    {
        $allowed_html = ['span' => ['class' => []]];

        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_current_blog_id();
        $is_orphaned = $this->is_commentmeta_row_orphaned($row);
        $origins = $this->resolve_commentmeta_origins($row);
        $is_deletable = $this->is_commentmeta_row_deletable($origins, $row);

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-commentmeta" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['meta_id' => $meta_id, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-commentmeta-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' .
            '<a href="#"' .
            ' class="cbdc-preview-trigger"' .
            ' data-entity="commentmeta"' .
            ' data-key="' .
            esc_attr($meta_key) .
            '"' .
            ' data-id="' .
            esc_attr((string) $comment_id) .
            '"' .
            ' data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html($comment_id) . '</td>';

        $origin_html_arr = [];
        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'commentmeta']) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }
        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_html) . '</td>';

        if ($is_orphaned) {
            echo '<td><span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span></td>';
        } else {
            $installed = !empty($row['installed']);
            if ($installed) {
                echo '<td><span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span></td>';
            } else {
                $origins_arr = $this->resolve_commentmeta_origins($row);
                $is_unknown = $this->is_commentmeta_origin_unknown($origins_arr);
                if ($is_unknown) {
                    echo '<td><span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span></td>';
                } else {
                    echo '<td><span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Unused', 'codingbunny-database-cleaner') . '</span></td>';
                }
            }
        }

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_commentmeta_single',
                    'meta_id' => $meta_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_commentmeta_single_' . $meta_id . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Confirm deletion of this meta row?', 'codingbunny-database-cleaner')) .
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

    public function handle_delete_commentmeta_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_commentmeta_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_enhanced' === $bulk_action) {
            $unused_rows = $this->collect_deletable_unused_commentmeta();
            $orphaned_rows = $this->collect_deletable_orphaned_commentmeta();
            $combined = array_merge($unused_rows, $orphaned_rows);
            $seen = [];
            foreach ($combined as $row) {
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
            $items_raw = isset($_POST['items']) ? (array) $_POST['items'] : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field(wp_unslash((string) $json)), true);
                if (is_array($decoded) && isset($decoded['meta_id'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'meta_id' => absint($decoded['meta_id']),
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

        if ('delete_selected' === $bulk_action) {
            $to_delete = $this->filter_deletable_commentmeta_ids($to_delete);
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_commentmeta_by_ids($to_delete);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'commentmeta_deleted'));
        exit();
    }

    public function handle_delete_commentmeta_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        $meta_id = isset($_GET['meta_id']) ? absint(wp_unslash($_GET['meta_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        check_admin_referer('cbdc_delete_commentmeta_single_' . $meta_id . '_' . $site_id, 'cbdc_nonce');

        if ($meta_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'invalid_request'));
            exit();
        }

        $row = $this->find_commentmeta_row($meta_id, $site_id);
        if (!$row || !$this->is_commentmeta_row_deletable($this->resolve_commentmeta_origins($row), $row)) {
            wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_commentmeta_by_ids([['meta_id' => $meta_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'commentmeta_deleted'));
        exit();
    }
}