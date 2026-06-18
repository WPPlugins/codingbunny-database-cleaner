<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_TM_DB_CHUNK') || define('CBDC_TM_DB_CHUNK', 1000);
defined('CBDC_TM_CACHE_TTL') || define('CBDC_TM_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_TM_DELETE_BATCH') || define('CBDC_TM_DELETE_BATCH', 200);
defined('CBDC_TM_BATCH_DELAY') || define('CBDC_TM_BATCH_DELAY', 0);
defined('CBDC_TM_MAX_IDS_PER_OPERATION') || define('CBDC_TM_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_TM_CACHE_KEY_PREFIX') || define('CBDC_TM_CACHE_KEY_PREFIX', 'cbdc_termmeta_');
defined('CBDC_TM_PER_PAGE_DEFAULT') || define('CBDC_TM_PER_PAGE_DEFAULT', 50);

function cbdc_termmeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_TM_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_termmeta_cache_get($suffix)
{
    $key = cbdc_termmeta_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_termmeta_cache_set($suffix, $data)
{
    $key = cbdc_termmeta_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_TM_CACHE_TTL);
}

function cbdc_flush_termmeta_cache()
{
    wp_cache_delete(cbdc_termmeta_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_termmeta_site_ids()
{
    $cached = cbdc_termmeta_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_termmeta_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_termmeta_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_termmeta_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_termmeta_allowed_orderby_map()
{
    return [
        // meta_key is a known slow-query candidate on large tables; the PHPCS warning is acknowledged and accepted here.
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        'meta_key' => 'tm.meta_key',
        'term_id' => 'tm.term_id',
        'meta_id' => 'tm.meta_id',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_termmeta_resolve_orderby($orderby, $order)
{
    $map = cbdc_termmeta_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'tm.meta_key';
    $order_sql = strtoupper($order) === 'DESC' ? 'DESC' : 'ASC';
    return [$orderby_sql, $order_sql];
}

function cbdc_termmeta_count_raw($site_id)
{
    global $wpdb;
    cbdc_termmeta_switch($site_id);
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->termmeta}");
    cbdc_termmeta_restore();
    return $n;
}

function cbdc_termmeta_get_distinct_keys($site_id, $search = '')
{
    $cache_suffix = 'distinct_keys_' . $site_id . '_' . md5($search);
    $cached = cbdc_termmeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    cbdc_termmeta_switch($site_id);
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $keys = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $like));
    } else {
        $keys = $wpdb->get_col("SELECT DISTINCT meta_key FROM {$wpdb->termmeta}");
    }

    cbdc_termmeta_restore();
    $keys = (array) $keys;
    cbdc_termmeta_cache_set($cache_suffix, $keys);
    return $keys;
}

function cbdc_termmeta_get_orphaned_meta_ids($site_id, $search = '')
{
    global $wpdb;
    $cache_suffix = 'orphaned_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_termmeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_termmeta_switch($site_id);
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT tm.meta_id FROM {$wpdb->termmeta} tm
				 LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id
				 WHERE t.term_id IS NULL AND tm.meta_key LIKE %s",
                $like
            )
        );
    } else {
        $ids = $wpdb->get_col(
            "SELECT tm.meta_id FROM {$wpdb->termmeta} tm
			 LEFT JOIN {$wpdb->terms} t ON t.term_id = tm.term_id
			 WHERE t.term_id IS NULL"
        );
    }

    cbdc_termmeta_restore();
    $ids = array_map('intval', (array) $ids);
    cbdc_termmeta_cache_set($cache_suffix, $ids);
    return $ids;
}

function cbdc_termmeta_classify_keys($site_id, $search = '')
{
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_termmeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
        'orphaned' => [],
    ];

    foreach (cbdc_termmeta_get_distinct_keys($site_id, $search) as $meta_key) {
        $oc = cbdc_termmeta_resolve_origin($meta_key);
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
                if (cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'termmeta'])) {
                    $installed = true;
                    break;
                }
            }
        }

        $buckets[$installed ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_termmeta_cache_set($cache_suffix, $buckets);
    return $buckets;
}

function cbdc_termmeta_count_filtered($site_id, $search)
{
    global $wpdb;
    cbdc_termmeta_switch($site_id);
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE tm.meta_key LIKE %s", $like));
    } else {
        $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE 1=1");
    }

    cbdc_termmeta_restore();
    return $n;
}

function cbdc_termmeta_count_by_keys($site_id, array $meta_keys, $search = '')
{
    global $wpdb;

    if (empty($meta_keys)) {
        return 0;
    }

    cbdc_termmeta_switch($site_id);
    $meta_keys = array_map('sanitize_text_field', $meta_keys);
    $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_keys);
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE tm.meta_key LIKE %s AND tm.meta_key IN ($placeholders)", $params));
    } else {
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE tm.meta_key IN ($placeholders)", $meta_keys));
    }

    cbdc_termmeta_restore();
    return $n;
}

function cbdc_termmeta_count_by_ids($site_id, array $meta_ids, $search = '')
{
    global $wpdb;

    if (empty($meta_ids)) {
        return 0;
    }

    cbdc_termmeta_switch($site_id);
    $meta_ids = array_map('intval', $meta_ids);
    $ids_placeholders = implode(',', array_fill(0, count($meta_ids), '%d'));
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_ids);
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE tm.meta_key LIKE %s AND tm.meta_id IN ($ids_placeholders)", $params));
    } else {
        $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->termmeta} tm WHERE tm.meta_id IN ($ids_placeholders)", $meta_ids));
    }

    cbdc_termmeta_restore();
    return $n;
}

function cbdc_termmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;
    cbdc_termmeta_switch($site_id);

    list($orderby_sql, $order_sql) = cbdc_termmeta_resolve_orderby($orderby, $order);

    $limit = (int) $limit;
    $offset = (int) $offset;
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE tm.meta_key LIKE %s
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $like,
            $limit,
            $offset
        );
    } else {
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE 1=1
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $limit,
            $offset
        );
    }

    $results = $wpdb->get_results($sql, ARRAY_A);
    cbdc_termmeta_restore();
    return is_array($results) ? $results : [];
}

function cbdc_termmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    global $wpdb;

    if (empty($meta_keys)) {
        return [];
    }

    cbdc_termmeta_switch($site_id);
    $meta_keys = array_map('sanitize_text_field', $meta_keys);
    $keys_placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
    $search = sanitize_text_field((string) $search);

    list($orderby_sql, $order_sql) = cbdc_termmeta_resolve_orderby($orderby, $order);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_keys, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE tm.meta_key LIKE %s
			   AND tm.meta_key IN ($keys_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    } else {
        $params = array_merge($meta_keys, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE tm.meta_key IN ($keys_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    }

    $results = $wpdb->get_results($sql, ARRAY_A);
    cbdc_termmeta_restore();
    return is_array($results) ? $results : [];
}

function cbdc_termmeta_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    global $wpdb;

    if (empty($meta_ids)) {
        return [];
    }

    cbdc_termmeta_switch($site_id);
    $meta_ids = array_map('intval', $meta_ids);
    $ids_placeholders = implode(',', array_fill(0, count($meta_ids), '%d'));
    $search = sanitize_text_field((string) $search);

    list($orderby_sql, $order_sql) = cbdc_termmeta_resolve_orderby($orderby, $order);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_ids, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE tm.meta_key LIKE %s
			   AND tm.meta_id IN ($ids_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    } else {
        $params = array_merge($meta_ids, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT tm.meta_id, tm.term_id, tm.meta_key,
				LENGTH(tm.meta_value)         AS val_len,
				SUBSTRING(tm.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->termmeta} tm
			 WHERE tm.meta_id IN ($ids_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    }

    $results = $wpdb->get_results($sql, ARRAY_A);
    cbdc_termmeta_restore();
    return is_array($results) ? $results : [];
}

function cbdc_termmeta_resolve_origin($meta_key)
{
    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($meta_key, 'termmeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $meta_key, 'type' => 'termmeta']);
    }

    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin, ['needle' => $meta_key, 'type' => 'termmeta']) : false;

    return [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_termmeta_enrich_rows(array $raw_rows, $site_id, array $orphaned_id_map = [])
{
    $origin_cache = [];
    $enriched = [];

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $term_id = isset($row['term_id']) ? (int) $row['term_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        if (!isset($origin_cache[$meta_key])) {
            $origin_cache[$meta_key] = cbdc_termmeta_resolve_origin($meta_key);
        }

        $oc = $origin_cache[$meta_key];
        $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

        $enriched[] = [
            'meta_id' => $meta_id,
            'term_id' => $term_id,
            'meta_key' => $meta_key,
            'value' => $preview,
            'size_bytes' => $val_len,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'orphaned' => isset($orphaned_id_map[$meta_id]) ? 1 : 0,
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_termmeta_summary()
{
    $cached = cbdc_termmeta_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $total = 0;
    foreach (cbdc_get_termmeta_site_ids() as $site_id) {
        $total += cbdc_termmeta_count_raw($site_id);
    }

    $summary = ['total' => $total];
    cbdc_termmeta_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_termmeta_count()
{
    $s = cbdc_get_termmeta_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_termmeta_info()
{
    $all = [];
    foreach (cbdc_get_termmeta_site_ids() as $site_id) {
        $total = cbdc_termmeta_count_raw($site_id);
        $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id);
        $orphaned_id_map = array_flip($orphaned_ids);
        $offset = 0;
        while ($offset < $total) {
            $raw = cbdc_termmeta_fetch_page($site_id, CBDC_TM_DB_CHUNK, $offset, 'meta_key', 'asc', '');
            if (empty($raw)) {
                break;
            }
            $all = array_merge($all, cbdc_termmeta_enrich_rows($raw, $site_id, $orphaned_id_map));
            $offset += CBDC_TM_DB_CHUNK;
        }
    }
    return $all;
}

function cbdc_delete_termmeta_by_ids($meta_ids_with_site)
{
    if (empty($meta_ids_with_site)) {
        return 0;
    }

    global $wpdb;
    $multisite = is_multisite();
    $deleted = 0;
    $by_site = [];

    foreach ($meta_ids_with_site as $row) {
        $site = isset($row['site_id']) ? absint($row['site_id']) : get_current_blog_id();
        $mid = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        if ($mid > 0) {
            $by_site[$site][] = $mid;
        }
    }

    foreach ($by_site as $site_id => $meta_ids) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));
        $max = (int) apply_filters('cbdc_tm_max_ids_per_operation', CBDC_TM_MAX_IDS_PER_OPERATION);
        if (count($ids) > $max) {
            $ids = array_slice($ids, 0, $max);
        }

        $batch = max(1, (int) apply_filters('cbdc_tm_delete_batch', CBDC_TM_DELETE_BATCH));
        $delay = (int) apply_filters('cbdc_tm_batch_delay', CBDC_TM_BATCH_DELAY);

        foreach (array_chunk($ids, $batch) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $sql = $wpdb->prepare("DELETE FROM {$wpdb->termmeta} WHERE meta_id IN ($placeholders)", $chunk);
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
        cbdc_flush_termmeta_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Termmeta
{
    protected function resolve_termmeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_termmeta_origin_installed(array $origins, array $row)
    {
        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }
        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'termmeta'])) {
                return true;
            }
        }
        return false;
    }

    protected function is_termmeta_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_termmeta_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_termmeta_row_deletable(array $origins, array $row)
    {
        if ($this->is_termmeta_row_orphaned($row)) {
            return true;
        }
        if ($this->is_any_termmeta_origin_installed($origins, $row)) {
            return false;
        }
        foreach ($origins as $o) {
            if (in_array($o, ['Core', 'WordPress'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function get_termmeta_tab_counts($site_id_filter = 'all', $search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter . '|' . $search);
        $cached = cbdc_termmeta_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $site_ids = cbdc_get_termmeta_site_ids();
        if ('all' !== (string) $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($site_ids as $site_id) {
            $counts['all'] += cbdc_termmeta_count_filtered($site_id, $search);
            $buckets = cbdc_termmeta_classify_keys($site_id, $search);
            $counts['used'] += cbdc_termmeta_count_by_keys($site_id, $buckets['used'], $search);
            $counts['not-used'] += cbdc_termmeta_count_by_keys($site_id, $buckets['not-used'], $search);
            $counts['unknown'] += cbdc_termmeta_count_by_keys($site_id, $buckets['unknown'], $search);
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, $search);
            $counts['orphaned'] += count($orphaned_ids);
        }

        cbdc_termmeta_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_termmeta_count()
    {
        $cached = cbdc_termmeta_cache_get('unused_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = 0;
        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            $buckets = cbdc_termmeta_classify_keys($site_id, '');
            $count += cbdc_termmeta_count_by_keys($site_id, $buckets['not-used']);
        }
        cbdc_termmeta_cache_set('unused_count', $count);
        return $count;
    }

    protected function get_orphaned_termmeta_count()
    {
        $cached = cbdc_termmeta_cache_get('orphaned_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = 0;
        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, '');
            $count += count($orphaned_ids);
        }
        cbdc_termmeta_cache_set('orphaned_count', $count);
        return $count;
    }

    protected function collect_deletable_unused_termmeta()
    {
        $result = [];
        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            $buckets = cbdc_termmeta_classify_keys($site_id, '');
            $meta_keys = $buckets['not-used'];
            if (empty($meta_keys)) {
                continue;
            }
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, '');
            $orphaned_id_map = array_flip($orphaned_ids);
            $total = cbdc_termmeta_count_by_keys($site_id, $meta_keys);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_termmeta_fetch_page_by_keys($site_id, CBDC_TM_DB_CHUNK, $offset, 'meta_key', 'asc', $meta_keys);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_termmeta_enrich_rows($raw, $site_id, $orphaned_id_map) as $row) {
                    if ($this->is_termmeta_row_deletable($this->resolve_termmeta_origins($row), $row)) {
                        $result[] = $row;
                    }
                }
                $offset += CBDC_TM_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function collect_deletable_orphaned_termmeta()
    {
        $result = [];
        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, '');
            if (empty($orphaned_ids)) {
                continue;
            }
            $orphaned_id_map = array_flip($orphaned_ids);
            $total = count($orphaned_ids);
            $offset = 0;
            while ($offset < $total) {
                $chunk_ids = array_slice($orphaned_ids, $offset, CBDC_TM_DB_CHUNK);
                $raw = cbdc_termmeta_fetch_page_by_ids($site_id, CBDC_TM_DB_CHUNK, 0, 'meta_key', 'asc', $chunk_ids);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_termmeta_enrich_rows($raw, $site_id, $orphaned_id_map) as $row) {
                    $result[] = $row;
                }
                $offset += CBDC_TM_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function filter_deletable_termmeta_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $requested_ids = array_map(static function ($i) {
            return (int) $i['meta_id'];
        }, $items);
        $requested_ids = array_values(array_filter($requested_ids));

        if (empty($requested_ids)) {
            return [];
        }

        $allowed = [];
        foreach (cbdc_get_termmeta_site_ids() as $site_id) {
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, '');
            $orphaned_id_map = array_flip($orphaned_ids);
            $raw = cbdc_termmeta_fetch_page_by_ids($site_id, count($requested_ids), 0, 'meta_key', 'asc', $requested_ids);
            $enriched = cbdc_termmeta_enrich_rows($raw, $site_id, $orphaned_id_map);
            foreach ($enriched as $row) {
                if ($this->is_termmeta_row_deletable($this->resolve_termmeta_origins($row), $row)) {
                    $allowed[] = [
                        'meta_id' => $row['meta_id'],
                        'site_id' => $row['site_id'],
                    ];
                }
            }
        }

        return $allowed;
    }

    protected function find_termmeta_row($meta_id, $site_id = null)
    {
        global $wpdb;
        $target_sites = is_null($site_id) ? cbdc_get_termmeta_site_ids() : [absint($site_id)];

        foreach ($target_sites as $sid) {
            cbdc_termmeta_switch($sid);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT meta_id, term_id, meta_key,
						LENGTH(meta_value)         AS val_len,
						SUBSTRING(meta_value,1,81) AS meta_preview
					 FROM {$wpdb->termmeta} WHERE meta_id = %d",
                    (int) $meta_id
                ),
                ARRAY_A
            );
            cbdc_termmeta_restore();

            if (!empty($row)) {
                $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($sid, '');
                $orphaned_id_map = array_flip($orphaned_ids);
                $enriched = cbdc_termmeta_enrich_rows([$row], $sid, $orphaned_id_map);
                return !empty($enriched) ? $enriched[0] : false;
            }
        }

        return false;
    }

    protected function get_site_filter_options_termmeta()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info
                ? /* translators: 1: site ID, 2: site name */
                sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $info->blogname)
                : /* translators: %d: site ID */
                sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function render_termmeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'term_id', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_termmeta_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'meta_key');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $raw_site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        if ('all' !== $raw_site_id_filter && !$nonce_view_value) {
            wp_safe_redirect(
                add_query_arg(
                    [
                        'page' => 'codingbunny-database-cleaner',
                        'tab' => 'termmeta',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_termmeta_view'),
                    ],
                    admin_url('admin.php')
                )
            );
            exit();
        }

        $site_id_filter = $raw_site_id_filter;
        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'meta_key';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = CBDC_TM_PER_PAGE_DEFAULT;

        $site_ids = cbdc_get_termmeta_site_ids();
        if ('all' !== $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = $this->get_termmeta_tab_counts($site_id_filter, $search);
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
            $orphaned_ids = cbdc_termmeta_get_orphaned_meta_ids($site_id, $search);
            $orphaned_id_map = array_flip($orphaned_ids);

            if ('orphaned' === $filter) {
                $chunk_ids = array_slice($orphaned_ids, $offset, $needed);
                $raw = cbdc_termmeta_fetch_page_by_ids($site_id, $needed, 0, $orderby, $order, $chunk_ids, $search);
            } elseif (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                $buckets = cbdc_termmeta_classify_keys($site_id, $search);
                $meta_keys = $buckets[$filter];
                $raw = cbdc_termmeta_fetch_page_by_keys($site_id, $needed, $offset, $orderby, $order, $meta_keys, $search);
            } else {
                $raw = cbdc_termmeta_fetch_page($site_id, $needed, $offset, $orderby, $order, $search);
            }

            $page_rows = array_merge($page_rows, cbdc_termmeta_enrich_rows($raw, $site_id, $orphaned_id_map));
        }

        $count_unused = $this->get_unused_termmeta_count();
        $count_orphaned = $this->get_orphaned_termmeta_count();
        $count_enhanced = $count_unused + $count_orphaned;
        $site_opts = $this->get_site_filter_options_termmeta();

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Term Meta', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is Term Meta?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Just as posts have postmeta, WordPress uses term meta to store extra information about your categories, tags, or custom taxonomies. Examples include custom category banners, color codes for product attributes, or specific display settings assigned to a taxonomy, all stored in the wp_termmeta table.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'When you delete a category, a tag, or an entire custom taxonomy (often during a plugin uninstallation), the corresponding metadata in the wp_termmeta table can get left behind. These orphaned metadata rows serve no purpose and needlessly inflate your database, slowing down queries that handle content categorization and filtering.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('termmeta');

        $filter_options = [
            'all' => __('All term meta', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused term meta', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned term meta', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'termmeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_termmeta_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Term Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Term Meta', 'codingbunny-database-cleaner') . '</span>';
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
            $base_url = add_query_arg(
                [
                    'status' => $filter,
                    'orderby' => $orderby,
                    'order' => $order,
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_termmeta_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-termmeta" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('termmeta');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-termmeta-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_termmeta_bulk" />';
        wp_nonce_field('cbdc_delete_termmeta_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-termmeta" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected term meta', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected term meta?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected term meta', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-termmeta-count" style="margin-left:1px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_enhanced > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all term meta? This will delete all unused and orphaned term meta. This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: total number of unused and orphaned term meta entries */
        echo esc_html(sprintf(__('Delete unused & orphaned term meta (%d)', 'codingbunny-database-cleaner'), $count_enhanced));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'termmeta', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 7 : 6;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-termmeta');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'termmeta', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'termmeta', $filter);
        $this->print_sortable_header('term_id', __('Term ID', 'codingbunny-database-cleaner'), $orderby, $order, 'termmeta', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No term meta found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_termmeta_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'termmeta', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_termmeta_row(array $row)
    {
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $term_id = isset($row['term_id']) ? (int) $row['term_id'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_current_blog_id();
        $is_orphaned = $this->is_termmeta_row_orphaned($row);
        $origins = $this->resolve_termmeta_origins($row);
        $is_deletable = $this->is_termmeta_row_deletable($origins, $row);

        $allowed_kses = [
            'span' => ['class' => []],
            'br' => [],
        ];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-termmeta" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['meta_id' => $meta_id, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-termmeta-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' .
            '<a href="#"' .
            ' class="cbdc-preview-trigger"' .
            ' data-entity="termmeta"' .
            ' data-key="' .
            esc_attr($meta_key) .
            '"' .
            ' data-id="' .
            esc_attr((string) $term_id) .
            '"' .
            ' data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html($term_id) . '</td>';

        $origin_html_arr = [];
        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'termmeta']) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge_class = $o_installed ? 'cbdc-origin-badge-installed' : 'cbdc-origin-badge-not-installed';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . '<span class="' . esc_attr($badge_class) . '"></span> ' . esc_html($o_label) . '</span>';
            }
        }
        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        if ($is_orphaned) {
            echo '<td><span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span></td>';
        } else {
            $installed = !empty($row['installed']);
            if ($installed) {
                echo '<td><span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span></td>';
            } else {
                $origins_arr = $this->resolve_termmeta_origins($row);
                $is_unknown = $this->is_termmeta_origin_unknown($origins_arr);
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
                    'action' => 'cbdc_delete_termmeta_single',
                    'meta_id' => $meta_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_termmeta_single_' . $meta_id . '_' . $site_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete this meta row?', 'codingbunny-database-cleaner')) .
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

    public function handle_delete_termmeta_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_termmeta_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_enhanced' === $bulk_action) {
            $unused_rows = $this->collect_deletable_unused_termmeta();
            $orphaned_rows = $this->collect_deletable_orphaned_termmeta();
            $combined = array_merge($unused_rows, $orphaned_rows);
            $seen = [];
            foreach ($combined as $row) {
                $k = (int) $row['meta_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = [
                        'meta_id' => $k,
                        'site_id' => absint($row['site_id']),
                    ];
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field((string) $json), true);
                if (is_array($decoded) && isset($decoded['meta_id'], $decoded['site_id']) && (int) $decoded['meta_id'] > 0) {
                    $to_delete[] = [
                        'meta_id' => (int) $decoded['meta_id'],
                        'site_id' => absint($decoded['site_id']),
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
            $to_delete = $this->filter_deletable_termmeta_ids($to_delete);
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_termmeta_by_ids($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'termmeta_deleted'));
        exit();
    }

    public function handle_delete_termmeta_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $meta_id = isset($_GET['meta_id']) ? absint(wp_unslash($_GET['meta_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? absint(wp_unslash($_GET['site_id'])) : get_current_blog_id();

        if ($meta_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_termmeta_single_' . $meta_id . '_' . $site_id, 'cbdc_nonce');

        $row = $this->find_termmeta_row($meta_id, $site_id);
        if (!$row || !$this->is_termmeta_row_deletable($this->resolve_termmeta_origins($row), $row)) {
            wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_termmeta_by_ids([['meta_id' => $meta_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('termmeta', 'termmeta_deleted'));
        exit();
    }
}