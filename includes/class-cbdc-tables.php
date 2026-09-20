<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1048576);
}

defined('CBDC_TABLES_CACHE_TTL') || define('CBDC_TABLES_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_TABLES_CACHE_MAX_BYTES') || define('CBDC_TABLES_CACHE_MAX_BYTES', 4 * MB_IN_BYTES);
defined('CBDC_OPTIMIZE_RATIO') || define('CBDC_OPTIMIZE_RATIO', 0.2);
defined('CBDC_OPTIMIZE_MIN_OVERHEAD') || define('CBDC_OPTIMIZE_MIN_OVERHEAD', 5 * MB_IN_BYTES);
defined('CBDC_INNODB_OPTIMIZE_RATIO') || define('CBDC_INNODB_OPTIMIZE_RATIO', 0.3);
defined('CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD') || define('CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD', 50 * MB_IN_BYTES);
defined('CBDC_TABLES_BATCH_SIZE') || define('CBDC_TABLES_BATCH_SIZE', 10);
defined('CBDC_TABLES_BATCH_DELAY') || define('CBDC_TABLES_BATCH_DELAY', 0);
defined('CBDC_MAX_TABLES_PER_OPERATION') || define('CBDC_MAX_TABLES_PER_OPERATION', 100);
defined('CBDC_TABLE_NAME_SUFFIX_REGEX') || define('CBDC_TABLE_NAME_SUFFIX_REGEX', '/^[A-Za-z0-9_]+$/');
defined('CBDC_ALLOWED_ENGINES') || define('CBDC_ALLOWED_ENGINES', 'INNODB,MYISAM');
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_DB_OPERATION_TIMEOUT_SECONDS') || define('CBDC_DB_OPERATION_TIMEOUT_SECONDS', 30);
defined('CBDC_INNODB_LOCK_DURATION') || define('CBDC_INNODB_LOCK_DURATION', 900);
defined('CBDC_TABLES_CACHE_KEY_PREFIX') || define('CBDC_TABLES_CACHE_KEY_PREFIX', 'cbdc_tables_');
defined('CBDC_REPAIRABLE_ENGINES') || define('CBDC_REPAIRABLE_ENGINES', 'MYISAM,INNODB,ARIA');
defined('CBDC_TABLES_CACHE_VERSION_OPTION') || define('CBDC_TABLES_CACHE_VERSION_OPTION', 'cbdc_tables_cache_version');
defined('CBDC_TABLES_INTEGRITY_OPTION') || define('CBDC_TABLES_INTEGRITY_OPTION', 'cbdc_tables_integrity_report');
defined('CBDC_TABLES_INTEGRITY_TTL') || define('CBDC_TABLES_INTEGRITY_TTL', 12 * HOUR_IN_SECONDS);
defined('CBDC_TABLES_INTEGRITY_MAX_TABLES') || define('CBDC_TABLES_INTEGRITY_MAX_TABLES', 200);
defined('CBDC_TABLES_INTEGRITY_MAX_BYTES') || define('CBDC_TABLES_INTEGRITY_MAX_BYTES', 2048 * MB_IN_BYTES);
defined('CBDC_TABLES_META_CHUNK') || define('CBDC_TABLES_META_CHUNK', 200);
defined('CBDC_TABLES_ASYNC_THRESHOLD') || define('CBDC_TABLES_ASYNC_THRESHOLD', 25);
defined('CBDC_TABLES_SITE_FILTER_MAX') || define('CBDC_TABLES_SITE_FILTER_MAX', 200);
defined('CBDC_TABLES_PER_PAGE') || define('CBDC_TABLES_PER_PAGE', 50);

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

function cbdc_tables_state($key, $value = null)
{
    static $state = [
        'skipped' => 0,
        'deferred' => 0,
        'inline' => false,
    ];

    if (null !== $value) {
        $state[$key] = $value;
    }

    return isset($state[$key]) ? $state[$key] : null;
}

function cbdc_tables_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC Tables] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_tables_raise_limits()
{
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }

    if (function_exists('set_time_limit')) {
        set_time_limit(0); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit
    }

    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('admin');
    }
}

function cbdc_tables_is_mariadb()
{
    static $is_mariadb = null;

    if (null !== $is_mariadb) {
        return $is_mariadb;
    }

    global $wpdb;
    $info = method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : (string) $wpdb->get_var('SELECT VERSION()');

    return $is_mariadb = false !== stripos($info, 'mariadb');
}

function cbdc_tables_set_statement_timeout($seconds)
{
    global $wpdb;

    $seconds = max(0, (int) $seconds);

    if (0 === $seconds) {
        return;
    }

    $suppress = $wpdb->suppress_errors(true);

    if (cbdc_tables_is_mariadb()) {
        $wpdb->query($wpdb->prepare('SET SESSION max_statement_time = %d', $seconds));
    } else {
        $wpdb->query($wpdb->prepare('SET SESSION max_execution_time = %d', $seconds * 1000));
    }

    $wpdb->suppress_errors($suppress);
}

function cbdc_tables_reset_statement_timeout()
{
    global $wpdb;

    $suppress = $wpdb->suppress_errors(true);

    if (cbdc_tables_is_mariadb()) {
        $wpdb->query('SET SESSION max_statement_time = 0');
    } else {
        $wpdb->query('SET SESSION max_execution_time = 0');
    }

    $wpdb->suppress_errors($suppress);
}

function cbdc_tables_cache_version()
{
    $version = (int) get_site_option(CBDC_TABLES_CACHE_VERSION_OPTION, 1);
    return $version > 0 ? $version : 1;
}

function cbdc_tables_bump_cache_version()
{
    update_site_option(CBDC_TABLES_CACHE_VERSION_OPTION, cbdc_tables_cache_version() + 1);
}

function cbdc_tables_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_TABLES_CACHE_KEY_PREFIX . md5($version . '|' . cbdc_tables_cache_version());
}

function cbdc_tables_cache_id($suffix, $global = false)
{
    $scope = $global ? 'net' : (string) get_current_blog_id();
    return cbdc_tables_cache_key() . '_' . md5($scope) . '_' . sanitize_key((string) $suffix);
}

function cbdc_tables_cache_get($suffix, $global = false)
{
    $key = cbdc_tables_cache_id($suffix, $global);

    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data) {
        return $data;
    }

    $data = CBDC_Cache_Bucket::get(CBDC_TABLES_CACHE_KEY_PREFIX, $key);
    if (false !== $data) {
        wp_cache_set($key, $data, 'cbdc', CBDC_TABLES_CACHE_TTL);
        return $data;
    }

    return false;
}

function cbdc_tables_cache_set($suffix, $data, $global = false, $ttl = null)
{
    $key = cbdc_tables_cache_id($suffix, $global);
    $ttl = null === $ttl ? (int) CBDC_TABLES_CACHE_TTL : (int) $ttl;

    wp_cache_set($key, $data, 'cbdc', $ttl);

    $max_bytes = (int) apply_filters('cbdc_tables_cache_max_bytes', CBDC_TABLES_CACHE_MAX_BYTES, $suffix);

    if ($max_bytes > 0 && strlen((string) maybe_serialize($data)) > $max_bytes) {
        cbdc_tables_log(sprintf('payload "%s" exceeds %d bytes, persistent cache skipped', $suffix, $max_bytes));
        return;
    }

    CBDC_Cache_Bucket::set(CBDC_TABLES_CACHE_KEY_PREFIX, $key, $data, $ttl);
}

function cbdc_flush_tables_cache()
{
    cbdc_tables_bump_cache_version();
    CBDC_Cache_Bucket::flush(CBDC_TABLES_CACHE_KEY_PREFIX);

    if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('cbdc');
    }

    cbdc_reset_existing_tables_cache();
    cbdc_reset_tables_index_cache();
    cbdc_innodb_file_per_table_enabled(true);
}

function cbdc_get_all_site_prefixes($reset = false)
{
    static $cache = null;

    if ($reset) {
        $cache = null;
        delete_site_transient('cbdc_site_prefix_map');
        return [];
    }

    if (null !== $cache) {
        return $cache;
    }

    global $wpdb;

    if (!is_multisite()) {
        return $cache = [(string) $wpdb->base_prefix => 1];
    }

    $stored = get_site_transient('cbdc_site_prefix_map');
    if (is_array($stored) && !empty($stored)) {
        return $cache = $stored;
    }

    $limit = (int) apply_filters('cbdc_site_prefix_map_limit', 0);

    $site_ids = get_sites([
        'fields' => 'ids',
        'number' => $limit > 0 ? $limit : 0,
        'no_found_rows' => true,
        'orderby' => 'id',
        'order' => 'ASC',
    ]);

    $prefixes = [];
    foreach ((array) $site_ids as $site_id) {
        $prefixes[$wpdb->get_blog_prefix((int) $site_id)] = (int) $site_id;
    }

    uksort($prefixes, static function ($a, $b) {
        return strlen($b) - strlen($a);
    });

    set_site_transient('cbdc_site_prefix_map', $prefixes, DAY_IN_SECONDS);

    return $cache = $prefixes;
}

function cbdc_reset_site_prefixes_cache()
{
    cbdc_get_all_site_prefixes(true);
}

function cbdc_tables_known_site_ids()
{
    static $known = null;

    if (null !== $known) {
        return $known;
    }

    $ids = array_map('intval', array_values(cbdc_get_all_site_prefixes()));

    return $known = array_flip($ids);
}

function cbdc_tables_site_exists($site_id)
{
    static $memo = [];

    $site_id = (int) $site_id;

    if ($site_id <= 0) {
        return false;
    }

    if (isset($memo[$site_id])) {
        return $memo[$site_id];
    }

    if (!is_multisite()) {
        return $memo[$site_id] = 1 === $site_id;
    }

    $known = cbdc_tables_known_site_ids();

    if (isset($known[$site_id])) {
        return $memo[$site_id] = true;
    }

    return $memo[$site_id] = get_site($site_id) instanceof WP_Site;
}

function cbdc_get_table_prefix_and_site_id($table_name)
{
    global $wpdb;

    $table_name = (string) $table_name;
    $base = (string) $wpdb->base_prefix;
    $unresolved = ['prefix' => '', 'site_id' => 'N/A', 'suffix' => $table_name];

    if ('' === $table_name || '' === $base || 0 !== strpos($table_name, $base)) {
        return $unresolved;
    }

    $rest = substr($table_name, strlen($base));

    if ('' === $rest) {
        return $unresolved;
    }

    if (!is_multisite()) {
        return ['prefix' => $base, 'site_id' => 1, 'suffix' => $rest];
    }

    if (preg_match('/^(\d+)_(.+)$/', $rest, $matches)) {
        $site_id = (int) $matches[1];

        if (!cbdc_tables_site_exists($site_id)) {
            return $unresolved;
        }

        return [
            'prefix' => $base . $matches[1] . '_',
            'site_id' => $site_id,
            'suffix' => $matches[2],
        ];
    }

    $main_site_id = function_exists('get_main_site_id') ? (int) get_main_site_id() : 1;

    return ['prefix' => $base, 'site_id' => $main_site_id, 'suffix' => $rest];
}

function cbdc_table_has_valid_prefix($table_name)
{
    $info = cbdc_get_table_prefix_and_site_id($table_name);
    return '' !== $info['prefix'];
}

function cbdc_is_network_table($table_name)
{
    if (!is_multisite()) {
        return false;
    }

    global $wpdb;

    $bp = (string) $wpdb->base_prefix;
    $network_tables = [$bp . 'users', $bp . 'usermeta', $bp . 'blogs', $bp . 'blogmeta', $bp . 'site', $bp . 'sitemeta', $bp . 'sitecategories', $bp . 'registration_log', $bp . 'signups', $bp . 'blog_versions'];

    return in_array($table_name, (array) apply_filters('cbdc_network_tables', $network_tables), true);
}

function cbdc_get_core_table_suffixes()
{
    return (array) apply_filters('cbdc_core_table_suffixes', [
        'commentmeta',
        'comments',
        'links',
        'options',
        'postmeta',
        'posts',
        'term_relationships',
        'term_taxonomy',
        'termmeta',
        'terms',
        'usermeta',
        'users',
        'blogs',
        'blogmeta',
        'blog_versions',
        'registration_log',
        'signups',
        'site',
        'sitecategories',
        'sitemeta',
    ]);
}

function cbdc_is_core_table($table_name)
{
    $info = cbdc_get_table_prefix_and_site_id($table_name);
    $suffix = '' !== $info['prefix'] ? $info['suffix'] : (string) $table_name;

    return in_array(strtolower($suffix), array_map('strtolower', cbdc_get_core_table_suffixes()), true);
}

function cbdc_is_protected_table($table_name)
{
    return (bool) apply_filters('cbdc_is_protected_table', cbdc_is_network_table($table_name) || cbdc_is_core_table($table_name), $table_name);
}

function cbdc_get_existing_tables()
{
    if (isset($GLOBALS['cbdc_existing_tables_cache']) && is_array($GLOBALS['cbdc_existing_tables_cache'])) {
        return $GLOBALS['cbdc_existing_tables_cache'];
    }

    global $wpdb;

    $rows = $wpdb->get_col('SHOW TABLES');
    $GLOBALS['cbdc_existing_tables_cache'] = is_array($rows) ? array_flip($rows) : [];

    return $GLOBALS['cbdc_existing_tables_cache'];
}

function cbdc_reset_existing_tables_cache()
{
    $GLOBALS['cbdc_existing_tables_cache'] = null;
}

function cbdc_sanitize_table_list(array $table_names)
{
    $existing = cbdc_get_existing_tables();
    $pattern = (string) apply_filters('cbdc_table_name_suffix_regex', CBDC_TABLE_NAME_SUFFIX_REGEX);
    $result = [];

    foreach ($table_names as $table) {
        $table = str_replace('`', '', trim((string) $table));

        if ('' === $table || !isset($existing[$table])) {
            continue;
        }

        if (cbdc_is_network_table($table)) {
            continue;
        }

        $info = cbdc_get_table_prefix_and_site_id($table);

        if ('' === $info['prefix'] || '' === $info['suffix']) {
            continue;
        }

        if (!preg_match($pattern, $info['suffix'])) {
            continue;
        }

        $result[] = $table;
    }

    return array_values(array_unique($result));
}

function cbdc_filter_droppable_tables(array $table_names)
{
    return array_values(
        array_filter($table_names, static function ($table) {
            return !cbdc_is_protected_table($table);
        })
    );
}

function cbdc_maybe_truncate_list(array $list, $max, $caller = '')
{
    $max = max(1, (int) $max);
    $count = count($list);

    if ($count <= $max) {
        cbdc_tables_state('skipped', 0);
        return $list;
    }

    cbdc_tables_state('skipped', $count - $max);
    cbdc_tables_log(sprintf('%s: %d of %d tables skipped by CBDC_MAX_TABLES_PER_OPERATION', '' !== $caller ? $caller : 'operation', $count - $max, $count));

    return array_slice($list, 0, $max);
}

function cbdc_get_tables_index()
{
    if (isset($GLOBALS['cbdc_tables_index_cache']) && is_array($GLOBALS['cbdc_tables_index_cache'])) {
        return $GLOBALS['cbdc_tables_index_cache'];
    }

    $index = [];

    foreach (cbdc_get_tables_info('') as $row) {
        $name = isset($row['name']) ? (string) $row['name'] : '';

        if ('' === $name) {
            continue;
        }

        $index[$name] = [
            'engine' => isset($row['engine']) ? (string) $row['engine'] : '',
            'overhead' => isset($row['overhead']) ? (int) $row['overhead'] : 0,
            'size_bytes' => isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0,
        ];
    }

    $GLOBALS['cbdc_tables_index_cache'] = $index;

    return $index;
}

function cbdc_reset_tables_index_cache()
{
    $GLOBALS['cbdc_tables_index_cache'] = null;
}

function cbdc_fetch_table_meta_from_db(array $table_names)
{
    if (empty($table_names)) {
        return [];
    }

    global $wpdb;

    $meta = [];
    $chunk_size = max(1, (int) apply_filters('cbdc_tables_meta_chunk', CBDC_TABLES_META_CHUNK));

    foreach (array_chunk(array_values($table_names), $chunk_size) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '%s'));

        $sql = "SELECT table_name AS name, UPPER(engine) AS engine,
		COALESCE(data_free, 0) AS overhead,
		COALESCE(data_length, 0) + COALESCE(index_length, 0) AS size_bytes
		FROM information_schema.TABLES
		WHERE table_schema = %s AND table_type = 'BASE TABLE' AND table_name IN ({$placeholders})";

        $args = array_merge([DB_NAME], $chunk);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $meta[$row['name']] = [
                    'engine' => (string) $row['engine'],
                    'overhead' => (int) $row['overhead'],
                    'size_bytes' => (int) $row['size_bytes'],
                ];
            }
        }

        $wpdb->flush();
    }

    return $meta;
}

function cbdc_fetch_table_meta(array $table_names)
{
    if (empty($table_names)) {
        return [];
    }

    $index = cbdc_get_tables_index();
    $meta = [];
    $missing = [];

    foreach ($table_names as $table) {
        $table = (string) $table;

        if (isset($index[$table])) {
            $meta[$table] = $index[$table];
            continue;
        }

        $missing[] = $table;
    }

    if (!empty($missing)) {
        $meta += cbdc_fetch_table_meta_from_db($missing);
    }

    return $meta;
}

function cbdc_run_batched(array $tables, callable $operation, $batch_size = CBDC_TABLES_BATCH_SIZE, $delay_secs = CBDC_TABLES_BATCH_DELAY)
{
    $processed = 0;
    $batch_size = max(1, (int) $batch_size);
    $delay_secs = max(0, (int) $delay_secs);
    $chunks = array_chunk($tables, $batch_size);
    $last = count($chunks) - 1;

    foreach ($chunks as $position => $chunk) {
        foreach ($chunk as $table) {
            $result = $operation($table);

            if (false === $result) {
                continue;
            }

            $processed++;
        }

        if ($delay_secs > 0 && $position < $last) {
            sleep($delay_secs);
        }
    }

    return $processed;
}

function cbdc_tables_can_defer(array $tables)
{
    if (cbdc_tables_state('inline')) {
        return false;
    }

    if (!function_exists('as_enqueue_async_action')) {
        return false;
    }

    if (!apply_filters('cbdc_tables_defer_operations', true, $tables)) {
        return false;
    }

    $threshold = (int) apply_filters('cbdc_tables_async_threshold', CBDC_TABLES_ASYNC_THRESHOLD);

    return $threshold > 0 && count($tables) > $threshold;
}

function cbdc_tables_defer_operation($operation, array $tables)
{
    $chunk_size = max(1, (int) apply_filters('cbdc_tables_async_chunk', CBDC_TABLES_BATCH_SIZE));

    foreach (array_chunk($tables, $chunk_size) as $chunk) {
        as_enqueue_async_action('cbdc_tables_run_operation', [(string) $operation, array_values($chunk)], 'cbdc');
    }

    cbdc_tables_state('deferred', count($tables));
    cbdc_tables_log(sprintf('%s deferred to Action Scheduler for %d tables', $operation, count($tables)));

    return count($tables);
}

function cbdc_tables_run_operation($operation, $tables)
{
    $tables = array_values((array) $tables);

    if (empty($tables)) {
        return 0;
    }

    cbdc_tables_state('inline', true);
    cbdc_tables_raise_limits();

    switch ((string) $operation) {
        case 'optimize':
            $processed = cbdc_optimize_tables($tables, false);
            break;
        case 'convert':
            $processed = cbdc_convert_tables_to_innodb($tables);
            break;
        case 'repair':
            $processed = cbdc_repair_tables($tables, true);
            break;
        case 'delete':
            $processed = cbdc_delete_tables($tables);
            break;
        default:
            $processed = 0;
            break;
    }

    cbdc_tables_state('inline', false);

    return $processed;
}

function cbdc_get_tables_raw()
{
    $cached = cbdc_tables_cache_get('raw', true);

    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;

    $sql = "SELECT table_name AS name, UPPER(engine) AS engine,
        COALESCE(data_free, 0) AS data_free,
        COALESCE(data_length, 0) + COALESCE(index_length, 0) AS size_bytes
        FROM information_schema.TABLES
        WHERE table_schema = %s AND table_type = 'BASE TABLE'";

    $args = [DB_NAME];

    if (apply_filters('cbdc_tables_restrict_to_prefix', false)) {
        $sql .= ' AND table_name LIKE %s';
        $args[] = $wpdb->esc_like((string) $wpdb->base_prefix) . '%';
    }

    $results = $wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A);
    $wpdb->flush();

    if (!is_array($results)) {
        return [];
    }

    $raw = [];

    foreach ($results as $key => $table) {
        unset($results[$key]);

        $name = isset($table['name']) ? (string) $table['name'] : '';

        if ('' === $name) {
            continue;
        }

        $raw[] = [
            'name' => $name,
            'engine' => isset($table['engine']) ? strtoupper(trim((string) $table['engine'])) : '',
            'size_bytes' => isset($table['size_bytes']) ? (int) $table['size_bytes'] : 0,
            'overhead' => isset($table['data_free']) ? (int) $table['data_free'] : 0,
        ];
    }

    unset($results);

    cbdc_tables_cache_set('raw', $raw, true);

    return $raw;
}

function cbdc_build_tables_data($search = '')
{
    unset($search);

    $raw = cbdc_get_tables_raw();

    if (empty($raw)) {
        return ['rows' => [], 'total' => 0, 'summary' => ['total_bytes' => 0, 'total_mb' => 0.0, 'count' => 0]];
    }

    $info = [];
    $total_bytes = 0;
    $has_origin_engine = function_exists('cbdc_guess_origin_details');
    $has_active_filter = function_exists('cbdc_filter_active_origins');
    $has_installed_check = function_exists('cbdc_is_origin_installed');

    foreach ($raw as $table) {
        $name = $table['name'];
        $size_bytes = (int) $table['size_bytes'];
        $table_info = cbdc_get_table_prefix_and_site_id($name);
        $prefix = $table_info['prefix'];
        $has_valid_prefix = '' !== $prefix;
        $site_id = $has_valid_prefix ? (int) $table_info['site_id'] : 0;
        $needle = $has_valid_prefix ? $table_info['suffix'] : $name;

        $det_all = $has_origin_engine ? cbdc_guess_origin_details($needle, 'table') : [];
        $origins = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

        if ($has_active_filter) {
            $origins = cbdc_filter_active_origins($origins, ['needle' => $needle, 'type' => 'table']);
        }

        $origins = array_values(array_unique(array_filter($origins)));
        $origin = !empty($origins) ? (string) $origins[0] : 'Unknown';

        $any_installed = false;

        if ($has_installed_check) {
            foreach ($origins as $candidate) {
                if (cbdc_is_origin_installed($candidate, ['needle' => $needle, 'type' => 'table', 'origins' => $origins])) {
                    $any_installed = true;
                    break;
                }
            }
        }

        $total_bytes += $size_bytes;

        $info[] = [
            'name' => $name,
            'size_bytes' => $size_bytes,
            'engine' => $table['engine'],
            'overhead' => (int) $table['overhead'],
            'origin' => $origin,
            'origins_matched' => $origins,
            'installed' => $any_installed ? 1 : 0,
            'any_installed' => $any_installed ? 1 : 0,
            'prefix' => $prefix,
            'site_id' => $site_id,
            'has_valid_prefix' => $has_valid_prefix,
        ];
    }

    return [
        'rows' => $info,
        'total' => count($info),
        'summary' => [
            'total_bytes' => $total_bytes,
            'total_mb' => round($total_bytes / MB_IN_BYTES, 6),
            'count' => count($info),
        ],
    ];
}

function cbdc_get_tables_payload($search = '')
{
    $cached = cbdc_tables_cache_get('rows');

    if (false !== $cached && is_array($cached) && isset($cached['rows'])) {
        $payload = $cached;
    } else {
        $payload = cbdc_build_tables_data();
        cbdc_tables_cache_set('rows', $payload);
    }

    $search = sanitize_text_field((string) $search);

    if ('' === $search) {
        return $payload;
    }

    $rows = [];
    $total_bytes = 0;

    foreach ($payload['rows'] as $row) {
        if (false === mb_stripos((string) $row['name'], $search, 0, 'UTF-8')) {
            continue;
        }

        $rows[] = $row;
        $total_bytes += (int) $row['size_bytes'];
    }

    return [
        'rows' => $rows,
        'total' => count($rows),
        'summary' => [
            'total_bytes' => $total_bytes,
            'total_mb' => round($total_bytes / MB_IN_BYTES, 6),
            'count' => count($rows),
        ],
    ];
}

function cbdc_get_tables_info($search = '')
{
    $payload = cbdc_get_tables_payload($search);
    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_tables_count()
{
    return (int) cbdc_get_tables_payload('')['total'];
}

function cbdc_get_tables_summary()
{
    return cbdc_get_tables_payload('')['summary'];
}

function cbdc_innodb_file_per_table_enabled($reset = false)
{
    static $cache = null;

    if ($reset) {
        $cache = null;
        return false;
    }

    if (null !== $cache) {
        return $cache;
    }

    global $wpdb;

    $suppress = $wpdb->suppress_errors(true);
    $val = $wpdb->get_var('SELECT @@innodb_file_per_table');
    $wpdb->suppress_errors($suppress);

    if (null === $val) {
        return $cache = false;
    }

    $val_str = strtoupper(trim((string) $val));

    return $cache = 'ON' === $val_str || '1' === $val_str;
}

function cbdc_innodb_lock_key($table_name)
{
    return 'cbdc_innodb_lock_' . md5((string) $table_name);
}

function cbdc_innodb_get_lock_data()
{
    $registry = get_site_option('cbdc_innodb_conversion_lock', []);
    return is_array($registry) ? $registry : [];
}

function cbdc_innodb_save_lock_data(array $lock)
{
    $now = time();

    foreach (array_keys($lock) as $table) {
        if ($now - (int) $lock[$table] >= (int) CBDC_INNODB_LOCK_DURATION) {
            unset($lock[$table]);
        }
    }

    if (empty($lock)) {
        delete_site_option('cbdc_innodb_conversion_lock');
        return;
    }

    update_site_option('cbdc_innodb_conversion_lock', $lock);
}

function cbdc_innodb_is_locked($table_name)
{
    $key = cbdc_innodb_lock_key($table_name);
    $timestamp = (int) get_site_option($key, 0);

    if ($timestamp <= 0) {
        return false;
    }

    if (time() - $timestamp >= (int) CBDC_INNODB_LOCK_DURATION) {
        delete_site_option($key);
        return false;
    }

    return true;
}

function cbdc_innodb_lock($table_name)
{
    if (cbdc_innodb_is_locked($table_name)) {
        return false;
    }

    $key = cbdc_innodb_lock_key($table_name);
    delete_site_option($key);

    return (bool) add_site_option($key, time());
}

function cbdc_innodb_unlock($table_name)
{
    delete_site_option(cbdc_innodb_lock_key($table_name));
}

function cbdc_get_allowed_engines($engine = '', $overhead = 0, $size_bytes = 0)
{
    $allowed_raw = defined('CBDC_ALLOWED_ENGINES') ? CBDC_ALLOWED_ENGINES : 'INNODB,MYISAM';
    $allowed = array_map('strtoupper', array_map('trim', explode(',', $allowed_raw)));

    return (array) apply_filters('cbdc_allowed_engines', $allowed, $engine, $overhead, $size_bytes);
}

function cbdc_is_table_optimizable($engine, $overhead, $size_bytes = 0, $strict = true)
{
    $engine = strtoupper(trim((string) $engine));
    $overhead = (int) $overhead;
    $size_bytes = (int) $size_bytes;

    $allowed = cbdc_get_allowed_engines($engine, $overhead, $size_bytes);

    if (!in_array($engine, $allowed, true) || $overhead <= 0) {
        return false;
    }

    if (!$strict) {
        return true;
    }

    $total = $size_bytes + $overhead;

    if ($total <= 0) {
        return false;
    }

    if ('MYISAM' === $engine) {
        $ratio = (float) apply_filters('cbdc_optimize_ratio', CBDC_OPTIMIZE_RATIO, $engine, $overhead, $size_bytes);
        $min_overhead = (int) apply_filters('cbdc_optimize_min_overhead', CBDC_OPTIMIZE_MIN_OVERHEAD, $engine, $overhead, $size_bytes);
        $is_opt = $overhead / $total >= $ratio && $overhead >= $min_overhead;

        return (bool) apply_filters('cbdc_is_table_optimizable_myisam', $is_opt, $engine, $overhead, $size_bytes);
    }

    if (!cbdc_innodb_file_per_table_enabled()) {
        $allow = (bool) apply_filters('cbdc_is_table_optimizable_innodb_file_per_table_disabled', false, $engine, $overhead, $size_bytes);

        if (!$allow) {
            return false;
        }
    }

    $ratio = (float) apply_filters('cbdc_innodb_optimize_ratio', CBDC_INNODB_OPTIMIZE_RATIO, $engine, $overhead, $size_bytes);
    $min_overhead = (int) apply_filters('cbdc_innodb_optimize_min_overhead', CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD, $engine, $overhead, $size_bytes);

    $is_opt = $overhead / $total >= $ratio && $overhead >= $min_overhead;
    $is_opt = (bool) apply_filters('cbdc_is_table_optimizable_innodb', $is_opt, $engine, $overhead, $size_bytes, $ratio, $min_overhead);

    return (bool) apply_filters('cbdc_is_table_optimizable', $is_opt, $engine, $overhead, $size_bytes, $ratio, $min_overhead);
}

function cbdc_tables_optimize_ui_strict()
{
    return (bool) apply_filters('cbdc_tables_optimize_ui_strict', true);
}

function cbdc_is_table_convertible_to_innodb($engine)
{
    $engine = strtoupper(trim((string) $engine));
    $allowed = cbdc_get_allowed_engines($engine);

    return 'INNODB' !== $engine && '' !== $engine && in_array($engine, $allowed, true);
}

function cbdc_is_table_repairable_engine($engine)
{
    $engine = strtoupper(trim((string) $engine));
    $allowed = array_map('strtoupper', array_map('trim', explode(',', CBDC_REPAIRABLE_ENGINES)));
    $allowed = (array) apply_filters('cbdc_repairable_engines', $allowed, $engine);

    return in_array($engine, $allowed, true);
}

function cbdc_check_tables(array $table_names)
{
    if (empty($table_names)) {
        return [];
    }

    global $wpdb;

    $needs_repair = [];
    $quick = (bool) apply_filters('cbdc_check_tables_quick', true);
    $sql = $quick ? 'CHECK TABLE %i QUICK' : 'CHECK TABLE %i';

    cbdc_tables_set_statement_timeout((int) apply_filters('cbdc_db_operation_timeout', CBDC_DB_OPERATION_TIMEOUT_SECONDS));

    foreach ($table_names as $table) {
        $rows = $wpdb->get_results($wpdb->prepare($sql, $table), ARRAY_A);

        if (!is_array($rows)) {
            continue;
        }

        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $msg_type = isset($row['msg_type']) ? strtolower(trim((string) $row['msg_type'])) : '';
            $msg_text = isset($row['msg_text']) ? trim((string) $row['msg_text']) : '';
            $msg_text_lc = strtolower($msg_text);

            if ('status' === $msg_type && ('ok' === $msg_text_lc || 'table is already up to date' === $msg_text_lc)) {
                continue;
            }

            if (in_array($msg_type, ['error', 'warning'], true)) {
                $needs_repair[$table] = $msg_text;
                break;
            }
        }

        $wpdb->flush();
    }

    cbdc_tables_reset_statement_timeout();

    return $needs_repair;
}

function cbdc_get_tables_integrity_report()
{
    $report = get_site_option(CBDC_TABLES_INTEGRITY_OPTION, []);

    $defaults = [
        'time' => 0,
        'tables' => [],
        'checked' => 0,
        'skipped' => [],
        'partial' => false,
    ];

    if (!is_array($report)) {
        return $defaults;
    }

    $report = array_merge($defaults, $report);
    $report['tables'] = is_array($report['tables']) ? $report['tables'] : [];
    $report['skipped'] = is_array($report['skipped']) ? $report['skipped'] : [];

    return $report;
}

function cbdc_tables_integrity_has_run()
{
    $report = cbdc_get_tables_integrity_report();
    return (int) $report['time'] > 0;
}

function cbdc_tables_integrity_is_stale()
{
    $report = cbdc_get_tables_integrity_report();

    if ((int) $report['time'] <= 0) {
        return true;
    }

    return time() - (int) $report['time'] > (int) apply_filters('cbdc_tables_integrity_ttl', CBDC_TABLES_INTEGRITY_TTL);
}

function cbdc_get_repairable_tables()
{
    $report = cbdc_get_tables_integrity_report();
    return array_values(array_keys($report['tables']));
}

function cbdc_get_repairable_tables_map()
{
    $report = cbdc_get_tables_integrity_report();
    return array_fill_keys(array_keys($report['tables']), true);
}

function cbdc_run_tables_integrity_scan()
{
    cbdc_tables_raise_limits();

    $index = cbdc_get_tables_index();
    $names = cbdc_sanitize_table_list(array_keys($index));
    $max_bytes = (int) apply_filters('cbdc_tables_integrity_max_bytes', CBDC_TABLES_INTEGRITY_MAX_BYTES);
    $max_tables = (int) apply_filters('cbdc_tables_integrity_max_tables', CBDC_TABLES_INTEGRITY_MAX_TABLES);

    $checkable = [];
    $skipped = [];

    foreach ($names as $table) {
        if (!isset($index[$table]) || !cbdc_is_table_repairable_engine($index[$table]['engine'])) {
            continue;
        }

        if ($max_bytes > 0 && $index[$table]['size_bytes'] > $max_bytes) {
            $skipped[] = $table;
            continue;
        }

        $checkable[] = $table;
    }

    $partial = false;

    if ($max_tables > 0 && count($checkable) > $max_tables) {
        $skipped = array_merge($skipped, array_slice($checkable, $max_tables));
        $checkable = array_slice($checkable, 0, $max_tables);
        $partial = true;
    }

    $report = [
        'time' => time(),
        'tables' => cbdc_check_tables($checkable),
        'checked' => count($checkable),
        'skipped' => array_values($skipped),
        'partial' => $partial || !empty($skipped),
    ];

    update_site_option(CBDC_TABLES_INTEGRITY_OPTION, $report);
    cbdc_tables_log(sprintf('integrity scan: %d checked, %d skipped, %d flagged', $report['checked'], count($report['skipped']), count($report['tables'])));

    return $report;
}

function cbdc_tables_integrity_recheck(array $tables)
{
    $tables = array_values(array_filter(array_map('strval', $tables)));

    if (empty($tables)) {
        return;
    }

    $report = cbdc_get_tables_integrity_report();

    if ((int) $report['time'] <= 0) {
        return;
    }

    $recheck = cbdc_check_tables($tables);

    foreach ($tables as $table) {
        unset($report['tables'][$table]);
    }

    $report['tables'] = array_merge($report['tables'], $recheck);
    $report['time'] = time();

    update_site_option(CBDC_TABLES_INTEGRITY_OPTION, $report);
}

function cbdc_delete_tables($table_names)
{
    $to_drop = cbdc_filter_droppable_tables(cbdc_sanitize_table_list(is_array($table_names) ? $table_names : [$table_names]));

    if (empty($to_drop)) {
        return 0;
    }

    $to_drop = cbdc_maybe_truncate_list($to_drop, (int) apply_filters('cbdc_max_tables_per_operation', CBDC_MAX_TABLES_PER_OPERATION), 'cbdc_delete_tables');

    cbdc_tables_raise_limits();

    global $wpdb;

    $dropped = cbdc_run_batched(
        $to_drop,
        static function ($table) use ($wpdb) {
            return $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        },
        (int) apply_filters('cbdc_tables_batch_size', CBDC_TABLES_BATCH_SIZE),
        (int) apply_filters('cbdc_tables_batch_delay', CBDC_TABLES_BATCH_DELAY)
    );

    if ($dropped > 0) {
        cbdc_flush_tables_cache();
    }

    return $dropped;
}

function cbdc_optimize_tables($table_names, $strict = true)
{
    $to_optimize = cbdc_sanitize_table_list(is_array($table_names) ? $table_names : [$table_names]);

    if (empty($to_optimize)) {
        return 0;
    }

    $to_optimize = cbdc_maybe_truncate_list($to_optimize, (int) apply_filters('cbdc_max_tables_per_operation', CBDC_MAX_TABLES_PER_OPERATION), 'cbdc_optimize_tables');

    if (cbdc_tables_can_defer($to_optimize)) {
        return cbdc_tables_defer_operation('optimize', $to_optimize);
    }

    $meta = cbdc_fetch_table_meta($to_optimize);

    cbdc_tables_raise_limits();

    global $wpdb;

    $optimized = cbdc_run_batched(
        $to_optimize,
        static function ($table) use ($wpdb, $meta, $strict) {
            if (!isset($meta[$table])) {
                return false;
            }

            $engine = strtoupper(trim($meta[$table]['engine']));
            $overhead = $meta[$table]['overhead'];
            $size_bytes = $meta[$table]['size_bytes'];

            if (!cbdc_is_table_optimizable($engine, $overhead, $size_bytes, $strict)) {
                return false;
            }

            if ('INNODB' === $engine) {
                if (!cbdc_innodb_lock($table)) {
                    return false;
                }

                $result = $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table));
                cbdc_innodb_unlock($table);

                return $result;
            }

            return $wpdb->query($wpdb->prepare('OPTIMIZE TABLE %i', $table));
        },
        (int) apply_filters('cbdc_tables_batch_size', CBDC_TABLES_BATCH_SIZE),
        (int) apply_filters('cbdc_tables_batch_delay', CBDC_TABLES_BATCH_DELAY)
    );

    if ($optimized > 0) {
        cbdc_flush_tables_cache();
    }

    return $optimized;
}

function cbdc_convert_tables_to_innodb($table_names)
{
    $to_convert = cbdc_sanitize_table_list(is_array($table_names) ? $table_names : [$table_names]);

    if (empty($to_convert)) {
        return 0;
    }

    $to_convert = cbdc_maybe_truncate_list($to_convert, (int) apply_filters('cbdc_max_tables_per_operation', CBDC_MAX_TABLES_PER_OPERATION), 'cbdc_convert_tables_to_innodb');

    if (cbdc_tables_can_defer($to_convert)) {
        return cbdc_tables_defer_operation('convert', $to_convert);
    }

    $meta = cbdc_fetch_table_meta($to_convert);

    cbdc_tables_raise_limits();

    global $wpdb;

    $converted = cbdc_run_batched(
        $to_convert,
        static function ($table) use ($wpdb, $meta) {
            if (!isset($meta[$table]) || 'INNODB' === strtoupper(trim($meta[$table]['engine']))) {
                cbdc_innodb_unlock($table);
                return false;
            }

            if (!cbdc_innodb_lock($table)) {
                return false;
            }

            $result = $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table));
            cbdc_innodb_unlock($table);

            return $result;
        },
        (int) apply_filters('cbdc_tables_batch_size', CBDC_TABLES_BATCH_SIZE),
        (int) apply_filters('cbdc_tables_batch_delay', CBDC_TABLES_BATCH_DELAY)
    );

    if ($converted > 0) {
        cbdc_flush_tables_cache();
    }

    return $converted;
}

function cbdc_repair_tables(array $table_names, $force = false)
{
    $to_repair = cbdc_sanitize_table_list($table_names);

    if (empty($to_repair)) {
        return 0;
    }

    $to_repair = cbdc_maybe_truncate_list($to_repair, (int) apply_filters('cbdc_max_tables_per_operation', CBDC_MAX_TABLES_PER_OPERATION), 'cbdc_repair_tables');

    if (!$force) {
        $needs_repair = cbdc_check_tables($to_repair);
        $to_repair = array_values(array_intersect($to_repair, array_keys($needs_repair)));
    }

    if (empty($to_repair)) {
        return 0;
    }

    if (cbdc_tables_can_defer($to_repair)) {
        return cbdc_tables_defer_operation('repair', $to_repair);
    }

    $meta = cbdc_fetch_table_meta($to_repair);

    cbdc_tables_raise_limits();

    global $wpdb;

    $repaired = cbdc_run_batched(
        $to_repair,
        static function ($table) use ($wpdb, $meta) {
            if (!isset($meta[$table])) {
                return false;
            }

            $engine = strtoupper(trim($meta[$table]['engine']));

            if (!cbdc_is_table_repairable_engine($engine)) {
                return false;
            }

            if ('INNODB' === $engine) {
                if (!cbdc_innodb_lock($table)) {
                    return false;
                }

                $result = $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table));
                cbdc_innodb_unlock($table);

                return $result;
            }

            return $wpdb->query($wpdb->prepare('REPAIR TABLE %i', $table));
        },
        (int) apply_filters('cbdc_tables_batch_size', CBDC_TABLES_BATCH_SIZE),
        (int) apply_filters('cbdc_tables_batch_delay', CBDC_TABLES_BATCH_DELAY)
    );

    if ($repaired > 0) {
        cbdc_tables_integrity_recheck($to_repair);
        cbdc_flush_tables_cache();
    }

    return $repaired;
}

function cbdc_tables_notice_map()
{
    return [
        'table_repaired' => ['updated', __('Table repaired.', 'codingbunny-database-cleaner')],
        'tables_repaired' => ['updated', __('Selected tables have been repaired.', 'codingbunny-database-cleaner')],
        'queued' => ['notice notice-info', __('The operation has been queued and will run in the background. Reload this page in a few minutes to see the updated values.', 'codingbunny-database-cleaner')],
        'integrity_clean' => ['updated', __('Integrity scan completed: no table needs repair.', 'codingbunny-database-cleaner')],
        'integrity_found' => ['notice notice-warning', __('Integrity scan completed: one or more tables need repair.', 'codingbunny-database-cleaner')],
        'protected_table' => ['notice notice-error', __('This table is protected and cannot be deleted.', 'codingbunny-database-cleaner')],
    ];
}

function cbdc_tables_admin_notices()
{
    $cap = is_multisite() ? 'manage_network' : 'manage_options';

    if (!current_user_can($cap)) {
        return;
    }

    $notice = isset($_GET['cbdc_tables_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_tables_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    if ('' === $notice) {
        return;
    }

    $map = cbdc_tables_notice_map();

    if (!isset($map[$notice])) {
        return;
    }

    $skipped = isset($_GET['cbdc_tables_skipped']) ? absint(wp_unslash($_GET['cbdc_tables_skipped'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $message = $map[$notice][1];

    if ($skipped > 0) {
        $message .=
            ' ' .
            sprintf(
                /* translators: %s: Number of tables that were not processed */
                _n('%s table was skipped because of the per-operation limit.', '%s tables were skipped because of the per-operation limit.', $skipped, 'codingbunny-database-cleaner'),
                number_format_i18n($skipped)
            );
    }

    echo '<div class="notice ' . esc_attr($map[$notice][0]) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
}

function cbdc_handle_scan_tables_integrity()
{
    $cap = is_multisite() ? 'manage_network' : 'manage_options';

    if (!current_user_can($cap)) {
        wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
    }

    check_admin_referer('cbdc_scan_tables_integrity', 'cbdc_nonce_scan');

    $report = cbdc_run_tables_integrity_scan();

    $args = [
        'page' => 'codingbunny-database-cleaner',
        'tab' => 'tables',
        'cbdc_tables_notice' => empty($report['tables']) ? 'integrity_clean' : 'integrity_found',
    ];

    if (!empty($report['skipped'])) {
        $args['cbdc_tables_skipped'] = count($report['skipped']);
    }

    wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
    exit();
}

add_action('cbdc_tables_run_operation', 'cbdc_tables_run_operation', 10, 2);
add_action('cbdc_tables_integrity_scan', 'cbdc_run_tables_integrity_scan');
add_action('wp_initialize_site', 'cbdc_reset_site_prefixes_cache', 99);
add_action('wp_delete_site', 'cbdc_reset_site_prefixes_cache', 99);

if (is_admin()) {
    add_action('admin_notices', 'cbdc_tables_admin_notices');
    add_action('admin_post_cbdc_scan_tables_integrity', 'cbdc_handle_scan_tables_integrity');
}

trait CBDC_Admin_Tables
{
    protected function get_admin_post_url()
    {
        return is_multisite() && is_network_admin() ? network_admin_url('admin-post.php') : admin_url('admin-post.php');
    }

    protected function get_tables_capability()
    {
        return is_multisite() ? 'manage_network' : 'manage_options';
    }

    protected function require_tables_capability()
    {
        if (!current_user_can($this->get_tables_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
    }

    protected function get_tables_action_url($action, $table_name = '')
    {
        $args = ['action' => $action];

        if ('' !== $table_name) {
            $args['table_name'] = $table_name;
        }

        return add_query_arg($args, $this->get_admin_post_url());
    }

    protected function get_posted_table_name()
    {
        $raw = isset($_REQUEST['table_name']) ? sanitize_text_field(wp_unslash($_REQUEST['table_name'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return $this->sanitize_string($raw);
    }

    protected function get_posted_table_items()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return array_values(array_unique(array_filter(array_map([$this, 'sanitize_string'], $items_raw))));
    }

    protected function get_table_row_by_name($table_name)
    {
        static $map = null;

        if (null === $map) {
            $map = [];

            foreach (cbdc_get_tables_info('') as $row) {
                $name = isset($row['name']) ? (string) $row['name'] : '';

                if ('' !== $name) {
                    $map[$name] = $row;
                }
            }
        }

        $table_name = (string) $table_name;

        return isset($map[$table_name]) ? $map[$table_name] : null;
    }

    protected function resolve_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];

        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }

        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_origin_installed(array $origins, array $row)
    {
        if (isset($row['any_installed'])) {
            return (bool) $row['any_installed'];
        }

        $name = isset($row['name']) ? (string) $row['name'] : '';

        foreach ($origins as $o) {
            if (function_exists('cbdc_is_origin_installed') && cbdc_is_origin_installed($o, ['needle' => $name, 'origins' => $origins])) {
                return true;
            }
        }

        return false;
    }

    protected function is_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_table_row_deletable(array $row)
    {
        if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
            return false;
        }

        $name = isset($row['name']) ? (string) $row['name'] : '';

        if ('' === $name || cbdc_is_protected_table($name)) {
            return false;
        }

        $origins = $this->resolve_origins($row);

        if ($this->is_any_origin_installed($origins, $row)) {
            return false;
        }

        foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
            foreach ($origins as $origin) {
                if (0 === strcasecmp(trim((string) $origin), $reserved)) {
                    return false;
                }
            }
        }

        return true;
    }

    protected function is_table_row_optimizable(array $row, $strict = null)
    {
        $strict = null === $strict ? cbdc_tables_optimize_ui_strict() : (bool) $strict;

        if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
            return false;
        }

        return cbdc_is_table_optimizable(
            isset($row['engine']) ? (string) $row['engine'] : '',
            isset($row['overhead']) ? (int) $row['overhead'] : 0,
            isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0,
            $strict
        );
    }

    protected function is_table_row_convertible(array $row)
    {
        if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
            return false;
        }

        return cbdc_is_table_convertible_to_innodb(isset($row['engine']) ? (string) $row['engine'] : '');
    }

    protected function is_table_row_repairable(array $row, array $repairable_map)
    {
        if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
            return false;
        }

        $name = isset($row['name']) ? (string) $row['name'] : '';

        if ('' === $name || !isset($repairable_map[$name])) {
            return false;
        }

        return cbdc_is_table_repairable_engine(isset($row['engine']) ? (string) $row['engine'] : '');
    }

    protected function row_matches_site(array $row, $site_id_filter)
    {
        if ('all' === (string) $site_id_filter) {
            return true;
        }

        if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
            return false;
        }

        return isset($row['site_id']) && (int) $row['site_id'] === (int) $site_id_filter;
    }

    protected function get_tables_tab_counts($site_id_filter = 'all')
    {
        $integrity = cbdc_get_tables_integrity_report();
        $cache_suffix = 'tabcounts_' . md5((string) $site_id_filter . '|' . (string) $integrity['time']);
        $cached = cbdc_tables_cache_get($cache_suffix);

        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'optimizable' => 0, 'not-innodb' => 0, 'repairable' => 0];
        $repairable_map = cbdc_get_repairable_tables_map();

        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }

            $name = isset($row['name']) ? (string) $row['name'] : '';

            if ('' === $name || cbdc_is_network_table($name)) {
                continue;
            }

            if (!$this->row_matches_site($row, $site_id_filter)) {
                continue;
            }

            $origins = $this->resolve_origins($row);
            $counts['all']++;

            if ($this->is_origin_unknown($origins)) {
                $counts['unknown']++;
            } elseif ($this->is_any_origin_installed($origins, $row)) {
                $counts['used']++;
            } else {
                $counts['not-used']++;
            }

            if ($this->is_table_row_optimizable($row)) {
                $counts['optimizable']++;
            }

            if ($this->is_table_row_convertible($row)) {
                $counts['not-innodb']++;
            }

            if ($this->is_table_row_repairable($row, $repairable_map)) {
                $counts['repairable']++;
            }
        }

        cbdc_tables_cache_set($cache_suffix, $counts);

        return $counts;
    }

    protected function get_valid_tables_for_site($site_id_filter = 'all')
    {
        $valid = [];

        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }

            $name = isset($row['name']) ? (string) $row['name'] : '';

            if ('' === $name || cbdc_is_network_table($name)) {
                continue;
            }

            if (!$this->row_matches_site($row, $site_id_filter)) {
                continue;
            }

            $valid[] = $row;
        }

        return $valid;
    }

    protected function apply_table_filter(array $valid, $filter)
    {
        switch ($filter) {
            case 'used':
                return array_values(
                    array_filter($valid, function ($r) {
                        return $this->is_any_origin_installed($this->resolve_origins($r), $r);
                    })
                );
            case 'not-used':
                return array_values(
                    array_filter($valid, function ($r) {
                        $origins = $this->resolve_origins($r);
                        return !$this->is_any_origin_installed($origins, $r) && !$this->is_origin_unknown($origins);
                    })
                );
            case 'unknown':
                return array_values(
                    array_filter($valid, function ($r) {
                        return $this->is_origin_unknown($this->resolve_origins($r));
                    })
                );
            case 'optimizable':
                return array_values(
                    array_filter($valid, function ($r) {
                        return $this->is_table_row_optimizable($r);
                    })
                );
            case 'not-innodb':
                return array_values(
                    array_filter($valid, function ($r) {
                        return $this->is_table_row_convertible($r);
                    })
                );
            case 'repairable':
                $repairable_map = cbdc_get_repairable_tables_map();
                return array_values(
                    array_filter($valid, function ($r) use ($repairable_map) {
                        return $this->is_table_row_repairable($r, $repairable_map);
                    })
                );
            default:
                return array_values($valid);
        }
    }

    protected function filter_tables_by_search(array $tables, $search)
    {
        $search = (string) $search;

        if ('' === $search) {
            return $tables;
        }

        return array_values(
            array_filter($tables, static function ($r) use ($search) {
                $name = isset($r['name']) ? (string) $r['name'] : '';
                return false !== mb_stripos($name, $search, 0, 'UTF-8');
            })
        );
    }

    protected function sort_tables(array $tables, $orderby, $order)
    {
        $numeric_cols = ['size_bytes', 'overhead'];
        $direction = 'asc' === $order ? 1 : -1;

        usort($tables, static function ($a, $b) use ($orderby, $direction, $numeric_cols) {
            if (in_array($orderby, $numeric_cols, true)) {
                $cmp = (int) (isset($a[$orderby]) ? $a[$orderby] : 0) <=> (int) (isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }

            if (0 === $cmp) {
                return strcasecmp((string) (isset($a['name']) ? $a['name'] : ''), (string) (isset($b['name']) ? $b['name'] : ''));
            }

            return $direction * $cmp;
        });

        return $tables;
    }

    protected function collect_deletable_unused_tables()
    {
        $safe = [];

        foreach (cbdc_get_tables_info('') as $row) {
            if (!$this->is_table_row_deletable($row)) {
                continue;
            }

            if ($this->is_origin_unknown($this->resolve_origins($row))) {
                continue;
            }

            $name = isset($row['name']) ? (string) $row['name'] : '';

            if ('' !== $name) {
                $safe[] = $name;
            }
        }

        return $safe;
    }

    protected function collect_deletable_selected_tables()
    {
        $items = $this->get_posted_table_items();

        if (empty($items)) {
            return [];
        }

        $safe = [];

        foreach ($items as $name) {
            $row = $this->get_table_row_by_name($name);

            if (is_array($row) && $this->is_table_row_deletable($row)) {
                $safe[] = (string) $name;
            }
        }

        return $safe;
    }

    protected function collect_selected_tables_for(callable $predicate)
    {
        $items = $this->get_posted_table_items();

        if (empty($items)) {
            return [];
        }

        $safe = [];

        foreach ($items as $name) {
            $row = $this->get_table_row_by_name($name);

            if (is_array($row) && $predicate($row)) {
                $safe[] = (string) $name;
            }
        }

        return $safe;
    }

    protected function assert_table_is_deletable($table_name)
    {
        if (cbdc_is_protected_table($table_name)) {
            return false;
        }

        $row = $this->get_table_row_by_name($table_name);

        return is_array($row) ? $this->is_table_row_deletable($row) : false;
    }

    protected function assert_table_is_optimizable($table_name, $strict = true)
    {
        $row = $this->get_table_row_by_name($table_name);

        return is_array($row) ? $this->is_table_row_optimizable($row, $strict) : false;
    }

    protected function assert_table_is_convertible($table_name)
    {
        $row = $this->get_table_row_by_name($table_name);

        return is_array($row) ? $this->is_table_row_convertible($row) : false;
    }

    protected function assert_table_is_repairable($table_name)
    {
        if (cbdc_is_network_table($table_name)) {
            return false;
        }

        $row = $this->get_table_row_by_name($table_name);

        return is_array($row) ? $this->is_table_row_repairable($row, cbdc_get_repairable_tables_map()) : false;
    }

    protected function get_site_filter_tables()
    {
        if (!is_multisite()) {
            return [];
        }

        global $wpdb;

        $limit = (int) apply_filters('cbdc_tables_site_filter_max', CBDC_TABLES_SITE_FILTER_MAX);

        $sites = get_sites([
            'number' => $limit > 0 ? $limit : 0,
            'orderby' => 'id',
            'order' => 'ASC',
            'no_found_rows' => true,
        ]);

        $options = [];

        foreach ((array) $sites as $site) {
            $site_id = (int) $site->blog_id;
            $label = untrailingslashit((string) $site->domain . (string) $site->path);

            $options[$site_id] = sprintf(
                /* translators: 1: Site ID, 2: Site domain and path, 3: Database table prefix */
                __('Site %1$d — %2$s (%3$s)', 'codingbunny-database-cleaner'),
                $site_id,
                $label,
                $wpdb->get_blog_prefix($site_id)
            );
        }

        return $options;
    }

    protected function flush_tables_caches()
    {
        add_filter('cbdc_run_analyze_after_flush', '__return_false', 99);
        $this->flush_all_caches();
        remove_filter('cbdc_run_analyze_after_flush', '__return_false', 99);
    }

    protected function redirect_tables_result($default_notice, $tables_notice = '')
    {
        $skipped = (int) cbdc_tables_state('skipped');
        $deferred = (int) cbdc_tables_state('deferred');

        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'tables'];

        if ($deferred > 0) {
            $args['cbdc_tables_notice'] = 'queued';
        } elseif ('' !== $tables_notice) {
            $args['cbdc_tables_notice'] = $tables_notice;
        } else {
            $args['cbdc_notice'] = $default_notice;
        }

        if ($skipped > 0) {
            $args['cbdc_tables_skipped'] = $skipped;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    protected function redirect_tables_invalid()
    {
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
        exit();
    }

    protected function print_tables_bulk_button(array $args)
    {
        $args = wp_parse_args($args, [
            'id' => '',
            'action' => '',
            'value' => '',
            'label' => '',
            'icon' => 'dashicons-trash',
            'confirm' => '',
            'count_id' => '',
            'class' => 'button button-small button-link-delete',
            'disabled' => true,
        ]);

        $count_html = '' !== $args['count_id'] ? ' <span id="' . esc_attr($args['count_id']) . '" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span>' : '';

        printf(
            '<button type="submit" id="%1$s" form="cbdc-form-tables-bulk" name="cbdc-bulk-action" value="%2$s" formaction="%3$s" class="%4$s"%5$s%6$s><span class="dashicons %7$s" aria-hidden="true"></span> %8$s%9$s</button>',
            esc_attr($args['id']),
            esc_attr($args['value']),
            esc_url($this->get_tables_action_url($args['action'])),
            esc_attr($args['class']),
            $args['disabled'] ? ' disabled' : '',
            '' !== $args['confirm'] ? ' data-cbdc-confirm="' . esc_attr($args['confirm']) . '"' : '',
            esc_attr($args['icon']),
            esc_html($args['label']),
            $count_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        );
    }

    protected function print_tables_row_button(array $args)
    {
        $args = wp_parse_args($args, [
            'form' => '',
            'action' => '',
            'table' => '',
            'label' => '',
            'icon' => 'dashicons-trash',
            'confirm' => '',
            'class' => 'button button-small button-link-delete',
            'enabled' => false,
        ]);

        if (!$args['enabled']) {
            printf('<button type="button" class="%1$s" disabled><span class="dashicons %2$s" aria-hidden="true"></span> %3$s</button>', esc_attr($args['class']), esc_attr($args['icon']), esc_html($args['label']));
            return;
        }

        printf(
            '<button type="submit" form="%1$s" formaction="%2$s" class="%3$s"%4$s><span class="dashicons %5$s" aria-hidden="true"></span> %6$s</button>',
            esc_attr($args['form']),
            esc_url($this->get_tables_action_url($args['action'], $args['table'])),
            esc_attr($args['class']),
            '' !== $args['confirm'] ? ' data-cbdc-confirm="' . esc_attr($args['confirm']) . '"' : '',
            esc_attr($args['icon']),
            esc_html($args['label'])
        );
    }

    protected function print_tables_hidden_forms()
    {
        $post_url = esc_url($this->get_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-tables-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_tables_bulk', 'cbdc_nonce_bulk');
        wp_nonce_field('cbdc_optimize_tables_bulk', 'cbdc_nonce_optimize_bulk', false);
        wp_nonce_field('cbdc_repair_tables_bulk', 'cbdc_nonce_repair_bulk', false);
        wp_nonce_field('cbdc_convert_tables_innodb_bulk', 'cbdc_nonce_convert_bulk', false);
        echo '</form>';

        $row_forms = [
            'cbdc-form-row-delete' => 'cbdc_delete_table',
            'cbdc-form-row-optimize' => 'cbdc_optimize_table',
            'cbdc-form-row-convert' => 'cbdc_convert_table_innodb',
            'cbdc-form-row-repair' => 'cbdc_repair_table',
        ];

        foreach ($row_forms as $form_id => $nonce_action) {
            echo '<form method="post" action="' . $post_url . '" id="' . esc_attr($form_id) . '" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            wp_nonce_field($nonce_action, 'cbdc_nonce');
            echo '</form>';
        }
    }

    protected function enqueue_tables_inline_script()
    {
        if (wp_script_is('cbdc-tables-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-tables-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-tables-screen');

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
        var screen = document.querySelector(".cbdc-tables-screen");

        if (!screen) {
            return;
        }

        var checkAll = document.getElementById("cbdc-tables-check-all");
        var items = Array.prototype.slice.call(screen.querySelectorAll(".cbdc-bulk-check-item-tables"));

        var groups = [
            { suffix: "delete", cls: "cbdc-bulk-check-item-tables-delete" },
            { suffix: "optimize", cls: "cbdc-bulk-check-item-tables-optimize" },
            { suffix: "repair", cls: "cbdc-bulk-check-item-tables-repair" },
            { suffix: "convert", cls: "cbdc-bulk-check-item-tables-convert" }
        ];

        function refresh() {
            groups.forEach(function (group) {
                var total = 0;
                var i;

                for (i = 0; i < items.length; i++) {
                    if (items[i].checked && items[i].classList.contains(group.cls)) {
                        total++;
                    }
                }

                var button = document.getElementById("cbdc-bulk-" + group.suffix + "-selected-tables");
                var counter = document.getElementById("cbdc-bulk-selected-tables-" + group.suffix + "-count");

                if (button) {
                    button.disabled = total === 0;
                }

                if (counter) {
                    counter.textContent = total > 0 ? "(" + total + ")" : "";
                    counter.style.display = total > 0 ? "" : "none";
                }
            });

            if (checkAll) {
                checkAll.checked = items.length > 0 && items.every(function (box) {
                    return box.checked;
                });
            }
        }

        if (checkAll) {
            checkAll.addEventListener("change", function () {
                items.forEach(function (box) {
                    box.checked = checkAll.checked;
                });
                refresh();
            });
        }

        items.forEach(function (box) {
            box.addEventListener("change", refresh);
        });

        refresh();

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

        var siteFilter = document.getElementById("cbdc-site-filter");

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

        wp_add_inline_script('cbdc-tables-screen', $script);
    }

    protected function print_tables_integrity_panel($filter)
    {
        $report = cbdc_get_tables_integrity_report();
        $has_run = cbdc_tables_integrity_has_run();
        $is_stale = cbdc_tables_integrity_is_stale();

        echo '<div class="cbdc-tables-integrity">';
        echo '<form method="post" action="' . esc_url($this->get_tables_action_url('cbdc_scan_tables_integrity')) . '" class="cbdc-integrity-form" style="display:inline-flex;align-items:center;gap:8px;">';
        wp_nonce_field('cbdc_scan_tables_integrity', 'cbdc_nonce_scan');
        echo '<button type="submit" class="button button-small button-optimize" data-cbdc-confirm="' .
            esc_attr__('The integrity scan runs CHECK TABLE on your tables and may take a while on large databases. Continue?', 'codingbunny-database-cleaner') .
            '">';
        echo '<span class="dashicons dashicons-search" aria-hidden="true"></span> ' . esc_html__('Scan table integrity', 'codingbunny-database-cleaner');
        echo '</button>';

        if ($has_run) {
            echo '<span class="cbdc-integrity-meta description">';
            echo esc_html(
                sprintf(
                    /* translators: 1: Human readable time difference, 2: Number of checked tables */
                    __('Last scan: %1$s ago — %2$s tables checked.', 'codingbunny-database-cleaner'),
                    human_time_diff((int) $report['time'], time()),
                    number_format_i18n((int) $report['checked'])
                )
            );

            if (!empty($report['skipped'])) {
                echo ' ';
                echo esc_html(
                    sprintf(
                        /* translators: %s: Number of skipped tables */
                        _n('%s table was skipped because of the size or count limit.', '%s tables were skipped because of the size or count limit.', count($report['skipped']), 'codingbunny-database-cleaner'),
                        number_format_i18n(count($report['skipped']))
                    )
                );
            }

            echo '</span>';
        } else {
            echo '<span class="cbdc-integrity-meta description">' . esc_html__('Never scanned. Tables requiring repair cannot be detected until you run a scan.', 'codingbunny-database-cleaner') . '</span>';
        }

        echo '</form>';
        echo '</div>';

        if ('repairable' === $filter && (!$has_run || $is_stale)) {
            echo '<div class="notice notice-info inline"><p>' .
                esc_html__('The integrity data is missing or outdated. Run a new scan to get an up to date list of the tables that need repair.', 'codingbunny-database-cleaner') .
                '</p></div>';
        }
    }

    protected function render_tables_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        $this->require_tables_capability();

        $sortable_cols = ['name', 'size_bytes', 'overhead'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'optimizable', 'not-innodb', 'repairable'];

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'size_bytes');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'desc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'size_bytes';
        $order = 'asc' === strtolower($order) ? 'asc' : 'desc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $site_id_filter = 'all' === $site_id_filter ? 'all' : (string) absint($site_id_filter);

        $per_page = max(1, (int) apply_filters('cbdc_tables_per_page', CBDC_TABLES_PER_PAGE));
        $counts = $this->get_tables_tab_counts($site_id_filter);
        $repairable_map = cbdc_get_repairable_tables_map();

        $valid = $this->get_valid_tables_for_site($site_id_filter);
        $filtered = $this->apply_table_filter($valid, $filter);
        $filtered = $this->filter_tables_by_search($filtered, $search);
        $filtered = $this->sort_tables($filtered, $orderby, $order);

        $count_unused = 0;
        foreach ($valid as $row) {
            if ($this->is_table_row_deletable($row) && !$this->is_origin_unknown($this->resolve_origins($row))) {
                $count_unused++;
            }
        }

        $site_opts = $this->get_site_filter_tables();
        $total = count($filtered);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;
        $rows = array_slice($filtered, $offset, $per_page);

        $this->enqueue_tables_inline_script();

        echo '<div class="cbdc-tables-screen">';

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Database Tables', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are Database Tables?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Your WordPress database is organized into core tables that store standard data like posts, users, and options. However, many advanced plugins create their own custom database tables to handle specialized data, such as security logs, e-commerce transactions, or analytics tracking.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'When you delete a plugin, WordPress does not automatically drop the custom tables it created. These leftover, orphaned tables remain in your database forever, occupying valuable server space and cluttering your database environment. Removing these useless tables reduces database weight, optimizes backups, and restores peak performance.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';

        $this->render_tab_summary_notice('tables');

        $filter_options = [
            'all' => __('All tables', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused tables', 'codingbunny-database-cleaner'),
            'optimizable' => __('Tables requiring optimization', 'codingbunny-database-cleaner'),
            'repairable' => __('Tables requiring repair', 'codingbunny-database-cleaner'),
            'not-innodb' => __('Tables not using InnoDB', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'tables',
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
                'tab' => 'tables',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'status' => $filter,
                'cbdc_search' => '' !== $search ? $search : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;justify-content:flex-start;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Tables', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Tables', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '</div>';

        $this->print_tables_integrity_panel($filter);
        $this->print_tables_hidden_forms();

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        $this->print_tables_bulk_button([
            'id' => 'cbdc-bulk-delete-selected-tables',
            'action' => 'cbdc_delete_tables_bulk',
            'value' => 'delete_selected',
            'label' => __('Delete selected tables', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-trash',
            'confirm' => __('Are you sure you want to delete the selected tables?', 'codingbunny-database-cleaner'),
            'count_id' => 'cbdc-bulk-selected-tables-delete-count',
        ]);

        $this->print_tables_bulk_button([
            'id' => 'cbdc-bulk-optimize-selected-tables',
            'action' => 'cbdc_optimize_tables_bulk',
            'value' => 'optimize_selected',
            'label' => __('Optimize selected tables', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-performance',
            'confirm' => __('Optimize selected tables? On large InnoDB tables this rebuilds the table and may take several minutes.', 'codingbunny-database-cleaner'),
            'count_id' => 'cbdc-bulk-selected-tables-optimize-count',
            'class' => 'button button-small button-optimize',
        ]);

        $this->print_tables_bulk_button([
            'id' => 'cbdc-bulk-repair-selected-tables',
            'action' => 'cbdc_repair_tables_bulk',
            'value' => 'repair_selected',
            'label' => __('Repair selected tables', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-admin-tools',
            'confirm' => __('Repair selected tables? Make sure you have a recent backup before proceeding.', 'codingbunny-database-cleaner'),
            'count_id' => 'cbdc-bulk-selected-tables-repair-count',
            'class' => 'button button-small button-repair',
        ]);

        $this->print_tables_bulk_button([
            'id' => 'cbdc-bulk-convert-selected-tables',
            'action' => 'cbdc_convert_tables_innodb_bulk',
            'value' => 'convert_selected',
            'label' => __('Convert selected to InnoDB', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-database-export',
            'confirm' => __('Convert the selected tables to InnoDB? This rebuilds each table and may take several minutes.', 'codingbunny-database-cleaner'),
            'count_id' => 'cbdc-bulk-selected-tables-convert-count',
            'class' => 'button button-small button-convert-innodb',
        ]);

        $this->print_tables_bulk_button([
            'id' => 'cbdc-bulk-delete-unused-tables',
            'action' => 'cbdc_delete_tables_bulk',
            'value' => 'delete_unused',
            /* translators: %d: Number of unused tables */
            'label' => sprintf(__('Delete unused tables (%d)', 'codingbunny-database-cleaner'), $count_unused),
            'icon' => 'dashicons-trash',
            'confirm' => $count_unused > 0 ? __('Delete all unused tables? This cannot be undone.', 'codingbunny-database-cleaner') : '',
            'disabled' => 0 === $count_unused,
        ]);

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'tables', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-tables-check-all');
        $this->print_sortable_header('name', __('Table name', 'codingbunny-database-cleaner'), $orderby, $order, 'tables', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'tables', $filter);
        echo '<th>' . esc_html__('Type', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('overhead', __('Overhead', 'codingbunny-database-cleaner'), $orderby, $order, 'tables', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No tables found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($rows as $row) {
                $this->render_table_row($row, $repairable_map);
            }
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'tables', $orderby, $order, $filter);
        echo '</div>';

        echo '</div>';
    }

    protected function render_table_row(array $row, array $repairable_map = [])
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $engine = isset($row['engine']) ? (string) $row['engine'] : '';
        $overhead = isset($row['overhead']) ? (int) $row['overhead'] : 0;
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $prefix = isset($row['prefix']) ? (string) $row['prefix'] : '';
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : 0;

        $origins = $this->resolve_origins($row);
        $is_deletable = $this->is_table_row_deletable($row);
        $is_optimizable = $this->is_table_row_optimizable($row);
        $is_convertible = $this->is_table_row_convertible($row);
        $is_repairable = $this->is_table_row_repairable($row, $repairable_map);

        echo '<tr>';

        if ($is_deletable || $is_optimizable || $is_repairable || $is_convertible) {
            $classes = array_filter([
                $is_deletable ? 'cbdc-bulk-check-item-tables-delete' : '',
                $is_optimizable ? 'cbdc-bulk-check-item-tables-optimize' : '',
                $is_repairable ? 'cbdc-bulk-check-item-tables-repair' : '',
                $is_convertible ? 'cbdc-bulk-check-item-tables-convert' : '',
                'cbdc-bulk-check-item-tables',
            ]);

            echo '<td style="text-align:center;"><input type="checkbox" class="' . esc_attr(implode(' ', $classes)) . '" name="items[]" value="' . esc_attr($name) . '" form="cbdc-form-tables-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        if ('' !== $prefix) {
            echo '<td class="cbdc-mono"><a href="#" class="cbdc-table-rows-trigger" data-table="' . esc_attr($name) . '"><strong>' . esc_html($prefix) . '</strong>' . esc_html(substr($name, strlen($prefix))) . '</a></td>';
        } else {
            echo '<td class="cbdc-mono"><a href="#" class="cbdc-table-rows-trigger" data-table="' . esc_attr($name) . '">' . esc_html($name) . '</a></td>';
        }

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td><span class="' . esc_attr($this->get_engine_class($engine)) . '">' . esc_html($engine) . '</span></td>';
        echo '<td>' . ($overhead > 0 ? '<span class="cbdc-overhead-value">' . esc_html(cbdc_format_size($overhead)) . '</span>' : '0 B') . '</td>';

        $origin_html = [];

        if (empty($origins)) {
            $oclass = $this->get_origin_class('Unknown', false);
            $origin_html[] = '<span class="' . esc_attr($oclass) . '"><span class="cbdc-origin-badge-not-installed"></span> ' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $any_installed = $this->is_any_origin_installed($origins, $row);

            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = $any_installed && function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $name, 'origins' => $origins]) : false;
                $oclass = $this->get_origin_class($o_label, $o_installed);
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses_post(implode('<br/>', $origin_html)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . ($site_id > 0 ? esc_html(number_format_i18n($site_id)) : '&mdash;') . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';

        $this->print_tables_row_button([
            'form' => 'cbdc-form-row-delete',
            'action' => 'cbdc_delete_table',
            'table' => $name,
            'label' => __('Delete', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-trash',
            'confirm' => __('Are you sure you want to permanently delete this table?', 'codingbunny-database-cleaner'),
            'class' => 'button button-small button-link-delete',
            'enabled' => $is_deletable,
        ]);

        $this->print_tables_row_button([
            'form' => 'cbdc-form-row-optimize',
            'action' => 'cbdc_optimize_table',
            'table' => $name,
            'label' => __('Optimize', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-performance',
            'confirm' => __('Optimize this table now? On large InnoDB tables this rebuilds the table and may take several minutes.', 'codingbunny-database-cleaner'),
            'class' => 'button button-small button-optimize',
            'enabled' => $is_optimizable,
        ]);

        $this->print_tables_row_button([
            'form' => 'cbdc-form-row-convert',
            'action' => 'cbdc_convert_table_innodb',
            'table' => $name,
            'label' => __('Convert to InnoDB', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-database-export',
            'confirm' => __('Are you sure you want to convert this table to InnoDB?', 'codingbunny-database-cleaner'),
            'class' => 'button button-small button-convert-innodb',
            'enabled' => $is_convertible,
        ]);

        $this->print_tables_row_button([
            'form' => 'cbdc-form-row-repair',
            'action' => 'cbdc_repair_table',
            'table' => $name,
            'label' => __('Repair', 'codingbunny-database-cleaner'),
            'icon' => 'dashicons-admin-tools',
            'confirm' => __('Repair this table now? Make sure you have a recent backup before proceeding.', 'codingbunny-database-cleaner'),
            'class' => 'button button-small button-repair',
            'enabled' => $is_repairable,
        ]);

        echo '</div></td></tr>';
    }

    public function handle_delete_table()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_delete_table', 'cbdc_nonce');

        $table_name = $this->get_posted_table_name();

        if ('' === $table_name || !$this->assert_table_is_deletable($table_name)) {
            $this->redirect_tables_invalid();
        }

        cbdc_delete_tables([$table_name]);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_deleted');
    }

    public function handle_delete_tables_bulk()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_delete_tables_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (!in_array($bulk_action, $allowed, true)) {
            $this->redirect_tables_invalid();
        }

        $safe = 'delete_unused' === $bulk_action ? $this->collect_deletable_unused_tables() : $this->collect_deletable_selected_tables();

        if (empty($safe)) {
            $this->redirect_tables_invalid();
        }

        cbdc_delete_tables($safe);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_deleted');
    }

    public function handle_optimize_table()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_optimize_table', 'cbdc_nonce');

        $table_name = $this->get_posted_table_name();

        if ('' === $table_name || !$this->assert_table_is_optimizable($table_name, false)) {
            $this->redirect_tables_invalid();
        }

        cbdc_optimize_tables([$table_name], false);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_optimized');
    }

    public function handle_optimize_tables_bulk()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_optimize_tables_bulk', 'cbdc_nonce_optimize_bulk');

        $safe = $this->collect_selected_tables_for(function ($row) {
            return $this->is_table_row_optimizable($row, false);
        });

        if (empty($safe)) {
            $this->redirect_tables_invalid();
        }

        cbdc_optimize_tables($safe, false);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_optimized');
    }

    public function handle_convert_table_innodb()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_convert_table_innodb', 'cbdc_nonce');

        $table_name = $this->get_posted_table_name();

        if ('' === $table_name || !$this->assert_table_is_convertible($table_name)) {
            $this->redirect_tables_invalid();
        }

        cbdc_convert_tables_to_innodb([$table_name]);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_converted');
    }

    public function handle_convert_tables_innodb_bulk()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_convert_tables_innodb_bulk', 'cbdc_nonce_convert_bulk');

        $safe = $this->collect_selected_tables_for(function ($row) {
            return $this->is_table_row_convertible($row);
        });

        if (empty($safe)) {
            $this->redirect_tables_invalid();
        }

        cbdc_convert_tables_to_innodb($safe);
        $this->flush_tables_caches();
        $this->redirect_tables_result('table_converted');
    }

    public function handle_repair_table()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_repair_table', 'cbdc_nonce');

        $table_name = $this->get_posted_table_name();

        if ('' === $table_name || !$this->assert_table_is_repairable($table_name)) {
            $this->redirect_tables_invalid();
        }

        cbdc_repair_tables([$table_name], true);
        $this->flush_tables_caches();
        $this->redirect_tables_result('', 'table_repaired');
    }

    public function handle_repair_tables_bulk()
    {
        $this->require_tables_capability();
        check_admin_referer('cbdc_repair_tables_bulk', 'cbdc_nonce_repair_bulk');

        $repairable_map = cbdc_get_repairable_tables_map();

        $safe = $this->collect_selected_tables_for(function ($row) use ($repairable_map) {
            return $this->is_table_row_repairable($row, $repairable_map);
        });

        if (empty($safe)) {
            $this->redirect_tables_invalid();
        }

        cbdc_repair_tables($safe, true);
        $this->flush_tables_caches();
        $this->redirect_tables_result('', 'tables_repaired');
    }
}