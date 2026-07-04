<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('MB_IN_BYTES')) {
    define('MB_IN_BYTES', 1048576);
}

defined('CBDC_TABLES_CACHE_TTL') || define('CBDC_TABLES_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_OPTIMIZE_RATIO') || define('CBDC_OPTIMIZE_RATIO', 0.2);
defined('CBDC_OPTIMIZE_MIN_OVERHEAD') || define('CBDC_OPTIMIZE_MIN_OVERHEAD', 5 * MB_IN_BYTES);
defined('CBDC_INNODB_OPTIMIZE_RATIO') || define('CBDC_INNODB_OPTIMIZE_RATIO', 0.3);
defined('CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD') || define('CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD', 50 * MB_IN_BYTES);
defined('CBDC_TABLES_BATCH_SIZE') || define('CBDC_TABLES_BATCH_SIZE', 10);
defined('CBDC_TABLES_BATCH_DELAY') || define('CBDC_TABLES_BATCH_DELAY', 1);
defined('CBDC_MAX_TABLES_PER_OPERATION') || define('CBDC_MAX_TABLES_PER_OPERATION', 100);
defined('CBDC_TABLE_NAME_SUFFIX_REGEX') || define('CBDC_TABLE_NAME_SUFFIX_REGEX', '/^[A-Za-z0-9_]+$/');
defined('CBDC_ALLOWED_ENGINES') || define('CBDC_ALLOWED_ENGINES', 'INNODB,MYISAM');
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_DB_OPERATION_TIMEOUT_SECONDS') || define('CBDC_DB_OPERATION_TIMEOUT_SECONDS', 30);
defined('CBDC_INNODB_LOCK_DURATION') || define('CBDC_INNODB_LOCK_DURATION', 900);
defined('CBDC_TABLES_CACHE_KEY_PREFIX') || define('CBDC_TABLES_CACHE_KEY_PREFIX', 'cbdc_tables_');
defined('CBDC_REPAIRABLE_ENGINES') || define('CBDC_REPAIRABLE_ENGINES', 'MYISAM,INNODB,ARIA');

function cbdc_get_all_site_prefixes($reset = false)
{
    static $cache = null;
    if ($reset) {
        $cache = null;
        return [];
    }
    if (null !== $cache) {
        return $cache;
    }
    global $wpdb;
    if (!is_multisite()) {
        $cache = [(string) $wpdb->base_prefix => 1];
        return $cache;
    }
    $site_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    $prefixes = [];
    foreach ((array) $site_ids as $site_id) {
        $prefixes[$wpdb->get_blog_prefix($site_id)] = (int) $site_id;
    }
    uksort($prefixes, static function ($a, $b) {
        return strlen($b) - strlen($a);
    });
    $cache = $prefixes;
    return $cache;
}

function cbdc_reset_site_prefixes_cache()
{
    cbdc_get_all_site_prefixes(true);
}

function cbdc_get_table_prefix_and_site_id($table_name)
{
    $prefixes = cbdc_get_all_site_prefixes();
    $found_prefix = '';
    $found_site = 'N/A';
    foreach ($prefixes as $prefix => $site_id) {
        if (0 === strpos($table_name, $prefix) && strlen($prefix) > strlen($found_prefix)) {
            $found_prefix = $prefix;
            $found_site = $site_id;
        }
    }
    return [
        'prefix' => $found_prefix,
        'site_id' => $found_site,
        'suffix' => $found_prefix ? substr($table_name, strlen($found_prefix)) : $table_name,
    ];
}

function cbdc_table_has_valid_prefix($table_name)
{
    foreach (cbdc_get_all_site_prefixes() as $prefix => $_) {
        if (0 === strpos($table_name, $prefix)) {
            return true;
        }
    }
    return false;
}

function cbdc_is_network_table($table_name)
{
    if (!is_multisite()) {
        return false;
    }
    global $wpdb;
    $bp = (string) $wpdb->base_prefix;
    $network_tables = [$bp . 'users', $bp . 'usermeta', $bp . 'blogs', $bp . 'site', $bp . 'sitemeta', $bp . 'sitecategories', $bp . 'registration_log', $bp . 'signups', $bp . 'blog_versions'];
    return in_array($table_name, (array) apply_filters('cbdc_network_tables', $network_tables), true);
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
    $prefixes = cbdc_get_all_site_prefixes();
    $pattern = (string) apply_filters('cbdc_table_name_suffix_regex', CBDC_TABLE_NAME_SUFFIX_REGEX);
    $result = [];
    foreach ($table_names as $table) {
        $table = str_replace('`', '', trim((string) $table));
        if (cbdc_is_network_table($table)) {
            continue;
        }
        $info = cbdc_get_table_prefix_and_site_id($table);
        $prefix = $info['prefix'];
        $suffix = $info['suffix'];
        if ('' === $prefix || !isset($prefixes[$prefix])) {
            continue;
        }
        if ('' === $suffix || !preg_match($pattern, $suffix)) {
            continue;
        }
        if (!isset($existing[$table])) {
            continue;
        }
        $result[] = $table;
    }
    return array_values(array_unique($result));
}

function cbdc_maybe_truncate_list(array $list, $max, $caller = '')
{
    if (count($list) <= $max) {
        return $list;
    }
    return array_slice($list, 0, $max);
}

function cbdc_fetch_table_meta(array $table_names)
{
    if (empty($table_names)) {
        return [];
    }
    global $wpdb;

    $placeholders = implode(', ', array_fill(0, count($table_names), '%s'));

    $sql = "SELECT table_name AS name, UPPER(engine) AS engine,
	COALESCE(data_free, 0) AS overhead,
	COALESCE(data_length, 0) + COALESCE(index_length, 0) AS size_bytes
	FROM information_schema.TABLES
	WHERE table_schema = %s AND table_name IN ({$placeholders})";

    $args = array_merge([DB_NAME], $table_names);

    $prepared = $wpdb->prepare($sql, ...$args);

    $rows = $wpdb->get_results($prepared, ARRAY_A);

    $meta = [];
    if (is_array($rows)) {
        foreach ($rows as $row) {
            $meta[$row['name']] = [
                'engine' => (string) $row['engine'],
                'overhead' => (int) $row['overhead'],
                'size_bytes' => (int) $row['size_bytes'],
            ];
        }
    }
    return $meta;
}

function cbdc_run_batched(array $tables, callable $operation, $batch_size = CBDC_TABLES_BATCH_SIZE, $delay_secs = CBDC_TABLES_BATCH_DELAY)
{
    $processed = 0;
    $batch_size = max(1, (int) $batch_size);
    $delay_secs = max(0, (int) $delay_secs);

    foreach (array_chunk($tables, $batch_size) as $chunk) {
        foreach ($chunk as $table) {
            $result = $operation($table);
            if (false === $result) {
                continue;
            }
            $processed++;
        }
        if ($delay_secs > 0) {
            sleep($delay_secs);
        }
    }
    return $processed;
}

function cbdc_tables_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_TABLES_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_tables_cache_get($suffix)
{
    $key = cbdc_tables_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_tables_cache_set($suffix, $data)
{
    $key = cbdc_tables_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_TABLES_CACHE_TTL);
}

function cbdc_flush_tables_cache()
{
    wp_cache_delete(cbdc_tables_cache_key() . '_rows', 'cbdc');
    wp_cache_flush_group('cbdc');
    cbdc_reset_existing_tables_cache();
    cbdc_innodb_file_per_table_enabled(true);
}

function cbdc_build_tables_data($search = '')
{
    global $wpdb;
    $search = sanitize_text_field((string) $search);
    $results = $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A);
    if (!is_array($results)) {
        return ['rows' => [], 'total' => 0, 'summary' => ['total_bytes' => 0, 'total_mb' => 0.0, 'count' => 0]];
    }
    $info = [];
    $total_bytes = 0;
    foreach ($results as $table) {
        $table = array_change_key_case($table, CASE_LOWER);
        $name = isset($table['name']) ? (string) $table['name'] : '';
        if ('' === $name) {
            continue;
        }
        if ('' !== $search && false === mb_stripos($name, $search, 0, 'UTF-8')) {
            continue;
        }
        $data_length = isset($table['data_length']) ? (int) $table['data_length'] : 0;
        $index_length = isset($table['index_length']) ? (int) $table['index_length'] : 0;
        $size_bytes = $data_length + $index_length;
        $engine = isset($table['engine']) ? strtoupper(trim((string) $table['engine'])) : '';
        $data_free = isset($table['data_free']) ? (int) $table['data_free'] : 0;
        $table_info = cbdc_get_table_prefix_and_site_id($name);
        $prefix = $table_info['prefix'];
        $site_id = $table_info['site_id'];
        $needle = '' !== $prefix ? $table_info['suffix'] : $name;
        $has_valid_prefix = '' !== $prefix;
        $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($needle, 'table') : [];
        $origins = isset($det_all['origins']) ? (array) $det_all['origins'] : [];
        $patterns = isset($det_all['patterns']) ? (array) $det_all['patterns'] : [];

        if (function_exists('cbdc_filter_active_origins')) {
            $origins = cbdc_filter_active_origins($origins, ['needle' => $needle, 'type' => 'table']);
        }

        $origin = !empty($origins) ? (string) $origins[0] : 'Unknown';
        $pattern = !empty($patterns) ? (string) $patterns[0] : '';
        $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin, ['needle' => $needle, 'type' => 'table']) : false;
        $total_bytes += $size_bytes;
        $info[] = [
            'name' => $name,
            'size_bytes' => $size_bytes,
            'size_mb' => round($size_bytes / MB_IN_BYTES, 6),
            'engine' => $engine,
            'overhead' => $data_free,
            'origin' => $origin,
            'pattern' => $pattern,
            'origins_matched' => $origins,
            'patterns_matched' => $patterns,
            'installed' => $installed ? 1 : 0,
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
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);
    $cached = cbdc_tables_cache_get($suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $data = cbdc_build_tables_data($search);
    cbdc_tables_cache_set($suffix, $data);
    return $data;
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
    $val = $wpdb->get_var('SELECT @@innodb_file_per_table');
    if (null === $val) {
        $cache = false;
        return $cache;
    }
    $val_str = strtoupper(trim((string) $val));
    $cache = 'ON' === $val_str || '1' === $val_str;
    return $cache;
}

function cbdc_innodb_get_lock_data()
{
    $lock = wp_cache_get('cbdc_innodb_conversion_lock', 'cbdc');
    return is_array($lock) ? $lock : [];
}

function cbdc_innodb_save_lock_data(array $lock)
{
    $now = time();
    foreach (array_keys($lock) as $table) {
        if ($now - (int) $lock[$table] >= CBDC_INNODB_LOCK_DURATION) {
            unset($lock[$table]);
        }
    }
    if (empty($lock)) {
        wp_cache_delete('cbdc_innodb_conversion_lock', 'cbdc');
    } else {
        wp_cache_set('cbdc_innodb_conversion_lock', $lock, 'cbdc', CBDC_INNODB_LOCK_DURATION);
    }
}

function cbdc_innodb_is_locked($table_name)
{
    $lock = cbdc_innodb_get_lock_data();
    return isset($lock[$table_name]) && time() - (int) $lock[$table_name] < CBDC_INNODB_LOCK_DURATION;
}

function cbdc_innodb_lock($table_name)
{
    $lock = cbdc_innodb_get_lock_data();
    $lock[$table_name] = time();
    cbdc_innodb_save_lock_data($lock);
}

function cbdc_innodb_unlock($table_name)
{
    $lock = cbdc_innodb_get_lock_data();
    if (!isset($lock[$table_name])) {
        return;
    }
    unset($lock[$table_name]);
    cbdc_innodb_save_lock_data($lock);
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

    if ('MYISAM' === $engine) {
        return (bool) apply_filters('cbdc_is_table_optimizable_myisam', true, $engine, $overhead, $size_bytes);
    }

    if (!cbdc_innodb_file_per_table_enabled()) {
        $allow = (bool) apply_filters('cbdc_is_table_optimizable_innodb_file_per_table_disabled', false, $engine, $overhead, $size_bytes);
        if (!$allow) {
            return false;
        }
    }

    $total = $size_bytes + $overhead;
    if ($total <= 0) {
        return false;
    }

    $ratio = (float) apply_filters('cbdc_innodb_optimize_ratio', CBDC_INNODB_OPTIMIZE_RATIO, $engine, $overhead, $size_bytes);
    $min_overhead = (int) apply_filters('cbdc_innodb_optimize_min_overhead', CBDC_INNODB_OPTIMIZE_MIN_OVERHEAD, $engine, $overhead, $size_bytes);

    $is_opt = $overhead / $total >= $ratio && $overhead >= $min_overhead;
    $is_opt = (bool) apply_filters('cbdc_is_table_optimizable_innodb', $is_opt, $engine, $overhead, $size_bytes, $ratio, $min_overhead);

    return (bool) apply_filters('cbdc_is_table_optimizable', $is_opt, $engine, $overhead, $size_bytes, $ratio, $min_overhead);
}

function cbdc_is_table_convertible_to_innodb($engine)
{
    $engine = strtoupper(trim((string) $engine));
    $allowed = cbdc_get_allowed_engines($engine);
    return 'INNODB' !== $engine && in_array($engine, $allowed, true);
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
    foreach ($table_names as $table) {
        $rows = $wpdb->get_results($wpdb->prepare('CHECK TABLE %i', $table), ARRAY_A);
        if (!is_array($rows)) {
            continue;
        }
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $msg_type = isset($row['msg_type']) ? strtolower(trim($row['msg_type'])) : '';
            $msg_text = isset($row['msg_text']) ? trim($row['msg_text']) : '';
            if ('status' === $msg_type && ('OK' === $msg_text || 'Table is already up to date' === $msg_text)) {
                continue;
            }
            if (in_array($msg_type, ['error', 'warning'], true)) {
                $needs_repair[$table] = $msg_text;
                break;
            }
        }
    }
    return $needs_repair;
}

function cbdc_get_repairable_tables()
{
    $cached = cbdc_tables_cache_get('repairable');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }
    $all_tables = array_column(cbdc_get_tables_info(''), 'name');
    $sanitized = cbdc_sanitize_table_list($all_tables);
    $meta = cbdc_fetch_table_meta($sanitized);
    $checkable = array_values(
        array_filter($sanitized, static function ($t) use ($meta) {
            return isset($meta[$t]) && cbdc_is_table_repairable_engine($meta[$t]['engine']);
        })
    );
    $result = array_keys(cbdc_check_tables($checkable));
    cbdc_tables_cache_set('repairable', $result);
    return $result;
}

function cbdc_delete_tables($table_names)
{
    $to_drop = cbdc_sanitize_table_list(is_array($table_names) ? $table_names : [$table_names]);
    if (empty($to_drop)) {
        return 0;
    }
    $to_drop = cbdc_maybe_truncate_list($to_drop, (int) apply_filters('cbdc_max_tables_per_operation', CBDC_MAX_TABLES_PER_OPERATION), 'cbdc_delete_tables');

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
    $meta = cbdc_fetch_table_meta($to_optimize);
    global $wpdb;
    $optimized = cbdc_run_batched(
        $to_optimize,
        static function ($table) use ($wpdb, $meta, $strict) {
            if (!isset($meta[$table])) {
                return false;
            }
            $engine = $meta[$table]['engine'];
            $overhead = $meta[$table]['overhead'];
            $size_bytes = $meta[$table]['size_bytes'];
            if (!cbdc_is_table_optimizable($engine, $overhead, $size_bytes, $strict)) {
                return false;
            }
            return 'INNODB' === $engine ? $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table)) : $wpdb->query($wpdb->prepare('OPTIMIZE TABLE %i', $table));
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
    $meta = cbdc_fetch_table_meta($to_convert);

    global $wpdb;
    $converted = cbdc_run_batched(
        $to_convert,
        static function ($table) use ($wpdb, $meta) {
            if (!isset($meta[$table]) || 'INNODB' === $meta[$table]['engine']) {
                cbdc_innodb_unlock($table);
                return false;
            }
            if (cbdc_innodb_is_locked($table)) {
                return false;
            }
            cbdc_innodb_lock($table);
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
    $meta = cbdc_fetch_table_meta($to_repair);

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
            return 'INNODB' === $engine ? $wpdb->query($wpdb->prepare('ALTER TABLE %i ENGINE=InnoDB', $table)) : $wpdb->query($wpdb->prepare('REPAIR TABLE %i', $table));
        },
        (int) apply_filters('cbdc_tables_batch_size', CBDC_TABLES_BATCH_SIZE),
        (int) apply_filters('cbdc_tables_batch_delay', CBDC_TABLES_BATCH_DELAY)
    );

    if ($repaired > 0) {
        cbdc_flush_tables_cache();
    }
    return $repaired;
}

trait CBDC_Admin_Tables
{
    protected function get_admin_post_url()
    {
        return is_multisite() && is_network_admin() ? network_admin_url('admin-post.php') : admin_url('admin-post.php');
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
        $name = isset($row['name']) ? (string) $row['name'] : '';
        foreach ($origins as $o) {
            if (function_exists('cbdc_is_origin_installed') && cbdc_is_origin_installed($o, ['needle' => $name])) {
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
        if (cbdc_is_network_table($name)) {
            return false;
        }
        $origins = $this->resolve_origins($row);
        if ($this->is_any_origin_installed($origins, $row)) {
            return false;
        }
        return !in_array('Core', $origins, true) && !in_array('WordPress', $origins, true);
    }

    protected function get_tables_tab_counts($site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter);
        $cached = cbdc_tables_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'optimizable' => 0, 'not-innodb' => 0, 'repairable' => 0];
        $repairable_names = cbdc_get_repairable_tables();

        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }
            $name = isset($row['name']) ? (string) $row['name'] : '';
            if (cbdc_is_network_table($name)) {
                continue;
            }
            if ('all' !== $site_id_filter && (!isset($row['site_id']) || (int) $row['site_id'] !== (int) $site_id_filter)) {
                continue;
            }
            $origins = $this->resolve_origins($row);
            $installed = $this->is_any_origin_installed($origins, $row);
            $engine = isset($row['engine']) ? (string) $row['engine'] : '';
            $overhead = isset($row['overhead']) ? (int) $row['overhead'] : 0;
            $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
            $counts['all']++;
            if ($this->is_origin_unknown($origins)) {
                $counts['unknown']++;
            } elseif ($installed) {
                $counts['used']++;
            } else {
                $counts['not-used']++;
            }
            if (cbdc_is_table_optimizable($engine, $overhead, $size_bytes, true)) {
                $counts['optimizable']++;
            }
            if (cbdc_is_table_convertible_to_innodb($engine)) {
                $counts['not-innodb']++;
            }
            if (cbdc_is_table_repairable_engine($engine) && in_array($name, $repairable_names, true)) {
                $counts['repairable']++;
            }
        }

        cbdc_tables_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_valid_tables_for_site($site_id_filter = 'all')
    {
        return array_values(
            array_filter(cbdc_get_tables_info(''), static function ($r) use ($site_id_filter) {
                if (!isset($r['has_valid_prefix']) || !$r['has_valid_prefix']) {
                    return false;
                }
                $name = isset($r['name']) ? (string) $r['name'] : '';
                if (cbdc_is_network_table($name)) {
                    return false;
                }
                if ('all' !== $site_id_filter && (!isset($r['site_id']) || (int) $r['site_id'] !== (int) $site_id_filter)) {
                    return false;
                }
                return true;
            })
        );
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
                    array_filter($valid, static function ($r) {
                        return cbdc_is_table_optimizable(isset($r['engine']) ? (string) $r['engine'] : '', isset($r['overhead']) ? (int) $r['overhead'] : 0, isset($r['size_bytes']) ? (int) $r['size_bytes'] : 0, true);
                    })
                );
            case 'not-innodb':
                return array_values(
                    array_filter($valid, static function ($r) {
                        return cbdc_is_table_convertible_to_innodb(isset($r['engine']) ? (string) $r['engine'] : '');
                    })
                );
            case 'repairable':
                $repairable_names = cbdc_get_repairable_tables();
                return array_values(
                    array_filter($valid, static function ($r) use ($repairable_names) {
                        $name = isset($r['name']) ? (string) $r['name'] : '';
                        $engine = isset($r['engine']) ? (string) $r['engine'] : '';
                        return cbdc_is_table_repairable_engine($engine) && in_array($name, $repairable_names, true);
                    })
                );
            default:
                return array_values($valid);
        }
    }

    protected function filter_tables_by_search(array $tables, $search)
    {
        if ('' === $search) {
            return $tables;
        }
        $search_lc = mb_strtolower($search, 'UTF-8');
        return array_values(
            array_filter($tables, static function ($r) use ($search_lc) {
                $name = isset($r['name']) ? $r['name'] : '';
                return false !== mb_strpos(mb_strtolower($name, 'UTF-8'), $search_lc, 0, 'UTF-8');
            })
        );
    }

    protected function sort_tables(array $tables, $orderby, $order)
    {
        $numeric_cols = ['size_bytes', 'overhead'];
        usort($tables, static function ($a, $b) use ($orderby, $order, $numeric_cols) {
            if (in_array($orderby, $numeric_cols, true)) {
                $cmp = intval(isset($a[$orderby]) ? $a[$orderby] : 0) <=> intval(isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }
            return 'asc' === $order ? $cmp : -$cmp;
        });
        return $tables;
    }

    protected function collect_deletable_unused_tables()
    {
        $safe = [];
        foreach (cbdc_get_tables_info('') as $row) {
            if ($this->is_table_row_deletable($row) && !$this->is_origin_unknown($this->resolve_origins($row))) {
                $safe[] = isset($row['name']) ? (string) $row['name'] : '';
            }
        }
        return array_filter($safe);
    }

    protected function collect_deletable_selected_tables()
    {
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];
        $items = array_values(array_filter(array_map([$this, 'sanitize_string'], $items_raw)));
        $safe = [];
        foreach (cbdc_get_tables_info('') as $row) {
            $name = isset($row['name']) ? (string) $row['name'] : '';
            if (in_array($name, $items, true) && $this->is_table_row_deletable($row)) {
                $safe[] = $name;
            }
        }
        return $safe;
    }

    protected function assert_table_is_deletable($table_name)
    {
        if (cbdc_is_network_table($table_name)) {
            return false;
        }
        foreach (cbdc_get_tables_info('') as $row) {
            if (isset($row['name']) && (string) $row['name'] === $table_name) {
                return $this->is_table_row_deletable($row);
            }
        }
        return false;
    }

    protected function assert_table_is_optimizable($table_name, $strict = true)
    {
        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['name']) || (string) $row['name'] !== $table_name) {
                continue;
            }
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                return false;
            }
            return cbdc_is_table_optimizable(isset($row['engine']) ? (string) $row['engine'] : '', isset($row['overhead']) ? (int) $row['overhead'] : 0, isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0, $strict);
        }
        return false;
    }

    protected function assert_table_is_convertible($table_name)
    {
        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['name']) || (string) $row['name'] !== $table_name) {
                continue;
            }
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                return false;
            }
            return cbdc_is_table_convertible_to_innodb(isset($row['engine']) ? (string) $row['engine'] : '');
        }
        return false;
    }

    protected function assert_table_is_repairable($table_name)
    {
        if (cbdc_is_network_table($table_name)) {
            return false;
        }
        foreach (cbdc_get_tables_info('') as $row) {
            if (!isset($row['name']) || (string) $row['name'] !== $table_name) {
                continue;
            }
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                return false;
            }
            $engine = isset($row['engine']) ? (string) $row['engine'] : '';
            $repairable_names = cbdc_get_repairable_tables();
            return cbdc_is_table_repairable_engine($engine) && in_array($table_name, $repairable_names, true);
        }
        return false;
    }

    protected function get_site_filter_tables()
    {
        if (!is_multisite()) {
            return [];
        }
        $options = [];
        foreach (cbdc_get_all_site_prefixes() as $prefix => $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info ? sprintf('Site %d — %s (%s)', $site_id, $info->blogname, $prefix) : sprintf('Site %d (%s)', $site_id, $prefix);
        }
        return $options;
    }

    protected function render_tables_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['name', 'size_bytes', 'overhead'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'optimizable', 'not-innodb', 'repairable'];
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'size_bytes');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'desc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'size_bytes';
        $order = 'asc' === strtolower($order) ? 'asc' : 'desc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = 50;
        $counts = $this->get_tables_tab_counts($site_id_filter);
        $valid = $this->get_valid_tables_for_site($site_id_filter);
        $filtered = $this->apply_table_filter($valid, $filter);
        $filtered = $this->filter_tables_by_search($filtered, $search);
        $filtered = $this->sort_tables($filtered, $orderby, $order);
        $all_unused = array_values(
            array_filter($valid, function ($r) {
                return $this->is_table_row_deletable($r) && !$this->is_origin_unknown($this->resolve_origins($r));
            })
        );
        $count_unused = count($all_unused);
        $site_opts = $this->get_site_filter_tables();
        $total = count($filtered);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;
        $rows = array_slice($filtered, $offset, $per_page);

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
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'tables',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );
        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;justify-content:flex-start;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Tables', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n((int) $count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Tables', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' . ' value="' . esc_attr($search) . '"' . ' placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '"' . ' autocomplete="off" />';
        echo '</label>';
        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(['status' => $filter, 'orderby' => $orderby, 'order' => $order], remove_query_arg('cbdc_site_id'));
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }
        echo '</div>';

        echo '<form method="post" action="' . esc_url($this->get_admin_post_url()) . '" id="cbdc-form-tables-bulk" style="display:none;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_tables_bulk" />';
        wp_nonce_field('cbdc_delete_tables_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-tables" name="cbdc-bulk-action" value="delete_selected"' .
            ' form="cbdc-form-tables-bulk"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected tables', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected tables?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected tables', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-tables-count" style="margin-left:6px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        echo '<button type="submit" id="cbdc-bulk-optimize-selected-tables" name="cbdc-bulk-action" value="optimize_selected"' .
            ' form="cbdc-form-tables-optimize-bulk"' .
            ' class="button button-small button-optimize"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Optimize selected tables?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-performance"></span> ' . esc_html__('Optimize selected tables', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-tables-optimize-count" style="margin-left:6px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        echo '<button type="submit" id="cbdc-bulk-repair-selected-tables" name="cbdc-bulk-action" value="repair_selected"' .
            ' form="cbdc-form-tables-repair-bulk"' .
            ' class="button button-small button-repair"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Repair selected tables?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-admin-tools"></span> ' . esc_html__('Repair selected tables', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-tables-repair-count" style="margin-left:6px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_unused > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" form="cbdc-form-tables-bulk" class="button button-small button-link-delete"' . // ← AGGIUNTO
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all unused tables? This cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" form="cbdc-form-tables-bulk" class="button button-small button-link-delete" disabled>'; // ← AGGIUNTO
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: Number of unused tables */
        echo esc_html(sprintf(__('Delete unused tables (%d)', 'codingbunny-database-cleaner'), $count_unused));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'tables', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;
        $forms_buffer = [];

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-tables');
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
            $row_index = 0;
            foreach ($rows as $row) {
                $this->render_table_row($row, ++$row_index, $forms_buffer);
            }
        }

        echo '</tbody></table>';

        echo '<form method="post" action="' . esc_url($this->get_admin_post_url()) . '" id="cbdc-form-tables-optimize-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_optimize_tables_bulk" />';
        wp_nonce_field('cbdc_optimize_tables_bulk', 'cbdc_nonce_optimize_bulk');
        echo '</form>';

        echo '<form method="post" action="' . esc_url($this->get_admin_post_url()) . '" id="cbdc-form-tables-repair-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_repair_tables_bulk" />';
        wp_nonce_field('cbdc_repair_tables_bulk', 'cbdc_nonce_repair_bulk');
        echo '</form>';

        if (!empty($forms_buffer)) {
            echo implode("\n", $forms_buffer);
        }

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'tables', $orderby, $order, $filter);
        echo '</div>';
    }
    protected function render_table_row(array $row, $row_index, array &$forms_buffer)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $engine = isset($row['engine']) ? (string) $row['engine'] : '';
        $overhead = isset($row['overhead']) ? (int) $row['overhead'] : 0;
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $prefix = isset($row['prefix']) ? (string) $row['prefix'] : '';
        $site_id = isset($row['site_id']) ? $row['site_id'] : 'N/A';
        $optimize_form_id = 'cbdc-optimize-form-' . $row_index;
        $convert_form_id = 'cbdc-convert-form-' . $row_index;
        $repair_form_id = 'cbdc-repair-form-' . $row_index;
        $origins = $this->resolve_origins($row);
        $is_deletable = $this->is_table_row_deletable($row);
        $is_optimizable = cbdc_is_table_optimizable($engine, $overhead, $size_bytes, false);
        $is_convertible = isset($row['has_valid_prefix']) && $row['has_valid_prefix'] && cbdc_is_table_convertible_to_innodb($engine);
        $repairable_names = cbdc_get_repairable_tables();
        $is_repairable = isset($row['has_valid_prefix']) && $row['has_valid_prefix'] && cbdc_is_table_repairable_engine($engine) && in_array($name, $repairable_names, true);

        if ($is_optimizable) {
            $forms_buffer[] =
                '<form method="post" action="' .
                esc_url($this->get_admin_post_url()) .
                '" id="' .
                esc_attr($optimize_form_id) .
                '">' .
                '<input type="hidden" name="action" value="cbdc_optimize_table" />' .
                '<input type="hidden" name="table_name" value="' .
                esc_attr($name) .
                '" />' .
                wp_nonce_field('cbdc_optimize_table', 'cbdc_nonce', true, false) .
                '</form>';
        }
        if ($is_convertible) {
            $forms_buffer[] =
                '<form method="post" action="' .
                esc_url($this->get_admin_post_url()) .
                '" id="' .
                esc_attr($convert_form_id) .
                '">' .
                '<input type="hidden" name="action" value="cbdc_convert_table_innodb" />' .
                '<input type="hidden" name="table_name" value="' .
                esc_attr($name) .
                '" />' .
                wp_nonce_field('cbdc_convert_table_innodb', 'cbdc_nonce', true, false) .
                '</form>';
        }
        if ($is_repairable) {
            $forms_buffer[] =
                '<form method="post" action="' .
                esc_url($this->get_admin_post_url()) .
                '" id="' .
                esc_attr($repair_form_id) .
                '">' .
                '<input type="hidden" name="action" value="cbdc_repair_table" />' .
                '<input type="hidden" name="table_name" value="' .
                esc_attr($name) .
                '" />' .
                wp_nonce_field('cbdc_repair_table', 'cbdc_nonce', true, false) .
                '</form>';
        }

        echo '<tr>';
        if ($is_deletable || $is_optimizable || $is_repairable) {
            $classes = array_filter([
                $is_deletable ? 'cbdc-bulk-check-item-tables-delete' : '',
                $is_optimizable ? 'cbdc-bulk-check-item-tables-optimize' : '',
                $is_repairable ? 'cbdc-bulk-check-item-tables-repair' : '',
                'cbdc-bulk-check-item-tables',
            ]);
            echo '<td style="text-align:center;"><input type="checkbox" class="' . esc_attr(implode(' ', $classes)) . '" name="items[]" value="' . esc_attr($name) . '" form="cbdc-form-tables-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        if ('' !== $prefix) {
            echo '<td class="cbdc-mono"><a href="#" class="cbdc-table-rows-trigger" data-table="' . esc_attr($name) . '">' . '<strong>' . esc_html($prefix) . '</strong>' . esc_html(substr($name, strlen($prefix))) . '</a></td>';
        } else {
            echo '<td class="cbdc-mono"><a href="#" class="cbdc-table-rows-trigger" data-table="' . esc_attr($name) . '">' . esc_html($name) . '</a></td>';
        }

        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';
        echo '<td>' . esc_html($engine) . '</td>';
        echo '<td>' . ($overhead > 0 ? '<span class="cbdc-overhead-value">' . esc_html(cbdc_format_size($overhead)) . '</span>' : '0 B') . '</td>';

        $origin_html = [];
        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html[] = '<span class="' . esc_attr($oclass) . '"><span class="cbdc-origin-badge-not-installed"></span> ' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $name]) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                $origin_html[] = '<span class="' . esc_attr($oclass) . '">' . $badge . ' ' . esc_html($o_label) . '</span>';
            }
        }
        echo '<td>' . wp_kses_post(implode('<br/>', $origin_html)) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        $this->render_table_row_delete_action($name, $is_deletable);
        $this->render_table_row_optimize_action($optimize_form_id, $is_optimizable);
        $this->render_table_row_convert_action($convert_form_id, $is_convertible);
        $this->render_table_row_repair_action($repair_form_id, $is_repairable);
        echo '</div></td></tr>';
    }

    protected function get_confirm_attr($message)
    {
        return ' onclick="return confirm(\'' . esc_js($message) . '\');"';
    }

    protected function render_table_row_delete_action($name, $is_deletable)
    {
        if ($is_deletable) {
            $del_url = add_query_arg(['action' => 'cbdc_delete_table', 'table_name' => $name, 'cbdc_nonce' => wp_create_nonce('cbdc_delete_table')], $this->get_admin_post_url());
            $confirm_attr = $this->get_confirm_attr(__('Are you sure you want to permanently delete this table?', 'codingbunny-database-cleaner'));
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete" ' .
                wp_kses_data($confirm_attr) .
                '>' .
                '<span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled>' . '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
    }

    protected function render_table_row_optimize_action($form_id, $is_optimizable)
    {
        if ($is_optimizable) {
            $confirm_attr = $this->get_confirm_attr(__('Optimize this table now?', 'codingbunny-database-cleaner'));
            echo '<button type="submit" class="button button-small button-optimize" form="' .
                esc_attr($form_id) .
                '" ' .
                wp_kses_data($confirm_attr) .
                '>' .
                '<span class="dashicons dashicons-performance"></span> ' .
                esc_html__('Optimize', 'codingbunny-database-cleaner') .
                '</button>';
        } else {
            echo '<button type="button" class="button button-small button-optimize" disabled>' . '<span class="dashicons dashicons-performance"></span> ' . esc_html__('Optimize', 'codingbunny-database-cleaner') . '</button>';
        }
    }

    protected function render_table_row_convert_action($form_id, $is_convertible)
    {
        if ($is_convertible) {
            $confirm_attr = $this->get_confirm_attr(__('Are you sure you want to convert this table to InnoDB?', 'codingbunny-database-cleaner'));
            echo '<button type="submit" class="button button-small button-convert-innodb" form="' .
                esc_attr($form_id) .
                '" ' .
                wp_kses_data($confirm_attr) .
                '>' .
                '<span class="dashicons dashicons-database-export"></span> ' .
                esc_html__('Convert to InnoDB', 'codingbunny-database-cleaner') .
                '</button>';
        } else {
            echo '<button type="button" class="button button-small button-convert-innodb" disabled>' .
                '<span class="dashicons dashicons-database-export"></span> ' .
                esc_html__('Convert to InnoDB', 'codingbunny-database-cleaner') .
                '</button>';
        }
    }

    protected function render_table_row_repair_action($form_id, $is_repairable)
    {
        if ($is_repairable) {
            $confirm_attr = $this->get_confirm_attr(__('Repair this table now? Make sure you have a recent backup before proceeding.', 'codingbunny-database-cleaner'));
            echo '<button type="submit" class="button button-small button-repair" form="' .
                esc_attr($form_id) .
                '" ' .
                wp_kses_data($confirm_attr) .
                '>' .
                '<span class="dashicons dashicons-admin-tools"></span> ' .
                esc_html__('Repair', 'codingbunny-database-cleaner') .
                '</button>';
        } else {
            echo '<button type="button" class="button button-small button-repair" disabled>' . '<span class="dashicons dashicons-admin-tools"></span> ' . esc_html__('Repair', 'codingbunny-database-cleaner') . '</button>';
        }
    }

    public function handle_delete_table()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_table', 'cbdc_nonce');
        $table_name = isset($_GET['table_name']) ? $this->sanitize_string(sanitize_text_field(wp_unslash($_GET['table_name']))) : '';
        if ('' === $table_name || !$this->assert_table_is_deletable($table_name)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_delete_tables([$table_name]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_deleted'));
        exit();
    }

    public function handle_delete_tables_bulk()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_delete_tables_bulk', 'cbdc_nonce_bulk');
        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';
        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        $safe = 'delete_unused' === $bulk_action ? $this->collect_deletable_unused_tables() : $this->collect_deletable_selected_tables();
        if (empty($safe)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_delete_tables($safe);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_deleted'));
        exit();
    }

    public function handle_optimize_table()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_optimize_table', 'cbdc_nonce');
        $table_name = isset($_POST['table_name']) ? $this->sanitize_string(sanitize_text_field(wp_unslash($_POST['table_name']))) : '';
        if ('' === $table_name || !$this->assert_table_is_optimizable($table_name, false)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_optimize_tables([$table_name], false);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_optimized'));
        exit();
    }

    public function handle_optimize_tables_bulk()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_optimize_tables_bulk', 'cbdc_nonce_optimize_bulk');
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];
        $items = array_values(array_filter(array_map([$this, 'sanitize_string'], $items_raw)));
        if (empty($items)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        $safe = [];
        foreach (cbdc_get_tables_info('') as $row) {
            $name = isset($row['name']) ? (string) $row['name'] : '';
            if (!in_array($name, $items, true) || !isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }
            if (cbdc_is_table_optimizable(isset($row['engine']) ? (string) $row['engine'] : '', isset($row['overhead']) ? (int) $row['overhead'] : 0, isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0, false)) {
                $safe[] = $name;
            }
        }
        if (empty($safe)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_optimize_tables($safe, false);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_optimized'));
        exit();
    }

    public function handle_convert_table_innodb()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_convert_table_innodb', 'cbdc_nonce');
        $table_name = isset($_POST['table_name']) ? $this->sanitize_string(sanitize_text_field(wp_unslash($_POST['table_name']))) : '';
        if ('' === $table_name || !$this->assert_table_is_convertible($table_name)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_convert_tables_to_innodb([$table_name]);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_converted'));
        exit();
    }

    public function handle_convert_tables_innodb_bulk()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_convert_tables_innodb_bulk', 'cbdc_nonce_convert_bulk');
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];
        $items = array_values(array_filter(array_map([$this, 'sanitize_string'], $items_raw)));
        if (empty($items)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        $safe = [];
        foreach (cbdc_get_tables_info('') as $row) {
            $name = isset($row['name']) ? (string) $row['name'] : '';
            if (!in_array($name, $items, true) || !isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }
            if (cbdc_is_table_convertible_to_innodb(isset($row['engine']) ? (string) $row['engine'] : '')) {
                $safe[] = $name;
            }
        }
        if (empty($safe)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_convert_tables_to_innodb($safe);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_converted'));
        exit();
    }

    public function handle_repair_table()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_repair_table', 'cbdc_nonce');
        $table_name = isset($_POST['table_name']) ? $this->sanitize_string(sanitize_text_field(wp_unslash($_POST['table_name']))) : '';
        if ('' === $table_name || !$this->assert_table_is_repairable($table_name)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_repair_tables([$table_name], true);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_repaired'));
        exit();
    }

    public function handle_repair_tables_bulk()
    {
        $cap = is_multisite() ? 'manage_network' : 'manage_options';
        if (!current_user_can($cap)) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_repair_tables_bulk', 'cbdc_nonce_repair_bulk');
        $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];
        $items = array_values(array_filter(array_map([$this, 'sanitize_string'], $items_raw)));
        if (empty($items)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        $repairable_names = cbdc_get_repairable_tables();
        $safe = [];
        foreach (cbdc_get_tables_info('') as $row) {
            $name = isset($row['name']) ? (string) $row['name'] : '';
            $engine = isset($row['engine']) ? (string) $row['engine'] : '';
            if (!in_array($name, $items, true)) {
                continue;
            }
            if (!isset($row['has_valid_prefix']) || !$row['has_valid_prefix']) {
                continue;
            }
            if (!cbdc_is_table_repairable_engine($engine)) {
                continue;
            }
            if (!in_array($name, $repairable_names, true)) {
                continue;
            }
            $safe[] = $name;
        }
        if (empty($safe)) {
            wp_safe_redirect($this->get_admin_redirect_url('tables', 'invalid_request'));
            exit();
        }
        cbdc_repair_tables($safe, true);
        $this->flush_all_caches();
        wp_safe_redirect($this->get_admin_redirect_url('tables', 'table_repaired'));
        exit();
    }
}