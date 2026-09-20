<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_OE_DB_CHUNK') || define('CBDC_OE_DB_CHUNK', 1000);
defined('CBDC_OE_CACHE_TTL') || define('CBDC_OE_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_OE_COUNTS_CACHE_TTL') || define('CBDC_OE_COUNTS_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_OE_CACHE_MAX_BYTES') || define('CBDC_OE_CACHE_MAX_BYTES', 1048576);
defined('CBDC_OE_DELETE_BATCH') || define('CBDC_OE_DELETE_BATCH', 200);
defined('CBDC_OE_LOOKUP_CHUNK') || define('CBDC_OE_LOOKUP_CHUNK', 500);
defined('CBDC_OE_BATCH_DELAY') || define('CBDC_OE_BATCH_DELAY', 0);
defined('CBDC_OE_MAX_IDS_PER_OPERATION') || define('CBDC_OE_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_OE_MAX_ROWS') || define('CBDC_OE_MAX_ROWS', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_OE_CACHE_KEY_PREFIX') || define('CBDC_OE_CACHE_KEY_PREFIX', 'cbdc_oembed_');
defined('CBDC_OE_CACHE_VERSION_OPTION') || define('CBDC_OE_CACHE_VERSION_OPTION', 'cbdc_oembed_cache_version');
defined('CBDC_OE_PER_PAGE_DEFAULT') || define('CBDC_OE_PER_PAGE_DEFAULT', 50);
defined('CBDC_OE_META_KEY_PREFIX') || define('CBDC_OE_META_KEY_PREFIX', '_oembed_');
defined('CBDC_OE_TIME_KEY_PREFIX') || define('CBDC_OE_TIME_KEY_PREFIX', '_oembed_time_');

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

function cbdc_oembed_state($key, $value = null)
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

function cbdc_oembed_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC oEmbed] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_oembed_cache_version()
{
    $version = (int) get_site_option(CBDC_OE_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_oembed_bump_cache_version()
{
    update_site_option(CBDC_OE_CACHE_VERSION_OPTION, cbdc_oembed_cache_version() + 1);
}

function cbdc_oembed_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';

    return CBDC_OE_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_oembed_cache_version());
}

function cbdc_oembed_cache_id($suffix)
{
    return cbdc_oembed_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_oembed_cache_get($suffix)
{
    $key = cbdc_oembed_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_OE_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_OE_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_oembed_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_oembed_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_OE_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_oe_cache_max_bytes', CBDC_OE_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_oembed_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_OE_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_oembed_cache()
{
    cbdc_oembed_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_OE_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_oembed_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_oembed_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_oembed_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_oembed_cache_get('site_ids');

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

    cbdc_oembed_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_oembed_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_oembed_site_ids(), true) ? $site_id : 0;
}

function cbdc_oembed_target_site_ids($site_id_filter = 'all')
{
    if ('all' === (string) $site_id_filter || '' === (string) $site_id_filter) {
        return cbdc_get_oembed_site_ids();
    }

    $resolved = cbdc_oembed_resolve_site_id($site_id_filter);

    return $resolved > 0 ? [$resolved] : [];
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

function cbdc_oembed_ttl()
{
    $ttl = (int) apply_filters('cbdc_oembed_ttl', DAY_IN_SECONDS);

    return $ttl > 0 ? $ttl : DAY_IN_SECONDS;
}

function cbdc_oembed_expired_cutoff()
{
    return time() - cbdc_oembed_ttl();
}

function cbdc_oembed_allowed_filters()
{
    return ['all', 'expired'];
}

function cbdc_oembed_key_like()
{
    global $wpdb;

    return $wpdb->esc_like(CBDC_OE_META_KEY_PREFIX) . '%';
}

function cbdc_oembed_time_like()
{
    global $wpdb;

    return $wpdb->esc_like(CBDC_OE_TIME_KEY_PREFIX) . '%';
}

function cbdc_oembed_run_var($sql, array $params)
{
    global $wpdb;

    return $wpdb->get_var(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_oembed_run_col($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_col(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_oembed_run_results($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_results(empty($params) ? $sql : $wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_oembed_from_clause($filter = 'all')
{
    global $wpdb;

    if ('expired' === (string) $filter) {
        return ' FROM ' . $wpdb->postmeta . ' pm INNER JOIN ' . $wpdb->postmeta . " t ON t.post_id = pm.post_id AND t.meta_key = CONCAT('" . CBDC_OE_TIME_KEY_PREFIX . "', SUBSTRING(pm.meta_key, " . (strlen(CBDC_OE_META_KEY_PREFIX) + 1) . '))';
    }

    return ' FROM ' . $wpdb->postmeta . ' pm';
}

function cbdc_oembed_build_where($search)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $parts[] = 'pm.meta_key LIKE %s';
    $params[] = cbdc_oembed_key_like();

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'pm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_oembed_build_where_with_ids($search, array $meta_ids)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $parts[] = 'pm.meta_key LIKE %s';
    $params[] = cbdc_oembed_key_like();

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'pm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (!empty($meta_ids)) {
        $placeholders = implode(', ', array_fill(0, count($meta_ids), '%d'));
        $parts[] = 'pm.meta_id IN ( ' . $placeholders . ' )';
        $params = array_merge($params, $meta_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_oembed_filter_where($filter, $search = '')
{
    $where = cbdc_oembed_build_where($search);

    if ('expired' !== (string) $filter) {
        return $where;
    }

    $where['sql'] .= ' AND pm.meta_key NOT LIKE %s AND CAST(t.meta_value AS UNSIGNED) < %d';
    $where['params'][] = cbdc_oembed_time_like();
    $where['params'][] = cbdc_oembed_expired_cutoff();

    return $where;
}

function cbdc_oembed_count_raw($site_id)
{
    $site_id = (int) $site_id;
    $suffix = 'count_raw_' . $site_id;

    $cached = cbdc_oembed_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_oembed_switch($site_id);
    $count = (int) cbdc_oembed_run_var('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_key LIKE %s', [cbdc_oembed_key_like()]);
    cbdc_oembed_restore();

    cbdc_oembed_cache_set($suffix, $count, CBDC_OE_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_oembed_count_site($site_id, $filter = 'all', $search = '')
{
    $site_id = (int) $site_id;
    $filter = (string) $filter;
    $search = sanitize_text_field((string) $search);

    if ('all' === $filter && '' === $search) {
        return cbdc_oembed_count_raw($site_id);
    }

    $suffix = 'count_' . $site_id . '_' . md5($filter . '|' . $search);
    $cached = cbdc_oembed_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $where = cbdc_oembed_filter_where($filter, $search);

    cbdc_oembed_switch($site_id);
    $count = (int) cbdc_oembed_run_var('SELECT COUNT(*)' . cbdc_oembed_from_clause($filter) . ' WHERE ' . $where['sql'], $where['params']);
    cbdc_oembed_restore();

    cbdc_oembed_cache_set($suffix, $count, CBDC_OE_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_oembed_count_filtered($site_id, $search, $filter)
{
    return cbdc_oembed_count_site($site_id, $filter, $search);
}

function cbdc_oembed_orderby_sql($orderby)
{
    $map = [
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        'meta_key' => 'pm.meta_key',
        'post_id' => 'pm.post_id',
        'meta_id' => 'pm.meta_id',
        'size_bytes' => 'val_len',
        'site_id' => 'pm.meta_id',
    ];

    return isset($map[$orderby]) ? $map[$orderby] : 'pm.meta_key';
}

function cbdc_oembed_select_columns()
{
    return 'SELECT pm.meta_id, pm.post_id, pm.meta_key, LENGTH(pm.meta_value) AS val_len';
}

function cbdc_oembed_get_meta_ids($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $suffix = 'meta_ids_' . $site_id . '_' . md5($search);

    $cached = cbdc_oembed_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $limit = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);
    $limit = $limit > 0 ? $limit : CBDC_OE_MAX_IDS_PER_OPERATION;

    $where = cbdc_oembed_build_where($search);

    cbdc_oembed_switch($site_id);

    $ids = array_map(
        'intval',
        cbdc_oembed_run_col(
            'SELECT pm.meta_id' . cbdc_oembed_from_clause('all') . ' WHERE ' . $where['sql'] . ' ORDER BY pm.meta_id ASC LIMIT %d',
            array_merge($where['params'], [$limit])
        )
    );

    cbdc_oembed_restore();

    if (count($ids) >= $limit) {
        cbdc_oembed_log(sprintf('meta id list truncated at %d for site %d, use cbdc_oembed_count_raw() for the real total', $limit, $site_id));
    }

    cbdc_oembed_cache_set($suffix, $ids);

    return $ids;
}

function cbdc_oembed_get_ttl_expired_ids($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $suffix = 'expired_ids_' . $site_id . '_' . md5($search);

    $cached = cbdc_oembed_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $limit = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);
    $limit = $limit > 0 ? $limit : CBDC_OE_MAX_IDS_PER_OPERATION;

    $where = cbdc_oembed_filter_where('expired', $search);

    cbdc_oembed_switch($site_id);

    $ids = array_map(
        'intval',
        cbdc_oembed_run_col(
            'SELECT pm.meta_id' . cbdc_oembed_from_clause('expired') . ' WHERE ' . $where['sql'] . ' ORDER BY pm.meta_id ASC LIMIT %d',
            array_merge($where['params'], [$limit])
        )
    );

    cbdc_oembed_restore();

    if (count($ids) >= $limit) {
        cbdc_oembed_log(sprintf('expired id list truncated at %d for site %d, use cbdc_oembed_count_site() for the real total', $limit, $site_id));
    }

    cbdc_oembed_cache_set($suffix, $ids);

    return $ids;
}

function cbdc_oembed_fetch_page($site_id, $limit, $offset, $orderby, $order, $search, $filter)
{
    $site_id = (int) $site_id;
    $limit = max(0, (int) $limit);
    $offset = max(0, (int) $offset);

    if ($limit <= 0) {
        return [];
    }

    $where = cbdc_oembed_filter_where($filter, $search);
    $column = cbdc_oembed_orderby_sql($orderby);
    $direction = 'desc' === strtolower((string) $order) ? 'DESC' : 'ASC';

    $sql =
        cbdc_oembed_select_columns() .
        cbdc_oembed_from_clause($filter) .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $column .
        ' ' .
        $direction .
        ', pm.meta_id ' .
        $direction .
        ' LIMIT %d OFFSET %d';

    cbdc_oembed_switch($site_id);
    $rows = cbdc_oembed_run_results($sql, array_merge($where['params'], [$limit, $offset]));
    cbdc_oembed_restore();

    return $rows;
}

function cbdc_oembed_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (empty($meta_ids)) {
        return [];
    }

    $where = cbdc_oembed_build_where_with_ids($search, $meta_ids);
    $column = cbdc_oembed_orderby_sql($orderby);
    $direction = 'desc' === strtolower((string) $order) ? 'DESC' : 'ASC';

    $sql =
        cbdc_oembed_select_columns() .
        cbdc_oembed_from_clause('all') .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $column .
        ' ' .
        $direction .
        ', pm.meta_id ' .
        $direction .
        ' LIMIT %d OFFSET %d';

    cbdc_oembed_switch($site_id);
    $rows = cbdc_oembed_run_results($sql, array_merge($where['params'], [max(1, (int) $limit), max(0, (int) $offset)]));
    cbdc_oembed_restore();

    return $rows;
}

function cbdc_oembed_count_by_ids($site_id, array $meta_ids, $search = '')
{
    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (empty($meta_ids)) {
        return 0;
    }

    global $wpdb;

    $chunk_size = max(1, (int) apply_filters('cbdc_oe_lookup_chunk', CBDC_OE_LOOKUP_CHUNK));

    cbdc_oembed_switch($site_id);

    $count = 0;

    foreach (array_chunk($meta_ids, $chunk_size) as $chunk) {
        $where = cbdc_oembed_build_where_with_ids($search, $chunk);
        $count += (int) cbdc_oembed_run_var('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' pm WHERE ' . $where['sql'], $where['params']);
    }

    cbdc_oembed_restore();

    return $count;
}

function cbdc_oembed_enrich_rows(array $raw_rows, $site_id, array $expired_id_map = [])
{
    $enriched = [];
    $site_id = (int) $site_id;
    $time_prefix_len = strlen(CBDC_OE_TIME_KEY_PREFIX);

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        $enriched[] = [
            'meta_id' => $meta_id,
            'post_id' => isset($row['post_id']) ? (int) $row['post_id'] : 0,
            'meta_key' => $meta_key,
            'size_bytes' => isset($row['val_len']) ? (int) $row['val_len'] : 0,
            'is_timestamp' => 0 === strncmp($meta_key, CBDC_OE_TIME_KEY_PREFIX, $time_prefix_len) ? 1 : 0,
            'expired' => isset($expired_id_map[$meta_id]) ? 1 : 0,
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_oembed_counts($site_id_filter = 'all')
{
    $counts = ['all' => 0, 'expired' => 0];

    foreach (cbdc_oembed_target_site_ids($site_id_filter) as $site_id) {
        $counts['all'] += cbdc_oembed_count_site($site_id, 'all', '');
        $counts['expired'] += cbdc_oembed_count_site($site_id, 'expired', '');
    }

    return $counts;
}

function cbdc_get_oembed_page(array $args = [])
{
    $defaults = [
        'filter' => 'all',
        'search' => '',
        'orderby' => 'meta_key',
        'order' => 'asc',
        'paged' => 1,
        'per_page' => CBDC_OE_PER_PAGE_DEFAULT,
        'site_id_filter' => 'all',
    ];

    $args = array_merge($defaults, $args);

    $filter = in_array((string) $args['filter'], cbdc_oembed_allowed_filters(), true) ? (string) $args['filter'] : 'all';
    $search = sanitize_text_field((string) $args['search']);
    $per_page = max(1, (int) $args['per_page']);
    $paged = max(1, (int) $args['paged']);

    $sites = cbdc_oembed_target_site_ids($args['site_id_filter']);

    $per_site = [];
    $total = 0;

    foreach ($sites as $site_id) {
        $count = cbdc_oembed_count_site($site_id, $filter, $search);
        $per_site[$site_id] = $count;
        $total += $count;
    }

    $pages = max(1, (int) ceil($total / $per_page));
    $paged = min($paged, $pages);

    $offset = ($paged - 1) * $per_page;
    $rows = [];

    foreach ($sites as $site_id) {
        if (count($rows) >= $per_page) {
            break;
        }

        $count = isset($per_site[$site_id]) ? (int) $per_site[$site_id] : 0;

        if ($count <= 0) {
            continue;
        }

        if ($offset >= $count) {
            $offset -= $count;
            continue;
        }

        $need = $per_page - count($rows);
        $raw = cbdc_oembed_fetch_page($site_id, $need, $offset, $args['orderby'], $args['order'], $search, $filter);

        $map = [];

        if ('expired' === $filter) {
            foreach ($raw as $r) {
                $map[(int) $r['meta_id']] = true;
            }
        }

        foreach (cbdc_oembed_enrich_rows($raw, $site_id, $map) as $row) {
            $rows[] = $row;
        }

        $offset = 0;
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'pages' => $pages,
        'paged' => $paged,
        'per_page' => $per_page,
    ];
}

function cbdc_get_oembed_summary()
{
    $cached = cbdc_oembed_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['expired'])) {
        return $cached;
    }

    $counts = cbdc_get_oembed_counts('all');

    $summary = [
        'total' => (int) $counts['all'],
        'count' => (int) $counts['all'],
        'expired' => (int) $counts['expired'],
    ];

    cbdc_oembed_cache_set('summary', $summary, CBDC_OE_COUNTS_CACHE_TTL);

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
    $limit = (int) apply_filters('cbdc_oe_max_rows', CBDC_OE_MAX_ROWS);
    $limit = $limit > 0 ? $limit : CBDC_OE_MAX_ROWS;

    foreach (cbdc_get_oembed_site_ids() as $site_id) {
        if (count($all) >= $limit) {
            break;
        }

        $total = cbdc_oembed_count_raw($site_id);
        $offset = 0;

        while ($offset < $total && count($all) < $limit) {
            $take = (int) min(CBDC_OE_DB_CHUNK, $limit - count($all));
            $raw = cbdc_oembed_fetch_page($site_id, $take, $offset, 'meta_id', 'asc', '', 'all');

            if (empty($raw)) {
                break;
            }

            foreach (cbdc_oembed_enrich_rows($raw, $site_id) as $row) {
                $all[] = $row;
            }

            $offset += $take;
        }
    }

    return $all;
}

function cbdc_oembed_expand_pairs($site_id, array $meta_ids)
{
    global $wpdb;

    $meta_ids = array_values(array_unique(array_filter(array_map('absint', $meta_ids))));

    if (empty($meta_ids) || !apply_filters('cbdc_oembed_delete_pairs', true)) {
        return $meta_ids;
    }

    $chunk_size = max(1, (int) apply_filters('cbdc_oe_lookup_chunk', CBDC_OE_LOOKUP_CHUNK));
    $time_prefix_len = strlen(CBDC_OE_TIME_KEY_PREFIX);
    $key_prefix_len = strlen(CBDC_OE_META_KEY_PREFIX);

    $out = [];

    foreach ($meta_ids as $id) {
        $out[$id] = $id;
    }

    foreach (array_chunk($meta_ids, $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        $rows = cbdc_oembed_run_results(
            'SELECT pm.meta_id, pm.post_id, pm.meta_key FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_id IN ( ' . $placeholders . ' ) AND pm.meta_key LIKE %s',
            array_merge($chunk, [cbdc_oembed_key_like()])
        );

        $wanted = [];

        foreach ($rows as $row) {
            $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
            $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;

            if ('' === $key || $post_id <= 0) {
                continue;
            }

            if (0 === strncmp($key, CBDC_OE_TIME_KEY_PREFIX, $time_prefix_len)) {
                $twin = CBDC_OE_META_KEY_PREFIX . substr($key, $time_prefix_len);
            } else {
                $twin = CBDC_OE_TIME_KEY_PREFIX . substr($key, $key_prefix_len);
            }

            $wanted[] = ['post_id' => $post_id, 'meta_key' => $twin];
        }

        foreach (array_chunk($wanted, $chunk_size) as $pairs) {
            if (empty($pairs)) {
                continue;
            }

            $tuples = implode(', ', array_fill(0, count($pairs), '( %d, %s )'));
            $params = [];

            foreach ($pairs as $pair) {
                $params[] = $pair['post_id'];
                $params[] = $pair['meta_key'];
            }

            foreach (cbdc_oembed_run_col('SELECT pm.meta_id FROM ' . $wpdb->postmeta . ' pm WHERE ( pm.post_id, pm.meta_key ) IN ( ' . $tuples . ' )', $params) as $twin_id) {
                $twin_id = (int) $twin_id;

                if ($twin_id > 0) {
                    $out[$twin_id] = $twin_id;
                }
            }
        }
    }

    return array_values($out);
}

function cbdc_oembed_filter_deletable_ids($site_id, array $meta_ids)
{
    global $wpdb;

    $meta_ids = array_values(array_unique(array_filter(array_map('absint', $meta_ids))));

    if (empty($meta_ids)) {
        return [];
    }

    $chunk_size = max(1, (int) apply_filters('cbdc_oe_lookup_chunk', CBDC_OE_LOOKUP_CHUNK));

    cbdc_oembed_switch($site_id);

    $allowed = [];

    foreach (array_chunk($meta_ids, $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        foreach (
            cbdc_oembed_run_col(
                'SELECT pm.meta_id FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_id IN ( ' . $placeholders . ' ) AND pm.meta_key LIKE %s',
                array_merge($chunk, [cbdc_oembed_key_like()])
            ) as $id
        ) {
            $allowed[] = (int) $id;
        }
    }

    $allowed = cbdc_oembed_expand_pairs($site_id, $allowed);

    cbdc_oembed_restore();

    return $allowed;
}

function cbdc_oembed_delete_ids_on_site($site_id, array $meta_ids, $budget)
{
    global $wpdb;

    $meta_ids = array_values(array_unique(array_filter(array_map('absint', $meta_ids))));
    $budget = (int) $budget;

    if (empty($meta_ids) || $budget <= 0) {
        return 0;
    }

    $batch = max(1, (int) apply_filters('cbdc_oe_delete_batch', CBDC_OE_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_oe_batch_delay', CBDC_OE_BATCH_DELAY));

    if (count($meta_ids) > $budget) {
        $meta_ids = array_slice($meta_ids, 0, $budget);
    }

    cbdc_oembed_switch($site_id);

    $post_ids = [];
    $deleted = 0;

    $chunks = array_chunk($meta_ids, $batch);
    $last = count($chunks) - 1;

    foreach ($chunks as $position => $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        foreach (
            cbdc_oembed_run_col(
                'SELECT DISTINCT pm.post_id FROM ' . $wpdb->postmeta . ' pm WHERE pm.meta_id IN ( ' . $placeholders . ' )',
                $chunk
            ) as $pid
        ) {
            $post_ids[(int) $pid] = true;
        }

        $res = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $wpdb->postmeta . ' WHERE meta_id IN ( ' . $placeholders . ' ) AND meta_key LIKE %s', array_merge($chunk, [cbdc_oembed_key_like()])) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        );

        if (false !== $res) {
            $deleted += (int) $res;
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
        }
    }

    foreach (array_keys($post_ids) as $post_id) {
        wp_cache_delete((int) $post_id, 'post_meta');
    }

    cbdc_oembed_restore();

    return $deleted;
}

function cbdc_delete_oembed_by_ids($meta_ids_with_site)
{
    if (empty($meta_ids_with_site)) {
        return 0;
    }

    $by_site = [];
    $requested = 0;

    foreach ((array) $meta_ids_with_site as $row) {
        if (is_array($row) && isset($row['meta_id'])) {
            $site_id = isset($row['site_id']) ? cbdc_oembed_resolve_site_id($row['site_id']) : (int) get_current_blog_id();
            $meta_id = absint($row['meta_id']);
        } else {
            $site_id = (int) get_current_blog_id();
            $meta_id = absint($row);
        }

        if ($site_id <= 0 || $meta_id <= 0) {
            continue;
        }

        $by_site[$site_id][$meta_id] = $meta_id;
        $requested++;
    }

    if (empty($by_site)) {
        cbdc_oembed_state('skipped', 0);
        cbdc_oembed_state('protected', 0);

        return 0;
    }

    $max = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $validate = (bool) apply_filters('cbdc_oe_validate_ids', true);

    $deleted = 0;
    $refused = 0;

    foreach ($by_site as $site_id => $ids) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_values($ids);

        if ($validate) {
            $allowed = cbdc_oembed_filter_deletable_ids($site_id, $ids);
            $refused += max(0, count($ids) - count(array_intersect($ids, $allowed)));
        } else {
            $allowed = $ids;
        }

        if (empty($allowed)) {
            continue;
        }

        $removed = cbdc_oembed_delete_ids_on_site($site_id, $allowed, $budget);

        $deleted += $removed;
        $budget -= $removed;
    }

    cbdc_oembed_state('protected', $refused);

    $skipped = $requested - $deleted - $refused;
    cbdc_oembed_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($deleted > 0) {
        cbdc_flush_oembed_cache();
    }

    return $deleted;
}

function cbdc_oembed_delete_by_filter($filter, $site_id_filter = 'all')
{
    if (!in_array((string) $filter, cbdc_oembed_allowed_filters(), true)) {
        return 0;
    }

    $sites = cbdc_oembed_target_site_ids($site_id_filter);

    if (empty($sites)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $batch = max(1, (int) apply_filters('cbdc_oe_delete_batch', CBDC_OE_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_oe_batch_delay', CBDC_OE_BATCH_DELAY));

    $where = cbdc_oembed_filter_where($filter, '');
    $deleted = 0;

    foreach ($sites as $site_id) {
        if ($budget <= 0) {
            break;
        }

        cbdc_oembed_switch($site_id);

        $sql = 'SELECT pm.meta_id' . cbdc_oembed_from_clause($filter) . ' WHERE ' . $where['sql'] . ' ORDER BY pm.meta_id ASC LIMIT %d';

        while ($budget > 0) {
            $room = 'expired' === $filter ? max(1, (int) floor($budget / 2)) : $budget;
            $take = (int) min($batch, $room);
            $ids = array_map('absint', cbdc_oembed_run_col($sql, array_merge($where['params'], [$take])));
            $ids = array_values(array_filter($ids));

            if (empty($ids)) {
                break;
            }

            $targets = 'expired' === $filter ? cbdc_oembed_expand_pairs($site_id, $ids) : $ids;
            $removed = cbdc_oembed_delete_ids_on_site($site_id, $targets, $budget);

            $deleted += $removed;
            $budget -= $removed;

            if (0 === $removed) {
                cbdc_oembed_log(sprintf('cleanup "%s" made no progress on site %d, aborting', $filter, (int) $site_id));
                break;
            }

            if (count($ids) < $take) {
                break;
            }

            if ($delay > 0) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_oembed_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_oembed_cache();
    }

    return $deleted;
}

function cbdc_oembed_notice_map()
{
    return [
        'not_deletable' => ['notice notice-error', __('That row is not an oEmbed cache entry and was not deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage oEmbed caches for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_oembed_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_oembed_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_oembed_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_oembed_skipped']) ? absint(wp_unslash($_GET['cbdc_oembed_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $refused = isset($_GET['cbdc_oembed_refused']) ? absint(wp_unslash($_GET['cbdc_oembed_refused'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_oembed_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($refused > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of rows that were refused */
            _n('%s row was skipped because it is not an oEmbed cache entry.', '%s rows were skipped because they are not oEmbed cache entries.', $refused, 'codingbunny-database-cleaner'),
            number_format_i18n($refused)
        );
    }

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of rows that were not processed */
            _n('%s row was skipped because of the per-operation limit.', '%s rows were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_oembed_admin_notices');
}

trait CBDC_Admin_OembedCache
{
    protected function get_oembed_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function is_oembed_row_deletable(array $row)
    {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        if ('' === $meta_key) {
            return false;
        }

        return 0 === strncmp($meta_key, CBDC_OE_META_KEY_PREFIX, strlen(CBDC_OE_META_KEY_PREFIX));
    }

    protected function get_oembed_tab_counts($site_id_filter = 'all', $search = '')
    {
        $search = sanitize_text_field((string) $search);

        if ('' === $search) {
            return cbdc_get_oembed_counts($site_id_filter);
        }

        $counts = ['all' => 0, 'expired' => 0];

        foreach (cbdc_oembed_target_site_ids($site_id_filter) as $site_id) {
            $counts['all'] += cbdc_oembed_count_site($site_id, 'all', $search);
            $counts['expired'] += cbdc_oembed_count_site($site_id, 'expired', $search);
        }

        return $counts;
    }

    protected function get_oembed_total_count()
    {
        $counts = cbdc_get_oembed_counts('all');

        return isset($counts['all']) ? (int) $counts['all'] : 0;
    }

    protected function get_expired_oembed_count()
    {
        $counts = cbdc_get_oembed_counts('all');

        return isset($counts['expired']) ? (int) $counts['expired'] : 0;
    }

    protected function get_oembed_collect_limit()
    {
        $max = (int) apply_filters('cbdc_oe_max_ids_per_operation', CBDC_OE_MAX_IDS_PER_OPERATION);

        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function collect_oembed_rows($filter)
    {
        $result = [];
        $limit = $this->get_oembed_collect_limit();

        foreach (cbdc_get_oembed_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $total = cbdc_oembed_count_site($site_id, $filter, '');

            if ($total <= 0) {
                continue;
            }

            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $take = (int) min(CBDC_OE_DB_CHUNK, $limit - count($result));
                $raw = cbdc_oembed_fetch_page($site_id, $take, $offset, 'meta_id', 'asc', '', $filter);

                if (empty($raw)) {
                    break;
                }

                $map = [];

                if ('expired' === $filter) {
                    foreach ($raw as $r) {
                        $map[(int) $r['meta_id']] = true;
                    }
                }

                foreach (cbdc_oembed_enrich_rows($raw, $site_id, $map) as $row) {
                    $result[] = $row;
                }

                $offset += $take;
            }
        }

        return $result;
    }

    protected function collect_all_oembed()
    {
        return $this->collect_oembed_rows('all');
    }

    protected function collect_expired_oembed()
    {
        return $this->collect_oembed_rows('expired');
    }

    protected function find_oembed_row($meta_id, $site_id = null)
    {
        $meta_id = absint($meta_id);

        if ($meta_id <= 0) {
            return false;
        }

        if (null === $site_id || '' === $site_id) {
            $target_sites = cbdc_get_oembed_site_ids();
        } else {
            $resolved = cbdc_oembed_resolve_site_id($site_id);
            $target_sites = $resolved > 0 ? [$resolved] : [];
        }

        foreach ($target_sites as $sid) {
            $raw = cbdc_oembed_fetch_page_by_ids((int) $sid, 1, 0, 'meta_id', 'asc', [$meta_id]);

            if (empty($raw)) {
                continue;
            }

            $enriched = cbdc_oembed_enrich_rows($raw, (int) $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options_oembed()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_oembed_site_ids();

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

    protected function enqueue_oembed_inline_script()
    {
        if (wp_script_is('cbdc-oembed-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-oembed-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-oembed-screen');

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
        var screen = document.querySelector(".cbdc-oembed-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-oembed");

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

        wp_add_inline_script('cbdc-oembed-screen', $script);
    }

    protected function print_oembed_hidden_forms($site_id_filter = 'all')
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-oembed-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_oembed_bulk" />';
        echo '<input type="hidden" name="cbdc_site_id" value="' . esc_attr((string) $site_id_filter) . '" />';
        wp_nonce_field('cbdc_delete_oembed_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-oembed-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_oembed_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_oembed_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'post_id', 'size_bytes', 'site_id', 'meta_id'];
        $allowed_filters = cbdc_oembed_allowed_filters();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'meta_key');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'meta_key';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_oe_per_page', CBDC_OE_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_oembed_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $counts = $this->get_oembed_tab_counts($site_id_filter, $search);
        $site_opts = $this->get_site_filter_options_oembed();

        $page = cbdc_get_oembed_page([
            'filter' => $filter,
            'search' => $search,
            'orderby' => $orderby,
            'order' => $order,
            'paged' => $paged,
            'per_page' => $per_page,
            'site_id_filter' => $site_id_filter,
        ]);

        $page_rows = isset($page['rows']) ? (array) $page['rows'] : [];
        $pages = isset($page['pages']) ? (int) $page['pages'] : 1;
        $paged = isset($page['paged']) ? (int) $page['paged'] : 1;

        $count_all = isset($counts['all']) ? (int) $counts['all'] : 0;
        $count_expired = isset($counts['expired']) ? (int) $counts['expired'] : 0;

        $this->enqueue_oembed_inline_script();

        echo '<div class="cbdc-oembed-screen">';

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

        $site_redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'oembed',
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
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by meta key…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-oembed" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $slabel) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('oembed');
        echo '</label>';
        echo '</div>';

        $this->print_oembed_hidden_forms($site_id_filter);

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-oembed" form="cbdc-form-oembed-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-oembed-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected oEmbed caches', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected oEmbed caches?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected oEmbed caches', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-oembed-bulk" name="cbdc-bulk-action" value="delete_all" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_all > 0 ? '' : ' disabled',
            $count_all > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all oEmbed caches? WordPress will regenerate them as needed. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: total number of oEmbed cache entries */
                    __('Delete all oEmbed caches (%d)', 'codingbunny-database-cleaner'),
                    $count_all
                )
            )
        );

        printf(
            '<button type="submit" form="cbdc-form-oembed-bulk" name="cbdc-bulk-action" value="delete_expired" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_expired > 0 ? '' : ' disabled',
            $count_expired > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete only expired oEmbed caches? This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: number of expired oEmbed cache entries */
                    __('Delete expired oEmbed caches (%d)', 'codingbunny-database-cleaner'),
                    $count_expired
                )
            )
        );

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

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'oembed', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_oembed_row(array $row)
    {
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $is_deletable = $this->is_oembed_row_deletable($row);
        $expired = !empty($row['expired']);

        echo $expired ? '<tr class="cbdc-row-expired">' : '<tr>';

        echo '<td style="text-align:center;">';
        if ($is_deletable) {
            echo '<input type="checkbox" class="cbdc-bulk-check-item-oembed" name="items[]" value="' . esc_attr($site_id . '|' . $meta_id) . '" form="cbdc-form-oembed-bulk" />';
        }
        echo '</td>';

        echo '<td class="cbdc-mono">' . esc_html($meta_key);
        if ($expired) {
            echo ' <span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Expired', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        echo '<td>' . esc_html(number_format_i18n($meta_id)) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($post_id)) . '</td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-oembed-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_oembed_action_url('cbdc_delete_oembed_single', ['meta_id' => $meta_id, 'site_id' => $site_id])),
                esc_attr__('Confirm deletion of this oEmbed cache entry?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function parse_posted_oembed_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $parts = explode('|', $value, 2);

            if (2 !== count($parts)) {
                $meta_id = absint($value);

                if ($meta_id > 0) {
                    $items[] = ['meta_id' => $meta_id, 'site_id' => (int) get_current_blog_id()];
                }

                continue;
            }

            $site_id = absint($parts[0]);
            $meta_id = absint($parts[1]);

            if ($meta_id <= 0) {
                continue;
            }

            $items[] = ['meta_id' => $meta_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()];
        }

        return $items;
    }

    protected function filter_deletable_oembed_items(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $site_id = isset($item['site_id']) ? cbdc_oembed_resolve_site_id($item['site_id']) : 0;
            $meta_id = isset($item['meta_id']) ? absint($item['meta_id']) : 0;

            if ($site_id <= 0 || $meta_id <= 0) {
                continue;
            }

            $by_site[$site_id][$meta_id] = $meta_id;
        }

        $allowed = [];

        foreach ($by_site as $site_id => $ids) {
            foreach (cbdc_oembed_filter_deletable_ids($site_id, array_values($ids)) as $meta_id) {
                $allowed[] = ['meta_id' => (int) $meta_id, 'site_id' => (int) $site_id];
            }
        }

        return $allowed;
    }

    protected function redirect_oembed_result($notice, $oembed_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'oembed'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $oembed_notice) {
            $args['cbdc_oembed_notice'] = $oembed_notice;
        }

        $skipped = (int) cbdc_oembed_state('skipped');
        $refused = (int) cbdc_oembed_state('protected');

        if ($skipped > 0) {
            $args['cbdc_oembed_skipped'] = $skipped;
        }

        if ($refused > 0) {
            $args['cbdc_oembed_refused'] = $refused;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_oembed_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('oembed', 'invalid_request'));
        exit();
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
            $this->redirect_oembed_invalid();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('all' !== $site_id_filter && cbdc_oembed_resolve_site_id($site_id_filter) <= 0) {
            $this->redirect_oembed_result('', 'site_denied');
        }

        $filter_map = ['delete_all' => 'all', 'delete_expired' => 'expired'];

        if (isset($filter_map[$bulk_action])) {
            $deleted = cbdc_oembed_delete_by_filter($filter_map[$bulk_action], $site_id_filter);
            $this->flush_all_caches();

            $this->redirect_oembed_result($deleted > 0 ? 'oembed_deleted' : 'nothing_to_delete');
        }

        $to_delete = $this->filter_deletable_oembed_items($this->parse_posted_oembed_items());

        if (empty($to_delete)) {
            $this->redirect_oembed_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_oembed_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_oembed_result($deleted > 0 ? 'oembed_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_oembed_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_oembed_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $meta_id = isset($_REQUEST['meta_id']) ? absint(wp_unslash($_REQUEST['meta_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($meta_id <= 0) {
            $this->redirect_oembed_invalid();
        }

        if ($site_id > 0 && cbdc_oembed_resolve_site_id($site_id) <= 0) {
            $this->redirect_oembed_result('', 'site_denied');
        }

        $allowed = $this->filter_deletable_oembed_items([
            ['meta_id' => $meta_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()],
        ]);

        if (empty($allowed)) {
            $this->redirect_oembed_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_oembed_by_ids($allowed);
        $this->flush_all_caches();

        $this->redirect_oembed_result($deleted > 0 ? 'oembed_deleted' : 'nothing_to_delete');
    }
}