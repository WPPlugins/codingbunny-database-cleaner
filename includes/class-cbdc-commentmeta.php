<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_COMMENTMETA_DB_CHUNK') || define('CBDC_COMMENTMETA_DB_CHUNK', 1000);
defined('CBDC_COMMENTMETA_CACHE_TTL') || define('CBDC_COMMENTMETA_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_COMMENTMETA_CACHE_MAX_BYTES') || define('CBDC_COMMENTMETA_CACHE_MAX_BYTES', 1048576);
defined('CBDC_COMMENTMETA_DELETE_BATCH') || define('CBDC_COMMENTMETA_DELETE_BATCH', 200);
defined('CBDC_COMMENTMETA_BATCH_DELAY') || define('CBDC_COMMENTMETA_BATCH_DELAY', 0);
defined('CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION') || define('CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_COMMENTMETA_ORPHAN_ID_LIMIT') || define('CBDC_COMMENTMETA_ORPHAN_ID_LIMIT', 10000);
defined('CBDC_COMMENTMETA_KEYS_CHUNK') || define('CBDC_COMMENTMETA_KEYS_CHUNK', 500);
defined('CBDC_COMMENTMETA_MAX_KEYS_IN_QUERY') || define('CBDC_COMMENTMETA_MAX_KEYS_IN_QUERY', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_COMMENTMETA_CACHE_KEY_PREFIX') || define('CBDC_COMMENTMETA_CACHE_KEY_PREFIX', 'cbdc_commentmeta_');
defined('CBDC_COMMENTMETA_CACHE_VERSION_OPTION') || define('CBDC_COMMENTMETA_CACHE_VERSION_OPTION', 'cbdc_commentmeta_cache_version');
defined('CBDC_COMMENTMETA_PER_PAGE_DEFAULT') || define('CBDC_COMMENTMETA_PER_PAGE_DEFAULT', 50);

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

function cbdc_commentmeta_state($key, $value = null)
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

function cbdc_commentmeta_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Commentmeta] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_commentmeta_cache_version()
{
    $version = (int) get_site_option(CBDC_COMMENTMETA_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_commentmeta_bump_cache_version()
{
    update_site_option(CBDC_COMMENTMETA_CACHE_VERSION_OPTION, cbdc_commentmeta_cache_version() + 1);
}

function cbdc_commentmeta_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';

    return CBDC_COMMENTMETA_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_commentmeta_cache_version());
}

function cbdc_commentmeta_cache_id($suffix)
{
    return cbdc_commentmeta_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_commentmeta_cache_get($suffix)
{
    $key = cbdc_commentmeta_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_COMMENTMETA_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_COMMENTMETA_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_commentmeta_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_commentmeta_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_COMMENTMETA_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_commentmeta_cache_max_bytes', CBDC_COMMENTMETA_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_commentmeta_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_COMMENTMETA_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_commentmeta_cache()
{
    cbdc_commentmeta_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_COMMENTMETA_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_commentmeta_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_commentmeta_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_commentmeta_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_commentmeta_cache_get('site_ids');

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

    cbdc_commentmeta_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_commentmeta_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_commentmeta_site_ids(), true) ? $site_id : 0;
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

function cbdc_get_protected_commentmeta_keys()
{
    $defaults = [
        '_wp_trash_meta_status',
        '_wp_trash_meta_time',
        '_wp_trash_meta_comments_status',
    ];

    return array_map('strval', (array) apply_filters('cbdc_protected_commentmeta_keys', $defaults));
}

function cbdc_get_protected_commentmeta_prefixes()
{
    return array_map('strval', (array) apply_filters('cbdc_protected_commentmeta_prefixes', ['cbdc_']));
}

function cbdc_is_protected_commentmeta_key($meta_key)
{
    $meta_key = (string) $meta_key;

    if ('' === $meta_key) {
        return true;
    }

    if (in_array(strtolower($meta_key), array_map('strtolower', cbdc_get_protected_commentmeta_keys()), true)) {
        return true;
    }

    foreach (cbdc_get_protected_commentmeta_prefixes() as $prefix) {
        if ('' !== $prefix && 0 === strpos($meta_key, $prefix)) {
            return true;
        }
    }

    return (bool) apply_filters('cbdc_is_protected_commentmeta_key', false, $meta_key);
}

function cbdc_commentmeta_allowed_orderby_map()
{
    return [
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        'meta_key' => 'cm.meta_key',
        'comment_id' => 'cm.comment_id',
        'meta_id' => 'cm.meta_id',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_commentmeta_resolve_orderby($orderby, $order)
{
    $map = cbdc_commentmeta_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'cm.meta_key';
    $order_sql = 'DESC' === strtoupper((string) $order) ? 'DESC' : 'ASC';

    return [$orderby_sql, $order_sql];
}

function cbdc_commentmeta_search_clause($search, $alias = 'cm')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return '';
    }

    return $wpdb->prepare(' AND ' . $alias . '.meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
}

function cbdc_commentmeta_select_columns()
{
    return 'cm.meta_id, cm.comment_id, cm.meta_key,
			LENGTH(cm.meta_value) AS val_len,
			SUBSTRING(cm.meta_value,1,81) AS meta_preview,
			c.comment_ID AS comment_exists';
}

function cbdc_commentmeta_from_clause()
{
    global $wpdb;

    return ' FROM ' . $wpdb->commentmeta . ' cm LEFT JOIN ' . $wpdb->comments . ' c ON c.comment_ID = cm.comment_id';
}

function cbdc_commentmeta_build_where($search)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_commentmeta_build_where_with_keys($search, array $meta_keys)
{
    global $wpdb;

    $parts = ['1=1'];
    $params = [];

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    $meta_keys = array_values(array_unique(array_map('strval', $meta_keys)));

    if (!empty($meta_keys)) {
        $placeholders = implode(', ', array_fill(0, count($meta_keys), '%s'));
        $parts[] = 'cm.meta_key IN ( ' . $placeholders . ' )';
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

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'cm.meta_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (!empty($meta_ids)) {
        $placeholders = implode(', ', array_fill(0, count($meta_ids), '%d'));
        $parts[] = 'cm.meta_id IN ( ' . $placeholders . ' )';
        $params = array_merge($params, $meta_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_commentmeta_count_raw($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'count_raw_' . $site_id;
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_commentmeta_switch($site_id);
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->commentmeta); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    cbdc_commentmeta_restore();

    cbdc_commentmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_commentmeta_count_filtered($site_id, $search)
{
    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return cbdc_commentmeta_count_raw($site_id);
    }

    $site_id = (int) $site_id;
    $cache_suffix = 'count_filtered_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_commentmeta_switch($site_id);
    $count = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->commentmeta . ' cm WHERE 1=1' . cbdc_commentmeta_search_clause($search)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    cbdc_commentmeta_restore();

    cbdc_commentmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_commentmeta_count_orphans($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphan_count_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    cbdc_commentmeta_switch($site_id);

    $count = (int) $wpdb->get_var('SELECT COUNT(*)' . cbdc_commentmeta_from_clause() . ' WHERE c.comment_ID IS NULL' . cbdc_commentmeta_search_clause($search)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_commentmeta_restore();

    cbdc_commentmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_commentmeta_get_distinct_keys($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'distinct_keys_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    cbdc_commentmeta_switch($site_id);

    $sql = 'SELECT DISTINCT meta_key FROM ' . $wpdb->commentmeta;

    if ('' !== $search) {
        $sql .= $wpdb->prepare(' WHERE meta_key LIKE %s', '%' . $wpdb->esc_like($search) . '%');
    }

    $keys = array_values(array_filter(array_map('strval', (array) $wpdb->get_col($sql)))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->flush();

    cbdc_commentmeta_restore();

    cbdc_commentmeta_cache_set($cache_suffix, $keys);

    return $keys;
}

function cbdc_commentmeta_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search = '')
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_commentmeta_resolve_orderby($orderby, $order);

    cbdc_commentmeta_switch($site_id);

    $sql =
        'SELECT ' .
        cbdc_commentmeta_select_columns() .
        cbdc_commentmeta_from_clause() .
        ' WHERE c.comment_ID IS NULL' .
        cbdc_commentmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', cm.meta_id ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_commentmeta_restore();

    return $rows;
}

function cbdc_commentmeta_orphan_map_for_ids($site_id, array $meta_ids)
{
    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    cbdc_commentmeta_switch($site_id);

    $map = [];

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT cm.meta_id' . cbdc_commentmeta_from_clause() . ' WHERE c.comment_ID IS NULL AND cm.meta_id IN ( ' . $placeholders . ' )', $chunk); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        foreach ((array) $wpdb->get_col($sql) as $id) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $map[(int) $id] = true;
        }
    }

    cbdc_commentmeta_restore();

    return $map;
}

function cbdc_commentmeta_get_orphaned_meta_ids($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'orphaned_ids_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $limit = (int) apply_filters('cbdc_commentmeta_orphan_id_limit', CBDC_COMMENTMETA_ORPHAN_ID_LIMIT);

    cbdc_commentmeta_switch($site_id);

    $sql = 'SELECT cm.meta_id' . cbdc_commentmeta_from_clause() . ' WHERE c.comment_ID IS NULL' . cbdc_commentmeta_search_clause($search) . ' ORDER BY cm.meta_id ASC';

    if ($limit > 0) {
        $sql .= $wpdb->prepare(' LIMIT %d', $limit);
    }

    $ids = array_map('intval', (array) $wpdb->get_col($sql)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->flush();

    cbdc_commentmeta_restore();

    if ($limit > 0 && count($ids) >= $limit) {
        cbdc_commentmeta_log(sprintf('orphan id list truncated at %d for site %d, use cbdc_commentmeta_count_orphans() for the real total', $limit, $site_id));
    }

    cbdc_commentmeta_cache_set($cache_suffix, $ids);

    return $ids;
}

function cbdc_commentmeta_resolve_origin($meta_key)
{
    static $memo = [];

    $meta_key = (string) $meta_key;

    if (array_key_exists($meta_key, $memo)) {
        return $memo[$meta_key];
    }

    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($meta_key, 'commentmeta') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

    if (function_exists('cbdc_filter_active_origins')) {
        $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $meta_key, 'type' => 'commentmeta']);
    }

    $origins_matched = array_values(array_unique(array_filter($origins_matched)));
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';

    $installed = false;

    if (function_exists('cbdc_is_origin_installed')) {
        foreach ($origins_matched as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'commentmeta', 'origins_matched' => $origins_matched])) {
                $installed = true;
                break;
            }
        }
    }

    return $memo[$meta_key] = [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_commentmeta_reserved_origins()
{
    return array_map('strval', (array) apply_filters('cbdc_commentmeta_reserved_origins', ['core', 'wordpress', 'wordpress core']));
}

function cbdc_commentmeta_has_reserved_origin(array $origins)
{
    $reserved = array_map('strtolower', cbdc_commentmeta_reserved_origins());

    foreach ($origins as $origin) {
        if (in_array(strtolower(trim((string) $origin)), $reserved, true)) {
            return true;
        }
    }

    return false;
}

function cbdc_commentmeta_classify_keys($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached && is_array($cached) && isset($cached['used'], $cached['not-used'], $cached['unknown'])) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
        'orphaned' => [],
    ];

    foreach (cbdc_commentmeta_get_distinct_keys($site_id, $search) as $meta_key) {
        if (function_exists('cbdc_is_force_deletable') && cbdc_is_force_deletable($meta_key, 'commentmeta')) {
            continue;
        }

        if (cbdc_is_protected_commentmeta_key($meta_key)) {
            $buckets['used'][] = $meta_key;
            continue;
        }

        $oc = cbdc_commentmeta_resolve_origin($meta_key);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));

        if (empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0])) {
            $buckets['unknown'][] = $meta_key;
            continue;
        }

        if (cbdc_commentmeta_has_reserved_origin($origins)) {
            $buckets['used'][] = $meta_key;
            continue;
        }

        $buckets[$oc['installed'] ? 'used' : 'not-used'][] = $meta_key;
    }

    cbdc_commentmeta_cache_set($cache_suffix, $buckets);

    return $buckets;
}

function cbdc_commentmeta_cap_key_list(array $items)
{
    $max = (int) apply_filters('cbdc_commentmeta_max_keys_in_query', CBDC_COMMENTMETA_MAX_KEYS_IN_QUERY);

    if ($max > 0 && count($items) > $max) {
        cbdc_commentmeta_log(sprintf('key list capped at %d of %d for a single query', $max, count($items)));
        return array_slice($items, 0, $max);
    }

    return $items;
}

function cbdc_commentmeta_count_by_keys($site_id, array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return 0;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', $meta_keys)));
    $search_clause = cbdc_commentmeta_search_clause($search);

    cbdc_commentmeta_switch($site_id);

    $count = 0;

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->commentmeta . ' cm WHERE cm.meta_key IN ( ' . $placeholders . ' )', $chunk); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $count += (int) $wpdb->get_var($sql . $search_clause); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_commentmeta_restore();

    return $count;
}

function cbdc_commentmeta_count_enhanced($site_id)
{
    $site_id = (int) $site_id;
    $cache_suffix = 'enhanced_count_' . $site_id;
    $cached = cbdc_commentmeta_cache_get($cache_suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $meta_keys = array_values(array_unique(array_map('strval', cbdc_commentmeta_classify_keys($site_id, '')['not-used'])));

    cbdc_commentmeta_switch($site_id);

    $count = (int) $wpdb->get_var('SELECT COUNT(*)' . cbdc_commentmeta_from_clause() . ' WHERE c.comment_ID IS NULL'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    foreach (array_chunk($meta_keys, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%s'));
        $count += (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->commentmeta . ' cm INNER JOIN ' . $wpdb->comments . ' c ON c.comment_ID = cm.comment_id WHERE cm.meta_key IN ( ' . $placeholders . ' )', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_commentmeta_restore();

    cbdc_commentmeta_cache_set($cache_suffix, $count);

    return $count;
}

function cbdc_commentmeta_count_by_ids($site_id, array $meta_ids, $search = '')
{
    if (empty($meta_ids)) {
        return 0;
    }

    global $wpdb;

    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));
    $search_clause = cbdc_commentmeta_search_clause($search);

    cbdc_commentmeta_switch($site_id);

    $count = 0;

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->commentmeta . ' cm WHERE cm.meta_id IN ( ' . $placeholders . ' )', $chunk); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $count += (int) $wpdb->get_var($sql . $search_clause); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_commentmeta_restore();

    return $count;
}

function cbdc_commentmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search)
{
    global $wpdb;

    list($orderby_sql, $order_sql) = cbdc_commentmeta_resolve_orderby($orderby, $order);

    cbdc_commentmeta_switch($site_id);

    $sql =
        'SELECT ' .
        cbdc_commentmeta_select_columns() .
        cbdc_commentmeta_from_clause() .
        ' WHERE 1=1' .
        cbdc_commentmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', cm.meta_id ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_commentmeta_restore();

    return $rows;
}

function cbdc_commentmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, array $meta_keys, $search = '')
{
    if (empty($meta_keys)) {
        return [];
    }

    global $wpdb;

    $meta_keys = cbdc_commentmeta_cap_key_list(array_values(array_unique(array_map('strval', $meta_keys))));
    $placeholders = implode(', ', array_fill(0, count($meta_keys), '%s'));

    list($orderby_sql, $order_sql) = cbdc_commentmeta_resolve_orderby($orderby, $order);

    cbdc_commentmeta_switch($site_id);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_commentmeta_select_columns() . cbdc_commentmeta_from_clause() . ' WHERE cm.meta_key IN ( ' . $placeholders . ' )', $meta_keys) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        cbdc_commentmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', cm.meta_id ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_commentmeta_restore();

    return $rows;
}

function cbdc_commentmeta_fetch_page_by_ids($site_id, $limit, $offset, $orderby, $order, array $meta_ids, $search = '')
{
    $meta_ids = array_values(array_unique(array_filter(array_map('intval', $meta_ids))));

    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $placeholders = implode(', ', array_fill(0, count($meta_ids), '%d'));

    list($orderby_sql, $order_sql) = cbdc_commentmeta_resolve_orderby($orderby, $order);

    cbdc_commentmeta_switch($site_id);

    $sql =
        $wpdb->prepare('SELECT ' . cbdc_commentmeta_select_columns() . cbdc_commentmeta_from_clause() . ' WHERE cm.meta_id IN ( ' . $placeholders . ' )', $meta_ids) . // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        cbdc_commentmeta_search_clause($search) .
        ' ORDER BY ' .
        $orderby_sql .
        ' ' .
        $order_sql .
        ', cm.meta_id ' .
        $order_sql .
        $wpdb->prepare(' LIMIT %d OFFSET %d', max(1, (int) $limit), max(0, (int) $offset));

    $rows = (array) $wpdb->get_results($sql, ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_commentmeta_restore();

    return $rows;
}

function cbdc_commentmeta_enrich_rows(array $raw_rows, $site_id, array $orphaned_id_map = [])
{
    $enriched = [];
    $site_id = (int) $site_id;

    foreach ($raw_rows as $row) {
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

        if ('' === $meta_key || $meta_id <= 0) {
            continue;
        }

        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $raw_preview = isset($row['meta_preview']) ? (string) $row['meta_preview'] : '';
        $comment_exists = array_key_exists('comment_exists', $row) ? $row['comment_exists'] : null;

        $orphaned = isset($orphaned_id_map[$meta_id]) || (array_key_exists('comment_exists', $row) && (null === $comment_exists || '' === $comment_exists));

        $oc = cbdc_commentmeta_resolve_origin($meta_key);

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
            'protected' => cbdc_is_protected_commentmeta_key($meta_key) ? 1 : 0,
            'orphaned' => $orphaned ? 1 : 0,
            'site_id' => $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_commentmeta_summary()
{
    $cached = cbdc_commentmeta_cache_get('summary');

    if (false !== $cached && is_array($cached) && isset($cached['orphaned'])) {
        return $cached;
    }

    $total = 0;
    $orphaned = 0;

    foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
        $total += cbdc_commentmeta_count_raw($site_id);
        $orphaned += cbdc_commentmeta_count_orphans($site_id, '');
    }

    $summary = [
        'total' => $total,
        'count' => $total,
        'orphaned' => $orphaned,
    ];

    cbdc_commentmeta_cache_set('summary', $summary);

    return $summary;
}

function cbdc_get_commentmeta_count()
{
    $s = cbdc_get_commentmeta_summary();

    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_get_commentmeta_top_offender()
{
    $cached = cbdc_commentmeta_cache_get('top_offender');

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $offender = ['label' => '', 'count' => 0];

    foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
        cbdc_commentmeta_switch($site_id);

        $row = $wpdb->get_row(
            'SELECT cm.meta_key AS label, COUNT(*) AS total' . cbdc_commentmeta_from_clause() . ' WHERE c.comment_ID IS NULL GROUP BY cm.meta_key ORDER BY total DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            ARRAY_A
        );

        cbdc_commentmeta_restore();

        if (is_array($row) && isset($row['total']) && (int) $row['total'] > (int) $offender['count']) {
            $offender = ['label' => isset($row['label']) ? (string) $row['label'] : '', 'count' => (int) $row['total']];
        }
    }

    cbdc_commentmeta_cache_set('top_offender', $offender);

    return $offender;
}

function cbdc_get_commentmeta_info()
{
    $all = [];
    $limit = (int) apply_filters('cbdc_commentmeta_max_rows', CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION);
    $limit = $limit > 0 ? $limit : CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION;

    foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
        if (count($all) >= $limit) {
            break;
        }

        $total = cbdc_commentmeta_count_raw($site_id);
        $offset = 0;

        while ($offset < $total && count($all) < $limit) {
            $take = (int) min(CBDC_COMMENTMETA_DB_CHUNK, $limit - count($all));
            $raw = cbdc_commentmeta_fetch_page($site_id, $take, $offset, 'meta_id', 'asc', '');

            if (empty($raw)) {
                break;
            }

            foreach (cbdc_commentmeta_enrich_rows($raw, $site_id) as $row) {
                $all[] = $row;
            }

            $offset += $take;
        }
    }

    return $all;
}

function cbdc_commentmeta_collect_comment_ids($site_id, array $meta_ids)
{
    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $comment_ids = [];

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT DISTINCT comment_id FROM ' . $wpdb->commentmeta . ' WHERE meta_id IN ( ' . $placeholders . ' )', $chunk); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        foreach ((array) $wpdb->get_col($sql) as $cid) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $comment_ids[(int) $cid] = true;
        }
    }

    return array_keys($comment_ids);
}

function cbdc_commentmeta_filter_protected_ids($site_id, array $meta_ids)
{
    if (empty($meta_ids)) {
        return [];
    }

    global $wpdb;

    $allowed = [];
    $blocked = 0;

    foreach (array_chunk($meta_ids, max(1, (int) CBDC_COMMENTMETA_KEYS_CHUNK)) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare('SELECT cm.meta_id, cm.meta_key, c.comment_ID AS owner' . cbdc_commentmeta_from_clause() . ' WHERE cm.meta_id IN ( ' . $placeholders . ' )', $chunk); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

        foreach ((array) $wpdb->get_results($sql, ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

            if ($meta_id <= 0) {
                continue;
            }

            $is_orphan = !isset($row['owner']) || null === $row['owner'];

            if (!$is_orphan && cbdc_is_protected_commentmeta_key(isset($row['meta_key']) ? $row['meta_key'] : '')) {
                $blocked++;
                cbdc_commentmeta_log(sprintf('protected commentmeta row skipped: %s (meta_id %d)', isset($row['meta_key']) ? $row['meta_key'] : '', $meta_id));
                continue;
            }

            $allowed[] = $meta_id;
        }
    }

    if ($blocked > 0) {
        cbdc_commentmeta_state('protected', (int) cbdc_commentmeta_state('protected') + $blocked);
    }

    return $allowed;
}

function cbdc_delete_commentmeta_by_ids($meta_ids_with_site)
{
    if (empty($meta_ids_with_site)) {
        return 0;
    }

    $by_site = [];

    foreach ((array) $meta_ids_with_site as $row) {
        if (is_array($row)) {
            $site = isset($row['site_id']) ? cbdc_commentmeta_resolve_site_id($row['site_id']) : (int) get_current_blog_id();
            $mid = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        } else {
            $site = (int) get_current_blog_id();
            $mid = (int) $row;
        }

        if ($site > 0 && $mid > 0) {
            $by_site[$site][$mid] = true;
        }
    }

    if (empty($by_site)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_commentmeta_max_ids_per_operation', CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $requested = 0;

    foreach ($by_site as $ids) {
        $requested += count($ids);
    }

    global $wpdb;

    $batch = max(1, (int) apply_filters('cbdc_commentmeta_delete_batch', CBDC_COMMENTMETA_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_commentmeta_batch_delay', CBDC_COMMENTMETA_BATCH_DELAY));
    $protected_before = (int) cbdc_commentmeta_state('protected');
    $deleted = 0;
    $processed = 0;

    foreach ($by_site as $site_id => $id_map) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_slice(array_keys($id_map), 0, $budget);

        cbdc_commentmeta_switch($site_id);

        $ids = cbdc_commentmeta_filter_protected_ids($site_id, $ids);

        if (empty($ids)) {
            cbdc_commentmeta_restore();
            continue;
        }

        $budget -= count($ids);
        $processed += count($ids);
        $comment_ids = cbdc_commentmeta_collect_comment_ids($site_id, $ids);

        $chunks = array_chunk($ids, $batch);
        $last = count($chunks) - 1;

        foreach ($chunks as $position => $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));
            $res = $wpdb->query($wpdb->prepare('DELETE FROM ' . $wpdb->commentmeta . ' WHERE meta_id IN ( ' . $placeholders . ' )', $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0 && $position < $last) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        foreach ($comment_ids as $comment_id) {
            wp_cache_delete((int) $comment_id, 'comment_meta');
        }

        cbdc_commentmeta_restore();
    }

    $skipped = $requested - $processed - ((int) cbdc_commentmeta_state('protected') - $protected_before);
    cbdc_commentmeta_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($skipped > 0) {
        cbdc_commentmeta_log(sprintf('operation capped: %d of %d rows skipped', $skipped, $requested));
    }

    if ($deleted > 0) {
        cbdc_flush_commentmeta_cache();
    }

    return $deleted;
}

function cbdc_commentmeta_notice_map()
{
    return [
        'protected_commentmeta' => ['notice notice-error', __('That row is protected and cannot be deleted while its comment still exists.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage comment meta for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_commentmeta_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_commentmeta_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_commentmeta_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_commentmeta_skipped']) ? absint(wp_unslash($_GET['cbdc_commentmeta_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $protected = isset($_GET['cbdc_commentmeta_protected']) ? absint(wp_unslash($_GET['cbdc_commentmeta_protected'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_commentmeta_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of rows that were not processed */
            _n('%s row was skipped because of the per-operation limit.', '%s rows were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if ($protected > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of protected rows */
            _n('%s row was skipped because it is protected.', '%s rows were skipped because they are protected.', $protected, 'codingbunny-database-cleaner'),
            number_format_i18n($protected)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_commentmeta_admin_notices');
}

trait CBDC_Admin_Commentmeta
{
    protected function get_commentmeta_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function resolve_commentmeta_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_commentmeta_origin_installed(array $origins, array $row)
    {
        if (isset($row['installed'])) {
            return (bool) $row['installed'];
        }

        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }

        $key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';

        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $key, 'type' => 'commentmeta', 'origins_matched' => $origins])) {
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

    protected function is_commentmeta_row_protected(array $row)
    {
        if (isset($row['protected'])) {
            return (bool) $row['protected'];
        }

        return cbdc_is_protected_commentmeta_key(isset($row['meta_key']) ? $row['meta_key'] : '');
    }

    protected function is_commentmeta_row_deletable(array $origins, array $row)
    {
        if ($this->is_commentmeta_row_orphaned($row)) {
            return true;
        }

        if ($this->is_commentmeta_row_protected($row)) {
            return false;
        }

        if ($this->is_any_commentmeta_origin_installed($origins, $row)) {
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

    protected function get_commentmeta_site_count($site_id, $filter, $search = '')
    {
        $site_id = (int) $site_id;
        $cache_suffix = 'sitecount_' . $site_id . '_' . sanitize_key((string) $filter) . '_' . md5((string) $search);
        $cached = cbdc_commentmeta_cache_get($cache_suffix);

        if (false !== $cached) {
            return (int) $cached;
        }

        switch ($filter) {
            case 'orphaned':
                $count = cbdc_commentmeta_count_orphans($site_id, $search);
                break;
            case 'used':
            case 'not-used':
            case 'unknown':
                $buckets = cbdc_commentmeta_classify_keys($site_id, $search);
                $count = cbdc_commentmeta_count_by_keys($site_id, $buckets[$filter], $search);
                break;
            default:
                $count = cbdc_commentmeta_count_filtered($site_id, $search);
                break;
        }

        cbdc_commentmeta_cache_set($cache_suffix, $count);

        return $count;
    }

    protected function resolve_commentmeta_site_ids($site_id_filter = 'all')
    {
        $site_ids = cbdc_get_commentmeta_site_ids();

        if ('all' === (string) $site_id_filter) {
            return $site_ids;
        }

        $sid = cbdc_commentmeta_resolve_site_id($site_id_filter);

        return $sid > 0 && in_array($sid, $site_ids, true) ? [$sid] : $site_ids;
    }

    protected function get_commentmeta_tab_counts($site_id_filter = 'all', $search = '')
    {
        $search = sanitize_text_field((string) $search);
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . $search);
        $cached = cbdc_commentmeta_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'orphaned' => 0];

        foreach ($this->resolve_commentmeta_site_ids($site_id_filter) as $site_id) {
            foreach (array_keys($counts) as $key) {
                $counts[$key] += $this->get_commentmeta_site_count($site_id, $key, $search);
            }
        }

        cbdc_commentmeta_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_unused_commentmeta_count()
    {
        $counts = $this->get_commentmeta_tab_counts('all', '');

        return isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
    }

    protected function get_orphaned_commentmeta_count()
    {
        $counts = $this->get_commentmeta_tab_counts('all', '');

        return isset($counts['orphaned']) ? (int) $counts['orphaned'] : 0;
    }

    protected function get_enhanced_commentmeta_count()
    {
        $count = 0;

        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            $count += cbdc_commentmeta_count_enhanced($site_id);
        }

        return $count;
    }

    protected function get_commentmeta_collect_limit()
    {
        $max = (int) apply_filters('cbdc_commentmeta_max_ids_per_operation', CBDC_COMMENTMETA_MAX_IDS_PER_OPERATION);

        return $max > 0 ? $max : PHP_INT_MAX;
    }

    protected function fetch_commentmeta_raw_page($site_id, $filter, $search, $orderby, $order, $offset, $limit)
    {
        if ('orphaned' === $filter) {
            return cbdc_commentmeta_fetch_orphan_page($site_id, $limit, $offset, $orderby, $order, $search);
        }

        if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
            $buckets = cbdc_commentmeta_classify_keys($site_id, $search);

            return cbdc_commentmeta_fetch_page_by_keys($site_id, $limit, $offset, $orderby, $order, $buckets[$filter], $search);
        }

        return cbdc_commentmeta_fetch_page($site_id, $limit, $offset, $orderby, $order, $search);
    }

    protected function get_commentmeta_page_rows(array $site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $rows = [];
        $remaining_offset = max(0, (int) $offset);
        $needed = max(1, (int) $per_page);

        foreach ($site_ids as $site_id) {
            if ($needed <= 0) {
                break;
            }

            $site_id = (int) $site_id;
            $site_total = $this->get_commentmeta_site_count($site_id, $filter, $search);

            if ($site_total <= 0) {
                continue;
            }

            if ($remaining_offset >= $site_total) {
                $remaining_offset -= $site_total;
                continue;
            }

            $take = min($needed, $site_total - $remaining_offset);
            $raw = $this->fetch_commentmeta_raw_page($site_id, $filter, $search, $orderby, $order, $remaining_offset, $take);

            if (empty($raw)) {
                $remaining_offset = 0;
                continue;
            }

            foreach (cbdc_commentmeta_enrich_rows($raw, $site_id) as $row) {
                $rows[] = $row;
            }

            $needed -= count($raw);
            $remaining_offset = 0;
        }

        return $rows;
    }

    protected function collect_deletable_unused_commentmeta()
    {
        $result = [];
        $limit = $this->get_commentmeta_collect_limit();

        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $buckets = cbdc_commentmeta_classify_keys($site_id, '');
            $meta_keys = $buckets['not-used'];

            if (empty($meta_keys)) {
                continue;
            }

            $total = cbdc_commentmeta_count_by_keys($site_id, $meta_keys);
            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_commentmeta_fetch_page_by_keys($site_id, CBDC_COMMENTMETA_DB_CHUNK, $offset, 'meta_id', 'asc', $meta_keys);

                if (empty($raw)) {
                    break;
                }

                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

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
        $limit = $this->get_commentmeta_collect_limit();

        foreach (cbdc_get_commentmeta_site_ids() as $site_id) {
            if (count($result) >= $limit) {
                break;
            }

            $total = cbdc_commentmeta_count_orphans($site_id, '');

            if ($total <= 0) {
                continue;
            }

            $offset = 0;

            while ($offset < $total && count($result) < $limit) {
                $raw = cbdc_commentmeta_fetch_orphan_page($site_id, CBDC_COMMENTMETA_DB_CHUNK, $offset, 'meta_id', 'asc', '');

                if (empty($raw)) {
                    break;
                }

                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id) as $row) {
                    if (count($result) >= $limit) {
                        break;
                    }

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

        $by_site = [];

        foreach ($items as $item) {
            if (is_array($item)) {
                $sid = cbdc_commentmeta_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);
                $mid = isset($item['meta_id']) ? (int) $item['meta_id'] : 0;
            } else {
                $sid = (int) get_current_blog_id();
                $mid = (int) $item;
            }

            if ($sid > 0 && $mid > 0) {
                $by_site[$sid][$mid] = true;
            }
        }

        $allowed_sites = cbdc_get_commentmeta_site_ids();
        $allowed = [];

        foreach ($by_site as $site_id => $id_map) {
            if (!in_array((int) $site_id, $allowed_sites, true)) {
                continue;
            }

            foreach (array_chunk(array_keys($id_map), CBDC_COMMENTMETA_DB_CHUNK) as $chunk) {
                $raw = cbdc_commentmeta_fetch_page_by_ids($site_id, count($chunk), 0, 'meta_id', 'asc', $chunk);

                foreach (cbdc_commentmeta_enrich_rows($raw, $site_id) as $row) {
                    if ($this->is_commentmeta_row_deletable($this->resolve_commentmeta_origins($row), $row)) {
                        $allowed[] = [
                            'meta_id' => (int) $row['meta_id'],
                            'site_id' => (int) $row['site_id'],
                        ];
                    }
                }
            }
        }

        return $allowed;
    }

    protected function find_commentmeta_row($meta_id, $site_id = null)
    {
        $meta_id = (int) $meta_id;

        if ($meta_id <= 0) {
            return false;
        }

        if (null === $site_id || '' === $site_id) {
            $target_sites = cbdc_get_commentmeta_site_ids();
        } else {
            $resolved = cbdc_commentmeta_resolve_site_id($site_id);
            $target_sites = $resolved > 0 ? [$resolved] : [];
        }

        foreach ($target_sites as $sid) {
            $raw = cbdc_commentmeta_fetch_page_by_ids((int) $sid, 1, 0, 'meta_id', 'asc', [$meta_id]);

            if (empty($raw)) {
                continue;
            }

            $enriched = cbdc_commentmeta_enrich_rows($raw, (int) $sid);

            if (!empty($enriched)) {
                return $enriched[0];
            }
        }

        return false;
    }

    protected function get_site_filter_options_commentmeta()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_commentmeta_site_ids();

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

    protected function enqueue_commentmeta_inline_script()
    {
        if (wp_script_is('cbdc-commentmeta-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-commentmeta-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-commentmeta-screen');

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
        var screen = document.querySelector(".cbdc-commentmeta-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-commentmeta");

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

        wp_add_inline_script('cbdc-commentmeta-screen', $script);
    }

    protected function print_commentmeta_hidden_forms($site_id_filter = 'all')
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-commentmeta-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_commentmeta_bulk" />';
        echo '<input type="hidden" name="cbdc_site_id" value="' . esc_attr((string) $site_id_filter) . '" />';
        wp_nonce_field('cbdc_delete_commentmeta_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-commentmeta-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_commentmeta_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_commentmeta_page($orderby = '', $order = '', $paged = 0, $filter = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['meta_key', 'comment_id', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'orphaned'];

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
        $per_page = max(1, (int) apply_filters('cbdc_commentmeta_per_page', CBDC_COMMENTMETA_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved_filter = cbdc_commentmeta_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved_filter > 0 ? (string) $resolved_filter : 'all';
        }

        $site_ids = $this->resolve_commentmeta_site_ids($site_id_filter);

        $counts = $this->get_commentmeta_tab_counts($site_id_filter, $search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $page_rows = $this->get_commentmeta_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $count_enhanced = $this->get_enhanced_commentmeta_count();
        $site_opts = $this->get_site_filter_options_commentmeta();

        $this->enqueue_commentmeta_inline_script();

        echo '<div class="cbdc-commentmeta-screen">';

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

        $this->render_tab_summary_notice('commentmeta');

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
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        $site_redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'commentmeta',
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
        echo '<span>' . esc_html__('Filter Comment Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Comment Meta', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by meta key…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-commentmeta" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('commentmeta');
        echo '</label>';
        echo '</div>';

        $this->print_commentmeta_hidden_forms($site_id_filter);

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-commentmeta" form="cbdc-form-commentmeta-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-commentmeta-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected comment meta', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected comment meta?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected comment meta', 'codingbunny-database-cleaner')
        );

        printf(
            '<button type="submit" form="cbdc-form-commentmeta-bulk" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"%1$s%2$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            $count_enhanced > 0 ? '' : ' disabled',
            $count_enhanced > 0 ? ' data-cbdc-confirm="' . esc_attr__('Delete all comment meta? This will delete all unused and orphaned comment meta. This action cannot be undone.', 'codingbunny-database-cleaner') . '"' : '',
            esc_html(
                sprintf(
                    /* translators: %d: total number of unused and orphaned comment meta entries */
                    __('Delete unused & orphaned comment meta (%d)', 'codingbunny-database-cleaner'),
                    $count_enhanced
                )
            )
        );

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

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'commentmeta', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_commentmeta_row(array $row)
    {
        $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;
        $meta_key = isset($row['meta_key']) ? (string) $row['meta_key'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $is_orphaned = $this->is_commentmeta_row_orphaned($row);
        $origins = $this->resolve_commentmeta_origins($row);
        $is_deletable = $this->is_commentmeta_row_deletable($origins, $row);

        $allowed_kses = ['span' => ['class' => []], 'br' => []];

        echo '<tr>';

        echo '<td style="text-align:center;">';
        if ($is_deletable) {
            echo '<input type="checkbox" class="cbdc-bulk-check-item-commentmeta" name="items[]" value="' . esc_attr($site_id . '|' . $meta_id) . '" form="cbdc-form-commentmeta-bulk" />';
        }
        echo '</td>';

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="commentmeta" data-key="' .
            esc_attr($meta_key) .
            '" data-id="' .
            esc_attr((string) $comment_id) .
            '" data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($meta_key) .
            '</a></td>';

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html(number_format_i18n($comment_id)) . '</td>';

        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = $this->is_any_commentmeta_origin_installed($origins, $row);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $meta_key, 'type' => 'commentmeta', 'origins_matched' => $origins]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        echo '<td>';
        if ($is_orphaned) {
            echo '<span class="cbdc-status-badge cbdc-status-orphaned">' . esc_html__('Orphaned', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_commentmeta_row_protected($row)) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('Protected field', 'codingbunny-database-cleaner') . '</span>';
        } elseif (!empty($row['installed'])) {
            echo '<span class="cbdc-status-badge cbdc-status-used">' . esc_html__('In use', 'codingbunny-database-cleaner') . '</span>';
        } elseif ($this->is_commentmeta_origin_unknown($origins)) {
            echo '<span class="cbdc-status-badge cbdc-status-unknown">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo '<span class="cbdc-status-badge cbdc-status-unused">' . esc_html__('Unused', 'codingbunny-database-cleaner') . '</span>';
        }
        echo '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-commentmeta-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_commentmeta_action_url('cbdc_delete_commentmeta_single', ['meta_id' => $meta_id, 'site_id' => $site_id])),
                esc_attr__('Confirm deletion of this meta row?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    protected function redirect_commentmeta_result($notice, $commentmeta_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'commentmeta'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $commentmeta_notice) {
            $args['cbdc_commentmeta_notice'] = $commentmeta_notice;
        }

        $skipped = (int) cbdc_commentmeta_state('skipped');
        $protected = (int) cbdc_commentmeta_state('protected');

        if ($skipped > 0) {
            $args['cbdc_commentmeta_skipped'] = $skipped;
        }

        if ($protected > 0) {
            $args['cbdc_commentmeta_protected'] = $protected;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_commentmeta_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('commentmeta', 'invalid_request'));
        exit();
    }

    protected function parse_posted_commentmeta_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $separator = strpos($value, '|');

            if (false === $separator) {
                $meta_id = absint($value);

                if ($meta_id > 0) {
                    $items[] = ['meta_id' => $meta_id, 'site_id' => (int) get_current_blog_id()];
                }

                continue;
            }

            $meta_id = absint(substr($value, $separator + 1));

            if ($meta_id <= 0) {
                continue;
            }

            $items[] = [
                'meta_id' => $meta_id,
                'site_id' => absint(substr($value, 0, $separator)),
            ];
        }

        return $items;
    }

    protected function collect_enhanced_commentmeta_targets()
    {
        $combined = array_merge($this->collect_deletable_unused_commentmeta(), $this->collect_deletable_orphaned_commentmeta());
        $seen = [];
        $to_delete = [];

        foreach ($combined as $row) {
            $meta_id = (int) $row['meta_id'];
            $site_id = (int) $row['site_id'];
            $key = $site_id . '_' . $meta_id;

            if ($meta_id > 0 && !isset($seen[$key])) {
                $seen[$key] = true;
                $to_delete[] = ['meta_id' => $meta_id, 'site_id' => $site_id];
            }
        }

        return $to_delete;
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
            $this->redirect_commentmeta_invalid();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('all' !== $site_id_filter && cbdc_commentmeta_resolve_site_id($site_id_filter) <= 0) {
            $this->redirect_commentmeta_result('', 'site_denied');
        }

        if ('delete_enhanced' === $bulk_action) {
            $to_delete = $this->collect_enhanced_commentmeta_targets();
        } else {
            $to_delete = $this->filter_deletable_commentmeta_ids($this->parse_posted_commentmeta_items());
        }

        if (empty($to_delete)) {
            $this->redirect_commentmeta_invalid();
        }

        cbdc_delete_commentmeta_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_commentmeta_result('commentmeta_deleted');
    }

    public function handle_delete_commentmeta_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_commentmeta_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $meta_id = isset($_REQUEST['meta_id']) ? absint(wp_unslash($_REQUEST['meta_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($meta_id <= 0) {
            $this->redirect_commentmeta_invalid();
        }

        if ($site_id > 0 && cbdc_commentmeta_resolve_site_id($site_id) <= 0) {
            $this->redirect_commentmeta_result('', 'site_denied');
        }

        $row = $this->find_commentmeta_row($meta_id, $site_id > 0 ? $site_id : null);

        if (!$row) {
            $this->redirect_commentmeta_invalid();
        }

        if (!$this->is_commentmeta_row_deletable($this->resolve_commentmeta_origins($row), $row)) {
            $this->redirect_commentmeta_result('', 'protected_commentmeta');
        }

        cbdc_delete_commentmeta_by_ids([['meta_id' => $meta_id, 'site_id' => (int) $row['site_id']]]);
        $this->flush_all_caches();

        $this->redirect_commentmeta_result('commentmeta_deleted');
    }

    public function handle_delete_orphan_commentmeta()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_orphan_commentmeta', 'cbdc_nonce');

        $to_delete = [];

        foreach ($this->collect_deletable_orphaned_commentmeta() as $row) {
            $meta_id = (int) $row['meta_id'];

            if ($meta_id > 0) {
                $to_delete[] = ['meta_id' => $meta_id, 'site_id' => (int) $row['site_id']];
            }
        }

        if (empty($to_delete)) {
            $this->redirect_commentmeta_result('nothing_to_delete');
        }

        cbdc_delete_commentmeta_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_commentmeta_result('commentmeta_deleted');
    }
}
