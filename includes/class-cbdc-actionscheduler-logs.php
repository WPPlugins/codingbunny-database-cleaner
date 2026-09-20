<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AS_LOG_DB_CHUNK') || define('CBDC_AS_LOG_DB_CHUNK', 1000);
defined('CBDC_AS_LOG_CACHE_TTL') || define('CBDC_AS_LOG_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_AS_LOG_CACHE_MAX_BYTES') || define('CBDC_AS_LOG_CACHE_MAX_BYTES', 1048576);
defined('CBDC_AS_LOG_DELETE_BATCH') || define('CBDC_AS_LOG_DELETE_BATCH', 200);
defined('CBDC_AS_LOG_LOOKUP_CHUNK') || define('CBDC_AS_LOG_LOOKUP_CHUNK', 500);
defined('CBDC_AS_LOG_BATCH_DELAY') || define('CBDC_AS_LOG_BATCH_DELAY', 0);
defined('CBDC_AS_LOG_MAX_IDS_PER_OP') || define('CBDC_AS_LOG_MAX_IDS_PER_OP', 10000);
defined('CBDC_AS_LOG_MESSAGE_PREVIEW') || define('CBDC_AS_LOG_MESSAGE_PREVIEW', 200);
defined('CBDC_AS_LOG_CACHE_KEY_PREFIX') || define('CBDC_AS_LOG_CACHE_KEY_PREFIX', 'cbdc_aslogs_');
defined('CBDC_AS_LOG_PER_PAGE_DEFAULT') || define('CBDC_AS_LOG_PER_PAGE_DEFAULT', 50);
defined('CBDC_AS_LOG_CACHE_VER_KEY') || define('CBDC_AS_LOG_CACHE_VER_KEY', 'cbdc_aslogs_ver');
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);

if (!class_exists('CBDC_Cache_Bucket')) {
    final class CBDC_Cache_Bucket
    {
        const MAX_ENTRIES = 250;
        const MAX_BYTES = 1048576;
        const GC_INTERVAL = 43200;
        const GC_OPTION = 'cbdc_cache_bucket_gc';

        private static $data = [];
        private static $dirty = [];
        private static $hooked = false;

        private static function transient_key($namespace)
        {
            return (string) $namespace . 'bucket';
        }

        private static function load($namespace)
        {
            if (isset(self::$data[$namespace])) {
                return;
            }

            $stored = get_site_transient(self::transient_key($namespace));
            self::$data[$namespace] = is_array($stored) ? $stored : [];
        }

        public static function get($namespace, $key)
        {
            self::load($namespace);

            if (!isset(self::$data[$namespace][$key])) {
                return false;
            }

            $entry = self::$data[$namespace][$key];

            if (!is_array($entry) || !array_key_exists('d', $entry)) {
                return false;
            }

            if (!empty($entry['e']) && (int) $entry['e'] < time()) {
                unset(self::$data[$namespace][$key]);
                self::mark($namespace);

                return false;
            }

            return $entry['d'];
        }

        public static function set($namespace, $key, $data, $ttl)
        {
            self::load($namespace);

            $ttl = (int) $ttl;

            unset(self::$data[$namespace][$key]);

            self::$data[$namespace][$key] = [
                'd' => $data,
                'e' => $ttl > 0 ? time() + $ttl : 0,
            ];

            self::prune($namespace);
            self::mark($namespace);
        }

        public static function reset($namespace = null)
        {
            if (null === $namespace) {
                self::$data = [];
                self::$dirty = [];
                return;
            }

            unset(self::$data[$namespace], self::$dirty[$namespace]);
        }

        public static function flush($namespace)
        {
            self::$data[$namespace] = [];
            unset(self::$dirty[$namespace]);

            delete_site_transient(self::transient_key($namespace));

            self::gc($namespace);
        }

        private static function prune($namespace)
        {
            $now = time();
            $bucket = self::$data[$namespace];

            foreach ($bucket as $key => $entry) {
                if (is_array($entry) && !empty($entry['e']) && (int) $entry['e'] < $now) {
                    unset($bucket[$key]);
                }
            }

            $max = (int) apply_filters('cbdc_cache_bucket_max_entries', self::MAX_ENTRIES, $namespace);

            if ($max > 0 && count($bucket) > $max) {
                $bucket = array_slice($bucket, -$max, null, true);
            }

            self::$data[$namespace] = $bucket;
        }

        private static function mark($namespace)
        {
            self::$dirty[$namespace] = true;

            if (!self::$hooked && function_exists('add_action')) {
                self::$hooked = true;
                add_action('shutdown', ['CBDC_Cache_Bucket', 'persist'], 0);
            }
        }

        public static function persist()
        {
            foreach (array_keys(self::$dirty) as $namespace) {
                $bucket = isset(self::$data[$namespace]) ? self::$data[$namespace] : [];

                if (empty($bucket)) {
                    delete_site_transient(self::transient_key($namespace));
                    continue;
                }

                $max_bytes = (int) apply_filters('cbdc_cache_bucket_max_bytes', self::MAX_BYTES, $namespace);

                while ($max_bytes > 0 && count($bucket) > 1 && strlen((string) maybe_serialize($bucket)) > $max_bytes) {
                    array_shift($bucket);
                }

                $now = time();
                $ttl = 0;

                foreach ($bucket as $entry) {
                    if (is_array($entry) && !empty($entry['e'])) {
                        $ttl = max($ttl, (int) $entry['e'] - $now);
                    } else {
                        $ttl = max($ttl, DAY_IN_SECONDS);
                    }
                }

                set_site_transient(self::transient_key($namespace), $bucket, max(300, $ttl));
            }

            self::$dirty = [];
        }

        public static function gc($namespace)
        {
            $namespace = (string) $namespace;

            if ('' === $namespace) {
                return;
            }

            if (!function_exists('apply_filters') || !apply_filters('cbdc_cache_bucket_gc_enabled', true, $namespace)) {
                return;
            }

            $marks = get_site_option(self::GC_OPTION, []);
            $marks = is_array($marks) ? $marks : [];
            $last = isset($marks[$namespace]) ? (int) $marks[$namespace] : 0;
            $interval = (int) apply_filters('cbdc_cache_bucket_gc_interval', self::GC_INTERVAL, $namespace);

            if ($last > 0 && $interval > 0 && time() - $last < $interval) {
                return;
            }

            $marks[$namespace] = time();
            update_site_option(self::GC_OPTION, $marks);

            global $wpdb;

            if (!isset($wpdb) || !is_object($wpdb)) {
                return;
            }

            $keep = self::transient_key($namespace);
            $like = $wpdb->esc_like($namespace) . '%';

            $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM ' .
                        $wpdb->options .
                        " WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s )
					   AND option_name NOT IN ( %s, %s )",
                    '_site_transient_' . $like,
                    '_site_transient_timeout_' . $like,
                    '_transient_' . $like,
                    '_transient_timeout_' . $like,
                    '_site_transient_' . $keep,
                    '_site_transient_timeout_' . $keep
                )
            );

            if (is_multisite() && !empty($wpdb->sitemeta)) {
                $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM ' .
                            $wpdb->sitemeta .
                            " WHERE ( meta_key LIKE %s OR meta_key LIKE %s )
						   AND meta_key NOT IN ( %s, %s )",
                        '_site_transient_' . $like,
                        '_site_transient_timeout_' . $like,
                        '_site_transient_' . $keep,
                        '_site_transient_timeout_' . $keep
                    )
                );
            }

            wp_cache_delete('alloptions', 'options');
        }
    }
}

function cbdc_as_log_state($key, $value = null)
{
    static $state = [
        'skipped' => 0,
        'refused' => 0,
    ];

    if (null !== $value) {
        $state[$key] = $value;
    }

    return isset($state[$key]) ? $state[$key] : null;
}

function cbdc_as_logs_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC AS Logs] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_as_log_types()
{
    return ['completed', 'failed', 'canceled', 'orphan'];
}

function cbdc_as_log_cache_version()
{
    $ver = (int) get_site_option(CBDC_AS_LOG_CACHE_VER_KEY, 1);

    return $ver > 0 ? $ver : 1;
}

function cbdc_as_log_cache_bump_version()
{
    $new_ver = cbdc_as_log_cache_version() + 1;
    update_site_option(CBDC_AS_LOG_CACHE_VER_KEY, $new_ver);

    return $new_ver;
}

function cbdc_as_log_cache_key()
{
    $pattern_ver = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';

    return CBDC_AS_LOG_CACHE_KEY_PREFIX . md5($pattern_ver . '_v' . cbdc_as_log_cache_version());
}

function cbdc_as_log_cache_id($suffix)
{
    return cbdc_as_log_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_as_log_cache_get($suffix)
{
    $key = cbdc_as_log_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_AS_LOG_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_AS_LOG_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_as_log_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_as_log_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_AS_LOG_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_as_log_cache_max_bytes', CBDC_AS_LOG_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_as_logs_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_AS_LOG_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_as_log_cache()
{
    cbdc_as_log_cache_bump_version();
    CBDC_Cache_Bucket::flush(CBDC_AS_LOG_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_as_log_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_as_log_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_as_log_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_as_log_cache_get('site_ids');

    if (false !== $cached && is_array($cached) && !empty($cached)) {
        return $cached;
    }

    $limit = (int) apply_filters('cbdc_multisite_max_sites', CBDC_MULTISITE_MAX_SITES);

    $site_ids = get_sites([
        'fields' => 'ids',
        'number' => $limit > 0 ? $limit : 0,
        'no_found_rows' => true,
        'orderby' => 'id',
        'order' => 'ASC',
    ]);

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    if (empty($site_ids)) {
        $site_ids = [(int) get_current_blog_id()];
    }

    cbdc_as_log_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_as_log_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_as_log_site_ids(), true) ? $site_id : 0;
}

function cbdc_as_log_target_site_ids($site_id_filter = 'all')
{
    if ('all' === (string) $site_id_filter || '' === (string) $site_id_filter) {
        return cbdc_as_log_site_ids();
    }

    $resolved = cbdc_as_log_resolve_site_id($site_id_filter);

    return $resolved > 0 ? [$resolved] : [];
}

function cbdc_as_log_switch($site_id)
{
    if (!is_multisite()) {
        return false;
    }

    $site_id = absint($site_id);

    if ($site_id <= 0 || $site_id === (int) get_current_blog_id()) {
        return false;
    }

    switch_to_blog($site_id);

    return true;
}

function cbdc_as_log_restore($switched = true)
{
    if (is_multisite() && $switched) {
        restore_current_blog();
    }
}

function cbdc_as_log_realign_table_prefix($name, $fallback_suffix)
{
    global $wpdb;

    $name = (string) $name;

    if ('' === $name) {
        return $wpdb->prefix . $fallback_suffix;
    }

    $base = (string) $wpdb->base_prefix;

    if ('' !== $base && 0 === strpos($name, $base)) {
        $rest = substr($name, strlen($base));
        $rest = preg_replace('/^\d+_/', '', $rest);

        return $wpdb->prefix . $rest;
    }

    return $name;
}

function cbdc_as_get_logs_table()
{
    global $wpdb;

    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();

        if (method_exists($store, 'get_table_name')) {
            return cbdc_as_log_realign_table_prefix($store->get_table_name('log'), 'actionscheduler_logs');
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
            return cbdc_as_log_realign_table_prefix($store->get_table_name('actions'), 'actionscheduler_actions');
        }
    }

    return $wpdb->prefix . 'actionscheduler_actions';
}

function cbdc_as_logs_installed()
{
    return function_exists('as_schedule_single_action') || class_exists('ActionScheduler');
}

function cbdc_as_logs_available($site_id = 0)
{
    if (!cbdc_as_logs_installed()) {
        return false;
    }

    $site_id = absint($site_id);
    $site_id = $site_id > 0 ? $site_id : (int) get_current_blog_id();

    $suffix = 'table_exists_' . $site_id;
    $cached = cbdc_as_log_cache_get($suffix);

    if (false !== $cached) {
        return (bool) $cached;
    }

    global $wpdb;

    $switched = cbdc_as_log_switch($site_id);

    $table = cbdc_as_get_logs_table();
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_as_log_restore($switched);

    $exists = !empty($found);

    cbdc_as_log_cache_set($suffix, $exists ? 1 : 0, HOUR_IN_SECONDS);

    return $exists;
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
    $order_sql = strtoupper((string) $order) === 'DESC' ? 'DESC' : 'ASC';

    return [$orderby_sql, $order_sql];
}

function cbdc_as_log_type_clause($log_type)
{
    switch ((string) $log_type) {
        case 'orphan':
            return ['sql' => 'a.action_id IS NULL', 'params' => []];
        case 'completed':
            return ['sql' => 'a.status = %s', 'params' => ['complete']];
        case 'failed':
            return ['sql' => 'a.status = %s', 'params' => ['failed']];
        case 'canceled':
            return ['sql' => 'a.status = %s', 'params' => ['canceled']];
        case 'deletable':
            return ['sql' => '( a.action_id IS NULL OR a.status IN ( %s, %s, %s ) )', 'params' => ['complete', 'failed', 'canceled']];
        default:
            return ['sql' => '', 'params' => []];
    }
}

function cbdc_as_log_build_where($search, $log_type)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = (string) $search;

    if ('' !== $search) {
        $parts[] = '(l.message LIKE %s OR a.hook LIKE %s)';
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $clause = cbdc_as_log_type_clause($log_type);

    if ('' !== $clause['sql']) {
        $parts[] = $clause['sql'];
        $params = array_merge($params, $clause['params']);
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_log_build_where_with_ids($search, array $log_ids)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = (string) $search;

    if ('' !== $search) {
        $parts[] = '(l.message LIKE %s OR a.hook LIKE %s)';
        $like = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $log_ids = array_values(array_unique(array_filter(array_map('intval', $log_ids))));

    if (!empty($log_ids)) {
        $placeholders = implode(', ', array_fill(0, count($log_ids), '%d'));
        $parts[] = 'l.log_id IN ( ' . $placeholders . ' )';
        $params = array_merge($params, $log_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_log_run_var($sql, array $params)
{
    global $wpdb;

    return $wpdb->get_var(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_as_log_run_row($sql, array $params)
{
    global $wpdb;

    return $wpdb->get_row(empty($params) ? $sql : $wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_as_log_run_col($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_col(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_as_log_run_results($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_results(empty($params) ? $sql : $wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_as_log_from_clause()
{
    return ' FROM ' . cbdc_as_get_logs_table() . ' l LEFT JOIN ' . cbdc_as_log_get_actions_table() . ' a ON a.action_id = l.action_id';
}

function cbdc_as_log_empty_aggregate()
{
    return [
        'total' => 0,
        'completed' => 0,
        'failed' => 0,
        'canceled' => 0,
        'orphan' => 0,
        'total_bytes' => 0,
        'completed_bytes' => 0,
        'failed_bytes' => 0,
        'canceled_bytes' => 0,
        'orphan_bytes' => 0,
    ];
}

function cbdc_as_log_site_aggregate($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = (string) $search;
    $suffix = 'agg_' . $site_id . '_' . md5($search);

    $cached = cbdc_as_log_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    if (!cbdc_as_logs_available($site_id)) {
        return cbdc_as_log_empty_aggregate();
    }

    $switched = cbdc_as_log_switch($site_id);

    $where = cbdc_as_log_build_where($search, 'all');

    $sql =
        'SELECT COUNT(*) AS total,
			SUM(CASE WHEN a.status = %s THEN 1 ELSE 0 END) AS completed,
			SUM(CASE WHEN a.status = %s THEN 1 ELSE 0 END) AS failed,
			SUM(CASE WHEN a.status = %s THEN 1 ELSE 0 END) AS canceled,
			SUM(CASE WHEN a.action_id IS NULL THEN 1 ELSE 0 END) AS orphan,
			SUM(24 + OCTET_LENGTH(l.message)) AS total_bytes,
			SUM(CASE WHEN a.status = %s THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS completed_bytes,
			SUM(CASE WHEN a.status = %s THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS failed_bytes,
			SUM(CASE WHEN a.status = %s THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS canceled_bytes,
			SUM(CASE WHEN a.action_id IS NULL THEN (24 + OCTET_LENGTH(l.message)) ELSE 0 END) AS orphan_bytes' .
        cbdc_as_log_from_clause() .
        ' WHERE ' .
        $where['sql'];

    $params = array_merge(['complete', 'failed', 'canceled', 'complete', 'failed', 'canceled'], $where['params']);

    $row = cbdc_as_log_run_row($sql, $params);

    cbdc_as_log_restore($switched);

    $aggregate = cbdc_as_log_empty_aggregate();

    if (is_array($row)) {
        foreach ($aggregate as $key => $unused) {
            $aggregate[$key] = isset($row[$key]) ? (int) $row[$key] : 0;
        }
    }

    cbdc_as_log_cache_set($suffix, $aggregate);

    return $aggregate;
}

function cbdc_as_log_aggregate($search = '', $site_id_filter = 'all')
{
    $aggregate = cbdc_as_log_empty_aggregate();

    foreach (cbdc_as_log_target_site_ids($site_id_filter) as $site_id) {
        $site = cbdc_as_log_site_aggregate($site_id, $search);

        foreach ($aggregate as $key => $value) {
            $aggregate[$key] = $value + (isset($site[$key]) ? (int) $site[$key] : 0);
        }
    }

    return $aggregate;
}

function cbdc_as_log_count_raw()
{
    $total = 0;

    foreach (cbdc_as_log_target_site_ids('all') as $site_id) {
        if (!cbdc_as_logs_available($site_id)) {
            continue;
        }

        $switched = cbdc_as_log_switch($site_id);
        $total += (int) cbdc_as_log_run_var('SELECT COUNT(*) FROM ' . cbdc_as_get_logs_table(), []);
        cbdc_as_log_restore($switched);
    }

    return $total;
}

function cbdc_get_as_log_summary()
{
    $cached = cbdc_as_log_cache_get('summary');

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $aggregate = cbdc_as_log_aggregate('', 'all');

    $summary = [
        'total' => (int) $aggregate['total'],
        'completed' => (int) $aggregate['completed'],
        'failed' => (int) $aggregate['failed'],
        'canceled' => (int) $aggregate['canceled'],
        'orphan' => (int) $aggregate['orphan'],
        'deletable' => (int) $aggregate['completed'] + (int) $aggregate['failed'] + (int) $aggregate['canceled'] + (int) $aggregate['orphan'],
        'total_bytes' => (int) $aggregate['total_bytes'],
        'deletable_bytes' => (int) $aggregate['completed_bytes'] + (int) $aggregate['failed_bytes'] + (int) $aggregate['canceled_bytes'] + (int) $aggregate['orphan_bytes'],
    ];

    cbdc_as_log_cache_set('summary', $summary);

    return $summary;
}

function cbdc_as_log_count_filtered($log_type, $search = '', $site_id_filter = 'all')
{
    $aggregate = cbdc_as_log_aggregate($search, $site_id_filter);

    switch ((string) $log_type) {
        case 'completed':
        case 'failed':
        case 'canceled':
        case 'orphan':
            return (int) $aggregate[$log_type];
        case 'deletable':
            return (int) $aggregate['completed'] + (int) $aggregate['failed'] + (int) $aggregate['canceled'] + (int) $aggregate['orphan'];
        default:
            return (int) $aggregate['total'];
    }
}

function cbdc_as_log_count_filtered_site($site_id, $log_type, $search = '')
{
    $aggregate = cbdc_as_log_site_aggregate($site_id, $search);

    switch ((string) $log_type) {
        case 'completed':
        case 'failed':
        case 'canceled':
        case 'orphan':
            return (int) $aggregate[$log_type];
        case 'deletable':
            return (int) $aggregate['completed'] + (int) $aggregate['failed'] + (int) $aggregate['canceled'] + (int) $aggregate['orphan'];
        default:
            return (int) $aggregate['total'];
    }
}

function cbdc_as_log_get_tab_counts($search = '', $site_id_filter = 'all')
{
    $aggregate = cbdc_as_log_aggregate($search, $site_id_filter);

    return [
        'all' => (int) $aggregate['total'],
        'completed' => (int) $aggregate['completed'],
        'failed' => (int) $aggregate['failed'],
        'canceled' => (int) $aggregate['canceled'],
        'orphan' => (int) $aggregate['orphan'],
    ];
}

function cbdc_as_log_get_tab_sizes($search = '', $site_id_filter = 'all')
{
    $aggregate = cbdc_as_log_aggregate($search, $site_id_filter);

    $sizes = [
        'completed' => (int) $aggregate['completed_bytes'],
        'failed' => (int) $aggregate['failed_bytes'],
        'canceled' => (int) $aggregate['canceled_bytes'],
        'orphan' => (int) $aggregate['orphan_bytes'],
    ];

    $sizes['all'] = $sizes['completed'] + $sizes['failed'] + $sizes['canceled'] + $sizes['orphan'];
    $sizes['total'] = (int) $aggregate['total_bytes'];

    return $sizes;
}

function cbdc_as_log_select_columns()
{
    $preview = max(31, (int) apply_filters('cbdc_as_log_message_preview', CBDC_AS_LOG_MESSAGE_PREVIEW));

    return 'SELECT l.log_id,
			l.action_id,
			LEFT(l.message, ' .
        (int) $preview .
        ") AS message,
			l.log_date_gmt,
			(24 + OCTET_LENGTH(l.message)) AS message_size,
			COALESCE(a.hook,   '')       AS hook,
			COALESCE(a.status, 'orphan') AS action_status,
			COALESCE(a.args,   '')       AS args";
}

function cbdc_as_log_fetch_site_page($site_id, $limit, $offset, $orderby, $order, $log_type, $search = '')
{
    $site_id = (int) $site_id;
    $limit = max(0, (int) $limit);
    $offset = max(0, (int) $offset);

    if ($limit <= 0 || !cbdc_as_logs_available($site_id)) {
        return [];
    }

    list($orderby_sql, $order_sql) = cbdc_as_log_resolve_orderby($orderby, $order);

    $switched = cbdc_as_log_switch($site_id);

    $where = cbdc_as_log_build_where($search, $log_type);

    $sql =
        cbdc_as_log_select_columns() .
        cbdc_as_log_from_clause() .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', l.log_id ' .
        $order_sql .
        ' LIMIT %d OFFSET %d';

    $rows = cbdc_as_log_run_results($sql, array_merge($where['params'], [$limit, $offset]));

    cbdc_as_log_restore($switched);

    foreach ($rows as $index => $row) {
        $rows[$index]['site_id'] = $site_id;
    }

    return $rows;
}

function cbdc_as_log_fetch_page($limit, $offset, $orderby, $order, $log_type, $search = '', $site_id_filter = 'all')
{
    $limit = max(0, (int) $limit);
    $offset = max(0, (int) $offset);

    if ($limit <= 0) {
        return [];
    }

    $sites = cbdc_as_log_target_site_ids($site_id_filter);

    if (1 === count($sites)) {
        return cbdc_as_log_fetch_site_page($sites[0], $limit, $offset, $orderby, $order, $log_type, $search);
    }

    $rows = [];

    foreach ($sites as $site_id) {
        if (count($rows) >= $limit) {
            break;
        }

        $count = cbdc_as_log_count_filtered_site($site_id, $log_type, $search);

        if ($count <= 0) {
            continue;
        }

        if ($offset >= $count) {
            $offset -= $count;
            continue;
        }

        $need = $limit - count($rows);

        foreach (cbdc_as_log_fetch_site_page($site_id, $need, $offset, $orderby, $order, $log_type, $search) as $row) {
            $rows[] = $row;
        }

        $offset = 0;
    }

    return $rows;
}

function cbdc_as_log_fetch_page_by_ids($limit, $offset, $orderby, $order, array $log_ids, $search = '', $site_id = 0)
{
    $log_ids = array_values(array_unique(array_filter(array_map('intval', $log_ids))));

    if (empty($log_ids)) {
        return [];
    }

    $site_id = absint($site_id);
    $site_id = $site_id > 0 ? $site_id : (int) get_current_blog_id();

    if (!cbdc_as_logs_available($site_id)) {
        return [];
    }

    list($orderby_sql, $order_sql) = cbdc_as_log_resolve_orderby($orderby, $order);

    $switched = cbdc_as_log_switch($site_id);

    $where = cbdc_as_log_build_where_with_ids($search, $log_ids);

    $sql =
        cbdc_as_log_select_columns() .
        cbdc_as_log_from_clause() .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', l.log_id ' .
        $order_sql .
        ' LIMIT %d OFFSET %d';

    $rows = cbdc_as_log_run_results($sql, array_merge($where['params'], [max(0, (int) $limit), max(0, (int) $offset)]));

    cbdc_as_log_restore($switched);

    foreach ($rows as $index => $row) {
        $rows[$index]['site_id'] = $site_id;
    }

    return $rows;
}

function cbdc_as_log_select_ids($site_id, $log_type, $limit)
{
    $site_id = (int) $site_id;
    $limit = max(0, (int) $limit);

    if ($limit <= 0 || !cbdc_as_logs_available($site_id)) {
        return [];
    }

    $switched = cbdc_as_log_switch($site_id);

    $where = cbdc_as_log_build_where('', $log_type);

    $sql = 'SELECT l.log_id' . cbdc_as_log_from_clause() . ' WHERE ' . $where['sql'] . ' ORDER BY l.log_id ASC LIMIT %d';

    $ids = cbdc_as_log_run_col($sql, array_merge($where['params'], [$limit]));

    cbdc_as_log_restore($switched);

    return array_values(array_map('intval', $ids));
}

function cbdc_as_log_max_ids()
{
    $max = (int) apply_filters('cbdc_as_log_max_ids_per_operation', CBDC_AS_LOG_MAX_IDS_PER_OP);

    return $max > 0 ? $max : CBDC_AS_LOG_MAX_IDS_PER_OP;
}

function cbdc_as_log_collect_orphan_ids($limit = 0)
{
    $limit = absint($limit);
    $limit = $limit > 0 ? $limit : cbdc_as_log_max_ids();

    return cbdc_as_log_select_ids((int) get_current_blog_id(), 'orphan', $limit);
}

function cbdc_as_log_collect_ids_by_action_status($as_status, $limit = 0)
{
    $map = ['complete' => 'completed', 'failed' => 'failed', 'canceled' => 'canceled'];

    if (!isset($map[(string) $as_status])) {
        return [];
    }

    $limit = absint($limit);
    $limit = $limit > 0 ? $limit : cbdc_as_log_max_ids();

    return cbdc_as_log_select_ids((int) get_current_blog_id(), $map[(string) $as_status], $limit);
}

function cbdc_as_log_filter_deletable_ids($site_id, array $log_ids)
{
    $log_ids = array_values(array_unique(array_filter(array_map('intval', $log_ids))));

    if (empty($log_ids) || !cbdc_as_logs_available($site_id)) {
        return [];
    }

    $clause = cbdc_as_log_type_clause('deletable');
    $chunk_size = max(1, (int) apply_filters('cbdc_as_log_lookup_chunk', CBDC_AS_LOG_LOOKUP_CHUNK));

    $switched = cbdc_as_log_switch($site_id);

    $allowed = [];

    foreach (array_chunk($log_ids, $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        $sql = 'SELECT l.log_id' . cbdc_as_log_from_clause() . ' WHERE l.log_id IN ( ' . $placeholders . ' ) AND ' . $clause['sql'];

        foreach (cbdc_as_log_run_col($sql, array_merge($chunk, $clause['params'])) as $id) {
            $allowed[] = (int) $id;
        }
    }

    cbdc_as_log_restore($switched);

    return $allowed;
}

function cbdc_as_log_delete_ids_on_site($site_id, array $log_ids, $budget)
{
    global $wpdb;

    $log_ids = array_values(array_unique(array_filter(array_map('intval', $log_ids))));
    $budget = (int) $budget;

    if (empty($log_ids) || $budget <= 0 || !cbdc_as_logs_available($site_id)) {
        return 0;
    }

    $batch = max(1, (int) apply_filters('cbdc_as_log_delete_batch', CBDC_AS_LOG_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_as_log_batch_delay', CBDC_AS_LOG_BATCH_DELAY));

    if (count($log_ids) > $budget) {
        $log_ids = array_slice($log_ids, 0, $budget);
    }

    $switched = cbdc_as_log_switch($site_id);

    $table = cbdc_as_get_logs_table();
    $deleted = 0;

    $chunks = array_chunk($log_ids, $batch);
    $last = count($chunks) - 1;

    foreach ($chunks as $position => $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $table . ' WHERE log_id IN ( ' . $placeholders . ' )', $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (false !== $res) {
            $deleted += (int) $res;
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
        }
    }

    cbdc_as_log_restore($switched);

    return $deleted;
}

function cbdc_delete_as_logs_by_ids(array $log_ids)
{
    if (empty($log_ids)) {
        return 0;
    }

    $by_site = [];
    $requested = 0;

    foreach ($log_ids as $entry) {
        if (is_array($entry) && isset($entry['log_id'])) {
            $site_id = isset($entry['site_id']) ? cbdc_as_log_resolve_site_id($entry['site_id']) : (int) get_current_blog_id();
            $log_id = absint($entry['log_id']);
        } else {
            $site_id = (int) get_current_blog_id();
            $log_id = absint($entry);
        }

        if ($site_id <= 0 || $log_id <= 0) {
            continue;
        }

        $by_site[$site_id][$log_id] = $log_id;
        $requested++;
    }

    if (empty($by_site)) {
        cbdc_as_log_state('skipped', 0);
        cbdc_as_log_state('refused', 0);

        return 0;
    }

    $budget = cbdc_as_log_max_ids();
    $validate = (bool) apply_filters('cbdc_as_log_validate_ids', true);

    $deleted = 0;
    $refused = 0;

    foreach ($by_site as $site_id => $ids) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_values($ids);

        if ($validate) {
            $allowed = cbdc_as_log_filter_deletable_ids($site_id, $ids);
            $refused += count($ids) - count($allowed);
        } else {
            $allowed = $ids;
        }

        if (empty($allowed)) {
            continue;
        }

        $removed = cbdc_as_log_delete_ids_on_site($site_id, $allowed, $budget);

        $deleted += $removed;
        $budget -= $removed;
    }

    cbdc_as_log_state('refused', $refused);

    $skipped = $requested - $deleted - $refused;
    cbdc_as_log_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($deleted > 0) {
        cbdc_flush_as_log_cache();
    }

    return $deleted;
}

function cbdc_delete_as_logs_by_type($log_type, $site_id_filter = 'all')
{
    $allowed_types = array_merge(cbdc_as_log_types(), ['deletable']);

    if (!in_array((string) $log_type, $allowed_types, true)) {
        return 0;
    }

    $sites = cbdc_as_log_target_site_ids($site_id_filter);

    if (empty($sites)) {
        return 0;
    }

    $budget = cbdc_as_log_max_ids();
    $batch = max(1, (int) apply_filters('cbdc_as_log_delete_batch', CBDC_AS_LOG_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_as_log_batch_delay', CBDC_AS_LOG_BATCH_DELAY));

    $deleted = 0;

    foreach ($sites as $site_id) {
        if ($budget <= 0) {
            break;
        }

        while ($budget > 0) {
            $take = (int) min($batch, $budget);
            $ids = cbdc_as_log_select_ids($site_id, $log_type, $take);

            if (empty($ids)) {
                break;
            }

            $removed = cbdc_as_log_delete_ids_on_site($site_id, $ids, $budget);

            $deleted += $removed;
            $budget -= $removed;

            if (0 === $removed) {
                cbdc_as_logs_log(sprintf('delete "%s" made no progress on site %d, aborting', $log_type, (int) $site_id));
                break;
            }

            if (count($ids) < $take) {
                break;
            }

            if ($delay > 0) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }
    }

    if ($deleted > 0) {
        cbdc_flush_as_log_cache();
    }

    return $deleted;
}

function cbdc_as_log_resolve_origin($hook)
{
    static $memo = [];

    $hook = (string) $hook;

    if ('' === $hook) {
        return ['origin' => 'Unknown', 'installed' => 0, 'origins_matched' => [], 'patterns_matched' => [], 'pattern' => ''];
    }

    if (isset($memo[$hook])) {
        return $memo[$hook];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'actionscheduler') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];
    $origin_label = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin_label, ['needle' => $hook, 'type' => 'actionscheduler']) : false;

    return $memo[$hook] = [
        'origin' => $origin_label,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_as_log_enrich_rows(array $raw_rows)
{
    if (empty($raw_rows)) {
        return [];
    }

    $enriched = [];
    $date_format = get_option('date_format') . ' ' . get_option('time_format');

    $status_to_log_type = [
        'complete' => 'completed',
        'failed' => 'failed',
        'canceled' => 'canceled',
    ];

    foreach ($raw_rows as $row) {
        $log_id = isset($row['log_id']) ? (int) $row['log_id'] : 0;

        if ($log_id <= 0) {
            continue;
        }

        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $message = isset($row['message']) ? (string) $row['message'] : '';
        $log_date_gmt = isset($row['log_date_gmt']) ? (string) $row['log_date_gmt'] : '';
        $message_size = isset($row['message_size']) ? (int) $row['message_size'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $as_status = isset($row['action_status']) ? (string) $row['action_status'] : '';
        $args = isset($row['args']) ? (string) $row['args'] : '';
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();

        $log_date_local = '' !== $log_date_gmt && function_exists('get_date_from_gmt') ? get_date_from_gmt($log_date_gmt, $date_format) : '—';

        if ('orphan' === $as_status) {
            $log_type = 'orphan';
        } elseif (isset($status_to_log_type[$as_status])) {
            $log_type = $status_to_log_type[$as_status];
        } else {
            $log_type = $as_status;
        }

        $origin_data = cbdc_as_log_resolve_origin($hook);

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
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_as_log_notice_map()
{
    return [
        'not_deletable' => ['notice notice-error', __('Only completed, failed, canceled and orphan logs can be deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage Action Scheduler logs for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_as_log_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_as_log_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_as_log_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_as_log_skipped']) ? absint(wp_unslash($_GET['cbdc_as_log_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $refused = isset($_GET['cbdc_as_log_refused']) ? absint(wp_unslash($_GET['cbdc_as_log_refused'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_as_log_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($refused > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of log entries that were refused */
            _n('%s log entry was skipped because its action is still pending or running.', '%s log entries were skipped because their actions are still pending or running.', $refused, 'codingbunny-database-cleaner'),
            number_format_i18n($refused)
        );
    }

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of log entries that were not processed */
            _n('%s log entry was skipped because of the per-operation limit.', '%s log entries were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_as_log_admin_notices');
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

        return in_array($log_type, cbdc_as_log_types(), true);
    }

    protected function get_as_logs_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function get_as_log_tab_counts($search = '', $site_id_filter = 'all')
    {
        return cbdc_as_log_get_tab_counts($search, $site_id_filter);
    }

    protected function get_as_log_tab_sizes($search = '', $site_id_filter = 'all')
    {
        return cbdc_as_log_get_tab_sizes($search, $site_id_filter);
    }

    protected function collect_deletable_logs_by_type($log_type, $site_id_filter = 'all')
    {
        if (!in_array((string) $log_type, cbdc_as_log_types(), true)) {
            return [];
        }

        $budget = cbdc_as_log_max_ids();
        $result = [];

        foreach (cbdc_as_log_target_site_ids($site_id_filter) as $site_id) {
            if ($budget <= 0) {
                break;
            }

            $ids = cbdc_as_log_select_ids($site_id, $log_type, $budget);

            if (empty($ids)) {
                continue;
            }

            $budget -= count($ids);

            foreach (array_chunk($ids, CBDC_AS_LOG_DB_CHUNK) as $chunk) {
                foreach (cbdc_as_log_enrich_rows(cbdc_as_log_fetch_page_by_ids(count($chunk), 0, 'log_id', 'asc', $chunk, '', $site_id)) as $row) {
                    if ($this->is_log_row_deletable($row)) {
                        $result[] = $row;
                    }
                }
            }
        }

        return $result;
    }

    protected function collect_all_deletable_logs($site_id_filter = 'all')
    {
        $budget = cbdc_as_log_max_ids();
        $result = [];
        $seen = [];

        foreach (cbdc_as_log_target_site_ids($site_id_filter) as $site_id) {
            if ($budget <= 0) {
                break;
            }

            $ids = cbdc_as_log_select_ids($site_id, 'deletable', $budget);

            if (empty($ids)) {
                continue;
            }

            $budget -= count($ids);

            foreach (array_chunk($ids, CBDC_AS_LOG_DB_CHUNK) as $chunk) {
                foreach (cbdc_as_log_enrich_rows(cbdc_as_log_fetch_page_by_ids(count($chunk), 0, 'log_id', 'asc', $chunk, '', $site_id)) as $row) {
                    $key = (int) $row['site_id'] . '|' . (int) $row['log_id'];

                    if (isset($seen[$key]) || !$this->is_log_row_deletable($row)) {
                        continue;
                    }

                    $seen[$key] = true;
                    $result[] = $row;
                }
            }
        }

        return $result;
    }

    protected function filter_deletable_log_items(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $log_id = isset($item['log_id']) ? absint($item['log_id']) : 0;
                $site_id = isset($item['site_id']) ? cbdc_as_log_resolve_site_id($item['site_id']) : (int) get_current_blog_id();
            } else {
                $log_id = absint($item);
                $site_id = (int) get_current_blog_id();
            }

            if ($log_id <= 0 || $site_id <= 0) {
                continue;
            }

            $by_site[$site_id][$log_id] = $log_id;
        }

        $allowed = [];

        foreach ($by_site as $site_id => $ids) {
            foreach (cbdc_as_log_filter_deletable_ids($site_id, array_values($ids)) as $log_id) {
                $allowed[] = ['log_id' => (int) $log_id, 'site_id' => (int) $site_id];
            }
        }

        return $allowed;
    }

    protected function filter_deletable_log_ids(array $items)
    {
        $allowed = [];

        foreach ($this->filter_deletable_log_items($items) as $item) {
            $allowed[] = (int) $item['log_id'];
        }

        return $allowed;
    }

    protected function find_as_log_row($log_id, $site_id = 0)
    {
        $log_id = absint($log_id);

        if ($log_id <= 0) {
            return false;
        }

        $site_id = absint($site_id);
        $site_id = $site_id > 0 ? $site_id : (int) get_current_blog_id();

        $rows = cbdc_as_log_fetch_page_by_ids(1, 0, 'log_id', 'asc', [$log_id], '', $site_id);

        if (empty($rows)) {
            return false;
        }

        $enriched = cbdc_as_log_enrich_rows($rows);

        return !empty($enriched) ? $enriched[0] : false;
    }

    protected function get_site_filter_options_as_logs()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_as_log_site_ids();

        if (count($allowed) < 2) {
            return [];
        }

        $limit = (int) apply_filters('cbdc_multisite_max_sites', CBDC_MULTISITE_MAX_SITES);

        $sites = get_sites([
            'number' => $limit > 0 ? $limit : 0,
            'orderby' => 'id',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);

        $options = [];

        foreach ((array) $sites as $site) {
            $site_id = (int) $site->blog_id;

            if (!in_array($site_id, $allowed, true)) {
                continue;
            }

            $options[$site_id] = sprintf(
                /* translators: 1: Site ID, 2: Site domain and path */
                __('Site %1$d — %2$s', 'codingbunny-database-cleaner'),
                $site_id,
                untrailingslashit((string) $site->domain . (string) $site->path)
            );
        }

        return $options;
    }

    protected function enqueue_as_logs_inline_script()
    {
        if (wp_script_is('cbdc-as-logs-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-as-logs-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-as-logs-screen');

        $script = '(function () {
    "use strict";

    function onReady(fn) {
        if (document.readyState !== "loading") {
            fn();
        } else {
            document.addEventListener("DOMContentLoaded", fn);
        }
    }

    onReady(function () {
        var screen = document.querySelector(".cbdc-as-logs-screen");

        if (!screen) {
            return;
        }

        document.addEventListener("click", function (event) {
            var target = event.target;

            if (!target || !target.closest) {
                return;
            }

            var trigger = target.closest("[data-cbdc-confirm]");

            if (!trigger) {
                return;
            }

            if (!window.confirm(trigger.getAttribute("data-cbdc-confirm"))) {
                event.preventDefault();
                event.stopPropagation();
            }
        });

        var siteFilter = document.getElementById("cbdc-site-filter-as-logs");

        if (siteFilter) {
            siteFilter.addEventListener("change", function () {
                var base = siteFilter.getAttribute("data-cbdc-redirect-base");

                if (!base) {
                    return;
                }

                var separator = base.indexOf("?") !== -1 ? "&" : "?";
                window.location.href = base + separator + "cbdc_site_id=" + encodeURIComponent(siteFilter.value);
            });
        }
    });
})();';

        wp_add_inline_script('cbdc-as-logs-screen', $script);
    }

    protected function print_as_logs_hidden_forms($site_id_filter = 'all')
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-as-logs-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_as_logs_bulk" />';
        echo '<input type="hidden" name="cbdc_site_id" value="' . esc_attr((string) $site_id_filter) . '" />';
        wp_nonce_field('cbdc_delete_as_logs_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-as-logs-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_as_log_single', 'cbdc_nonce');
        echo '</form>';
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

        $sortable_cols = ['log_id', 'action_id', 'message', 'log_date_gmt'];
        $allowed_filters = array_merge(['all'], cbdc_as_log_types());

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'log_date_gmt';
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'desc';
        $filter = isset($_GET['log_type']) ? sanitize_text_field(wp_unslash($_GET['log_type'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'log_date_gmt';
        $order = 'asc' === strtolower($order) ? 'asc' : 'desc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_as_log_per_page', CBDC_AS_LOG_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_as_log_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $counts = $this->get_as_log_tab_counts($search, $site_id_filter);
        $counts_unfiltered = '' !== $search ? $this->get_as_log_tab_counts('', $site_id_filter) : $counts;
        $sizes_deletable = '' !== $search ? $this->get_as_log_tab_sizes('', $site_id_filter) : $this->get_as_log_tab_sizes($search, $site_id_filter);
        $site_opts = $this->get_site_filter_options_as_logs();

        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : (isset($counts['all']) ? (int) $counts['all'] : 0);

        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = cbdc_as_log_enrich_rows(cbdc_as_log_fetch_page($per_page, $offset, $orderby, $order, $filter, $search, $site_id_filter));

        $count_all_deletable =
            (isset($counts_unfiltered['completed']) ? (int) $counts_unfiltered['completed'] : 0) +
            (isset($counts_unfiltered['failed']) ? (int) $counts_unfiltered['failed'] : 0) +
            (isset($counts_unfiltered['canceled']) ? (int) $counts_unfiltered['canceled'] : 0) +
            (isset($counts_unfiltered['orphan']) ? (int) $counts_unfiltered['orphan'] : 0);

        $size_all_deletable = isset($sizes_deletable['all']) ? (int) $sizes_deletable['all'] : 0;

        $this->enqueue_as_logs_inline_script();

        echo '<div class="cbdc-as-logs-screen">';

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
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        $site_redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'action-scheduler-logs',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'log_type' => $filter,
                'cbdc_search' => '' !== $search ? $search : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter logs', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-log-type-filter" data-redirect-base="' . esc_attr($redirect_base) . '" data-param="log_type">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html($count) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search logs', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-log-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search logs…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-as-logs" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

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

        $this->print_as_logs_hidden_forms($site_id_filter);

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-logs" form="cbdc-form-as-logs-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-logs-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected logs', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected log entries?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected logs', 'codingbunny-database-cleaner')
        );

        $size_all_label = $size_all_deletable > 0 && function_exists('size_format') ? ' — ~ ' . size_format($size_all_deletable, 2) : '';

        printf(
            '<button type="submit" form="cbdc-form-as-logs-bulk" name="cbdc-bulk-action" value="delete_all_deletable" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_all_deletable > 0 ? '' : ' disabled',
            $count_all_deletable > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all completed, failed, canceled, and orphan logs? This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: Number of deletable log entries */
                    __('Delete all completed, failed, canceled & orphan logs (%d)', 'codingbunny-database-cleaner'),
                    $count_all_deletable
                ) . $size_all_label
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'action-scheduler-logs', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-logs');
        $this->print_sortable_header('log_id', __('Log ID', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('action_id', __('Action ID', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('message', __('Message', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        $this->print_sortable_header('log_date_gmt', __('Log Date', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler-logs', $filter);
        echo '<th>' . esc_html__('Size', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Type', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No log entries found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_as_log_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'action-scheduler-logs', $orderby, $order, $filter);
        echo '</div>';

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
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $is_deletable = $this->is_log_row_deletable($row);

        $size_label = $message_size > 0 && function_exists('size_format') ? size_format($message_size) : '—';
        $msg_display = mb_strlen($message, 'UTF-8') > 30 ? mb_substr($message, 0, 30, 'UTF-8') . '…' : $message;

        echo '<tr>';

        echo '<td style="text-align:center;">';
        if ($is_deletable) {
            echo '<input type="checkbox" class="cbdc-bulk-check-item-logs" name="items[]" value="' . esc_attr($site_id . '|' . $log_id) . '" form="cbdc-form-as-logs-bulk" />';
        }
        echo '</td>';

        echo '<td class="cbdc-mono">' . esc_html($log_id > 0 ? number_format_i18n($log_id) : '—') . '</td>';
        echo '<td class="cbdc-mono">' . esc_html($action_id > 0 ? number_format_i18n($action_id) : '—') . '</td>';

        echo '<td><a href="#" class="cbdc-preview-trigger cbdc-log-msg-expand" data-entity="as_log" data-key="' .
            esc_attr((string) $log_id) .
            '" data-log-id="' .
            esc_attr((string) $log_id) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '" title="' .
            esc_attr($message) .
            '">' .
            esc_html('' !== $msg_display ? $msg_display : '—') .
            '</a></td>';

        echo '<td>' . esc_html($log_date) . '</td>';
        echo '<td>' . esc_html($size_label) . '</td>';
        echo '<td>' . wp_kses($this->render_log_type_badge($log_type), ['span' => ['class' => []]]) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html($site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-as-logs-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_as_logs_action_url('cbdc_delete_as_log_single', ['log_id' => $log_id, 'site_id' => $site_id])),
                esc_attr__('Confirm deletion of this log entry?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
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
            'in-progress' => ['class' => 'cbdc-status-unknown', 'label' => __('In progress', 'codingbunny-database-cleaner')],
        ];

        if (isset($map[$log_type])) {
            return '<span class="cbdc-status-badge ' . esc_attr($map[$log_type]['class']) . '">' . esc_html($map[$log_type]['label']) . '</span>';
        }

        return '<span class="cbdc-status-badge">' . esc_html(ucfirst((string) $log_type)) . '</span>';
    }

    protected function parse_posted_log_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $parts = explode('|', $value, 2);

            if (2 !== count($parts)) {
                $log_id = absint($value);

                if ($log_id > 0) {
                    $items[] = ['log_id' => $log_id, 'site_id' => (int) get_current_blog_id()];
                }

                continue;
            }

            $site_id = absint($parts[0]);
            $log_id = absint($parts[1]);

            if ($log_id <= 0) {
                continue;
            }

            $items[] = ['log_id' => $log_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()];
        }

        return $items;
    }

    protected function redirect_as_logs_result($notice, $log_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'action-scheduler-logs'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $log_notice) {
            $args['cbdc_as_log_notice'] = $log_notice;
        }

        $skipped = (int) cbdc_as_log_state('skipped');
        $refused = (int) cbdc_as_log_state('refused');

        if ($skipped > 0) {
            $args['cbdc_as_log_skipped'] = $skipped;
        }

        if ($refused > 0) {
            $args['cbdc_as_log_refused'] = $refused;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_as_logs_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler-logs', 'invalid_request'));
        exit();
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
            $this->redirect_as_logs_invalid();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('all' !== $site_id_filter && cbdc_as_log_resolve_site_id($site_id_filter) <= 0) {
            $this->redirect_as_logs_result('', 'site_denied');
        }

        if ('delete_all_deletable' === $bulk_action) {
            $deleted = cbdc_delete_as_logs_by_type('deletable', $site_id_filter);
            $this->flush_all_caches();

            $this->redirect_as_logs_result($deleted > 0 ? 'as_log_deleted' : 'nothing_to_delete');
        }

        $to_delete = $this->filter_deletable_log_items($this->parse_posted_log_items());

        if (empty($to_delete)) {
            $this->redirect_as_logs_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_as_logs_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_as_logs_result($deleted > 0 ? 'as_log_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_as_log_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_as_log_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $log_id = isset($_REQUEST['log_id']) ? absint(wp_unslash($_REQUEST['log_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($log_id <= 0) {
            $this->redirect_as_logs_invalid();
        }

        if ($site_id > 0 && cbdc_as_log_resolve_site_id($site_id) <= 0) {
            $this->redirect_as_logs_result('', 'site_denied');
        }

        $allowed = $this->filter_deletable_log_items([
            ['log_id' => $log_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()],
        ]);

        if (empty($allowed)) {
            $this->redirect_as_logs_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_as_logs_by_ids($allowed);
        $this->flush_all_caches();

        $this->redirect_as_logs_result($deleted > 0 ? 'as_log_deleted' : 'nothing_to_delete');
    }
}