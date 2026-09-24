<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_COMMENTS_CACHE_TTL') || define('CBDC_COMMENTS_CACHE_TTL', 2 * MINUTE_IN_SECONDS);
defined('CBDC_COMMENTS_COUNTS_CACHE_TTL') || define('CBDC_COMMENTS_COUNTS_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_COMMENTS_BYTES_CACHE_TTL') || define('CBDC_COMMENTS_BYTES_CACHE_TTL', HOUR_IN_SECONDS);
defined('CBDC_COMMENTS_CACHE_MAX_BYTES') || define('CBDC_COMMENTS_CACHE_MAX_BYTES', 1048576);
defined('CBDC_COMMENTS_DELETE_BATCH') || define('CBDC_COMMENTS_DELETE_BATCH', 200);
defined('CBDC_COMMENTS_LOOKUP_CHUNK') || define('CBDC_COMMENTS_LOOKUP_CHUNK', 500);
defined('CBDC_COMMENTS_BATCH_DELAY') || define('CBDC_COMMENTS_BATCH_DELAY', 0);
defined('CBDC_COMMENTS_MAX_DELETES_PER_OPERATION') || define('CBDC_COMMENTS_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_COMMENTS_MAX_ROWS') || define('CBDC_COMMENTS_MAX_ROWS', 2000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_COMMENTS_CACHE_KEY_PREFIX') || define('CBDC_COMMENTS_CACHE_KEY_PREFIX', 'cbdc_comments_');
defined('CBDC_COMMENTS_CACHE_VERSION_OPTION') || define('CBDC_COMMENTS_CACHE_VERSION_OPTION', 'cbdc_comments_cache_version');
defined('CBDC_COMMENTS_PER_PAGE_DEFAULT') || define('CBDC_COMMENTS_PER_PAGE_DEFAULT', 50);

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

function cbdc_comments_state($key, $value = null)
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

function cbdc_comments_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Comments] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_comments_cache_version()
{
    $version = (int) get_site_option(CBDC_COMMENTS_CACHE_VERSION_OPTION, 1);

    return $version > 0 ? $version : 1;
}

function cbdc_comments_bump_cache_version()
{
    update_site_option(CBDC_COMMENTS_CACHE_VERSION_OPTION, cbdc_comments_cache_version() + 1);
}

function cbdc_comments_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';

    return CBDC_COMMENTS_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_comments_cache_version() . '|' . implode(',', cbdc_comments_excluded_types()) . '|' . implode(',', cbdc_comments_excluded_post_types()));
}

function cbdc_comments_sanitize_list($values)
{
    $clean = [];

    foreach ((array) $values as $value) {
        $value = sanitize_key((string) $value);

        if ('' !== $value) {
            $clean[] = $value;
        }
    }

    $clean = array_values(array_unique($clean));
    sort($clean);

    return $clean;
}

function cbdc_comments_excluded_types()
{
    return cbdc_comments_sanitize_list(apply_filters('cbdc_comments_excluded_types', []));
}

function cbdc_comments_excluded_post_types()
{
    return cbdc_comments_sanitize_list(apply_filters('cbdc_comments_excluded_post_types', (array) apply_filters('cbdc_posts_excluded_post_types', [])));
}

function cbdc_comments_orphan_sql()
{
    global $wpdb;

    return '( p.ID IS NULL OR ( c.comment_parent > 0 AND NOT EXISTS ( SELECT 1 FROM ' . $wpdb->comments . ' cbdc_pc WHERE cbdc_pc.comment_ID = c.comment_parent ) ) )';
}

function cbdc_comments_exclusion()
{
    global $wpdb;

    $types = cbdc_comments_excluded_types();
    $post_types = cbdc_comments_excluded_post_types();
    $parts = [];
    $params = [];

    if (!empty($types)) {
        $parts[] = 'c.comment_type NOT IN ( ' . implode(', ', array_fill(0, count($types), '%s')) . ' )';
        $params = array_merge($params, $types);
    }

    if (!empty($post_types)) {
        $parts[] = 'NOT EXISTS ( SELECT 1 FROM ' . $wpdb->posts . ' cbdc_cp WHERE cbdc_cp.ID = c.comment_post_ID AND cbdc_cp.post_type IN ( ' . implode(', ', array_fill(0, count($post_types), '%s')) . ' ) )';
        $params = array_merge($params, $post_types);
    }

    return ['sql' => empty($parts) ? '' : '( ' . implode(' AND ', $parts) . ' )', 'params' => $params];
}

function cbdc_comments_cache_id($suffix)
{
    return cbdc_comments_cache_key() . '_' . sanitize_key((string) $suffix);
}

function cbdc_comments_cache_get($suffix)
{
    $key = cbdc_comments_cache_id($suffix);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_COMMENTS_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_COMMENTS_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_comments_cache_set($suffix, $data, $ttl = null)
{
    $key = cbdc_comments_cache_id($suffix);
    $ttl = null === $ttl ? (int) CBDC_COMMENTS_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_comments_cache_max_bytes', CBDC_COMMENTS_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_comments_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_COMMENTS_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_comments_cache()
{
    cbdc_comments_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_COMMENTS_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }
}

function cbdc_comments_user_can_read_network()
{
    if (!is_multisite()) {
        return true;
    }

    if (!function_exists('is_user_logged_in') || !is_user_logged_in()) {
        return true;
    }

    return current_user_can('manage_network');
}

function cbdc_get_comments_site_ids()
{
    if (!is_multisite()) {
        return [(int) get_current_blog_id()];
    }

    if (!cbdc_comments_user_can_read_network()) {
        return [(int) get_current_blog_id()];
    }

    $cached = cbdc_comments_cache_get('site_ids');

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

    cbdc_comments_cache_set('site_ids', $site_ids, DAY_IN_SECONDS);

    return $site_ids;
}

function cbdc_comments_resolve_site_id($site_id)
{
    $site_id = absint($site_id);

    if ($site_id <= 0) {
        return (int) get_current_blog_id();
    }

    if ($site_id === (int) get_current_blog_id()) {
        return $site_id;
    }

    return in_array($site_id, cbdc_get_comments_site_ids(), true) ? $site_id : 0;
}

function cbdc_comments_target_site_ids($site_id_filter = 'all')
{
    if ('all' === (string) $site_id_filter || '' === (string) $site_id_filter) {
        return cbdc_get_comments_site_ids();
    }

    $resolved = cbdc_comments_resolve_site_id($site_id_filter);

    return $resolved > 0 ? [$resolved] : [];
}

function cbdc_comments_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_comments_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_comments_allowed_filters()
{
    return ['all', 'approved', 'unapproved', 'spam', 'trash', 'orphan', 'pingback', 'trackback'];
}

function cbdc_comments_filter_clause($filter)
{
    switch ((string) $filter) {
        case 'approved':
            return ['sql' => 'c.comment_approved = %s', 'params' => ['1'], 'needs_join' => false];
        case 'unapproved':
            return ['sql' => 'c.comment_approved = %s', 'params' => ['0'], 'needs_join' => false];
        case 'spam':
            return ['sql' => 'c.comment_approved = %s', 'params' => ['spam'], 'needs_join' => false];
        case 'trash':
            return ['sql' => 'c.comment_approved = %s', 'params' => ['trash'], 'needs_join' => false];
        case 'pingback':
            return ['sql' => 'c.comment_type = %s', 'params' => ['pingback'], 'needs_join' => false];
        case 'trackback':
            return ['sql' => 'c.comment_type = %s', 'params' => ['trackback'], 'needs_join' => false];
        case 'orphan':
            return ['sql' => cbdc_comments_orphan_sql(), 'params' => [], 'needs_join' => true];
        default:
            return ['sql' => '', 'params' => [], 'needs_join' => false];
    }
}

function cbdc_comments_where($filter, $search = '')
{
    global $wpdb;

    $parts = [];
    $params = [];

    $exclusion = cbdc_comments_exclusion();

    if ('' !== $exclusion['sql']) {
        $parts[] = $exclusion['sql'];
        $params = array_merge($params, $exclusion['params']);
    }

    $clause = cbdc_comments_filter_clause($filter);

    if ('' !== $clause['sql']) {
        $parts[] = $clause['sql'];
        $params = array_merge($params, $clause['params']);
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'c.comment_author LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return [
        'sql' => empty($parts) ? '1 = 1' : implode(' AND ', $parts),
        'params' => $params,
        'needs_join' => !empty($clause['needs_join']),
    ];
}

function cbdc_comments_from_clause($with_join = true)
{
    global $wpdb;

    if (!$with_join) {
        return ' FROM ' . $wpdb->comments . ' c';
    }

    return ' FROM ' . $wpdb->comments . ' c LEFT JOIN ' . $wpdb->posts . ' p ON c.comment_post_ID = p.ID';
}

function cbdc_comments_select_columns()
{
    return 'SELECT c.comment_ID, c.comment_post_ID, c.comment_author, c.comment_type, c.comment_approved,
			LENGTH(c.comment_content) AS val_len,
			SUBSTRING(c.comment_content, 1, 81) AS content_preview,
			CASE WHEN p.ID IS NOT NULL THEN 1 ELSE 0 END AS post_exists,
			CASE WHEN ' . cbdc_comments_orphan_sql() . ' THEN 1 ELSE 0 END AS is_orphan';
}

function cbdc_comments_run_var($sql, array $params)
{
    global $wpdb;

    return $wpdb->get_var(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_comments_run_col($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_col(empty($params) ? $sql : $wpdb->prepare($sql, $params)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_comments_run_results($sql, array $params)
{
    global $wpdb;

    return (array) $wpdb->get_results(empty($params) ? $sql : $wpdb->prepare($sql, $params), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

function cbdc_comments_empty_matrix()
{
    return [
        'all' => 0,
        'approved' => 0,
        'unapproved' => 0,
        'spam' => 0,
        'trash' => 0,
        'pingback' => 0,
        'trackback' => 0,
    ];
}

function cbdc_comments_site_matrix($site_id)
{
    global $wpdb;

    $site_id = (int) $site_id;
    $suffix = 'matrix_' . $site_id;

    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_comments_switch($site_id);

    $exclusion = cbdc_comments_exclusion();

    if ('' === $exclusion['sql']) {
        $rows = $wpdb->get_results(
            'SELECT comment_approved, comment_type, COUNT(*) AS n FROM ' . $wpdb->comments . ' GROUP BY comment_approved, comment_type', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            ARRAY_A
        );
    } else {
        $rows = cbdc_comments_run_results('SELECT c.comment_approved, c.comment_type, COUNT(*) AS n FROM ' . $wpdb->comments . ' c WHERE ' . $exclusion['sql'] . ' GROUP BY c.comment_approved, c.comment_type', $exclusion['params']);
    }

    cbdc_comments_restore();

    $counts = cbdc_comments_empty_matrix();

    foreach ((array) $rows as $row) {
        $approved = isset($row['comment_approved']) ? (string) $row['comment_approved'] : '';
        $type = isset($row['comment_type']) ? (string) $row['comment_type'] : '';
        $n = isset($row['n']) ? (int) $row['n'] : 0;

        $counts['all'] += $n;

        if ('1' === $approved) {
            $counts['approved'] += $n;
        } elseif ('0' === $approved) {
            $counts['unapproved'] += $n;
        } elseif ('spam' === $approved) {
            $counts['spam'] += $n;
        } elseif ('trash' === $approved) {
            $counts['trash'] += $n;
        }

        if ('pingback' === $type) {
            $counts['pingback'] += $n;
        } elseif ('trackback' === $type) {
            $counts['trackback'] += $n;
        }
    }

    cbdc_comments_cache_set($suffix, $counts, CBDC_COMMENTS_COUNTS_CACHE_TTL);

    return $counts;
}

function cbdc_comments_count_orphans($site_id, $search = '')
{
    $site_id = (int) $site_id;
    $search = sanitize_text_field((string) $search);
    $suffix = 'orphan_count_' . $site_id . '_' . md5($search);

    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $where = cbdc_comments_where('orphan', $search);

    cbdc_comments_switch($site_id);
    $count = (int) cbdc_comments_run_var('SELECT COUNT(*)' . cbdc_comments_from_clause(true) . ' WHERE ' . $where['sql'], $where['params']);
    cbdc_comments_restore();

    cbdc_comments_cache_set($suffix, $count, CBDC_COMMENTS_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_comments_site_bytes($site_id)
{
    $site_id = (int) $site_id;

    if (!apply_filters('cbdc_comments_compute_bytes', true, $site_id)) {
        return ['total' => 0, 'orphan' => 0];
    }

    $suffix = 'bytes_' . $site_id;
    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_comments_switch($site_id);

    $exclusion = cbdc_comments_exclusion();
    $and = '' === $exclusion['sql'] ? '' : ' AND ' . $exclusion['sql'];

    $total = (int) cbdc_comments_run_var('SELECT SUM(LENGTH(c.comment_content))' . cbdc_comments_from_clause(false) . ('' === $exclusion['sql'] ? '' : ' WHERE ' . $exclusion['sql']), $exclusion['params']);
    $orphan = (int) cbdc_comments_run_var('SELECT SUM(LENGTH(c.comment_content))' . cbdc_comments_from_clause(true) . ' WHERE ' . cbdc_comments_orphan_sql() . $and, $exclusion['params']);

    cbdc_comments_restore();

    $bytes = ['total' => $total, 'orphan' => $orphan];

    cbdc_comments_cache_set($suffix, $bytes, (int) apply_filters('cbdc_comments_bytes_cache_ttl', CBDC_COMMENTS_BYTES_CACHE_TTL, $site_id));

    return $bytes;
}

function cbdc_comments_count_site($site_id, $filter = 'all', $search = '')
{
    $site_id = (int) $site_id;
    $filter = (string) $filter;
    $search = sanitize_text_field((string) $search);

    if ('orphan' === $filter) {
        return cbdc_comments_count_orphans($site_id, $search);
    }

    if ('' === $search) {
        $matrix = cbdc_comments_site_matrix($site_id);

        return isset($matrix[$filter]) ? (int) $matrix[$filter] : (int) $matrix['all'];
    }

    $suffix = 'count_' . $site_id . '_' . md5($filter . '|' . $search);
    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    $where = cbdc_comments_where($filter, $search);

    cbdc_comments_switch($site_id);
    $count = (int) cbdc_comments_run_var('SELECT COUNT(*)' . cbdc_comments_from_clause($where['needs_join']) . ' WHERE ' . $where['sql'], $where['params']);
    cbdc_comments_restore();

    cbdc_comments_cache_set($suffix, $count);

    return $count;
}

function cbdc_comments_orderby_sql($orderby)
{
    $map = [
        'comment_id' => 'c.comment_ID',
        'post_id' => 'c.comment_post_ID',
        'author' => 'c.comment_author',
        'type' => 'c.comment_type',
        'approved' => 'c.comment_approved',
        'size_bytes' => 'val_len',
        'site_id' => 'c.comment_ID',
    ];

    return isset($map[$orderby]) ? $map[$orderby] : 'c.comment_ID';
}

function cbdc_comments_shape_row(array $row, $site_id)
{
    $comment_id = isset($row['comment_ID']) ? (int) $row['comment_ID'] : 0;
    $post_id = isset($row['comment_post_ID']) ? (int) $row['comment_post_ID'] : 0;
    $author = isset($row['comment_author']) ? (string) $row['comment_author'] : '';
    $type = isset($row['comment_type']) ? (string) $row['comment_type'] : 'comment';
    $approved = isset($row['comment_approved']) ? (string) $row['comment_approved'] : '1';
    $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
    $raw_preview = isset($row['content_preview']) ? (string) $row['content_preview'] : '';
    $post_exists = !empty($row['post_exists']);
    $orphan = isset($row['is_orphan']) ? !empty($row['is_orphan']) : !$post_exists;

    $preview = mb_strlen($raw_preview, 'UTF-8') > 80 ? mb_substr($raw_preview, 0, 80, 'UTF-8') . '…' : $raw_preview;

    return [
        'comment_id' => $comment_id,
        'post_id' => $post_id,
        'author' => $author,
        'type' => '' === $type ? 'comment' : $type,
        'approved' => $approved,
        'value' => $preview,
        'size_bytes' => $val_len,
        'orphan' => $orphan ? 1 : 0,
        'post_exists' => $post_exists ? 1 : 0,
        'site_id' => (int) $site_id,
    ];
}

function cbdc_comments_fetch_site($site_id, $filter, $search, $orderby, $order, $limit, $offset)
{
    $site_id = (int) $site_id;
    $limit = max(0, (int) $limit);
    $offset = max(0, (int) $offset);

    if ($limit <= 0) {
        return [];
    }

    $where = cbdc_comments_where($filter, $search);
    $column = cbdc_comments_orderby_sql($orderby);
    $direction = 'desc' === strtolower((string) $order) ? 'DESC' : 'ASC';

    $sql =
        cbdc_comments_select_columns() .
        cbdc_comments_from_clause(true) .
        ' WHERE ' .
        $where['sql'] .
        ' ORDER BY ' .
        $column .
        ' ' .
        $direction .
        ', c.comment_ID ' .
        $direction .
        ' LIMIT %d OFFSET %d';

    cbdc_comments_switch($site_id);
    $rows = cbdc_comments_run_results($sql, array_merge($where['params'], [$limit, $offset]));
    cbdc_comments_restore();

    $out = [];

    foreach ($rows as $row) {
        $out[] = cbdc_comments_shape_row($row, $site_id);
    }

    return $out;
}

function cbdc_comments_cleanable_where()
{
    $exclusion = cbdc_comments_exclusion();
    $where = ' WHERE c.comment_approved IN ( %s, %s ) OR c.comment_type IN ( %s, %s ) OR ' . cbdc_comments_orphan_sql();

    return '' === $exclusion['sql'] ? $where : ' WHERE ( c.comment_approved IN ( %s, %s ) OR c.comment_type IN ( %s, %s ) OR ' . cbdc_comments_orphan_sql() . ' ) AND ' . $exclusion['sql'];
}

function cbdc_comments_cleanable_params()
{
    return array_merge(['spam', 'trash', 'pingback', 'trackback'], cbdc_comments_exclusion()['params']);
}

function cbdc_comments_count_cleanable_site($site_id)
{
    $site_id = (int) $site_id;
    $suffix = 'cleanable_' . $site_id;
    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    cbdc_comments_switch($site_id);

    $params = cbdc_comments_cleanable_params();
    $where = cbdc_comments_cleanable_where();

    $count = (int) cbdc_comments_run_var('SELECT COUNT(*)' . cbdc_comments_from_clause(true) . $where, $params);
    $bytes = (int) cbdc_comments_run_var('SELECT SUM(LENGTH(c.comment_content))' . cbdc_comments_from_clause(true) . $where, $params);

    cbdc_comments_restore();

    $result = ['count' => $count, 'bytes' => $bytes];

    cbdc_comments_cache_set($suffix, $result, CBDC_COMMENTS_COUNTS_CACHE_TTL);

    return $result;
}

function cbdc_comments_count_cleanable($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_comments_target_site_ids($site_id_filter) as $site_id) {
        $row = cbdc_comments_count_cleanable_site($site_id);
        $count += (int) $row['count'];
        $bytes += (int) $row['bytes'];
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_comments_counts($site_id_filter = 'all')
{
    $counts = [
        'all' => 0,
        'approved' => 0,
        'unapproved' => 0,
        'spam' => 0,
        'trash' => 0,
        'orphan' => 0,
        'pingback' => 0,
        'trackback' => 0,
    ];

    foreach (cbdc_comments_target_site_ids($site_id_filter) as $site_id) {
        $matrix = cbdc_comments_site_matrix($site_id);

        foreach ($matrix as $key => $value) {
            $counts[$key] += (int) $value;
        }

        $counts['orphan'] += cbdc_comments_count_orphans($site_id, '');
    }

    return $counts;
}

function cbdc_get_comments_page(array $args = [])
{
    $defaults = [
        'filter' => 'all',
        'search' => '',
        'orderby' => 'comment_id',
        'order' => 'asc',
        'paged' => 1,
        'per_page' => CBDC_COMMENTS_PER_PAGE_DEFAULT,
        'site_id_filter' => 'all',
    ];

    $args = array_merge($defaults, $args);

    $filter = in_array((string) $args['filter'], cbdc_comments_allowed_filters(), true) ? (string) $args['filter'] : 'all';
    $search = sanitize_text_field((string) $args['search']);
    $per_page = max(1, (int) $args['per_page']);
    $paged = max(1, (int) $args['paged']);

    $sites = cbdc_comments_target_site_ids($args['site_id_filter']);

    $per_site = [];
    $total = 0;

    foreach ($sites as $site_id) {
        $count = cbdc_comments_count_site($site_id, $filter, $search);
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

        foreach (cbdc_comments_fetch_site($site_id, $filter, $search, $args['orderby'], $args['order'], $need, $offset) as $row) {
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

function cbdc_get_comments_summary_data($site_id_filter = 'all')
{
    $suffix = 'summary_' . md5((string) $site_id_filter);
    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $counts = cbdc_get_comments_counts($site_id_filter);
    $total_bytes = 0;
    $orphan_bytes = 0;

    foreach (cbdc_comments_target_site_ids($site_id_filter) as $site_id) {
        $bytes = cbdc_comments_site_bytes($site_id);
        $total_bytes += (int) $bytes['total'];
        $orphan_bytes += (int) $bytes['orphan'];
    }

    $summary = [
        'count' => (int) $counts['all'],
        'total' => (int) $counts['all'],
        'approved' => (int) $counts['approved'],
        'spam' => (int) $counts['spam'],
        'trash' => (int) $counts['trash'],
        'unapproved' => (int) $counts['unapproved'],
        'orphans' => (int) $counts['orphan'],
        'orphan_bytes' => (int) $orphan_bytes,
        'pingbacks' => (int) $counts['pingback'],
        'trackbacks' => (int) $counts['trackback'],
        'total_bytes' => (int) $total_bytes,
    ];

    cbdc_comments_cache_set($suffix, $summary, CBDC_COMMENTS_COUNTS_CACHE_TTL);

    return $summary;
}

function cbdc_build_comments_data($search = '')
{
    $search = sanitize_text_field((string) $search);

    $max_rows = (int) apply_filters('cbdc_comments_max_rows', CBDC_COMMENTS_MAX_ROWS);
    $max_rows = $max_rows > 0 ? $max_rows : CBDC_COMMENTS_MAX_ROWS;

    $rows = [];
    $total = 0;

    foreach (cbdc_get_comments_site_ids() as $site_id) {
        $count = cbdc_comments_count_site($site_id, 'all', $search);
        $total += $count;

        $remaining = $max_rows - count($rows);

        if ($remaining > 0 && $count > 0) {
            foreach (cbdc_comments_fetch_site($site_id, 'all', $search, 'comment_id', 'asc', $remaining, 0) as $row) {
                $rows[] = $row;
            }
        }
    }

    $summary = cbdc_get_comments_summary_data('all');
    $summary['count'] = $total;
    $summary['total'] = $total;

    return [
        'rows' => $rows,
        'total' => $total,
        'truncated' => $total > count($rows) ? 1 : 0,
        'summary' => $summary,
    ];
}

function cbdc_get_comments_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_comments_cache_get($suffix);

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        return $cached;
    }

    $data = cbdc_build_comments_data($search);
    cbdc_comments_cache_set($suffix, $data);

    return $data;
}

function cbdc_get_comments_info($search = '')
{
    $payload = cbdc_get_comments_payload($search);

    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_comments_count()
{
    $summary = cbdc_get_comments_summary_data('all');

    return isset($summary['count']) ? (int) $summary['count'] : 0;
}

function cbdc_get_comments_summary()
{
    return cbdc_get_comments_summary_data('all');
}

function cbdc_get_protected_comment_ids()
{
    return array_values(array_filter(array_map('absint', (array) apply_filters('cbdc_protected_comment_ids', []))));
}

function cbdc_comment_is_deletable(array $row)
{
    $comment_id = isset($row['comment_ID']) ? (int) $row['comment_ID'] : (isset($row['comment_id']) ? (int) $row['comment_id'] : 0);

    if ($comment_id <= 0) {
        return false;
    }

    if (in_array($comment_id, cbdc_get_protected_comment_ids(), true)) {
        return false;
    }

    return (bool) apply_filters('cbdc_comment_is_deletable', true, $row);
}

function cbdc_comments_filter_deletable_ids($site_id, array $comment_ids)
{
    global $wpdb;

    $comment_ids = array_values(array_unique(array_filter(array_map('absint', $comment_ids))));

    if (empty($comment_ids)) {
        return [];
    }

    $chunk_size = max(1, (int) apply_filters('cbdc_comments_lookup_chunk', CBDC_COMMENTS_LOOKUP_CHUNK));

    cbdc_comments_switch($site_id);

    $allowed = [];

    foreach (array_chunk($comment_ids, $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%d'));

        $exclusion = cbdc_comments_exclusion();
        $sql =
            'SELECT c.comment_ID, c.comment_approved, c.comment_type, CASE WHEN p.ID IS NOT NULL THEN 1 ELSE 0 END AS post_exists' .
            cbdc_comments_from_clause(true) .
            ' WHERE c.comment_ID IN ( ' .
            $placeholders .
            ' )' .
            ('' === $exclusion['sql'] ? '' : ' AND ' . $exclusion['sql']);

        foreach (cbdc_comments_run_results($sql, array_merge($chunk, $exclusion['params'])) as $row) {
            if (cbdc_comment_is_deletable($row)) {
                $allowed[] = (int) $row['comment_ID'];
            }
        }
    }

    cbdc_comments_restore();

    return $allowed;
}

function cbdc_comments_delete_ids_on_site($site_id, array $comment_ids, $budget)
{
    $comment_ids = array_values(array_unique(array_filter(array_map('absint', $comment_ids))));
    $budget = (int) $budget;

    if (empty($comment_ids) || $budget <= 0) {
        return 0;
    }

    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY));

    if (count($comment_ids) > $budget) {
        $comment_ids = array_slice($comment_ids, 0, $budget);
    }

    cbdc_comments_switch($site_id);

    $deleted = 0;
    $chunks = array_chunk($comment_ids, $batch);
    $last = count($chunks) - 1;

    foreach ($chunks as $position => $chunk) {
        foreach ($chunk as $id) {
            if (wp_delete_comment((int) $id, true)) {
                $deleted++;
            }
        }

        if ($delay > 0 && $position < $last) {
            sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
        }
    }

    cbdc_comments_restore();

    return $deleted;
}

function cbdc_delete_comments_by_ids($comment_ids_with_site)
{
    if (empty($comment_ids_with_site)) {
        return 0;
    }

    $by_site = [];
    $requested = 0;

    foreach ((array) $comment_ids_with_site as $row) {
        if (is_array($row) && isset($row['comment_id'])) {
            $site_id = isset($row['site_id']) ? cbdc_comments_resolve_site_id($row['site_id']) : (int) get_current_blog_id();
            $comment_id = absint($row['comment_id']);
        } else {
            $site_id = (int) get_current_blog_id();
            $comment_id = absint($row);
        }

        if ($site_id <= 0 || $comment_id <= 0) {
            continue;
        }

        $by_site[$site_id][$comment_id] = $comment_id;
        $requested++;
    }

    if (empty($by_site)) {
        cbdc_comments_state('skipped', 0);
        cbdc_comments_state('protected', 0);

        return 0;
    }

    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $validate = (bool) apply_filters('cbdc_comments_validate_ids', true);

    $deleted = 0;
    $refused = 0;

    foreach ($by_site as $site_id => $ids) {
        if ($budget <= 0) {
            break;
        }

        $ids = array_values($ids);

        if ($validate) {
            $allowed = cbdc_comments_filter_deletable_ids($site_id, $ids);
            $refused += count($ids) - count($allowed);
        } else {
            $allowed = $ids;
        }

        if (empty($allowed)) {
            continue;
        }

        $removed = cbdc_comments_delete_ids_on_site($site_id, $allowed, $budget);

        $deleted += $removed;
        $budget -= $removed;
    }

    cbdc_comments_state('protected', $refused);

    $skipped = $requested - $deleted - $refused;
    cbdc_comments_state('skipped', $skipped > 0 ? $skipped : 0);

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

function cbdc_comments_delete_by_filter($filter, $site_id_filter = 'all')
{
    if (!in_array((string) $filter, cbdc_comments_allowed_filters(), true) || 'all' === (string) $filter) {
        return 0;
    }

    $sites = cbdc_comments_target_site_ids($site_id_filter);

    if (empty($sites)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_comments_max_deletes_per_operation', CBDC_COMMENTS_MAX_DELETES_PER_OPERATION);
    $budget = $max > 0 ? $max : PHP_INT_MAX;
    $batch = max(1, (int) apply_filters('cbdc_comments_delete_batch', CBDC_COMMENTS_DELETE_BATCH));
    $delay = max(0, (int) apply_filters('cbdc_comments_batch_delay', CBDC_COMMENTS_BATCH_DELAY));

    $where = cbdc_comments_where($filter, '');
    $deleted = 0;

    foreach ($sites as $site_id) {
        if ($budget <= 0) {
            break;
        }

        cbdc_comments_switch($site_id);

        $sql = 'SELECT c.comment_ID' . cbdc_comments_from_clause(true) . ' WHERE ' . $where['sql'] . ' ORDER BY c.comment_ID ASC LIMIT %d';

        while ($budget > 0) {
            $take = (int) min($batch, $budget);
            $ids = array_map('absint', cbdc_comments_run_col($sql, array_merge($where['params'], [$take])));
            $ids = array_values(array_filter($ids));

            if (empty($ids)) {
                break;
            }

            $removed = 0;

            foreach ($ids as $id) {
                if (wp_delete_comment((int) $id, true)) {
                    $removed++;
                    $budget--;
                }

                if ($budget <= 0) {
                    break;
                }
            }

            $deleted += $removed;

            if (0 === $removed) {
                cbdc_comments_log(sprintf('cleanup "%s" made no progress on site %d, aborting', $filter, (int) $site_id));
                break;
            }

            if (count($ids) < $take) {
                break;
            }

            if ($delay > 0) {
                sleep($delay); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_sleep
            }
        }

        cbdc_comments_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_comments_cache();
    }

    return $deleted;
}

function cbdc_delete_comments_by_status($status, $site_id_filter = 'all')
{
    $map = ['spam' => 'spam', 'trash' => 'trash', '0' => 'unapproved'];

    if (!isset($map[(string) $status])) {
        return 0;
    }

    return cbdc_comments_delete_by_filter($map[(string) $status], $site_id_filter);
}

function cbdc_delete_orphan_comments($site_id_filter = 'all')
{
    return cbdc_comments_delete_by_filter('orphan', $site_id_filter);
}

function cbdc_delete_comments_by_type($type, $site_id_filter = 'all')
{
    if (!in_array((string) $type, ['pingback', 'trackback'], true)) {
        return 0;
    }

    return cbdc_comments_delete_by_filter((string) $type, $site_id_filter);
}

function cbdc_comments_notice_map()
{
    return [
        'not_deletable' => ['notice notice-error', __('That comment is protected and was not deleted.', 'codingbunny-database-cleaner')],
        'site_denied' => ['notice notice-error', __('You do not have permission to manage comments for that site.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_comments_admin_notices()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $notice = isset($_GET['cbdc_comments_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_comments_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $skipped = isset($_GET['cbdc_comments_skipped']) ? absint(wp_unslash($_GET['cbdc_comments_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $refused = isset($_GET['cbdc_comments_refused']) ? absint(wp_unslash($_GET['cbdc_comments_refused'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    $map = cbdc_comments_notice_map();

    if ('' !== $notice && isset($map[$notice])) {
        echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($map[$notice][1]) . '</p></div>';
    }

    $parts = [];

    if ($refused > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of comments that were refused */
            _n('%s comment was skipped because it no longer exists or is protected.', '%s comments were skipped because they no longer exist or are protected.', $refused, 'codingbunny-database-cleaner'),
            number_format_i18n($refused)
        );
    }

    if ($skipped > 0) {
        $parts[] = sprintf(
            /* translators: %s: Number of comments that were not processed */
            _n('%s comment was skipped because of the per-operation limit.', '%s comments were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
            number_format_i18n($skipped)
        );
    }

    if (!empty($parts)) {
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(implode(' ', $parts)) . '</p></div>';
    }
}

if (is_admin()) {
    add_action('admin_notices', 'cbdc_comments_admin_notices');
}

trait CBDC_Admin_Comments
{
    protected function get_comments_action_url($action, array $extra = [])
    {
        return add_query_arg(array_merge(['action' => $action], $extra), admin_url('admin-post.php'));
    }

    protected function get_comments_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        unset($all_rows);

        return cbdc_get_comments_counts($site_id_filter);
    }

    protected function get_site_filter_options_comments()
    {
        if (!is_multisite()) {
            return [];
        }

        $allowed = cbdc_get_comments_site_ids();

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

    protected function enqueue_comments_inline_script()
    {
        if (wp_script_is('cbdc-comments-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-comments-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-comments-screen');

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
        var screen = document.querySelector(".cbdc-comments-screen");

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

        var siteFilter = document.getElementById("cbdc-site-filter-comments");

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

        wp_add_inline_script('cbdc-comments-screen', $script);
    }

    protected function print_comments_hidden_forms($site_id_filter = 'all')
    {
        $post_url = esc_url(admin_url('admin-post.php'));

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-comments-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_comments_bulk" />';
        echo '<input type="hidden" name="cbdc_site_id" value="' . esc_attr((string) $site_id_filter) . '" />';
        wp_nonce_field('cbdc_delete_comments_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-comments-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_comment_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function render_comments_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['comment_id', 'post_id', 'author', 'type', 'approved', 'size_bytes', 'site_id'];
        $allowed_filters = cbdc_comments_allowed_filters();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'comment_id');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'comment_id';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = max(1, (int) apply_filters('cbdc_comments_per_page', CBDC_COMMENTS_PER_PAGE_DEFAULT));

        if ('all' !== $site_id_filter) {
            $resolved = cbdc_comments_resolve_site_id($site_id_filter);
            $site_id_filter = $resolved > 0 ? (string) $resolved : 'all';
        }

        $counts = $this->get_comments_tab_counts([], $site_id_filter);
        $site_opts = $this->get_site_filter_options_comments();

        $page = cbdc_get_comments_page([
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

        $this->enqueue_comments_inline_script();

        echo '<div class="cbdc-comments-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Comments', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Comments?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The wp_comments table stores all user interactions left on your site. This includes not only legitimate blog discussions and article replies, but also WooCommerce product reviews, pingbacks, trackbacks, and comments currently sitting in your moderation queue, spam folder, or trash.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Spam bots can flood your website with thousands of fake comments in a very short time. Even if your anti-spam plugin catches them, keeping thousands of spam or trashed comments in the wp_comments table drastically increases your database size. This bloat slows down comment moderation dashboard loads and forces your server to work harder to render real user discussions. A comment is considered orphaned when the post, page or product it belongs to, or the comment it replied to, no longer exists.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('comments');

        $filter_options = [
            'all' => __('All comments', 'codingbunny-database-cleaner'),
            'approved' => __('Approved', 'codingbunny-database-cleaner'),
            'unapproved' => __('Pending', 'codingbunny-database-cleaner'),
            'spam' => __('Spam', 'codingbunny-database-cleaner'),
            'trash' => __('Trash', 'codingbunny-database-cleaner'),
            'orphan' => __('Orphaned', 'codingbunny-database-cleaner'),
            'pingback' => __('Pingbacks', 'codingbunny-database-cleaner'),
            'trackback' => __('Trackbacks', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'comments',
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
                'tab' => 'comments',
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
        echo '<span>' . esc_html__('Filter Comments', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Comments', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by author…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-comments" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Spam', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-spam');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trash', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-trashed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Orphans', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-orphan');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Pingbacks', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-pingbacks');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Trackbacks', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('comments-trackbacks');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        $this->print_comments_hidden_forms($site_id_filter);

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-comments" form="cbdc-form-comments-bulk" name="cbdc-bulk-action" value="delete_selected" class="button button-small button-link-delete" title="%1$s" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s <span id="cbdc-bulk-selected-comments-count" class="cbdc-bulk-selected-count" style="margin-left:2px;display:none;"></span></button>',
            esc_attr__('Delete selected comments', 'codingbunny-database-cleaner'),
            esc_attr__('Are you sure you want to delete the selected comments?', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected comments', 'codingbunny-database-cleaner')
        );

        $this->render_comments_status_button(
            'delete_spam',
            $counts['spam'],
            /* translators: %d: Number of spam comments to delete. */
            __('Delete spam (%d)', 'codingbunny-database-cleaner'),
            __('Delete all spam comments? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_comments_status_button(
            'delete_trash',
            $counts['trash'],
            /* translators: %d: Number of trashed comments to delete. */
            __('Delete trash (%d)', 'codingbunny-database-cleaner'),
            __('Delete all trashed comments? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_comments_status_button(
            'delete_orphan',
            $counts['orphan'],
            /* translators: %d: Number of orphaned comments to delete. */
            __('Delete orphan (%d)', 'codingbunny-database-cleaner'),
            __('Delete all orphaned comments? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_comments_status_button(
            'delete_pingbacks',
            $counts['pingback'],
            /* translators: %d: Number of pingbacks to delete. */
            __('Delete pingbacks (%d)', 'codingbunny-database-cleaner'),
            __('Delete all pingbacks? This action cannot be undone.', 'codingbunny-database-cleaner')
        );
        $this->render_comments_status_button(
            'delete_trackbacks',
            $counts['trackback'],
            /* translators: %d: Number of trackbacks to delete. */
            __('Delete trackbacks (%d)', 'codingbunny-database-cleaner'),
            __('Delete all trackbacks? This action cannot be undone.', 'codingbunny-database-cleaner')
        );

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'comments', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 9 : 8;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-comments');
        $this->print_sortable_header('comment_id', __('ID', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('post_id', __('Post ID', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('author', __('Author', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('type', __('Type', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('approved', __('Status', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        if (is_multisite()) {
            $this->print_sortable_header('site_id', __('Site', 'codingbunny-database-cleaner'), $orderby, $order, 'comments', $filter);
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No comments found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_comment_row($row);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'comments', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    private function render_comments_status_button($action_value, $count, $label_tpl, $confirm_msg)
    {
        $count = (int) $count;

        printf(
            '<button type="submit" form="cbdc-form-comments-bulk" name="cbdc-bulk-action" value="%1$s" class="button button-small button-link-delete"%2$s%3$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
            esc_attr($action_value),
            $count > 0 ? '' : ' disabled',
            $count > 0 ? ' data-cbdc-confirm="' . esc_attr($confirm_msg) . '"' : '',
            esc_html(sprintf($label_tpl, $count))
        );
    }

    protected function render_comment_row(array $row)
    {
        $comment_id = isset($row['comment_id']) ? (int) $row['comment_id'] : 0;
        $post_id = isset($row['post_id']) ? (int) $row['post_id'] : 0;
        $author = isset($row['author']) ? (string) $row['author'] : '';
        $type = isset($row['type']) ? (string) $row['type'] : 'comment';
        $approved = isset($row['approved']) ? (string) $row['approved'] : '1';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : (int) get_current_blog_id();
        $orphan = !empty($row['orphan']);
        $post_exists = isset($row['post_exists']) ? !empty($row['post_exists']) : !$orphan;

        $status_label = $this->cbdc_comment_status_label($approved);
        $status_class = $this->cbdc_comment_status_class($approved);

        echo $orphan ? '<tr class="cbdc-row-orphan">' : '<tr>';

        echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-comments" name="items[]" value="' . esc_attr($site_id . '|' . $comment_id) . '" form="cbdc-form-comments-bulk" /></td>';

        echo '<td>' . esc_html(number_format_i18n($comment_id)) . '</td>';

        echo '<td>';
        if ($orphan && !$post_exists) {
            echo '<span class="cbdc-origin-not-installed">' . esc_html(number_format_i18n($post_id)) . ' (' . esc_html__('orphan', 'codingbunny-database-cleaner') . ')</span>';
        } elseif ($orphan) {
            echo '<span class="cbdc-origin-not-installed">' . esc_html(number_format_i18n($post_id)) . ' (' . esc_html__('reply to a deleted comment', 'codingbunny-database-cleaner') . ')</span>';
        } else {
            echo esc_html(number_format_i18n($post_id));
        }
        echo '</td>';

        echo '<td class="cbdc-mono">';
        if ('' === $author) {
            echo '<em>' . esc_html__('(no author)', 'codingbunny-database-cleaner') . '</em>';
        } else {
            echo esc_html($author);
        }
        echo '</td>';

        echo '<td>' . esc_html($type) . '</td>';
        echo '<td><span class="' . esc_attr($status_class) . '">' . esc_html($status_label) . '</span></td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html(number_format_i18n($site_id)) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        printf(
            '<button type="submit" form="cbdc-form-comments-single" formaction="%1$s" class="button button-small button-link-delete" data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s</button>',
            esc_url($this->get_comments_action_url('cbdc_delete_comment_single', ['comment_id' => $comment_id, 'site_id' => $site_id])),
            esc_attr__('Delete this comment?', 'codingbunny-database-cleaner'),
            esc_html__('Delete', 'codingbunny-database-cleaner')
        );
        echo '</div></td>';
        echo '</tr>';
    }

    private function cbdc_comment_status_label($approved)
    {
        switch ($approved) {
            case '1':
                return __('Approved', 'codingbunny-database-cleaner');
            case '0':
                return __('Pending', 'codingbunny-database-cleaner');
            case 'spam':
                return __('Spam', 'codingbunny-database-cleaner');
            case 'trash':
                return __('Trash', 'codingbunny-database-cleaner');
            default:
                return $approved;
        }
    }

    private function cbdc_comment_status_class($approved)
    {
        switch ($approved) {
            case '1':
                return 'cbdc-origin-installed';
            case '0':
                return 'cbdc-origin-unknown';
            case 'spam':
            case 'trash':
                return 'cbdc-origin-not-installed';
            default:
                return 'cbdc-origin-unknown';
        }
    }

    protected function parse_posted_comment_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $items = [];

        foreach ($items_raw as $value) {
            $value = (string) $value;
            $parts = explode('|', $value, 2);

            if (2 !== count($parts)) {
                $comment_id = absint($value);

                if ($comment_id > 0) {
                    $items[] = ['comment_id' => $comment_id, 'site_id' => (int) get_current_blog_id()];
                }

                continue;
            }

            $site_id = absint($parts[0]);
            $comment_id = absint($parts[1]);

            if ($comment_id <= 0) {
                continue;
            }

            $items[] = ['comment_id' => $comment_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()];
        }

        return $items;
    }

    protected function filter_deletable_comment_items(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];

        foreach ($items as $item) {
            $site_id = isset($item['site_id']) ? cbdc_comments_resolve_site_id($item['site_id']) : 0;
            $comment_id = isset($item['comment_id']) ? absint($item['comment_id']) : 0;

            if ($site_id <= 0 || $comment_id <= 0) {
                continue;
            }

            $by_site[$site_id][$comment_id] = $comment_id;
        }

        $allowed = [];

        foreach ($by_site as $site_id => $ids) {
            foreach (cbdc_comments_filter_deletable_ids($site_id, array_values($ids)) as $comment_id) {
                $allowed[] = ['comment_id' => (int) $comment_id, 'site_id' => (int) $site_id];
            }
        }

        return $allowed;
    }

    protected function redirect_comments_result($notice, $comments_notice = '')
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'comments'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        if ('' !== $comments_notice) {
            $args['cbdc_comments_notice'] = $comments_notice;
        }

        $skipped = (int) cbdc_comments_state('skipped');
        $refused = (int) cbdc_comments_state('protected');

        if ($skipped > 0) {
            $args['cbdc_comments_skipped'] = $skipped;
        }

        if ($refused > 0) {
            $args['cbdc_comments_refused'] = $refused;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_comments_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('comments', 'invalid_request'));
        exit();
    }

    public function handle_delete_comments_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_comments_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_spam', 'delete_trash', 'delete_orphan', 'delete_pingbacks', 'delete_trackbacks'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_comments_invalid();
        }

        $site_id_filter = isset($_POST['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_POST['cbdc_site_id'])) : 'all';

        if ('all' !== $site_id_filter && cbdc_comments_resolve_site_id($site_id_filter) <= 0) {
            $this->redirect_comments_result('', 'site_denied');
        }

        $filter_map = [
            'delete_spam' => 'spam',
            'delete_trash' => 'trash',
            'delete_orphan' => 'orphan',
            'delete_pingbacks' => 'pingback',
            'delete_trackbacks' => 'trackback',
        ];

        if (isset($filter_map[$bulk_action])) {
            $deleted = cbdc_comments_delete_by_filter($filter_map[$bulk_action], $site_id_filter);
            $this->flush_all_caches();

            $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
        }

        $to_delete = $this->filter_deletable_comment_items($this->parse_posted_comment_items());

        if (empty($to_delete)) {
            $this->redirect_comments_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_comments_by_ids($to_delete);
        $this->flush_all_caches();

        $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_comment_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_comment_single', 'cbdc_nonce');

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $comment_id = isset($_REQUEST['comment_id']) ? absint(wp_unslash($_REQUEST['comment_id'])) : 0;
        $site_id = isset($_REQUEST['site_id']) ? absint(wp_unslash($_REQUEST['site_id'])) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if ($comment_id <= 0) {
            $this->redirect_comments_invalid();
        }

        if ($site_id > 0 && cbdc_comments_resolve_site_id($site_id) <= 0) {
            $this->redirect_comments_result('', 'site_denied');
        }

        $allowed = $this->filter_deletable_comment_items([
            ['comment_id' => $comment_id, 'site_id' => $site_id > 0 ? $site_id : (int) get_current_blog_id()],
        ]);

        if (empty($allowed)) {
            $this->redirect_comments_result('', 'not_deletable');
        }

        $deleted = cbdc_delete_comments_by_ids($allowed);
        $this->flush_all_caches();

        $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_spam_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_spam_comments', 'cbdc_nonce');

        $deleted = cbdc_delete_comments_by_status('spam');
        $this->flush_all_caches();

        $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_trash_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_trash_comments', 'cbdc_nonce');

        $deleted = cbdc_delete_comments_by_status('trash');
        $this->flush_all_caches();

        $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_orphan_comments()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_orphan_comments', 'cbdc_nonce');

        $deleted = cbdc_delete_orphan_comments();
        $this->flush_all_caches();

        $this->redirect_comments_result($deleted > 0 ? 'comments_deleted' : 'nothing_to_delete');
    }
}
