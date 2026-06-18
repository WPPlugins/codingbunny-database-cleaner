<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AS_LOG_DB_CHUNK') || define('CBDC_AS_LOG_DB_CHUNK', 1000);
defined('CBDC_AS_LOG_CACHE_TTL') || define('CBDC_AS_LOG_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_AS_LOG_DELETE_BATCH') || define('CBDC_AS_LOG_DELETE_BATCH', 200);
defined('CBDC_AS_LOG_BATCH_DELAY') || define('CBDC_AS_LOG_BATCH_DELAY', 0);
defined('CBDC_AS_LOG_MAX_IDS_PER_OP') || define('CBDC_AS_LOG_MAX_IDS_PER_OP', 10000);
defined('CBDC_AS_LOG_CACHE_KEY_PREFIX') || define('CBDC_AS_LOG_CACHE_KEY_PREFIX', 'cbdc_aslogs_');
defined('CBDC_AS_LOG_PER_PAGE_DEFAULT') || define('CBDC_AS_LOG_PER_PAGE_DEFAULT', 50);
defined('CBDC_AS_LOG_CACHE_VER_KEY') || define('CBDC_AS_LOG_CACHE_VER_KEY', 'cbdc_aslogs_ver');

function cbdc_as_log_types()
{
    return ['completed', 'failed', 'canceled', 'orphan'];
}

function cbdc_as_log_cache_version()
{
    $ver = wp_cache_get(CBDC_AS_LOG_CACHE_VER_KEY, 'cbdc');
    if (false === $ver) {
        $ver = 1;
        wp_cache_set(CBDC_AS_LOG_CACHE_VER_KEY, $ver, 'cbdc', 0);
    }
    return (int) $ver;
}

function cbdc_as_log_cache_bump_version()
{
    $new_ver = cbdc_as_log_cache_version() + 1;
    wp_cache_set(CBDC_AS_LOG_CACHE_VER_KEY, $new_ver, 'cbdc', 0);
    return $new_ver;
}

function cbdc_as_log_cache_key()
{
    $pattern_ver = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    $cache_ver = cbdc_as_log_cache_version();
    return CBDC_AS_LOG_CACHE_KEY_PREFIX . md5($pattern_ver . '_v' . $cache_ver);
}

function cbdc_as_log_cache_get($suffix)
{
    $key = cbdc_as_log_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_as_log_cache_set($suffix, $data)
{
    $key = cbdc_as_log_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_AS_LOG_CACHE_TTL);
}

function cbdc_flush_as_log_cache()
{
    $old_base = cbdc_as_log_cache_key();
    wp_cache_delete($old_base . '_summary', 'cbdc');
    cbdc_as_log_cache_bump_version();
    wp_cache_flush_group('cbdc');
}

function cbdc_as_get_logs_table()
{
    global $wpdb;
    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();
        if (method_exists($store, 'get_table_name')) {
            return $store->get_table_name('log');
        }
    }
    return $wpdb->prefix . 'actionscheduler_logs';
}

function cbdc_as_log_get_actions_table()
{
    global $wpdb;
    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();
        if (method_exists($store, 'get_table_name')) {
            return $store->get_table_name('actions');
        }
    }
    return $wpdb->prefix . 'actionscheduler_actions';
}

function cbdc_as_logs_available()
{
    static $cache = null;
    if (null !== $cache) {
        return $cache;
    }
    global $wpdb;
    if (!function_exists('as_schedule_single_action') && !class_exists('ActionScheduler')) {
        $cache = false;
        return $cache;
    }
    $table = cbdc_as_get_logs_table();
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    $cache = $exists === $table;
    return $cache;
}

function cbdc_as_log_allowed_orderby_map()
{
    return [
        'log_id' => 'l.log_id',
        'action_id' => 'l.action_id',
        'message' => 'l.message',
        'log_date_gmt' => 'l.log_date_gmt',
    ];
}

function cbdc_as_log_resolve_orderby($orderby, $order)
{
    $map = cbdc_as_log_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'l.log_date_gmt';
    $order_sql = strtoupper($order) === 'DESC' ? 'DESC' : 'ASC';
    return [$orderby_sql, $order_sql];
}

function cbdc_as_log_build_where($search, $log_type)
{
    global $wpdb;
    $actions_table = cbdc_as_log_get_actions_table();

    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = '(l.message LIKE %s OR a.hook LIKE %s)';
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $status_map = [
        'completed' => 'complete',
        'failed' => 'failed',
        'canceled' => 'canceled',
    ];

    if ('orphan' === $log_type) {
        $parts[] = "a.action_id IS NULL";
    } elseif (isset($status_map[$log_type])) {
        $parts[] = 'a.status = %s';
        $params[] = $status_map[$log_type];
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_log_build_where_with_ids($search, array $log_ids)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = '(l.message LIKE %s OR a.hook LIKE %s)';
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $params[] = $like;
        $params[] = $like;
    }

    if (!empty($log_ids)) {
        $placeholders = implode(',', array_fill(0, count($log_ids), '%d'));
        $parts[] = "l.log_id IN ({$placeholders})";
        $params = array_merge($params, $log_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_log_count_raw()
{
    global $wpdb;
    $table = cbdc_as_get_logs_table();
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
}

function cbdc_get_as_log_summary()
{
    $cached = cbdc_as_log_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    $sql = "SELECT 
                COUNT(*) AS total,
                SUM(CASE WHEN a.status = 'complete' THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN a.status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN a.status = 'canceled' THEN 1 ELSE 0 END) AS canceled,
                SUM(CASE WHEN a.action_id IS NULL THEN 1 ELSE 0 END) AS orphan
            FROM {$logs_table} l
            LEFT JOIN {$actions_table} a ON a.action_id = l.action_id";

    $row = $wpdb->get_row($sql, ARRAY_A);

    $summary = [
        'total' => (int) $row['total'],
        'completed' => (int) $row['completed'],
        'failed' => (int) $row['failed'],
        'canceled' => (int) $row['canceled'],
        'orphan' => (int) $row['orphan'],
        'deletable' => (int) $row['completed'] + (int) $row['failed'] + (int) $row['canceled'] + (int) $row['orphan'],
    ];

    cbdc_as_log_cache_set('summary', $summary);
    return $summary;
}

function cbdc_as_log_count_filtered($log_type, $search = '')
{
    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    $w = cbdc_as_log_build_where($search, $log_type);
    $sql = "SELECT COUNT(*)
            FROM {$logs_table} l
            LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
            WHERE {$w['sql']}";

    if (empty($w['params'])) {
        return (int) $wpdb->get_var($sql);
    }
    return (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
}

function cbdc_as_log_get_tab_counts($search = '')
{
    $cache_suffix = 'tabcounts_' . md5($search);
    $cached = cbdc_as_log_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    if ('' === $search) {
        $summary = cbdc_get_as_log_summary();
        $counts = [
            'all' => $summary['total'],
            'completed' => $summary['completed'],
            'failed' => $summary['failed'],
            'canceled' => $summary['canceled'],
            'orphan' => $summary['orphan'],
        ];
    } else {
        global $wpdb;
        $logs_table = cbdc_as_get_logs_table();
        $actions_table = cbdc_as_log_get_actions_table();
        $w = cbdc_as_log_build_where($search, 'all');

        $sql = "SELECT 
                    COUNT(*) AS total,
                    SUM(CASE WHEN a.status = 'complete' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN a.status = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN a.status = 'canceled' THEN 1 ELSE 0 END) AS canceled,
                    SUM(CASE WHEN a.action_id IS NULL THEN 1 ELSE 0 END) AS orphan
                FROM {$logs_table} l
                LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
                WHERE {$w['sql']}";

        if (!empty($w['params'])) {
            $row = $wpdb->get_row($wpdb->prepare($sql, ...$w['params']), ARRAY_A);
        } else {
            $row = $wpdb->get_row($sql, ARRAY_A);
        }

        $counts = [
            'all' => (int) $row['total'],
            'completed' => (int) $row['completed'],
            'failed' => (int) $row['failed'],
            'canceled' => (int) $row['canceled'],
            'orphan' => (int) $row['orphan'],
        ];
    }

    cbdc_as_log_cache_set($cache_suffix, $counts);
    return $counts;
}

function cbdc_as_log_get_tab_sizes($search = '')
{
    $cache_suffix = 'tabsizes_' . md5($search);
    $cached = cbdc_as_log_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    $sizes = array_fill_keys(['completed', 'failed', 'canceled', 'orphan', 'all'], 0);
    $w = cbdc_as_log_build_where($search, 'all');

    $sql = "SELECT 
                SUM(CASE WHEN a.status = 'complete' THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS completed,
                SUM(CASE WHEN a.status = 'failed' THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS failed,
                SUM(CASE WHEN a.status = 'canceled' THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS canceled,
                SUM(CASE WHEN a.action_id IS NULL THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS orphan
            FROM {$logs_table} l
            LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
            WHERE {$w['sql']}";

    if (!empty($w['params'])) {
        $row = $wpdb->get_row($wpdb->prepare($sql, ...$w['params']), ARRAY_A);
    } else {
        $row = $wpdb->get_row($sql, ARRAY_A);
    }

    $sizes['completed'] = (int) $row['completed'];
    $sizes['failed'] = (int) $row['failed'];
    $sizes['canceled'] = (int) $row['canceled'];
    $sizes['orphan'] = (int) $row['orphan'];
    $sizes['all'] = $sizes['completed'] + $sizes['failed'] + $sizes['canceled'] + $sizes['orphan'];

    cbdc_as_log_cache_set($cache_suffix, $sizes);
    return $sizes;
}

function cbdc_as_log_fetch_page($limit, $offset, $orderby, $order, $log_type, $search = '')
{
    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    list($orderby_sql, $order_sql) = cbdc_as_log_resolve_orderby($orderby, $order);

    $w = cbdc_as_log_build_where($search, $log_type);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = $wpdb->prepare(
        "SELECT l.log_id,
                l.action_id,
                l.message,
                l.log_date_gmt,
                (24 + OCTET_LENGTH(l.message)) AS message_size,
                COALESCE(a.hook,   '')       AS hook,
                COALESCE(a.status, 'orphan') AS action_status,
                COALESCE(a.args,   '')       AS args
         FROM {$logs_table} l
         LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
         WHERE {$w['sql']}
         ORDER BY {$orderby_sql} {$order_sql}
         LIMIT %d OFFSET %d",
        $params
    );

    return (array) $wpdb->get_results($sql, ARRAY_A);
}

function cbdc_as_log_fetch_page_by_ids($limit, $offset, $orderby, $order, array $log_ids, $search = '')
{
    global $wpdb;

    if (empty($log_ids)) {
        return [];
    }

    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    list($orderby_sql, $order_sql) = cbdc_as_log_resolve_orderby($orderby, $order);

    $w = cbdc_as_log_build_where_with_ids($search, $log_ids);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = $wpdb->prepare(
        "SELECT l.log_id,
                l.action_id,
                l.message,
                l.log_date_gmt,
                (24 + OCTET_LENGTH(l.message)) AS message_size,
                COALESCE(a.hook,   '')       AS hook,
                COALESCE(a.status, 'orphan') AS action_status,
                COALESCE(a.args,   '')       AS args
         FROM {$logs_table} l
         LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
         WHERE {$w['sql']}
         ORDER BY {$orderby_sql} {$order_sql}
         LIMIT %d OFFSET %d",
        $params
    );

    return (array) $wpdb->get_results($sql, ARRAY_A);
}

function cbdc_as_log_collect_orphan_ids()
{
    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    $ids = $wpdb->get_col(
        "SELECT l.log_id
         FROM {$logs_table} l
         LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
         WHERE a.action_id IS NULL"
    );
    return array_map('intval', (array) $ids);
}

function cbdc_as_log_collect_ids_by_action_status($as_status)
{
    global $wpdb;
    $logs_table = cbdc_as_get_logs_table();
    $actions_table = cbdc_as_log_get_actions_table();

    $allowed = ['complete', 'failed', 'canceled'];
    if (!in_array($as_status, $allowed, true)) {
        return [];
    }

    $ids = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT l.log_id FROM {$logs_table} l
             INNER JOIN {$actions_table} a ON a.action_id = l.action_id
             WHERE a.status = %s",
            $as_status
        )
    );
    return array_map('intval', (array) $ids);
}

function cbdc_as_log_enrich_rows(array $raw_rows)
{
    $origin_cache = [];
    $enriched = [];
    $date_format = get_option('date_format') . ' ' . get_option('time_format');

    $status_to_log_type = [
        'complete' => 'completed',
        'failed' => 'failed',
        'canceled' => 'canceled',
    ];

    foreach ($raw_rows as $row) {
        $log_id = isset($row['log_id']) ? (int) $row['log_id'] : 0;
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $message = isset($row['message']) ? (string) $row['message'] : '';
        $log_date_gmt = isset($row['log_date_gmt']) ? (string) $row['log_date_gmt'] : '';
        $message_size = isset($row['message_size']) ? (int) $row['message_size'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $as_status = isset($row['action_status']) ? (string) $row['action_status'] : '';
        $args = isset($row['args']) ? (string) $row['args'] : '';

        if ($log_id <= 0) {
            continue;
        }

        $log_date_local = !empty($log_date_gmt) ? get_date_from_gmt($log_date_gmt, $date_format) : '—';

        if ('orphan' === $as_status) {
            $log_type = 'orphan';
        } elseif (isset($status_to_log_type[$as_status])) {
            $log_type = $status_to_log_type[$as_status];
        } else {
            $log_type = $as_status;
        }

        $origin_data = ['origin' => 'Unknown', 'installed' => 0, 'origins_matched' => [], 'patterns_matched' => [], 'pattern' => ''];
        if ('' !== $hook) {
            if (!isset($origin_cache[$hook])) {
                $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'actionscheduler') : [];
                $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
                $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];
                $origin_label = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
                $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
                $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin_label, ['needle' => $hook, 'type' => 'actionscheduler']) : false;

                $origin_cache[$hook] = [
                    'origin' => $origin_label,
                    'installed' => $installed ? 1 : 0,
                    'origins_matched' => $origins_matched,
                    'patterns_matched' => $patterns_all,
                    'pattern' => $pattern,
                ];
            }
            $origin_data = $origin_cache[$hook];
        }

        $enriched[] = [
            'log_id' => $log_id,
            'action_id' => $action_id,
            'message' => $message,
            'message_size' => $message_size,
            'log_date' => $log_date_local,
            'log_date_gmt' => $log_date_gmt,
            'hook' => $hook,
            'action_status' => $as_status,
            'log_type' => $log_type,
            'args' => $args,
            'origin' => $origin_data['origin'],
            'pattern' => $origin_data['pattern'],
            'origins_matched' => $origin_data['origins_matched'],
            'patterns_matched' => $origin_data['patterns_matched'],
            'installed' => $origin_data['installed'],
        ];
    }

    return $enriched;
}

function cbdc_delete_as_logs_by_ids(array $log_ids)
{
    if (empty($log_ids)) {
        return 0;
    }

    global $wpdb;
    $table = cbdc_as_get_logs_table();
    $deleted = 0;

    $ids = array_values(array_unique(array_filter(array_map('intval', $log_ids))));
    $max = (int) apply_filters('cbdc_as_log_max_ids_per_operation', CBDC_AS_LOG_MAX_IDS_PER_OP);
    if (count($ids) > $max) {
        $ids = array_slice($ids, 0, $max);
    }

    $batch = max(1, (int) apply_filters('cbdc_as_log_delete_batch', CBDC_AS_LOG_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_as_log_batch_delay', CBDC_AS_LOG_BATCH_DELAY);

    foreach (array_chunk($ids, $batch) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare("DELETE FROM {$table} WHERE log_id IN ($placeholders)", $chunk);
        $res = $wpdb->query($sql);
        if (false !== $res) {
            $deleted += (int) $res;
        }
        if ($delay > 0) {
            sleep($delay);
        }
    }

    if ($deleted > 0) {
        cbdc_flush_as_log_cache();
    }

    return $deleted;
}

trait CBDC_Admin_ActionScheduler_Logs
{
    protected function resolve_log_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_log_row_deletable(array $row)
    {
        $log_type = isset($row['log_type']) ? (string) $row['log_type'] : '';
        $deletable_types = ['completed', 'failed', 'canceled', 'orphan'];
        return in_array($log_type, $deletable_types, true);
    }

    protected function get_as_log_tab_counts($search = '')
    {
        return cbdc_as_log_get_tab_counts($search);
    }

    protected function get_as_log_tab_sizes($search = '')
    {
        return cbdc_as_log_get_tab_sizes($search);
    }

    protected function collect_deletable_logs_by_type($log_type)
    {
        $result = [];
        $total = cbdc_as_log_count_filtered($log_type);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_as_log_fetch_page(CBDC_AS_LOG_DB_CHUNK, $offset, 'log_date_gmt', 'asc', $log_type);
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_as_log_enrich_rows($raw) as $row) {
                if ($this->is_log_row_deletable($row)) {
                    $result[] = $row;
                }
            }
            $offset += CBDC_AS_LOG_DB_CHUNK;
        }

        return $result;
    }

    protected function collect_all_deletable_logs()
    {
        $combined = array_merge($this->collect_deletable_logs_by_type('completed'), $this->collect_deletable_logs_by_type('failed'), $this->collect_deletable_logs_by_type('canceled'), $this->collect_deletable_logs_by_type('orphan'));

        $seen = [];
        $result = [];
        foreach ($combined as $row) {
            $k = (int) $row['log_id'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $result[] = $row;
            }
        }
        return $result;
    }

    protected function filter_deletable_log_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $index = [];
        foreach ($items as $item) {
            $index[(int) $item['log_id']] = true;
        }

        $allowed = [];
        $total = cbdc_as_log_count_raw();
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_as_log_fetch_page(CBDC_AS_LOG_DB_CHUNK, $offset, 'log_date_gmt', 'asc', 'all');
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_as_log_enrich_rows($raw) as $row) {
                $k = (int) $row['log_id'];
                if (isset($index[$k]) && $this->is_log_row_deletable($row)) {
                    $allowed[] = $k;
                }
            }
            $offset += CBDC_AS_LOG_DB_CHUNK;
        }

        return $allowed;
    }

    protected function find_as_log_row($log_id)
    {
        global $wpdb;
        $logs_table = cbdc_as_get_logs_table();
        $actions_table = cbdc_as_log_get_actions_table();

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT l.log_id,
                    l.action_id,
                    l.message,
                    l.log_date_gmt,
                    (24 + OCTET_LENGTH(l.message)) AS message_size,
                    COALESCE(a.hook,   '')       AS hook,
                    COALESCE(a.status, 'orphan') AS action_status,
                    COALESCE(a.args,   '')       AS args
             FROM {$logs_table} l
             LEFT JOIN {$actions_table} a ON a.action_id = l.action_id
             WHERE l.log_id = %d",
                (int) $log_id
            ),
            ARRAY_A
        );

        if (empty($row)) {
            return false;
        }

        $enriched = cbdc_as_log_enrich_rows([$row]);
        return !empty($enriched) ? $enriched[0] : false;
    }

    protected function render_action_scheduler_logs_page($filter = 'all', $paged = 1)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        if (!cbdc_as_logs_available()) {
            echo '<div class="notice notice-warning"><p>';
            esc_html_e('Action Scheduler logs are not available on this site.', 'codingbunny-database-cleaner');
            echo '</p></div>';
            return;
        }

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_as_logs_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['log_id', 'action_id', 'message', 'log_date_gmt'];
        $allowed_filters = array_merge(['all'], cbdc_as_log_types());

        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'log_date_gmt';
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'desc';
        $filter = isset($_GET['log_type']) ? sanitize_text_field(wp_unslash($_GET['log_type'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'log_date_gmt';
        $order = 'asc' === strtolower($order) ? 'asc' : 'desc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = CBDC_AS_LOG_PER_PAGE_DEFAULT;

        $counts = $this->get_as_log_tab_counts($search);
        $counts_unfiltered = '' !== $search ? $this->get_as_log_tab_counts('') : $counts;

        $sizes_current = $this->get_as_log_tab_sizes($search);
        $sizes_deletable = '' !== $search ? $this->get_as_log_tab_sizes('') : $sizes_current;

        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : (isset($counts['all']) ? (int) $counts['all'] : 0);

        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $raw_rows = cbdc_as_log_fetch_page($per_page, $offset, $orderby, $order, $filter, $search);
        $page_rows = cbdc_as_log_enrich_rows($raw_rows);

        $count_all_deletable =
            (isset($counts_unfiltered['completed']) ? (int) $counts_unfiltered['completed'] : 0) +
            (isset($counts_unfiltered['failed']) ? (int) $counts_unfiltered['failed'] : 0) +
            (isset($counts_unfiltered['canceled']) ? (int) $counts_unfiltered['canceled'] : 0) +
            (isset($counts_unfiltered['orphan']) ? (int) $counts_unfiltered['orphan'] : 0);

        $size_all_deletable = isset($sizes_deletable['all']) ? (int) $sizes_deletable['all'] : 0;

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Action Scheduler Logs', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are Action Scheduler logs?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every time Action Scheduler runs or attempts a scheduled action it writes a log entry to the actionscheduler_logs table. These entries record the outcome message and timestamp for each execution.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Log types', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Completed', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('Logs for actions that finished successfully.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Failed', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('Logs for actions that threw an exception or timed out.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Canceled', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('Logs for actions that were canceled before execution.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphan', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('Logs whose parent action no longer exists in the actions table. Safe to delete.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How do logs impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Log rows accumulate over time and are never pruned automatically. Removing logs for completed, failed, canceled, and orphaned actions keeps the table lean without affecting any active or pending work.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('as-logs');

        $filter_options = [
            'all' => __('All logs', 'codingbunny-database-cleaner'),
            'completed' => __('Completed logs', 'codingbunny-database-cleaner'),
            'failed' => __('Failed logs', 'codingbunny-database-cleaner'),
            'canceled' => __('Canceled logs', 'codingbunny-database-cleaner'),
            'orphan' => __('Orphan logs', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'action-scheduler-logs',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_as_logs_view'),
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter logs', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-log-type-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '" data-param="log_type">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')' . '</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search logs', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-log-search-input" class="cbdc-search-input"' .
            ' value="' .
            esc_attr($search) .
            '"' .
            ' placeholder="' .
            esc_attr__('Search logs…', 'codingbunny-database-cleaner') .
            '"' .
            ' autocomplete="off" />';
        echo '</label>';

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Completed', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-logs-completed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Failed', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-logs-failed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Canceled', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-logs-canceled');
        echo '</label>';

        echo '</div>';

        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-as-logs-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_as_logs_bulk" />';
        wp_nonce_field('cbdc_delete_as_logs_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-logs" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected logs', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected log entries?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected logs', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-logs-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        $size_all_label = $size_all_deletable > 0 ? ' — ~ ' . size_format($size_all_deletable, 2) : '';

        if ($count_all_deletable > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_all_deletable" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all completed, failed, canceled, and orphan logs? This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_all_deletable" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        echo esc_html(sprintf(__('Delete all completed, failed, canceled & orphan logs (%d)', 'codingbunny-database-cleaner'), $count_all_deletable));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'action-scheduler-logs', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-logs');
        $this->print_sortable_header('log_id', __('Log ID', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('action_id', __('Action ID', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('message', __('Message', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('log_date_gmt', __('Log Date', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        echo '<th>' . esc_html__('Size', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Type', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="8">' . esc_html__('No log entries found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_as_log_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'action-scheduler-logs', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_as_log_row(array $row)
    {
        $log_id = isset($row['log_id']) ? (int) $row['log_id'] : 0;
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $message = isset($row['message']) ? (string) $row['message'] : '';
        $log_date = isset($row['log_date']) ? (string) $row['log_date'] : '—';
        $log_type = isset($row['log_type']) ? (string) $row['log_type'] : 'orphan';
        $message_size = isset($row['message_size']) ? (int) $row['message_size'] : 0;
        $is_deletable = $this->is_log_row_deletable($row);

        $size_label = $message_size > 0 ? size_format($message_size) : '—';

        $msg_display = mb_strlen($message) > 30 ? mb_substr($message, 0, 30) . '…' : $message;

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-logs" name="items[]"' . ' value="' . esc_attr(wp_json_encode(['log_id' => $log_id])) . '"' . ' form="cbdc-form-as-logs-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($log_id > 0 ? (string) $log_id : '—') . '</td>';
        echo '<td class="cbdc-mono">' . esc_html($action_id > 0 ? (string) $action_id : '—') . '</td>';

        echo '<td>';
        echo '<a href="#" class="cbdc-preview-trigger cbdc-log-msg-expand"' .
            ' data-entity="as_log"' .
            ' data-key="' .
            esc_attr((string) $log_id) .
            '"' .
            ' data-log-id="' .
            esc_attr((string) $log_id) .
            '"' .
            ' data-message="' .
            esc_attr($message) .
            '"' .
            ' data-site-id="">' .
            esc_html($msg_display) .
            '</a>';
        echo '</td>';

        echo '<td>' . esc_html($log_date) . '</td>';
        echo '<td>' . esc_html($size_label) . '</td>';
        echo '<td>' . wp_kses($this->render_log_type_badge($log_type), ['span' => ['class' => []]]) . '</td>';

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_as_log_single',
                    'log_id' => $log_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_as_log_single_' . $log_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Confirm deletion of this log entry?', 'codingbunny-database-cleaner')) .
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

    protected function render_log_type_badge($log_type)
    {
        $map = [
            'completed' => ['class' => 'cbdc-status-used', 'label' => __('Completed', 'codingbunny-database-cleaner')],
            'failed' => ['class' => 'cbdc-status-not-used', 'label' => __('Failed', 'codingbunny-database-cleaner')],
            'canceled' => ['class' => 'cbdc-status-not-used', 'label' => __('Canceled', 'codingbunny-database-cleaner')],
            'orphan' => ['class' => 'cbdc-status-not-used', 'label' => __('Orphan', 'codingbunny-database-cleaner')],
            'pending' => ['class' => 'cbdc-status-unknown', 'label' => __('Pending', 'codingbunny-database-cleaner')],
        ];

        if (isset($map[$log_type])) {
            return '<span class="cbdc-status-badge ' . esc_attr($map[$log_type]['class']) . '">' . esc_html($map[$log_type]['label']) . '</span>';
        }

        return '<span class="cbdc-status-badge">' . esc_html(ucfirst($log_type)) . '</span>';
    }

    public function handle_delete_as_logs_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_as_logs_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_all_deletable'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_all_deletable' === $bulk_action) {
            $rows = $this->collect_all_deletable_logs();
            $seen = [];
            foreach ($rows as $row) {
                $k = (int) $row['log_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = $k;
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field((string) $json), true);
                if (is_array($decoded) && isset($decoded['log_id'])) {
                    $to_delete[] = (int) $decoded['log_id'];
                }
            }
        }

        $to_delete = array_values(array_filter(array_unique($to_delete)));

        if ('delete_selected' === $bulk_action) {
            $to_delete = $this->filter_deletable_log_ids(
                array_map(static function ($id) {
                    return ['log_id' => $id];
                }, $to_delete)
            );
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'nothing_to_delete'));
            exit();
        }

        cbdc_delete_as_logs_by_ids($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'as_log_deleted'));
        exit();
    }

    public function handle_delete_as_log_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $log_id = isset($_GET['log_id']) ? absint(wp_unslash($_GET['log_id'])) : 0;

        check_admin_referer('cbdc_delete_as_log_single_' . $log_id, 'cbdc_nonce');

        if ($log_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'invalid_request'));
            exit();
        }

        $row = $this->find_as_log_row($log_id);
        if (!$row || !$this->is_log_row_deletable($row)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'invalid_request'));
            exit();
        }

        cbdc_delete_as_logs_by_ids([$log_id]);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'as_log_deleted'));
        exit();
    }
}