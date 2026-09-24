<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_POSTS_CACHE_TTL') || define('CBDC_POSTS_CACHE_TTL', 2 * MINUTE_IN_SECONDS);
defined('CBDC_POSTS_COUNTS_CACHE_TTL') || define('CBDC_POSTS_COUNTS_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_POSTS_BYTES_CACHE_TTL') || define('CBDC_POSTS_BYTES_CACHE_TTL', HOUR_IN_SECONDS);
defined('CBDC_POSTS_CACHE_MAX_BYTES') || define('CBDC_POSTS_CACHE_MAX_BYTES', 1048576);
defined('CBDC_POSTS_DELETE_BATCH') || define('CBDC_POSTS_DELETE_BATCH', 200);
defined('CBDC_POSTS_LOOKUP_CHUNK') || define('CBDC_POSTS_LOOKUP_CHUNK', 500);
defined('CBDC_POSTS_BATCH_DELAY') || define('CBDC_POSTS_BATCH_DELAY', 0);
defined('CBDC_POSTS_MAX_DELETES_PER_OPERATION') || define('CBDC_POSTS_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_POSTS_MAX_ROWS') || define('CBDC_POSTS_MAX_ROWS', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_POSTS_CACHE_KEY_PREFIX') || define('CBDC_POSTS_CACHE_KEY_PREFIX', 'cbdc_posts_');
defined('CBDC_POSTS_CACHE_VERSION_OPTION') || define('CBDC_POSTS_CACHE_VERSION_OPTION', 'cbdc_posts_cache_version');
defined('CBDC_POSTS_PER_PAGE_DEFAULT') || define('CBDC_POSTS_PER_PAGE_DEFAULT', 50);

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

function cbdc_posts_state($key, $value = null)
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

function cbdc_posts_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Posts] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_posts_cache_version()
{
    $version = (int) get_site_option(CBDC_POSTS_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_posts_bump_cache_version()
{
    update_site_option(CBDC_POSTS_CACHE_VERSION_OPTION, cbdc_posts_cache_version() + 1);
}

function cbdc_posts_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';

    return CBDC_POSTS_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_posts_cache_version() . '|' . implode(',', cbdc_posts_excluded_types()));
}

function cbdc_posts_excluded_types()
{
    $types = [];

    foreach ((array) apply_filters('cbdc_posts_excluded_post_types', []) as $type) {
        $type = sanitize_key((string) $type);

        if ('' !== $type && 'revision' !== $type && 'attachment' !== $type) {
            $types[] = $type;
        }
    }

    $types = array_values(array_unique($types));
    sort($types);

    return $types;
}

function cbdc_posts_type_exclusion($column = 'p.post_type')
{
    $types = cbdc_posts_excluded_types();

    if (empty($types)) {
        return ['sql' => '', 'params' => []];
    }

    global $wpdb;

    $column = (string) $column;
    $dot = strrpos($column, '.');
    $owner = false === $dot ? $wpdb->posts : substr($column, 0, $dot);
    $placeholders = implode(', ', array_fill(0, count($types), '%s'));

    return [
        'sql' => '( ' . $column . ' NOT IN ( ' . $placeholders . ' ) AND NOT ( ' . $column . ' = \'revision\' AND EXISTS ( SELECT 1 FROM ' . $wpdb->posts . ' cbdc_rp WHERE cbdc_rp.ID = ' . $owner . '.post_parent AND cbdc_rp.post_type IN ( ' . $placeholders . ' ) ) ) )',
        'params' => array_merge($types, $types),
    ];
}

function cbdc_posts_cache_id($suffix)
{
    return cbdc_posts_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_posts_cache_get($suffix)
{
    $key = cbdc_posts_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_POSTS_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_POSTS_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_posts_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_posts_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_POSTS_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_posts_cache_max_bytes', CBDC_POSTS_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_posts_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_POSTS_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_posts_cache()
{
    cbdc_posts_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_POSTS_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_posts_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_posts_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_posts_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_posts_cache_get('site_ids');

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

    cbdc_posts_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_posts_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_posts_site_ids(), true) ? $site_id : 0;
}

function cbdc_posts_switch($site_id)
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

function cbdc_posts_restore($switched = true)
{
    if (is_multisite() && $switched) {
        restore_current_blog();
    }
}

function cbdc_posts_allowed_filters()
{
    return ['all', 'trash', 'revision', 'auto_draft'];
}

function cbdc_posts_filter_clause($filter)
{
    switch ((string) $filter) {
        case 'trash':
            return ['sql' => 'p.post_status = %s', 'params' => ['trash']];
        case 'revision':
            return ['sql' => 'p.post_type = %s', 'params' => ['revision']];
        case 'auto_draft':
            return ['sql' => '( p.post_status = %s AND p.post_type NOT IN ( %s, %s ) )', 'params' => ['auto-draft', 'revision', 'attachment']];
        default:
            return ['sql' => '', 'params' => []];
    }
}

function cbdc_posts_where($filter, $search = '')
{
    global $wpdb;

    $parts = [];
    $params = [];

    $exclusion = cbdc_posts_type_exclusion('p.post_type');

    if ('' !== $exclusion['sql']) {
        $parts[] = $exclusion['sql'];
        $params = array_merge($params, $exclusion['params']);
    }

    $clause = cbdc_posts_filter_clause($filter);

    if ('' !== $clause['sql']) {
        $parts[] = $clause['sql'];
        $params = array_merge($params, $clause['params']);
    }

    $search = (string) $search;

    if ('' !== $search) {
        $parts[] = 'p.post_title LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return [
        'sql' => empty($parts) ? '1 = 1' : implode(' AND ', $parts),
        'params' => $params,
    ];
}

function cbdc_posts_deletable_clause()
{
    $clause = [
        'sql' => '( p.post_type = %s OR ( p.post_status = %s AND p.post_type NOT IN ( %s, %s ) ) OR p.post_status = %s )',
        'params' => ['revision', 'auto-draft', 'revision', 'attachment', 'trash'],
    ];

    $exclusion = cbdc_posts_type_exclusion('p.post_type');

    if ('' !== $exclusion['sql']) {
        $clause['sql'] .= ' AND ' . $exclusion['sql'];
        $clause['params'] = array_merge($clause['params'], $exclusion['params']);
    }

    return $clause;
}

function cbdc_posts_site_matrix($site_id)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $suffix = 'matrix_' . $site_id;

    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $switched = cbdc_posts_switch($site_id);

    $exclusion = cbdc_posts_type_exclusion('p.post_type');
    $matrix_sql = '' === $exclusion['sql']
        ? 'SELECT post_type, post_status, COUNT(*) AS n FROM ' . $wpdb->posts . ' GROUP BY post_type, post_status'
        : 'SELECT p.post_type, p.post_status, COUNT(*) AS n FROM ' . $wpdb->posts . ' p WHERE ' . $exclusion['sql'] . ' GROUP BY p.post_type, p.post_status';

    $rows = $wpdb->get_results(
        empty($exclusion['params']) ? $matrix_sql : $wpdb->prepare($matrix_sql, $exclusion['params']), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_posts_restore($switched);

    $counts = ['all' => 0, 'trash' => 0, 'revision' => 0, 'auto_draft' => 0];
    $excluded = cbdc_posts_excluded_types();

    foreach ((array) $rows as $row) {
        $type = isset($row['post_type']) ? (string) $row['post_type'] : '';
        $status = isset($row['post_status']) ? (string) $row['post_status'] : '';
        $n = isset($row['n']) ? (int) $row['n'] : 0;

        if (in_array($type, $excluded, true)) {
            continue;
        }

        $counts['all'] += $n;

        if ('trash' === $status) {
            $counts['trash'] += $n;
        }

        if ('revision' === $type) {
            $counts['revision'] += $n;
        }

        if ('auto-draft' === $status && 'revision' !== $type && 'attachment' !== $type) {
            $counts['auto_draft'] += $n;
        }
    }

    cbdc_posts_cache_set($suffix, $counts, CBDC_POSTS_COUNTS_CACHE_TTL);

    return $counts;
}

function cbdc_posts_site_bytes($site_id)
{
    global $wpdb;

    if (!apply_filters('cbdc_posts_compute_bytes', true, $site_id)) {
        return 0;
    }

    $site_id = (int) $site_id;
    $suffix = 'bytes_' . $site_id;

    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $switched = cbdc_posts_switch($site_id);

    $exclusion = cbdc_posts_type_exclusion('post_type');
    $sql = 'SELECT SUM(LENGTH(post_content)) FROM ' . $wpdb->posts . ('' === $exclusion['sql'] ? '' : ' WHERE ' . $exclusion['sql']);
    $bytes = (int) $wpdb->get_var(empty($exclusion['params']) ? $sql : $wpdb->prepare($sql, $exclusion['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_posts_restore($switched);

    cbdc_posts_cache_set($suffix, $bytes, (int) apply_filters('cbdc_posts_bytes_cache_ttl', CBDC_POSTS_BYTES_CACHE_TTL, $site_id));

    return $bytes;
}

function cbdc_posts_count_site($site_id, $filter = 'all', $search = '')
{
    global $wpdb;

    $site_id = (int) $site_id;
    $search = (string) $search;

    if ('' === $search) {
        $matrix = cbdc_posts_site_matrix($site_id);

        return isset($matrix[$filter]) ? (int) $matrix[$filter] : (int) $matrix['all'];
    }

    $suffix = 'count_' . $site_id . '_' . md5($filter . '|' . $search);
    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $where = cbdc_posts_where($filter, $search);

    $switched = cbdc_posts_switch($site_id);

    $sql = 'SELECT COUNT(*) FROM ' . $wpdb->posts . ' p WHERE ' . $where['sql'];
    $count = (int) $wpdb->get_var(empty($where['params']) ? $sql : $wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_posts_restore($switched);

    cbdc_posts_cache_set($suffix, $count);

    return $count;
}

function cbdc_posts_orderby_sql($orderby)
{
    $map = [
        'post_id' => 'p.ID',
        'title' => 'p.post_title',
        'post_type' => 'p.post_type',
        'post_status' => 'p.post_status',
        'post_date' => 'p.post_date',
        'size_bytes' => 'LENGTH(p.post_content)',
        'site_id' => 'p.ID',
    ];

    return isset($map[$orderby]) ? $map[$orderby] : 'p.ID';
}

function cbdc_posts_shape_row(array $row, $site_id)
{
    $post_id = isset($row['ID']) ? (int) $row['ID'] : 0;
    $post_type = isset($row['post_type']) ? (string) $row['post_type'] : 'post';
    $post_status = isset($row['post_status']) ? (string) $row['post_status'] : 'publish';
    $post_date = isset($row['post_date']) ? (string) $row['post_date'] : '';
    $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
    $raw_preview = isset($row['title_preview']) ? (string) $row['title_preview'] : '';

    $is_revision = 'revision' === $post_type;
    $is_attachment = 'attachment' === $post_type;
    $is_auto_draft = 'auto-draft' === $post_status && !$is_revision && !$is_attachment;

    $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

    return [
        'post_id' => $post_id,
        'title' => $preview,
        'post_type' => $post_type,
        'post_status' => $post_status,
        'post_date' => $post_date,
        'size_bytes' => $val_len,
        'is_revision' => $is_revision ? 1 : 0,
        'is_attachment' => $is_attachment ? 1 : 0,
        'is_auto_draft' => $is_auto_draft ? 1 : 0,
        'site_id' => (int) $site_id,
    ];
}

function cbdc_posts_fetch_site($site_id, $filter, $search, $orderby, $order, $limit, $offset)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $limit = max(0, (int) $limit);
    $offset = max(0, (int) $offset);

    if ($limit <= 0) {
        return [];
    }

    $where = cbdc_posts_where($filter, $search);
    $column = cbdc_posts_orderby_sql($orderby);
    $direction = 'desc' === strtolower((string) $order) ? 'DESC' : 'ASC';

    $sql =
        'SELECT p.ID, p.post_type, p.post_status, p.post_date, LENGTH(p.post_content) AS val_len, SUBSTRING(p.post_title, 1, 81) AS title_preview FROM ' .
        $wpdb->posts .
        ' p WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $column .
        ' ' .
        $direction .
        ', p.ID ' .
        $direction .
        ' LIMIT %d OFFSET %d';

    $params = array_merge($where['params'], [$limit, $offset]);

    $switched = cbdc_posts_switch($site_id);

    $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_posts_restore($switched);

    $out = [];

    foreach ((array) $rows as $row) {
        $out[] = cbdc_posts_shape_row($row, $site_id);
    }

    return $out;
}

function cbdc_get_posts_counts($site_id_filter = 'all')
{
    $counts = ['all' => 0, 'trash' => 0, 'revision' => 0, 'auto_draft' => 0];

    foreach (cbdc_posts_target_site_ids($site_id_filter) as $site_id) {
        $matrix = cbdc_posts_site_matrix($site_id);

        foreach ($counts as $key => $value) {
            $counts[$key] = $value + (isset($matrix[$key]) ? (int) $matrix[$key] : 0);
        }
    }

    return $counts;
}

function cbdc_posts_target_site_ids($site_id_filter = 'all')
{
    if ('all' === (string) $site_id_filter || '' === (string) $site_id_filter) {
        return cbdc_get_posts_site_ids();
    }

    $resolved = cbdc_posts_resolve_site_id($site_id_filter);

    return $resolved > 0 ? [$resolved] : [];
}

function cbdc_get_posts_page(array $args = [])
{
    $defaults = [
        'filter' => 'all',
        'search' => '',
        'orderby' => 'post_id',
        'order' => 'asc',
        'paged' => 1,
        'per_page' => CBDC_POSTS_PER_PAGE_DEFAULT,
        'site_id_filter' => 'all',
    ];

    $args = array_merge($defaults, $args);

    $filter = in_array((string) $args['filter'], cbdc_posts_allowed_filters(), true) ? (string) $args['filter'] : 'all';
    $search = sanitize_text_field((string) $args['search']);
    $per_page = max(1, (int) $args['per_page']);
    $paged = max(1, (int) $args['paged']);

    $sites = cbdc_posts_target_site_ids($args['site_id_filter']);

    $per_site = [];
    $total = 0;

    foreach ($sites as $site_id) {
        $count = cbdc_posts_count_site($site_id, $filter, $search);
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
        $chunk = cbdc_posts_fetch_site($site_id, $filter, $search, $args['orderby'], $args['order'], $need, $offset);
        $offset = 0;

        foreach ($chunk as $row) {
            $rows[] = $row;
        }
    }

    return [
        'rows' => $rows,
        'total' => $total,
        'pages' => $pages,
        'paged' => $paged,
        'per_page' => $per_page,
    ];
}

function cbdc_posts_cleanable_where()
{
    $exclusion = cbdc_posts_type_exclusion('post_type');
    $where = ' WHERE ( post_type = %s OR ( post_status = %s AND post_type NOT IN ( %s, %s ) ) OR post_status = %s )';

    return '' === $exclusion['sql'] ? $where : $where . ' AND ' . $exclusion['sql'];
}

function cbdc_posts_cleanable_params()
{
    return array_merge(['revision', 'auto-draft', 'revision', 'attachment', 'trash'], cbdc_posts_type_exclusion('post_type')['params']);
}

function cbdc_posts_count_cleanable_site($site_id)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $suffix = 'cleanable_' . $site_id;
    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $switched = cbdc_posts_switch($site_id);

    $params = cbdc_posts_cleanable_params();
    $where = cbdc_posts_cleanable_where();

    $count = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->posts . $where, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $bytes = (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(LENGTH(post_content)) FROM ' . $wpdb->posts . $where, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    cbdc_posts_restore($switched);

    $result = ['count' => $count, 'bytes' => $bytes];

    cbdc_posts_cache_set($suffix, $result, CBDC_POSTS_COUNTS_CACHE_TTL);

    return $result;
}

function cbdc_posts_count_cleanable($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_posts_target_site_ids($site_id_filter) as $site_id) {
        $row = cbdc_posts_count_cleanable_site($site_id);
        $count += (int) $row['count'];
        $bytes += (int) $row['bytes'];
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_posts_summary_data($site_id_filter = 'all')
{
    $suffix = 'summary_' . md5((string) $site_id_filter);
    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $counts = cbdc_get_posts_counts($site_id_filter);
    $bytes = 0;

    foreach (cbdc_posts_target_site_ids($site_id_filter) as $site_id) {
        $bytes += cbdc_posts_site_bytes($site_id);
    }

    $summary = [
        'count' => (int) $counts['all'],
        'total' => (int) $counts['all'],
        'trash' => (int) $counts['trash'],
        'revisions' => (int) $counts['revision'],
        'auto_drafts' => (int) $counts['auto_draft'],
        'total_bytes' => (int) $bytes,
    ];

    cbdc_posts_cache_set($suffix, $summary, CBDC_POSTS_COUNTS_CACHE_TTL);

    return $summary;
}

function cbdc_build_posts_data($search = '')
{
    $search = sanitize_text_field((string) $search);

    $max_rows = (int) apply_filters('cbdc_posts_max_rows', CBDC_POSTS_MAX_ROWS);
    $max_rows = $max_rows > 0 ? $max_rows : CBDC_POSTS_MAX_ROWS;

    $rows = [];
    $total = 0;

    foreach (cbdc_get_posts_site_ids() as $site_id) {
        $count = cbdc_posts_count_site($site_id, 'all', $search);
        $total += $count;

        $remaining = $max_rows - count($rows);

        if ($remaining > 0 && $count > 0) {
            foreach (cbdc_posts_fetch_site($site_id, 'all', $search, 'post_id', 'asc', $remaining, 0) as $row) {
                $rows[] = $row;
            }
        }
    }

    $summary = cbdc_get_posts_summary_data('all');
    $summary['count'] = $total;
    $summary['total'] = $total;

    return [
        'rows' => $rows,
        'total' => $total,
        'truncated' => $total > count($rows) ? 1 : 0,
        'summary' => $summary,
    ];
}

function cbdc_get_posts_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_posts_cache_get($suffix);

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        return $cached;
    }

    $data = cbdc_build_posts_data($search);
    cbdc_posts_cache_set($suffix, $data);

    return $data;
}

function cbdc_get_posts_info($search = '')
{
    $payload = cbdc_get_posts_payload($search);

    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_posts_count()
{
    $summary = cbdc_get_posts_summary_data('all');

    return isset($summary['count']) ? (int) $summary['count'] : 0;
}

function cbdc_get_posts_summary()
{
    return cbdc_get_posts_summary_data('all');
}

function cbdc_posts_filter_deletable_ids($site_id, array $ids)
{
    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));

    if (empty($ids)) {
        return [];
    }

    $clause = cbdc_posts_deletable_clause();
    $chunk_size = max(1, (int) apply_filters('cbdc_posts_lookup_chunk', CBDC_POSTS_LOOKUP_CHUNK));

    $switched = cbdc_posts_switch($site_id);

    $allowed = [];

    foreach (array_chunk($ids, $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        $sql = 'SELECT p.ID FROM ' . $wpdb->posts . ' p WHERE p.ID IN ( ' . $placeholders . ' ) AND ' . $clause['sql'];
        $params = array_merge($chunk, $clause['params']);

        $found = $wpdb->get_col($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        foreach ((array) $found as $id) {
            $allowed[] = (int) $id;
        }
    }

    cbdc_posts_restore($switched);

    return $allowed;
}

function cbdc_posts_delete_one($post_id, $is_revision)
{
    $post_id = (int) $post_id;

    if ($is_revision && function_exists('wp_delete_post_revision')) {
        $result = wp_delete_post_revision($post_id);

        if ($result && !(function_exists('is_wp_error') && is_wp_error($result))) {
            return true;
        }

        return false;
    }

    return (bool) wp_delete_post($post_id, true);
}

function cbdc_delete_posts_by_ids($post_ids_with_site)
{
    if (empty($post_ids_with_site)) {
        return 0;
    }

    $by_site = [];
    $requested = 0;

    foreach ((array) $post_ids_with_site as $row) {
        if (is_array($row) && isset($row['post_id'], $row['site_id'])) {
            $site_id = cbdc_posts_resolve_site_id($row['site_id']);
            $post_id = absint($row['post_id']);
        } else {
            $site_id = (int) get_current_blog_id();
            $post_id = absint($row);
        }

        if ($site_id <= 0 || $post_id <= 0) {
            continue;
        }

        $by_site[$site_id][$post_id] = $post_id;
        $requested++;
    }

    if (empty($by_site)) {
        cbdc_posts_state('skipped', 0);

        return 0;
    }

    $max = (int) apply_filters('cbdc_posts_max_deletes_per_operation', CBDC_POSTS_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $batch = max(1, (int) apply_filters('cbdc_posts_delete_batch', CBDC_POSTS_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_posts_batch_delay', CBDC_POSTS_BATCH_DELAY));

    $deleted = 0;
    $refused = 0;

    foreach ($by_site as $site_id => $ids) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_values($ids);
        $allowed = cbdc_posts_filter_deletable_ids($site_id, $ids);

        $refused += count($ids) - count($allowed);

        if (empty($allowed)) {
            continue;
        }

        if (count($allowed) > $budget) {
            $allowed = array_slice($allowed, 0, $budget);
        }

        $switched = cbdc_posts_switch($site_id);

        $chunks = array_chunk($allowed, $batch);
        $last = count($chunks) - 1;

        foreach ($chunks as $position => $chunk) {
            foreach ($chunk as $id) {
                if (cbdc_posts_delete_one($id, false)) {
                    $deleted++;
                    $budget--;
                }
            }

            if ($delay > 0 && $position < $last) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_posts_restore($switched);
    }

    cbdc_posts_state('protected', $refused);

    $skipped = $requested - $deleted - $refused;
    cbdc_posts_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($deleted > 0) {
        cbdc_flush_posts_cache();
    }

    return $deleted;
}

function cbdc_posts_cleanup_clause($type)
{
    switch ((string) $type) {
        case 'revision':
            $clause = ['sql' => 'post_type = %s', 'params' => ['revision'], 'revision' => true];
            break;
        case 'auto-draft':
            $clause = ['sql' => 'post_status = %s AND post_type NOT IN ( %s, %s )', 'params' => ['auto-draft', 'revision', 'attachment'], 'revision' => false];
            break;
        case 'trash':
            $clause = ['sql' => 'post_status = %s', 'params' => ['trash'], 'revision' => false];
            break;
        default:
            return [];
    }

    $exclusion = cbdc_posts_type_exclusion('post_type');

    if ('' !== $exclusion['sql']) {
        $clause['sql'] .= ' AND ' . $exclusion['sql'];
        $clause['params'] = array_merge($clause['params'], $exclusion['params']);
    }

    return $clause;
}

function cbdc_delete_posts_by_cleanup_type($type, $site_id_filter = 'all')
{
    global $wpdb;

    $clause = cbdc_posts_cleanup_clause($type);

    if (empty($clause)) {
        return 0;
    }

    $site_ids = cbdc_posts_target_site_ids($site_id_filter);

    if (empty($site_ids)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_posts_max_deletes_per_operation', CBDC_POSTS_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $batch = max(1, (int) apply_filters('cbdc_posts_delete_batch', CBDC_POSTS_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_posts_batch_delay', CBDC_POSTS_BATCH_DELAY));

    $deleted = 0;

    foreach ($site_ids as $site_id) {
        if ($budget <= 0) {
            break;
        }

        $switched = cbdc_posts_switch($site_id);

        $sql = 'SELECT ID FROM ' . $wpdb->posts . ' WHERE ' . $clause['sql'] . ' ORDER BY ID ASC LIMIT %d';

        while ($budget > 0) {
            $take = (int) min($batch, $budget);
            $params = array_merge($clause['params'], [$take]);

            $ids = $wpdb->get_col($wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if (empty($ids)) {
                break;
            }

            $removed = 0;

            foreach ($ids as $id) {
                if (cbdc_posts_delete_one($id, !empty($clause['revision']))) {
                    $removed++;
                    $budget--;
                }

                if ($budget <= 0) {
                    break;
                }
            }

            $deleted += $removed;

            if (0 === $removed) {
                cbdc_posts_log(sprintf('cleanup "%s" made no progress on site %d, aborting', $type, (int) $site_id));
                break;
            }

            if (count($ids) < $take) {
                break;
            }

            if ($delay > 0) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_posts_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_posts_cache();
    }

    return $deleted;
}

function cbdc_posts_notice_map()
{
    return [
        'not_deletable' => ['notice notice-error', __('Only revisions, auto drafts and trashed posts can be deleted from this screen.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage posts for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_posts_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_posts_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_posts_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_posts_skipped']) ? absint(wp_unslash($_GET['cbdc_posts_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $refused = isset($_GET['cbdc_posts_refused']) ? absint(wp_unslash($_GET['cbdc_posts_refused'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_posts_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($refused > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of posts that were refused */
            _n('%s post was skipped because it is not a revision, an auto draft or a trashed post.', '%s posts were skipped because they are not revisions, auto drafts or trashed posts.', $refused, 'codingbunny-database-cleaner'),
            number_format_i18n($refused)
        );
    }

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of posts that were not processed */
            _n('%s post was skipped because of the per-operation limit.', '%s posts were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_posts_admin_notices');
}

trait CBDC_Admin_Posts
{
    private static function cbdc_post_is_deletable($post_status, $post_type)
    {
        if ('revision' === $post_type) {
            return true;
        }

        if ('auto-draft' === $post_status && 'revision' !== $post_type && 'attachment' !== $post_type) {
            return true;
        }

        if ('trash' === $post_status) {
            return true;
        }

        return false;
    }

    protected function is_post_row_deletable(array $row)
    {
        return self::cbdc_post_is_deletable(isset($row['post_status']) ? (string) $row['post_status'] : '', isset($row['post_type']) ? (string) $row['post_type'] : '');
    }

    protected function get_posts_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function get_posts_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        unset($all_rows);

        return cbdc_get_posts_counts($site_id_filter);
    }

    protected function get_site_filter_options_posts()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_posts_site_ids();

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

    protected function enqueue_posts_inline_script()
    {
        if (wp_script_is('cbdc-posts-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-posts-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-posts-screen');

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
        var screen = document.querySelector(".cbdc-posts-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-posts");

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

        wp_add_inline_script('cbdc-posts-screen', $script);
    }

    protected function print_posts_hidden_forms($site_id_filter = 'all')
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-posts-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_posts_bulk" />';
        echo '<input type="hidden" name="cbdc_site_id" value="' . esc_attr((string) $site_id_filter) . '" />';
        wp_nonce_field('cbdc_delete_posts_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-posts-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_post_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_posts_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['post_id', 'title', 'post_type', 'post_status', 'post_date', 'size_bytes', 'site_id'];
        $allowed_filters = cbdc_posts_allowed_filters();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'post_id');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'post_id';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_posts_per_page', CBDC_POSTS_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_posts_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $counts = $this->get_posts_tab_counts([], $site_id_filter);
        $site_opts = $this->get_site_filter_options_posts();

        $page = cbdc_get_posts_page([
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

        $this->enqueue_posts_inline_script();

        echo '<div class="cbdc-posts-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Posts', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Posts?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The wp_posts table is the core repository for your website content. Beyond standard blog posts and static pages, this table stores auto-drafts, trashed items, and post revisions, which WordPress automatically generates every time you save or update your content.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'While revisions are helpful for tracking edits, they accumulate rapidly. A single post can easily generate dozens of historical copies that stay in the database forever. Combined with old drafts and deleted items in the trash, this metadata-heavy data swells the wp_posts table, leading to inefficient search queries and slower content delivery.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('posts');

        $filter_options = [
            'all' => __('All posts', 'codingbunny-database-cleaner'),
            'trash' => __('Trash', 'codingbunny-database-cleaner'),
            'revision' => __('Revisions', 'codingbunny-database-cleaner'),
            'auto_draft' => __('Auto Drafts', 'codingbunny-database-cleaner'),
        ];

        $count_map = ['all' => 'all', 'trash' => 'trash', 'revision' => 'revision', 'auto_draft' => 'auto_draft'];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'posts',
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
                'tab' => 'posts',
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
        echo '<span>' . esc_html__('Filter Posts', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($count_map[$val], $counts[$count_map[$val]]) ? (int) $counts[$count_map[$val]] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Posts', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by title…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-posts" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Revisions', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-revisions');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Auto Drafts', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-autodrafts');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trash', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('post-trashed');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        $this->print_posts_hidden_forms($site_id_filter);

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-posts" form="cbdc-form-posts-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-posts-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected posts', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected posts?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected posts', 'codingbunny-database-cleaner')
        );

        $this->render_posts_cleanup_button(
            'delete_revisions',
            $counts['revision'],
            /* translators: %d: Number of revisions to delete. */
            __('Delete revisions (%d)', 'codingbunny-database-cleaner'),
            __('Delete all post revisions? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_posts_cleanup_button(
            'delete_auto_drafts',
            $counts['auto_draft'],
            /* translators: %d: Number of auto drafts to delete. */
            __('Delete auto drafts (%d)', 'codingbunny-database-cleaner'),
            __('Delete all auto drafts? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_posts_cleanup_button(
            'delete_trash',
            $counts['trash'],
            /* translators: %d: Number of trashed posts to delete. */
            __('Delete trash (%d)', 'codingbunny-database-cleaner'),
            __('Delete all trashed posts? This action cannot be undone.', 'codingbunny-database-cleaner')
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'posts', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-posts');
        $this->print_sortable_header('post_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('title', __('Title', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_type', __('Type', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_status', __('Status', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('post_date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        if (is_multisite()) {
            $this->print_sortable_header('site_id', __('Site', 'codingbunny-database-cleaner'), $orderby, $order, 'posts', $filter);
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No posts found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_post_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'posts', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    private function render_posts_cleanup_button($action_value, $count, $label_tpl, $confirm_msg)
    {
        $count = (int) $count;

        printf(
            '<button type="submit" form="cbdc-form-posts-bulk" name="cbdc-bulk-action" value="%1$s" class="button button-small button-link-delete"%2$s%3$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
            esc_attr($action_value),
            $count > 0 ? '' : ' disabled',
            $count > 0 ? ' data-cbdc-confirm="' . esc_attr($confirm_msg) . '"' : '',
            esc_html(sprintf($label_tpl, $count))
        );
    }

    protected function render_post_row(array $row)
    {
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $title = isset($row['title']) ? (string) $row['title'] : '';
        $post_type = isset($row['post_type']) ? (string) $row['post_type'] : 'post';
        $post_status = isset($row['post_status']) ? (string) $row['post_status'] : 'publish';
        $post_date = isset($row['post_date']) ? (string) $row['post_date'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();

        $is_deletable = self::cbdc_post_is_deletable($post_status, $post_type);
        $status_label = $this->cbdc_post_status_label($post_status, $post_type);
        $status_class = $is_deletable ? 'cbdc-origin-not-installed' : 'cbdc-origin-installed';
        $is_revision = !empty($row['is_revision']);
        $is_auto_draft = !empty($row['is_auto_draft']);

        if ($is_revision) {
            echo '<tr class="cbdc-row-revision">';
        } elseif ($is_auto_draft) {
            echo '<tr class="cbdc-row-auto-draft">';
        } else {
            echo '<tr>';
        }

        echo '<td style="text-align:center;">';
        if ($is_deletable) {
            echo '<input type="checkbox" class="cbdc-bulk-check-item-posts" name="items[]" value="' . esc_attr($site_id . '|' . $post_id) . '" form="cbdc-form-posts-bulk" />';
        }
        echo '</td>';

        echo '<td>' . esc_html(number_format_i18n($post_id)) . '</td>';

        echo '<td class="cbdc-mono">';
        if ('' === $title) {
            echo '<em>' . esc_html__('(no title)', 'codingbunny-database-cleaner') . '</em>';
        } else {
            echo esc_html($title);
        }
        echo '</td>';

        echo '<td>' . esc_html($post_type) . '</td>';
        echo '<td><span class="' . esc_attr($status_class) . '">' . esc_html($status_label) . '</span></td>';
        echo '<td>' . esc_html($post_date) . '</td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        if ($is_deletable) {
            printf(
                '<button type="submit" form="cbdc-form-posts-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
                esc_url($this->get_posts_action_url('cbdc_delete_post_single', ['post_id' => $post_id, 'site_id' => $site_id])),
                esc_attr__('Delete this post?', 'codingbunny-database-cleaner'),
                esc_html__('Delete', 'codingbunny-database-cleaner')
            );
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }

        echo '</div></td>';
        echo '</tr>';
    }

    private function cbdc_post_status_label($post_status, $post_type = '')
    {
        if ('inherit' === $post_status) {
            return 'attachment' === $post_type ? __('Attachment', 'codingbunny-database-cleaner') : __('Revision', 'codingbunny-database-cleaner');
        }

        switch ($post_status) {
            case 'publish':
                return __('Published', 'codingbunny-database-cleaner');
            case 'draft':
                return __('Draft', 'codingbunny-database-cleaner');
            case 'auto-draft':
                return __('Auto Draft', 'codingbunny-database-cleaner');
            case 'pending':
                return __('Pending', 'codingbunny-database-cleaner');
            case 'private':
                return __('Private', 'codingbunny-database-cleaner');
            case 'trash':
                return __('Trash', 'codingbunny-database-cleaner');
            case 'future':
                return __('Scheduled', 'codingbunny-database-cleaner');
            default:
                return $post_status;
        }
    }

    protected function parse_posted_post_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $parts = explode('|', $value, 2);

            if (2 !== count($parts)) {
                $post_id = absint($value);

                if ($post_id > 0) {
                    $items[] = ['post_id' => $post_id, 'site_id' => (int) get_current_blog_id()];
                }

                continue;
            }

            $site_id = absint($parts[0]);
            $post_id = absint($parts[1]);

            if ($post_id <= 0) {
                continue;
            }

            $items[] = ['post_id' => $post_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()];
        }

        return $items;
    }

    protected function filter_deletable_post_items(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $site_id = isset($item['site_id']) ? cbdc_posts_resolve_site_id($item['site_id']) : 0;
            $post_id = isset($item['post_id']) ? absint($item['post_id']) : 0;

            if ($site_id <= 0 || $post_id <= 0) {
                continue;
            }

            $by_site[$site_id][$post_id] = $post_id;
        }

        $allowed = [];

        foreach ($by_site as $site_id => $ids) {
            foreach (cbdc_posts_filter_deletable_ids($site_id, array_values($ids)) as $post_id) {
                $allowed[] = ['post_id' => (int) $post_id, 'site_id' => (int) $site_id];
            }
        }

        return $allowed;
    }

    protected function redirect_posts_result($notice, $posts_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'posts'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $posts_notice) {
            $args['cbdc_posts_notice'] = $posts_notice;
        }

        $skipped = (int) cbdc_posts_state('skipped');
        $refused = (int) cbdc_posts_state('protected');

        if ($skipped > 0) {
            $args['cbdc_posts_skipped'] = $skipped;
        }

        if ($refused > 0) {
            $args['cbdc_posts_refused'] = $refused;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_posts_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('posts', 'invalid_request'));
        exit();
    }

    public function handle_delete_posts_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_posts_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_revisions', 'delete_auto_drafts', 'delete_trash'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_posts_invalid();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('all' !== $site_id_filter && cbdc_posts_resolve_site_id($site_id_filter) <= 0) {
            $this->redirect_posts_result('', 'site_denied');
        }

        $type_map = [
            'delete_revisions' => 'revision',
            'delete_auto_drafts' => 'auto-draft',
            'delete_trash' => 'trash',
        ];

        if (isset($type_map[$bulk_action])) {
            $deleted = cbdc_delete_posts_by_cleanup_type($type_map[$bulk_action], $site_id_filter);
            $this->flush_all_caches();
            $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
        }

        $to_delete = $this->filter_deletable_post_items($this->parse_posted_post_items());

        if (empty($to_delete)) {
            $this->redirect_posts_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_posts_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_post_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_post_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $post_id = isset($_REQUEST['post_id']) ? absint(wp_unslash($_REQUEST['post_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($post_id <= 0) {
            $this->redirect_posts_invalid();
        }

        if ($site_id > 0 && cbdc_posts_resolve_site_id($site_id) <= 0) {
            $this->redirect_posts_result('', 'site_denied');
        }

        $allowed = $this->filter_deletable_post_items([
            ['post_id' => $post_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()],
        ]);

        if (empty($allowed)) {
            $this->redirect_posts_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_posts_by_ids($allowed);
        $this->flush_all_caches();

        $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_revisions()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_revisions', 'cbdc_nonce');

        $deleted = cbdc_delete_posts_by_cleanup_type('revision');
        $this->flush_all_caches();

        $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_auto_drafts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_auto_drafts', 'cbdc_nonce');

        $deleted = cbdc_delete_posts_by_cleanup_type('auto-draft');
        $this->flush_all_caches();

        $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_trash_posts()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_trash_posts', 'cbdc_nonce');

        $deleted = cbdc_delete_posts_by_cleanup_type('trash');
        $this->flush_all_caches();

        $this->redirect_posts_result($deleted > 0 ? 'posts_deleted' : 'nothing_to_delete');
    }
}
