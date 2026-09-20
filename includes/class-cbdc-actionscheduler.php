<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AS_DB_CHUNK') || define('CBDC_AS_DB_CHUNK', 1000);
defined('CBDC_AS_CACHE_TTL') || define('CBDC_AS_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_AS_CACHE_MAX_BYTES') || define('CBDC_AS_CACHE_MAX_BYTES', 4194304);
defined('CBDC_AS_DELETE_BATCH') || define('CBDC_AS_DELETE_BATCH', 200);
defined('CBDC_AS_BATCH_DELAY') || define('CBDC_AS_BATCH_DELAY', 0);
defined('CBDC_AS_MAX_IDS_PER_OPERATION') || define('CBDC_AS_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_AS_HOOKS_CHUNK') || define('CBDC_AS_HOOKS_CHUNK', 500);
defined('CBDC_AS_MAX_HOOKS_IN_QUERY') || define('CBDC_AS_MAX_HOOKS_IN_QUERY', 2000);
defined('CBDC_AS_MAX_DISTINCT_HOOKS') || define('CBDC_AS_MAX_DISTINCT_HOOKS', 5000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_AS_CACHE_KEY_PREFIX') || define('CBDC_AS_CACHE_KEY_PREFIX', 'cbdc_actionscheduler_');
defined('CBDC_AS_CACHE_VERSION_OPTION') || define('CBDC_AS_CACHE_VERSION_OPTION', 'cbdc_as_cache_version');
defined('CBDC_AS_PER_PAGE_DEFAULT') || define('CBDC_AS_PER_PAGE_DEFAULT', 50);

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

function cbdc_as_state($key, $value = null)
{
    static $state = [
        'skipped' => 0,
        'protected' => 0,
    ];

    if (null !== $value) {
        $state[$key] = $value;
    }

    return isset($state[$key]) ? $state[$key] : null;
}

function cbdc_as_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC ActionScheduler] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_as_cache_version()
{
    $version = (int) get_site_option(CBDC_AS_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_as_bump_cache_version()
{
    update_site_option(CBDC_AS_CACHE_VERSION_OPTION, cbdc_as_cache_version() + 1);
}

function cbdc_as_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_AS_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_as_cache_version());
}

function cbdc_as_cache_id($suffix)
{
    return cbdc_as_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_as_cache_get($suffix)
{
    $key = cbdc_as_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_AS_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_AS_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_as_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_as_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_AS_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_as_cache_max_bytes', CBDC_AS_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_as_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_AS_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_as_cache()
{
    cbdc_as_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_AS_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_as_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_as_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_as_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_as_cache_get('site_ids');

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

    cbdc_as_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_as_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_as_site_ids(), true) ? $site_id : 0;
}

function cbdc_as_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_as_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_as_realign_table_prefix($name, $fallback_suffix)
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

function cbdc_as_get_table()
{
    global $wpdb;

    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();

        if (method_exists($store, 'get_table_name')) {
            return cbdc_as_realign_table_prefix($store->get_table_name('actions'), 'actionscheduler_actions');
        }
    }

    return $wpdb->prefix . 'actionscheduler_actions';
}

function cbdc_as_get_groups_table()
{
    global $wpdb;

    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();

        if (method_exists($store, 'get_table_name')) {
            return cbdc_as_realign_table_prefix($store->get_table_name('groups'), 'actionscheduler_groups');
        }
    }

    return $wpdb->prefix . 'actionscheduler_groups';
}

function cbdc_as_available()
{
    return function_exists('as_schedule_single_action') || class_exists('ActionScheduler');
}

function cbdc_as_table_exists($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $cache_suffix = 'table_exists_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (bool) $cached;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    $exists = !empty($found);

    cbdc_as_cache_set($cache_suffix, $exists ? 1 : 0, HOUR_IN_SECONDS);

    return $exists;
}

function cbdc_as_allowed_statuses()
{
    return ['complete', 'failed', 'canceled', 'pending', 'in-progress'];
}

function cbdc_as_protected_statuses()
{
    return (array) apply_filters('cbdc_as_protected_statuses', ['in-progress']);
}

function cbdc_as_is_protected_status($status)
{
    return in_array((string) $status, array_map('strval', cbdc_as_protected_statuses()), true);
}

function cbdc_as_allowed_orderby_map()
{
    return [
        'hook' => 'a.hook',
        'scheduled_date_gmt' => 'a.scheduled_date_gmt',
        'schedule' => 'a.schedule',
        'status' => 'a.status',
        'action_id' => 'a.action_id',
    ];
}

function cbdc_as_resolve_orderby($orderby, $order)
{
    $map = cbdc_as_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'a.hook';
    $order_sql = 'DESC' === strtoupper((string) $order) ? 'DESC' : 'ASC';

    return [$orderby_sql, $order_sql];
}

function cbdc_as_count_raw($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $cache_suffix = 'count_raw_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    if (!cbdc_as_table_exists($site_id)) {
        return 0;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $table); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    cbdc_as_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_as_count_all_by_status($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $allowed = cbdc_as_allowed_statuses();
    $cache_suffix = 'counts_by_status_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $counts = array_fill_keys($allowed, 0);

    if (!cbdc_as_table_exists($site_id)) {
        return $counts;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $placeholders = implode(',', array_fill(0, count($allowed), '%s'));

    $rows = $wpdb->get_results(
        $wpdb->prepare('SELECT status, COUNT(*) AS cnt FROM ' . $table . ' WHERE status IN (' . $placeholders . ') GROUP BY status', $allowed), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    );

    foreach ((array) $rows as $row) {
        $status = isset($row['status']) ? (string) $row['status'] : '';

        if (isset($counts[$status])) {
            $counts[$status] = (int) $row['cnt'];
        }
    }

    $wpdb->flush();

    cbdc_as_cache_set($cache_suffix, $counts);

    return $counts;
}

function cbdc_as_count_by_status($status)
{
    if (!in_array($status, cbdc_as_allowed_statuses(), true)) {
        return 0;
    }

    $summary = cbdc_get_as_summary();

    return isset($summary[$status]) ? (int) $summary[$status] : 0;
}

function cbdc_as_get_counts()
{
    $summary = cbdc_get_as_summary();
    $counts = [];

    foreach (cbdc_as_allowed_statuses() as $status) {
        $counts[$status] = isset($summary[$status]) ? (int) $summary[$status] : 0;
    }

    return $counts;
}

function cbdc_as_resolve_origin($hook)
{
    static $memo = [];

    $hook = (string) $hook;

    if (array_key_exists($hook, $memo)) {
        return $memo[$hook];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'actionscheduler') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $hook, 'type' => 'actionscheduler']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $om) {
            if (cbdc_is_origin_installed($om, ['needle' => $hook, 'type' => 'actionscheduler', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$hook] = [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_as_get_distinct_hooks($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $cache_suffix = 'distinct_hooks_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $limit = (int) apply_filters('cbdc_as_max_distinct_hooks', CBDC_AS_MAX_DISTINCT_HOOKS);
    $limit = $limit > 0 ? $limit : CBDC_AS_MAX_DISTINCT_HOOKS;

    $hooks = $wpdb->get_col(
        $wpdb->prepare('SELECT DISTINCT hook FROM ' . $table . ' ORDER BY hook ASC LIMIT %d', $limit) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    );

    $hooks = array_values(array_filter(array_map('strval', (array) $hooks)));

    $wpdb->flush();

    cbdc_as_cache_set($cache_suffix, $hooks);

    return $hooks;
}

function cbdc_as_collect_unknown_origin_hooks($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $cache_suffix = 'unknown_hooks_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $unknown = [];

    foreach (cbdc_as_get_distinct_hooks($site_id) as $hook) {
        $oc = cbdc_as_resolve_origin($hook);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));

        if (empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0])) {
            $unknown[] = (string) $hook;
        }
    }

    cbdc_as_cache_set($cache_suffix, $unknown);

    return $unknown;
}

function cbdc_as_cap_hook_list(array $hooks)
{
    $max = (int) apply_filters('cbdc_as_max_hooks_in_query', CBDC_AS_MAX_HOOKS_IN_QUERY);

    if ($max > 0 && count($hooks) > $max) {
        cbdc_as_log(sprintf('hook list capped at %d of %d entries', $max, count($hooks)));
        return array_slice(array_values($hooks), 0, $max);
    }

    return array_values($hooks);
}

function cbdc_as_search_clause($search, $alias = 'a')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return '';
    }

    return $wpdb->prepare(' AND ' . $alias . '.hook LIKE %s', '%' . $wpdb->esc_like($search) . '%');
}

function cbdc_as_build_where($search, $status)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    if ('all' !== $status && in_array($status, cbdc_as_allowed_statuses(), true)) {
        $parts[] = 'a.status = %s';
        $params[] = $status;
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_build_where_with_ids($search, array $action_ids)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    if (!empty($action_ids)) {
        $ids = array_values(array_unique(array_map('intval', $action_ids)));
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $parts[] = 'a.action_id IN (' . $placeholders . ')';
        $params = array_merge($params, $ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_build_where_with_hooks($search, array $hooks)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $hooks = cbdc_as_cap_hook_list($hooks);

    if (!empty($hooks)) {
        $placeholders = implode(',', array_fill(0, count($hooks), '%s'));
        $parts[] = 'a.hook IN (' . $placeholders . ')';
        $params = array_merge($params, array_map('strval', $hooks));
    } else {
        $parts[] = '1=0';
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_count_filtered($search, $status, $site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (!cbdc_as_table_exists($site_id)) {
        return 0;
    }

    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'count_filtered_' . $site_id . '_' . sanitize_key((string) $status) . '_' . md5($search);
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $w = cbdc_as_build_where($search, $status);
    $sql = 'SELECT COUNT(*) FROM ' . $table . ' a WHERE ' . $w['sql'];

    $count = empty($w['params'])
        ? (int) $wpdb->get_var($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        : (int) $wpdb->get_var($wpdb->prepare($sql, $w['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

    cbdc_as_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_as_count_unknown_origin($search = '', $site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : 0;

    if ($site_id > 0) {
        return cbdc_as_count_unknown_origin_for_site($search, $site_id);
    }

    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'unknown_total_' . md5($search);
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $total = 0;

    foreach (cbdc_get_as_site_ids() as $sid) {
        cbdc_as_switch($sid);
        $total += cbdc_as_count_unknown_origin_for_site($search, (int) $sid);
        cbdc_as_restore();
    }

    cbdc_as_cache_set($cache_suffix, $total);

    return $total;
}

function cbdc_as_count_unknown_origin_for_site($search, $site_id)
{
    $site_id = (int) $site_id;

    if (!cbdc_as_table_exists($site_id)) {
        return 0;
    }

    $hooks = cbdc_as_collect_unknown_origin_hooks($site_id);

    if (empty($hooks)) {
        return 0;
    }

    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'unknown_count_' . $site_id . '_' . md5($search);
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $chunk_size = max(1, (int) apply_filters('cbdc_as_hooks_chunk', CBDC_AS_HOOKS_CHUNK));
    $count = 0;

    foreach (array_chunk($hooks, $chunk_size) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $params = array_map('strval', $chunk);
        $sql = 'SELECT COUNT(*) FROM ' . $table . ' a WHERE a.hook IN (' . $placeholders . ')';

        if ('' !== $search) {
            $sql .= ' AND a.hook LIKE %s';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }

        $count += (int) $wpdb->get_var($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
    }

    cbdc_as_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_as_get_deletable_size_bytes($site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : 0;

    if ($site_id > 0) {
        return cbdc_as_get_deletable_size_bytes_for_site($site_id);
    }

    $cached = cbdc_as_cache_get('deletable_size_total');

    if (false !== $cached) {
        return (int) $cached;
    }

    $total = 0;

    foreach (cbdc_get_as_site_ids() as $sid) {
        cbdc_as_switch($sid);
        $total += cbdc_as_get_deletable_size_bytes_for_site((int) $sid);
        cbdc_as_restore();
    }

    cbdc_as_cache_set('deletable_size_total', $total);

    return $total;
}

function cbdc_as_get_deletable_size_bytes_for_site($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'deletable_size_' . $site_id;
    $cached = cbdc_as_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    if (!cbdc_as_table_exists($site_id)) {
        return 0;
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $statuses = ['complete', 'failed', 'canceled'];
    $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

    $total = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COALESCE(SUM(LENGTH(hook) + LENGTH(COALESCE(args,'')) + LENGTH(COALESCE(schedule,''))), 0)
			 FROM " .
                $table .
                ' WHERE status IN (' .
                $placeholders .
                ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $statuses
        )
    );

    cbdc_as_cache_set($cache_suffix, $total);

    return $total;
}

function cbdc_as_select_columns()
{
    return "a.action_id,
			a.hook,
			a.status,
			a.scheduled_date_gmt,
			a.schedule,
			a.args,
			a.last_attempt_gmt,
			COALESCE(g.slug, '') AS `group`";
}

function cbdc_as_fetch_page($limit, $offset, $orderby, $order, $search, $status, $site_id = 0)
{
    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where($search, $status);
    $params = array_merge($w['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql = $wpdb->prepare(
        'SELECT ' .
            cbdc_as_select_columns() .
            ' FROM ' .
            $table .
            ' a LEFT JOIN ' .
            $groups_table .
            ' g ON g.group_id = a.group_id
		 WHERE ' .
            $w['sql'] .
            ' ORDER BY ' .
            $orderby_sql .
            ' ' .
            $order_sql .
            ', a.action_id ASC
		 LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $params
    );

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);
    $wpdb->flush();

    return $rows;
}

function cbdc_as_fetch_page_by_ids($limit, $offset, $orderby, $order, array $action_ids, $search = '', $site_id = 0)
{
    if (empty($action_ids)) {
        return [];
    }

    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where_with_ids($search, $action_ids);
    $params = array_merge($w['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql = $wpdb->prepare(
        'SELECT ' .
            cbdc_as_select_columns() .
            ' FROM ' .
            $table .
            ' a LEFT JOIN ' .
            $groups_table .
            ' g ON g.group_id = a.group_id
		 WHERE ' .
            $w['sql'] .
            ' ORDER BY ' .
            $orderby_sql .
            ' ' .
            $order_sql .
            ', a.action_id ASC
		 LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $params
    );

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);
    $wpdb->flush();

    return $rows;
}

function cbdc_as_fetch_page_by_hooks($limit, $offset, $orderby, $order, array $hooks, $search = '', $site_id = 0)
{
    if (empty($hooks)) {
        return [];
    }

    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where_with_hooks($search, $hooks);
    $params = array_merge($w['params'], [max(1, (int) $limit), max(0, (int) $offset)]);

    $sql = $wpdb->prepare(
        'SELECT ' .
            cbdc_as_select_columns() .
            ' FROM ' .
            $table .
            ' a LEFT JOIN ' .
            $groups_table .
            ' g ON g.group_id = a.group_id
		 WHERE ' .
            $w['sql'] .
            ' ORDER BY ' .
            $orderby_sql .
            ' ' .
            $order_sql .
            ', a.action_id ASC
		 LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $params
    );

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);
    $wpdb->flush();

    return $rows;
}

function cbdc_as_fetch_ids_by_status($status, $limit, $offset, $site_id = 0)
{
    if (!in_array($status, cbdc_as_allowed_statuses(), true)) {
        return [];
    }

    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();

    $ids = $wpdb->get_col(
        $wpdb->prepare(
            'SELECT action_id FROM ' . $table . ' WHERE status = %s ORDER BY action_id ASC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            $status,
            max(1, (int) $limit),
            max(0, (int) $offset)
        )
    );

    $wpdb->flush();

    return array_values(array_map('intval', (array) $ids));
}

function cbdc_collect_as_ids_by_status($status)
{
    if (!in_array($status, cbdc_as_allowed_statuses(), true)) {
        return [];
    }

    if (cbdc_as_is_protected_status($status)) {
        return [];
    }

    $max = (int) apply_filters('cbdc_as_max_ids_per_operation', CBDC_AS_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $chunk = max(1, (int) CBDC_AS_DB_CHUNK);
    $collected = [];

    foreach (cbdc_get_as_site_ids() as $site_id) {
        if (count($collected) >= $budget) {
            break;
        }

        cbdc_as_switch($site_id);

        $offset = 0;

        while (count($collected) < $budget) {
            $take = (int) min($chunk, $budget - count($collected));
            $ids = cbdc_as_fetch_ids_by_status($status, $take, $offset, (int) $site_id);

            if (empty($ids)) {
                break;
            }

            foreach ($ids as $id) {
                $collected[] = ['action_id' => (int) $id, 'site_id' => (int) $site_id];
            }

            if (count($ids) < $take) {
                break;
            }

            $offset += $take;
        }

        cbdc_as_restore();
    }

    return $collected;
}

function cbdc_as_parse_frequency($schedule_serialized)
{
    if (empty($schedule_serialized)) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    $schedule = maybe_unserialize($schedule_serialized);

    if (!is_object($schedule) && !is_array($schedule)) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    if (is_object($schedule)) {
        $class = get_class($schedule);

        if (false !== stripos($class, 'Cron')) {
            $expr = '';

            foreach (['cron_expression', 'cron_schedule', 'expression'] as $prop) {
                if (isset($schedule->{$prop})) {
                    $expr = (string) $schedule->{$prop};
                    break;
                }
            }

            return $expr
                ? sprintf(
                    /* translators: %s: cron expression string */
                    __('Cron: %s', 'codingbunny-database-cleaner'),
                    $expr
                )
                : __('Cron', 'codingbunny-database-cleaner');
        }

        if (false !== stripos($class, 'Interval') || false !== stripos($class, 'Recurring')) {
            $interval = null;

            foreach (['interval_in_seconds', 'interval', 'recurrence'] as $prop) {
                if (isset($schedule->{$prop})) {
                    $interval = (int) $schedule->{$prop};
                    break;
                }
            }

            if (null !== $interval && $interval > 0) {
                return cbdc_as_humanise_seconds($interval);
            }
        }
    }

    return __('Once', 'codingbunny-database-cleaner');
}

function cbdc_as_humanise_seconds($seconds)
{
    $seconds = (int) $seconds;

    if ($seconds <= 0) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    $minute = 60;
    $hour = 3600;
    $day = 86400;
    $week = 604800;

    if (0 === $seconds % $week) {
        $n = $seconds / $week;
        return sprintf(
            /* translators: %d: number of weeks */
            _n('Every %d week', 'Every %d weeks', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }

    if (0 === $seconds % $day) {
        $n = $seconds / $day;
        return sprintf(
            /* translators: %d: number of days */
            _n('Every %d day', 'Every %d days', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }

    if (0 === $seconds % $hour) {
        $n = $seconds / $hour;
        return sprintf(
            /* translators: %d: number of hours */
            _n('Every %d hour', 'Every %d hours', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }

    if (0 === $seconds % $minute) {
        $n = $seconds / $minute;
        return sprintf(
            /* translators: %d: number of minutes */
            _n('Every %d minute', 'Every %d minutes', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }

    return sprintf(
        /* translators: %d: number of seconds */
        __('Every %d seconds', 'codingbunny-database-cleaner'),
        $seconds
    );
}

function cbdc_as_enrich_rows(array $raw_rows, $site_id = 0)
{
    if (empty($raw_rows)) {
        return [];
    }

    $site_id = $site_id > 0 ? (int) $site_id : (int) get_current_blog_id();
    $enriched = [];
    $date_format = get_option('date_format') . ' ' . get_option('time_format');

    foreach ($raw_rows as $row) {
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $status = isset($row['status']) ? (string) $row['status'] : '';
        $group = isset($row['group']) ? (string) $row['group'] : '';
        $args = isset($row['args']) ? (string) $row['args'] : '';

        if ('' === $hook || $action_id <= 0) {
            continue;
        }

        $next_run_gmt = isset($row['scheduled_date_gmt']) ? (string) $row['scheduled_date_gmt'] : '';
        $next_run_ts = '' !== $next_run_gmt && '0000-00-00 00:00:00' !== $next_run_gmt ? strtotime($next_run_gmt . ' UTC') : 0;
        $next_run_local = $next_run_ts > 0 ? get_date_from_gmt($next_run_gmt, $date_format) : '—';

        $last_attempt_gmt = isset($row['last_attempt_gmt']) ? (string) $row['last_attempt_gmt'] : '';
        $last_attempt_local = '';

        if ('' !== $last_attempt_gmt && '0000-00-00 00:00:00' !== $last_attempt_gmt) {
            $last_attempt_local = get_date_from_gmt($last_attempt_gmt, $date_format);
        }

        $frequency = cbdc_as_parse_frequency(isset($row['schedule']) ? $row['schedule'] : '');
        $oc = cbdc_as_resolve_origin($hook);

        $enriched[] = [
            'action_id' => $action_id,
            'hook' => $hook,
            'status' => $status,
            'next_run' => $next_run_local,
            'next_run_ts' => $next_run_ts,
            'last_attempt' => $last_attempt_local,
            'frequency' => $frequency,
            'group' => $group,
            'args' => $args,
            'size_bytes' => strlen($hook) + strlen($args) + strlen(isset($row['schedule']) ? (string) $row['schedule'] : ''),
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
            'protected' => cbdc_as_is_protected_status($status) ? 1 : 0,
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_as_summary()
{
    $cached = cbdc_as_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['total'])) {
        return $cached;
    }

    $by_status = array_fill_keys(cbdc_as_allowed_statuses(), 0);

    foreach (cbdc_get_as_site_ids() as $site_id) {
        cbdc_as_switch($site_id);

        foreach (cbdc_as_count_all_by_status((int) $site_id) as $status => $count) {
            $by_status[$status] += (int) $count;
        }

        cbdc_as_restore();
    }

    $summary = array_merge(['total' => array_sum($by_status), 'count' => array_sum($by_status)], $by_status);

    cbdc_as_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_as_count()
{
    $s = cbdc_get_as_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_as_top_offender()
{
    $cached = cbdc_as_cache_get('top_offender');

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $totals = [];

    foreach (cbdc_get_as_site_ids() as $site_id) {
        cbdc_as_switch($site_id);

        if (cbdc_as_table_exists((int) $site_id)) {
            global $wpdb;

            $table = cbdc_as_get_table();
            $rows = $wpdb->get_results(
                'SELECT hook, COUNT(*) AS cnt FROM ' . $table . ' GROUP BY hook ORDER BY cnt DESC LIMIT 25', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                ARRAY_A
            );

            foreach ((array) $rows as $row) {
                $hook = isset($row['hook']) ? (string) $row['hook'] : '';

                if ('' === $hook) {
                    continue;
                }

                $oc = cbdc_as_resolve_origin($hook);
                $label = 'Unknown' !== $oc['origin'] ? (string) $oc['origin'] : $hook;

                if (!isset($totals[$label])) {
                    $totals[$label] = 0;
                }

                $totals[$label] += (int) $row['cnt'];
            }

            $wpdb->flush();
        }

        cbdc_as_restore();
    }

    if (empty($totals)) {
        $offender = ['label' => '', 'count' => 0];
        cbdc_as_cache_set('top_offender', $offender);

        return $offender;
    }

    arsort($totals);
    $label = (string) key($totals);

    $offender = ['label' => $label, 'count' => (int) $totals[$label]];

    cbdc_as_cache_set('top_offender', $offender);

    return $offender;
}

function cbdc_as_filter_protected_ids($site_id, array $action_ids)
{
    if (empty($action_ids)) {
        return [];
    }

    $site_id = (int) $site_id;

    if (!cbdc_as_table_exists($site_id)) {
        return [];
    }

    global $wpdb;

    $table = cbdc_as_get_table();
    $protected_statuses = array_map('strval', cbdc_as_protected_statuses());
    $allowed = [];
    $blocked = 0;

    foreach (array_chunk(array_values(array_unique(array_map('intval', $action_ids))), max(1, (int) CBDC_AS_HOOKS_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT action_id, status FROM ' . $table . ' WHERE action_id IN (' . $placeholders . ')', $chunk), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ARRAY_A
        );

        foreach ((array) $rows as $row) {
            $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;

            if ($action_id <= 0) {
                continue;
            }

            if (in_array(isset($row['status']) ? (string) $row['status'] : '', $protected_statuses, true)) {
                $blocked++;
                cbdc_as_log(sprintf('protected action skipped: %d (status %s)', $action_id, isset($row['status']) ? $row['status'] : ''));
                continue;
            }

            $allowed[] = $action_id;
        }
    }

    $wpdb->flush();

    if ($blocked > 0) {
        cbdc_as_state('protected', (int) cbdc_as_state('protected') + $blocked);
    }

    return $allowed;
}

function cbdc_delete_as_by_ids(array $action_ids)
{
    if (empty($action_ids)) {
        return 0;
    }

    $by_site = [];

    foreach ($action_ids as $entry) {
        if (is_array($entry)) {
            $site = isset($entry['site_id']) ? cbdc_as_resolve_site_id($entry['site_id']) : (int) get_current_blog_id();
            $id = isset($entry['action_id']) ? (int) $entry['action_id'] : 0;
        } else {
            $site = (int) get_current_blog_id();
            $id = (int) $entry;
        }

        if ($site > 0 && $id > 0) {
            $by_site[$site][$id] = true;
        }
    }

    if (empty($by_site)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_as_max_ids_per_operation', CBDC_AS_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $requested = 0;

    foreach ($by_site as $ids) {
        $requested += count($ids);
    }

    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_as_delete_batch', CBDC_AS_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_as_batch_delay', CBDC_AS_BATCH_DELAY));
    $deleted = 0;
    $processed = 0;

    foreach ($by_site as $site_id => $id_map) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_slice(array_keys($id_map), 0, $budget);

        cbdc_as_switch($site_id);

        if (!cbdc_as_table_exists((int) $site_id)) {
            cbdc_as_restore();
            continue;
        }

        $ids = cbdc_as_filter_protected_ids((int) $site_id, $ids);

        if (empty($ids)) {
            cbdc_as_restore();
            continue;
        }

        $budget -= count($ids);
        $processed += count($ids);

        $table = cbdc_as_get_table();
        $chunks = array_chunk($ids, $batch);
        $last = count($chunks) - 1;

        foreach ($chunks as $position => $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $table . ' WHERE action_id IN (' . $placeholders . ')', $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0 && $position < $last) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_as_restore();
    }

    $skipped = $requested - $processed - (int) cbdc_as_state('protected');
    cbdc_as_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($skipped > 0) {
        cbdc_as_log(sprintf('operation capped: %d of %d actions skipped', $skipped, $requested));
    }

    if ($deleted > 0) {
        cbdc_flush_as_cache();
    }

    return $deleted;
}

function cbdc_delete_as_actions(array $action_ids, $status = '')
{
    unset($status);

    return cbdc_delete_as_by_ids($action_ids);
}

function cbdc_as_notice_map()
{
    return [
        'protected_as' => ['notice notice-error', __('That action is running and cannot be deleted while it is in progress.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage scheduled actions for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_as_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_as_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_as_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_as_skipped']) ? absint(wp_unslash($_GET['cbdc_as_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_as_protected']) ? absint(wp_unslash($_GET['cbdc_as_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_as_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of actions that were not processed */
            _n('%s action was skipped because of the per-operation limit.', '%s actions were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of running actions */
            _n('%s action was skipped because it is still running.', '%s actions were skipped because they are still running.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_as_admin_notices');
}

trait CBDC_Admin_ActionScheduler
{
    protected function get_as_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_as_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_as_origin_installed(array $origins, array $row)
    {
        if (isset($row['installed'])) {
            return (bool) $row['installed'];
        }

        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }

        $hook = isset($row['hook']) ? (string) $row['hook'] : '';

        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'actionscheduler', 'origins_matched' => $origins])) {
                return true;
            }
        }

        return false;
    }

    protected function is_as_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_as_row_protected(array $row)
    {
        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_as_is_protected_status(isset($row['status']) ? $row['status'] : '');
    }

    protected function is_as_row_deletable(array $origins, array $row)
    {
        if ($this->is_as_row_protected($row)) {
            return false;
        }

        $status = isset($row['status']) ? (string) $row['status'] : '';

        if (in_array($status, ['complete', 'failed', 'canceled'], true)) {
            return true;
        }

        if ($this->is_any_as_origin_installed($origins, $row)) {
            return false;
        }

        foreach ($origins as $o) {
            foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
                if (0 === strcasecmp(trim((string) $o), $reserved)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function resolve_as_site_ids($site_id_filter = 'all')
    {
        $site_ids = cbdc_get_as_site_ids();

        if ('all' === (string) $site_id_filter) {
            return $site_ids;
        }

        $sid = cbdc_as_resolve_site_id($site_id_filter);

        return $sid > 0 && in_array($sid, $site_ids, true) ? [$sid] : $site_ids;
    }

    protected function get_as_site_count($site_id, $filter, $search = '')
    {
        $site_id = (int) $site_id;
        $cache_suffix = 'sitecount_' . $site_id . '_' . sanitize_key((string) $filter) . '_' . md5((string) $search);
        $cached = cbdc_as_cache_get($cache_suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        cbdc_as_switch($site_id);

        if ('unknown' === $filter) {
            $count = cbdc_as_count_unknown_origin_for_site($search, $site_id);
        } else {
            $count = cbdc_as_count_filtered($search, $filter, $site_id);
        }

        cbdc_as_restore();

        cbdc_as_cache_set($cache_suffix, $count);

        return $count;
    }

    protected function get_as_tab_counts($search = '', $site_id_filter = 'all')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . $search);
        $cached = cbdc_as_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $keys = array_merge(['all'], cbdc_as_allowed_statuses(), ['unknown']);
        $counts = array_fill_keys($keys, 0);

        foreach ($this->resolve_as_site_ids($site_id_filter) as $site_id) {
            foreach ($keys as $key) {
                $counts[$key] += $this->get_as_site_count($site_id, $key, $search);
            }
        }

        cbdc_as_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_as_collect_limit()
    {
        $max = (int) apply_filters('cbdc_as_max_ids_per_operation', CBDC_AS_MAX_IDS_PER_OPERATION);
        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function fetch_as_raw_page($site_id, $filter, $search, $orderby, $order, $offset, $limit)
    {
        if ('unknown' === $filter) {
            return cbdc_as_fetch_page_by_hooks($limit, $offset, $orderby, $order, cbdc_as_collect_unknown_origin_hooks($site_id), $search, $site_id);
        }

        return cbdc_as_fetch_page($limit, $offset, $orderby, $order, $search, $filter, $site_id);
    }

    protected function get_as_page_rows(array $site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $rows = [];
        $remaining_offset = max(0, (int) $offset);
        $needed = max(1, (int) $per_page);

        foreach ($site_ids as $site_id) {
            if ($needed <= 0) {
                break;
            }

            $site_id = (int) $site_id;
            $site_total = $this->get_as_site_count($site_id, $filter, $search);

            if ($site_total <= 0) {
                continue;
            }

            if ($remaining_offset >= $site_total) {
                $remaining_offset -= $site_total;
                continue;
            }

            $take = min($needed, $site_total - $remaining_offset);

            cbdc_as_switch($site_id);
            $raw = $this->fetch_as_raw_page($site_id, $filter, $search, $orderby, $order, $remaining_offset, $take);
            cbdc_as_restore();

            if (empty($raw)) {
                $remaining_offset = 0;
                continue;
            }

            foreach (cbdc_as_enrich_rows($raw, $site_id) as $row) {
                $rows[] = $row;
            }

            $needed -= count($raw);
            $remaining_offset = 0;
        }

        return $rows;
    }

    protected function collect_deletable_as_by_status($status)
    {
        if (!in_array($status, cbdc_as_allowed_statuses(), true) || cbdc_as_is_protected_status($status)) {
            return [];
        }

        $result = [];
        $limit = $this->get_as_collect_limit();
        $chunk = max(1, (int) CBDC_AS_DB_CHUNK);

        foreach (cbdc_get_as_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $site_id = (int) $site_id;

            cbdc_as_switch($site_id);

            $offset = 0;

            while (count($result) < $limit) {
                $take = (int) min($chunk, $limit - count($result));
                $raw = cbdc_as_fetch_page($take, $offset, 'action_id', 'asc', '', $status, $site_id);

                if (empty($raw)) {
                    break;
                }

                foreach (cbdc_as_enrich_rows($raw, $site_id) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

                    if ($this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
                        $result[] = ['action_id' => (int) $row['action_id'], 'site_id' => $site_id];
                    }
                }

                if (count($raw) < $take) {
                    break;
                }

                $offset += $take;
            }

            cbdc_as_restore();
        }

        return $result;
    }

    protected function collect_deletable_as_enhanced()
    {
        $combined = array_merge(
            $this->collect_deletable_as_by_status('complete'),
            $this->collect_deletable_as_by_status('failed'),
            $this->collect_deletable_as_by_status('canceled')
        );

        $seen = [];
        $result = [];

        foreach ($combined as $row) {
            $key = (int) $row['site_id'] . '_' . (int) $row['action_id'];

            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $row;
            }
        }

        return $result;
    }

    protected function filter_deletable_as_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $sid = cbdc_as_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);
                $aid = isset($item['action_id']) ? (int) $item['action_id'] : 0;
            } else {
                $sid = (int) get_current_blog_id();
                $aid = (int) $item;
            }

            if ($sid > 0 && $aid > 0) {
                $by_site[$sid][$aid] = true;
            }
        }

        $allowed_sites = cbdc_get_as_site_ids();
        $allowed = [];

        foreach ($by_site as $site_id => $id_map) {
            if (!in_array((int) $site_id, $allowed_sites, true)) {
                continue;
            }

            cbdc_as_switch((int) $site_id);

            foreach (array_chunk(array_keys($id_map), CBDC_AS_DB_CHUNK) as $chunk) {
                $raw = cbdc_as_fetch_page_by_ids(count($chunk), 0, 'action_id', 'asc', $chunk, '', (int) $site_id);

                foreach (cbdc_as_enrich_rows($raw, (int) $site_id) as $row) {
                    if ($this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
                        $allowed[] = ['action_id' => (int) $row['action_id'], 'site_id' => (int) $row['site_id']];
                    }
                }
            }

            cbdc_as_restore();
        }

        return $allowed;
    }

    protected function find_as_row($action_id, $site_id = null)
    {
        $action_id = (int) $action_id;

        if ($action_id <= 0) {
            return false;
        }

        if (null === $site_id) {
            $target_sites = cbdc_get_as_site_ids();
        } else {
            $resolved = cbdc_as_resolve_site_id($site_id);
            $target_sites = $resolved > 0 ? [$resolved] : [];
        }

        foreach ($target_sites as $sid) {
            cbdc_as_switch((int) $sid);
            $raw = cbdc_as_fetch_page_by_ids(1, 0, 'action_id', 'asc', [$action_id], '', (int) $sid);
            cbdc_as_restore();

            if (empty($raw)) {
                continue;
            }

            $enriched = cbdc_as_enrich_rows($raw, (int) $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options_as()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_as_site_ids();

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

    protected function enqueue_as_inline_script()
    {
        if (wp_script_is('cbdc-as-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-as-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-as-screen');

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
        var screen = document.querySelector(".cbdc-as-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-as");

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

        wp_add_inline_script('cbdc-as-screen', $script);
    }

    protected function print_as_hidden_forms()
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-as-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_as_bulk" />';
        wp_nonce_field('cbdc_delete_as_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-as-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_as_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_action_scheduler_page($filter = 'all', $paged = 1)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        if (!cbdc_as_available()) {
            echo '<div class="notice notice-warning"><p>';
            esc_html_e('Action Scheduler is not available on this site.', 'codingbunny-database-cleaner');
            echo '</p></div>';
            return;
        }

        $sortable_cols = ['hook', 'scheduled_date_gmt', 'schedule', 'status', 'action_id'];
        $allowed_filters = array_merge(['all', 'unknown'], cbdc_as_allowed_statuses());

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'hook';
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'asc';
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'hook';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_as_per_page', CBDC_AS_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved_filter = cbdc_as_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved_filter > 0 ? (string) $resolved_filter : 'all';
        }

        $site_ids = $this->resolve_as_site_ids($site_id_filter);

        $counts = $this->get_as_tab_counts($search, $site_id_filter);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : (isset($counts['all']) ? (int) $counts['all'] : 0);
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_as_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $count_enhanced =
            (isset($counts['complete']) ? (int) $counts['complete'] : 0) +
            (isset($counts['failed']) ? (int) $counts['failed'] : 0) +
            (isset($counts['canceled']) ? (int) $counts['canceled'] : 0);

        $site_opts = $this->get_site_filter_options_as();

        $this->enqueue_as_inline_script();

        echo '<div class="cbdc-as-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Action Scheduler', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is Action Scheduler?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Action Scheduler is a scalable, traceable job queue built on top of WordPress. Plugins like WooCommerce use it to run background tasks such as order processing, email delivery, and data syncing without slowing down page loads.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Over time, completed, failed, and canceled actions accumulate in the actionscheduler_actions table. Thousands of stale rows increase query execution time and inflate your database size. Regularly cleaning up finished actions keeps the queue lean and your site responsive.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('action-scheduler');

        $filter_options = [
            'all' => __('All action scheduler', 'codingbunny-database-cleaner'),
            'complete' => __('Completed', 'codingbunny-database-cleaner'),
            'failed' => __('Failed', 'codingbunny-database-cleaner'),
            'canceled' => __('Canceled', 'codingbunny-database-cleaner'),
            'pending' => __('Pending', 'codingbunny-database-cleaner'),
            'in-progress' => __('In progress', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'action-scheduler',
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
                'tab' => 'action-scheduler',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $filter,
                'cbdc_search' => '' !== $search ? $search : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Action Scheduler', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html($count) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Action Scheduler', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by hook…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-as" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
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
        cbdc_auto_clean_render_select('action-scheduler-complete');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Failed', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-failed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Canceled', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-canceled');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        $this->print_as_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-as" form="cbdc-form-as-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-as-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected actions scheduler', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected actions?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected actions scheduler', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-as-bulk" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_enhanced > 0 ? '' : ' disabled',
            $count_enhanced > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all completed, failed, and canceled actions? This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: total number of completed, failed and canceled actions */
                    __('Delete completed, failed & canceled actions scheduler (%d)', 'codingbunny-database-cleaner'),
                    $count_enhanced
                )
            )
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'action-scheduler', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-as');
        $this->print_sortable_header('action_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        $this->print_sortable_header('hook', __('Hook', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        $this->print_sortable_header('scheduled_date_gmt', __('Next run', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        echo '<th>' . esc_html__('Size', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('status', __('Status', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No scheduled actions found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_as_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'action-scheduler', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_as_row(array $row)
    {
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $status = isset($row['status']) ? (string) $row['status'] : '';
        $next_run = isset($row['next_run']) ? (string) $row['next_run'] : '—';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $origins = $this->resolve_as_origins($row);
        $is_deletable = $this->is_as_row_deletable($origins, $row);

        $allowed_kses = ['span' => ['class' => []], 'br' => []];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-as" name="items[]" value="' . esc_attr($site_id . '|' . $action_id) . '" form="cbdc-form-as-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($action_id) . '</td>';

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="as_args" data-key="' .
            esc_attr($hook) .
            '" data-id="' .
            esc_attr((string) $action_id) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($hook) .
            '</a></td>';

        echo '<td>' . esc_html($next_run) . '</td>';
        echo '<td>' . esc_html($size_bytes > 0 ? (function_exists('cbdc_format_size') ? cbdc_format_size($size_bytes) : size_format($size_bytes, 0)) : '—') . '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = $this->is_any_as_origin_installed($origins, $row);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'actionscheduler', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';
        echo '<td>' . wp_kses($this->render_as_status_badge($status), ['span' => ['class' => []]]) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html($site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-as-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_as_action_url('cbdc_delete_as_single', ['action_id' => $action_id, 'site_id' => $site_id])),
                esc_attr__('Confirm deletion of this scheduled action?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function render_as_status_badge($status)
    {
        $map = [
            'complete' => ['class' => 'cbdc-status-used', 'label' => __('Completed', 'codingbunny-database-cleaner')],
            'failed' => ['class' => 'cbdc-status-orphaned', 'label' => __('Failed', 'codingbunny-database-cleaner')],
            'canceled' => ['class' => 'cbdc-status-unused', 'label' => __('Canceled', 'codingbunny-database-cleaner')],
            'pending' => ['class' => 'cbdc-status-unknown', 'label' => __('Pending', 'codingbunny-database-cleaner')],
            'in-progress' => ['class' => 'cbdc-status-in-progress', 'label' => __('In progress', 'codingbunny-database-cleaner')],
        ];

        if (isset($map[$status])) {
            return '<span class="cbdc-status-badge ' . esc_attr($map[$status]['class']) . '">' . esc_html($map[$status]['label']) . '</span>';
        }

        return '<span class="cbdc-status-badge">' . esc_html(ucfirst((string) $status)) . '</span>';
    }

    protected function redirect_as_result($notice, $as_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'action-scheduler'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $as_notice) {
            $args['cbdc_as_notice'] = $as_notice;
        }

        $skipped = (int) cbdc_as_state('skipped');
        $protected = (int) cbdc_as_state('protected');

        if ($skipped > 0) {
            $args['cbdc_as_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_as_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_as_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'invalid_request'));
        exit();
    }

    protected function parse_posted_as_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                continue;
            }

            $action_id = absint(substr($value, $separator + 1));

            if ($action_id <= 0) {
                continue;
            }

            $items[] = [
                'action_id' => $action_id,
                'site_id' => absint(substr($value, 0, $separator)),
            ];
        }

        return $items;
    }

    public function handle_delete_as_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_as_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_as_invalid();
        }

        if ('delete_enhanced' === $bulk_action) {
            $to_delete = $this->collect_deletable_as_enhanced();
        } else {
            $to_delete = $this->filter_deletable_as_ids($this->parse_posted_as_items());
        }

        if (empty($to_delete)) {
            $this->redirect_as_invalid();
        }

        cbdc_delete_as_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_as_result('as_deleted');
    }

    public function handle_delete_as_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_as_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $action_id = isset($_REQUEST['action_id']) ? absint(wp_unslash($_REQUEST['action_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($action_id <= 0) {
            $this->redirect_as_invalid();
        }

        if ($site_id > 0 && cbdc_as_resolve_site_id($site_id) <= 0) {
            $this->redirect_as_result('', 'site_denied');
        }

        $row = $this->find_as_row($action_id, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_as_invalid();
        }

        if (!$this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
            $this->redirect_as_result('', 'protected_as');
        }

        cbdc_delete_as_by_ids([['action_id' => $action_id, 'site_id' => (int) $row['site_id']]]);
        $this->flush_all_caches();

        $this->redirect_as_result('as_deleted');
    }
}