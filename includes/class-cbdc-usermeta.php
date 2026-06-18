<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_USERMETA_DB_CHUNK') || define('CBDC_USERMETA_DB_CHUNK', 1000);
defined('CBDC_USERMETA_CACHE_TTL') || define('CBDC_USERMETA_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_USERMETA_DELETE_BATCH') || define('CBDC_USERMETA_DELETE_BATCH', 200);
defined('CBDC_USERMETA_BATCH_DELAY') || define('CBDC_USERMETA_BATCH_DELAY', 0);
defined('CBDC_USERMETA_MAX_IDS_PER_OPERATION') || define('CBDC_USERMETA_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_USERMETA_CACHE_KEY_PREFIX') || define('CBDC_USERMETA_CACHE_KEY_PREFIX', 'cbdc_usermeta_');
defined('CBDC_USERMETA_PER_PAGE_DEFAULT') || define('CBDC_USERMETA_PER_PAGE_DEFAULT', 50);

function cbdc_usermeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_USERMETA_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_usermeta_cache_get($suffix)
{
    $key = cbdc_usermeta_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_usermeta_cache_set($suffix, $data)
{
    $key = cbdc_usermeta_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_USERMETA_CACHE_TTL);
}

function cbdc_flush_usermeta_cache()
{
    wp_cache_delete(cbdc_usermeta_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_usermeta_site_ids()
{
    $cached = cbdc_usermeta_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_usermeta_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_get_usermeta_site_prefix_map()
{
    $cached = cbdc_usermeta_cache_get('site_prefix_map');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    $map = [];

    if (is_multisite()) {
        foreach (get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) as $sid) {
            $sid = (int) $sid;
            $map[$sid] = (string) $wpdb->get_blog_prefix($sid);
        }
    } else {
        $map[(int) get_current_blog_id()] = (string) $wpdb->prefix;
    }

    cbdc_usermeta_cache_set('site_prefix_map', $map);
    return $map;
}

function cbdc_usermeta_attribute_site($meta_key)
{
    $map = cbdc_get_usermeta_site_prefix_map();
    $main_blog_id = (int) get_main_site_id();

    if (!is_multisite()) {
        return $main_blog_id;
    }

    $best_len = 0;
    $attributed_sid = $main_blog_id;

    foreach ($map as $sid => $pfx) {
        $pfx = (string) $pfx;
        if ('' !== $pfx && 0 === strpos($meta_key, $pfx) && strlen($pfx) > $best_len) {
            $best_len = strlen($pfx);
            $attributed_sid = (int) $sid;
        }
    }

    return $attributed_sid;
}

function cbdc_usermeta_count_raw()
{
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta}");
}

function cbdc_usermeta_get_distinct_keys($search = '')
{
    $cache_suffix = 'distinct_keys_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $keys = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $like));
    } else {
        $keys = $wpdb->get_col("SELECT DISTINCT meta_key FROM {$wpdb->usermeta}");
    }

    $keys = (array) $keys;
    cbdc_usermeta_cache_set($cache_suffix, $keys);
    return $keys;
}

function cbdc_usermeta_get_orphaned_meta_ids($search = '')
{
    global $wpdb;
    $cache_suffix = 'orphaned_ids_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT um.umeta_id FROM {$wpdb->usermeta} um
				 LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
				 WHERE u.ID IS NULL AND um.meta_key LIKE %s",
                $like
            )
        );
    } else {
        $ids = $wpdb->get_col(
            "SELECT um.umeta_id FROM {$wpdb->usermeta} um
			 LEFT JOIN {$wpdb->users} u ON u.ID = um.user_id
			 WHERE u.ID IS NULL"
        );
    }

    $ids = array_map('intval', (array) $ids);
    cbdc_usermeta_cache_set($cache_suffix, $ids);
    return $ids;
}

function cbdc_usermeta_classify_keys($search = '')
{
    $cache_suffix = 'classified_' . md5($search);
    $cached = cbdc_usermeta_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
        'orphaned' => [],
    ];

    foreach (cbdc_usermeta_get_distinct_keys($search) as $meta_key) {
        if (cbdc_is_force_deletable($meta_key, 'usermeta')) {
            continue;
        }

        $oc = cbdc_usermeta_resolve_origin($meta_key);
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
                if (cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'usermeta'])) {
                    $installed = true;
                    break;
                }
            }
        }

        $buckets[$installed ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_usermeta_cache_set($cache_suffix, $buckets);
    return $buckets;
}

function cbdc_usermeta_allowed_orderby_map()
{
    return [
        'meta_key' => 'um.meta_key',
        'user_id' => 'um.user_id',
        'umeta_id' => 'um.umeta_id',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_usermeta_resolve_orderby($orderby, $order)
{
    $map = cbdc_usermeta_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'um.meta_key';
    $order_sql = strtoupper($order) === 'DESC' ? 'DESC' : 'ASC';
    return [$orderby_sql, $order_sql];
}

function cbdc_usermeta_count_filtered($search)
{
    global $wpdb;
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE um.meta_key LIKE %s", $like);
    } else {
        $sql = "SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE 1=1";
    }
    return (int) $wpdb->get_var($sql);
}

function cbdc_usermeta_count_by_keys(array $meta_keys, $search = '')
{
    global $wpdb;

    if (empty($meta_keys)) {
        return 0;
    }

    $meta_keys = array_map('sanitize_text_field', $meta_keys);
    $placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_keys);
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE um.meta_key LIKE %s AND um.meta_key IN ($placeholders)", $params);
    } else {
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE um.meta_key IN ($placeholders)", $meta_keys);
    }
    return (int) $wpdb->get_var($sql);
}

function cbdc_usermeta_count_by_ids(array $umeta_ids, $search = '')
{
    global $wpdb;

    if (empty($umeta_ids)) {
        return 0;
    }

    $umeta_ids = array_map('intval', $umeta_ids);
    $ids_placeholders = implode(',', array_fill(0, count($umeta_ids), '%d'));
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $umeta_ids);
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE um.meta_key LIKE %s AND um.umeta_id IN ($ids_placeholders)", $params);
    } else {
        $sql = $wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} um WHERE um.umeta_id IN ($ids_placeholders)", $umeta_ids);
    }
    return (int) $wpdb->get_var($sql);
}

function cbdc_usermeta_fetch_page($limit, $offset, $orderby, $order, $search)
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    $limit = (int) $limit;
    $offset = (int) $offset;
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';

        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
                LENGTH(um.meta_value) AS val_len,
                SUBSTRING(um.meta_value,1,81) AS meta_preview
             FROM {$wpdb->usermeta} um
             WHERE um.meta_key LIKE %s
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            $like,
            $limit,
            $offset
        );
    } else {
        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
                LENGTH(um.meta_value) AS val_len,
                SUBSTRING(um.meta_value,1,81) AS meta_preview
             FROM {$wpdb->usermeta} um
             WHERE 1=1
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            $limit,
            $offset
        );
    }

    $results = $wpdb->get_results($sql, ARRAY_A);

    return is_array($results) ? $results : [];
}

function cbdc_usermeta_fetch_page_by_keys($limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    global $wpdb;

    if (empty($meta_keys)) {
        return [];
    }

    $meta_keys = array_map('sanitize_text_field', $meta_keys);
    $keys_placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
    $search = sanitize_text_field((string) $search);

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $meta_keys, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
				LENGTH(um.meta_value) AS val_len,
				SUBSTRING(um.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->usermeta} um
			 WHERE um.meta_key LIKE %s
			   AND um.meta_key IN ($keys_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    } else {
        $params = array_merge($meta_keys, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
				LENGTH(um.meta_value) AS val_len,
				SUBSTRING(um.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->usermeta} um
			 WHERE um.meta_key IN ($keys_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    }
    $results = $wpdb->get_results($sql, ARRAY_A);
    return is_array($results) ? $results : [];
}

function cbdc_usermeta_fetch_page_by_ids($limit, $offset, $orderby, $order, array $umeta_ids, $search = '')
{
    global $wpdb;

    if (empty($umeta_ids)) {
        return [];
    }

    $umeta_ids = array_map('intval', $umeta_ids);
    $ids_placeholders = implode(',', array_fill(0, count($umeta_ids), '%d'));
    $search = sanitize_text_field((string) $search);

    list($orderby_sql, $order_sql) = cbdc_usermeta_resolve_orderby($orderby, $order);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge([$like], $umeta_ids, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
				LENGTH(um.meta_value) AS val_len,
				SUBSTRING(um.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->usermeta} um
			 WHERE um.meta_key LIKE %s
			   AND um.umeta_id IN ($ids_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    } else {
        $params = array_merge($umeta_ids, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT um.umeta_id, um.user_id, um.meta_key,
				LENGTH(um.meta_value) AS val_len,
				SUBSTRING(um.meta_value,1,81) AS meta_preview
			 FROM {$wpdb->usermeta} um
			 WHERE um.umeta_id IN ($ids_placeholders)
			 ORDER BY {$orderby_sql} {$order_sql}
			 LIMIT %d OFFSET %d",
            $params
        );
    }
    $results = $wpdb->get_results($sql, ARRAY_A);
    return is_array($results) ? $results : [];
}

function cbdc_usermeta_resolve_origin($meta_key)
{
    global $wpdb;
    $main_prefix = (string) $wpdb->prefix;
    $needle = 0 === strpos($meta_key, $main_prefix) ? substr($meta_key, strlen($main_prefix)) : $meta_key;
    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($needle, 'usermeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $needle, 'type' => 'usermeta']);
    }

    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin, ['needle' => $needle, 'type' => 'usermeta']) : false;

    return [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_usermeta_enrich_rows(array $raw_rows, array $orphaned_id_map = [])
{
    $origin_cache = [];
    $enriched = [];

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $umeta_id = isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;
        $user_id = isset($row['user_id']) ? (int) $row['user_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';

        if ('' === $meta_key || $umeta_id <= 0) {
            continue;
        }

        if (!isset($origin_cache[$meta_key])) {
            $origin_cache[$meta_key] = cbdc_usermeta_resolve_origin($meta_key);
        }

        $oc = $origin_cache[$meta_key];
        $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

        $enriched[] = [
            'umeta_id' => $umeta_id,
            'user_id' => $user_id,
            'meta_key' => $meta_key,
            'value' => $preview,
            'size_bytes' => $val_len,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'orphaned' => isset($orphaned_id_map[$umeta_id]) ? 1 : 0,
            'site_id' => cbdc_usermeta_attribute_site($meta_key),
        ];
    }

    return $enriched;
}

function cbdc_get_usermeta_summary()
{
    $cached = cbdc_usermeta_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $total = cbdc_usermeta_count_raw();
    $summary = ['total' => $total];
    cbdc_usermeta_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_usermeta_count()
{
    $s = cbdc_get_usermeta_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_usermeta_info()
{
    $total = cbdc_usermeta_count_raw();
    $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
    $orphaned_id_map = array_flip($orphaned_ids);
    $offset = 0;
    $all = [];

    while ($offset < $total) {
        $raw = cbdc_usermeta_fetch_page(CBDC_USERMETA_DB_CHUNK, $offset, 'meta_key', 'asc', '');
        if (empty($raw)) {
            break;
        }
        $all = array_merge($all, cbdc_usermeta_enrich_rows($raw, $orphaned_id_map));
        $offset += CBDC_USERMETA_DB_CHUNK;
    }

    return $all;
}

function cbdc_delete_usermeta_by_ids($umeta_ids_or_rows)
{
    if (empty($umeta_ids_or_rows)) {
        return 0;
    }

    global $wpdb;

    $ids = [];
    foreach ((array) $umeta_ids_or_rows as $item) {
        $ids[] = is_array($item) && isset($item['umeta_id']) ? (int) $item['umeta_id'] : (int) $item;
    }

    $ids = array_values(array_unique(array_filter($ids)));
    if (empty($ids)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_usermeta_max_ids_per_operation', CBDC_USERMETA_MAX_IDS_PER_OPERATION);
    if (count($ids) > $max) {
        $ids = array_slice($ids, 0, $max);
    }

    $batch = max(1, (int) apply_filters('cbdc_usermeta_delete_batch', CBDC_USERMETA_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_usermeta_batch_delay', CBDC_USERMETA_BATCH_DELAY);
    $deleted = 0;

    foreach (array_chunk($ids, $batch) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE umeta_id IN ($placeholders)", $chunk);
        $res = $wpdb->query($sql);
        if (false !== $res) {
            $deleted += (int) $res;
        }
        if ($delay > 0) {
            sleep($delay);
        }
    }

    if ($deleted > 0) {
        cbdc_flush_usermeta_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Usermeta
{
    protected function resolve_usermeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_usermeta_origin_installed(array $origins, array $row)
    {
        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }
        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'usermeta'])) {
                return true;
            }
        }
        return false;
    }

    protected function is_usermeta_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_usermeta_row_orphaned(array $row)
    {
        return !empty($row['orphaned']);
    }

    protected function is_usermeta_deletable_row(array $origins, array $row)
    {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        if ('' !== $meta_key && cbdc_is_force_deletable($meta_key, 'usermeta')) {
            return true;
        }
        if ($this->is_usermeta_row_orphaned($row)) {
            return true;
        }
        if ($this->is_any_usermeta_origin_installed($origins, $row)) {
            return false;
        }
        foreach ($origins as $o) {
            if (in_array($o, ['Core', 'WordPress'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function get_usermeta_tab_counts($search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($search);
        $cached = cbdc_usermeta_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $buckets = cbdc_usermeta_classify_keys($search);
        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids($search);

        $counts = [
            'all' => cbdc_usermeta_count_filtered($search),
            'used' => cbdc_usermeta_count_by_keys($buckets['used'], $search),
            'not-used' => cbdc_usermeta_count_by_keys($buckets['not-used'], $search),
            'unknown' => cbdc_usermeta_count_by_keys($buckets['unknown'], $search),
            'orphaned' => count($orphaned_ids),
        ];

        cbdc_usermeta_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_usermeta_count()
    {
        $cached = cbdc_usermeta_cache_get('unused_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $buckets = cbdc_usermeta_classify_keys('');
        $count = cbdc_usermeta_count_by_keys($buckets['not-used']);
        cbdc_usermeta_cache_set('unused_count', $count);
        return $count;
    }

    protected function get_orphaned_usermeta_count()
    {
        $cached = cbdc_usermeta_cache_get('orphaned_count');
        if (false !== $cached) {
            return (int) $cached;
        }
        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
        $count = count($orphaned_ids);
        cbdc_usermeta_cache_set('orphaned_count', $count);
        return $count;
    }

    protected function collect_deletable_unused_usermeta()
    {
        $result = [];
        $buckets = cbdc_usermeta_classify_keys('');
        $meta_keys = $buckets['not-used'];

        if (empty($meta_keys)) {
            return $result;
        }

        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
        $orphaned_id_map = array_flip($orphaned_ids);
        $total = cbdc_usermeta_count_by_keys($meta_keys);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_usermeta_fetch_page_by_keys(CBDC_USERMETA_DB_CHUNK, $offset, 'meta_key', 'asc', $meta_keys);
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_usermeta_enrich_rows($raw, $orphaned_id_map) as $row) {
                if ($this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
                    $result[] = $row;
                }
            }
            $offset += CBDC_USERMETA_DB_CHUNK;
        }

        return $result;
    }

    protected function collect_deletable_orphaned_usermeta()
    {
        $result = [];
        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');

        if (empty($orphaned_ids)) {
            return $result;
        }

        $orphaned_id_map = array_flip($orphaned_ids);
        $total = count($orphaned_ids);
        $offset = 0;

        while ($offset < $total) {
            $chunk_ids = array_slice($orphaned_ids, $offset, CBDC_USERMETA_DB_CHUNK);
            $raw = cbdc_usermeta_fetch_page_by_ids(CBDC_USERMETA_DB_CHUNK, 0, 'meta_key', 'asc', $chunk_ids);
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_usermeta_enrich_rows($raw, $orphaned_id_map) as $row) {
                $result[] = $row;
            }
            $offset += CBDC_USERMETA_DB_CHUNK;
        }

        return $result;
    }

    protected function filter_deletable_usermeta_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $requested_ids = array_map(static function ($i) {
            return (int) $i['umeta_id'];
        }, $items);
        $requested_ids = array_values(array_filter($requested_ids));

        if (empty($requested_ids)) {
            return [];
        }

        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
        $orphaned_id_map = array_flip($orphaned_ids);

        $raw = cbdc_usermeta_fetch_page_by_ids(count($requested_ids), 0, 'meta_key', 'asc', $requested_ids);
        $enriched = cbdc_usermeta_enrich_rows($raw, $orphaned_id_map);

        $allowed = [];
        foreach ($enriched as $row) {
            if ($this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
                $allowed[] = [
                    'umeta_id' => $row['umeta_id'],
                    'site_id' => $row['site_id'],
                ];
            }
        }

        return $allowed;
    }

    protected function find_usermeta_row($umeta_id, $site_id = null)
    {
        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT umeta_id, user_id, meta_key,
					LENGTH(meta_value)         AS val_len,
					SUBSTRING(meta_value,1,81) AS meta_preview
				 FROM {$wpdb->usermeta}
				 WHERE umeta_id = %d",
                (int) $umeta_id
            ),
            ARRAY_A
        );

        if (empty($row)) {
            return false;
        }

        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids('');
        $orphaned_id_map = array_flip($orphaned_ids);
        $enriched = cbdc_usermeta_enrich_rows([$row], $orphaned_id_map);

        if (empty($enriched)) {
            return false;
        }

        $found = $enriched[0];

        if (!is_null($site_id) && (string) $found['site_id'] !== (string) $site_id) {
            return false;
        }

        return $found;
    }

    protected function get_site_filter_options_usermeta()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info ? sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $info->blogname) : sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function render_usermeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'user_id', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_usermeta_view')) {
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
                        'tab' => 'usermeta',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_usermeta_view'),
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
        $per_page = CBDC_USERMETA_PER_PAGE_DEFAULT;
        $counts = $this->get_usermeta_tab_counts($search);
        $orphaned_ids = cbdc_usermeta_get_orphaned_meta_ids($search);
        $orphaned_id_map = array_flip($orphaned_ids);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        if ('orphaned' === $filter) {
            $chunk_ids = array_slice($orphaned_ids, $offset, $per_page);
            $raw = cbdc_usermeta_fetch_page_by_ids($per_page, 0, $orderby, $order, $chunk_ids, $search);
        } elseif (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
            $buckets = cbdc_usermeta_classify_keys($search);
            $meta_keys = $buckets[$filter];
            $raw = cbdc_usermeta_fetch_page_by_keys($per_page, $offset, $orderby, $order, $meta_keys, $search);
        } else {
            $raw = cbdc_usermeta_fetch_page($per_page, $offset, $orderby, $order, $search);
        }

        $page_rows = cbdc_usermeta_enrich_rows($raw, $orphaned_id_map);

        if (is_multisite() && 'all' !== $site_id_filter) {
            $page_rows = array_values(
                array_filter($page_rows, static function ($r) use ($site_id_filter) {
                    return (string) $r['site_id'] === (string) $site_id_filter;
                })
            );
        }

        $count_unused = $this->get_unused_usermeta_count();
        $count_orphaned = $this->get_orphaned_usermeta_count();
        $count_enhanced = $count_unused + $count_orphaned;
        $site_opts = $this->get_site_filter_options_usermeta();

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About User Meta', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is User Meta?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'WordPress stores core user profile details in one place, but uses user meta to hold all additional information. Saved in the wp_usermeta table, this includes everything from custom avatar paths and billing addresses for WooCommerce, to specific plugin permissions and dashboard display preferences.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                "Whenever you delete users or uninstall membership and e-commerce plugins, their custom metadata fields aren't always purged alongside them. This results in hundreds of orphaned rows in your wp_usermeta table. A cluttered user metadata table slows down user authentication, profile loading, and backend administrative tasks.",
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('usermeta');

        $filter_options = [
            'all' => __('All user meta', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused user meta', 'codingbunny-database-cleaner'),
            'orphaned' => __('Orphaned user meta', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'usermeta',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_usermeta_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter User Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search User Meta', 'codingbunny-database-cleaner') . '</span>';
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
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_usermeta_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-usermeta" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('usermeta');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-usermeta-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_usermeta_bulk" />';
        wp_nonce_field('cbdc_delete_usermeta_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-usermeta" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected user meta', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected user meta?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected user meta', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-usermeta-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_enhanced > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all user meta? This will delete all unused and orphaned user meta. This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        echo esc_html(sprintf(__('Delete unused & orphaned user meta (%d)', 'codingbunny-database-cleaner'), $count_enhanced));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'usermeta', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-usermeta');
        $this->print_sortable_header('meta_key', __('Meta key', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        $this->print_sortable_header('user_id', __('User ID', 'codingbunny-database-cleaner'), $orderby, $order, 'usermeta', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No user meta found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_usermeta_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'usermeta', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_usermeta_row(array $row)
    {
        $umeta_id = isset($row['umeta_id']) ? (int) $row['umeta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $user_id = isset($row['user_id']) ? (int) $row['user_id'] : 0;
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_main_site_id();
        $is_orphaned = $this->is_usermeta_row_orphaned($row);
        $origins = $this->resolve_usermeta_origins($row);
        $is_deletable = $this->is_usermeta_deletable_row($origins, $row);

        $allowed_kses = [
            'span' => ['class' => []],
            'br' => [],
        ];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-usermeta" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['umeta_id' => $umeta_id, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-usermeta-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' .
            '<a href="#"' .
            ' class="cbdc-preview-trigger"' .
            ' data-entity="usermeta"' .
            ' data-key="' .
            esc_attr($meta_key) .
            '"' .
            ' data-id="' .
            esc_attr((string) $user_id) .
            '"' .
            ' data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html($user_id) . '</td>';

        $origin_html_arr = [];
        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'usermeta']) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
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
                $origins_arr = $this->resolve_usermeta_origins($row);
                $is_unknown = $this->is_usermeta_origin_unknown($origins_arr);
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
                    'action' => 'cbdc_delete_usermeta_single',
                    'umeta_id' => $umeta_id,
                    'site_id' => $site_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_usermeta_single_' . $umeta_id . '_' . $site_id),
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

    public function handle_delete_usermeta_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_usermeta_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_enhanced' === $bulk_action) {
            $unused_rows = $this->collect_deletable_unused_usermeta();
            $orphaned_rows = $this->collect_deletable_orphaned_usermeta();
            $combined = array_merge($unused_rows, $orphaned_rows);
            $seen = [];
            foreach ($combined as $row) {
                $k = (int) $row['umeta_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = [
                        'umeta_id' => $k,
                        'site_id' => sanitize_text_field((string) $row['site_id']),
                    ];
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode((string) $json, true);
                if (is_array($decoded) && isset($decoded['umeta_id'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'umeta_id' => (int) $decoded['umeta_id'],
                        'site_id' => sanitize_text_field((string) $decoded['site_id']),
                    ];
                }
            }
        }

        $to_delete = array_values(
            array_filter($to_delete, static function ($item) {
                return (int) $item['umeta_id'] > 0;
            })
        );

        if ('delete_selected' === $bulk_action) {
            $to_delete = $this->filter_deletable_usermeta_ids($to_delete);
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_usermeta_by_ids($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'usermeta_deleted'));
        exit();
    }

    public function handle_delete_usermeta_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $umeta_id = isset($_GET['umeta_id']) ? absint(wp_unslash($_GET['umeta_id'])) : 0;
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        if ($umeta_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'invalid_request'));
            exit();
        }

        check_admin_referer('cbdc_delete_usermeta_single_' . $umeta_id . '_' . $site_id, 'cbdc_nonce');

        $row = $this->find_usermeta_row($umeta_id, $site_id);
        if (!$row || !$this->is_usermeta_deletable_row($this->resolve_usermeta_origins($row), $row)) {
            wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'invalid_request'));
            exit();
        }

        cbdc_delete_usermeta_by_ids([['umeta_id' => $umeta_id, 'site_id' => $site_id]]);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('usermeta', 'usermeta_deleted'));
        exit();
    }
}