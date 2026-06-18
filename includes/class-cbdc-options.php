<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_OPTIONS_CACHE_TTL') || define('CBDC_OPTIONS_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_OPTIONS_DB_CHUNK') || define('CBDC_OPTIONS_DB_CHUNK', 1000);
defined('CBDC_OPTIONS_BATCH_SIZE') || define('CBDC_OPTIONS_BATCH_SIZE', 50);
defined('CBDC_OPTIONS_BATCH_DELAY') || define('CBDC_OPTIONS_BATCH_DELAY', 0);
defined('CBDC_MAX_OPTIONS_PER_OPERATION') || define('CBDC_MAX_OPTIONS_PER_OPERATION', 500);
defined('CBDC_OPTION_NAME_REGEX') || define('CBDC_OPTION_NAME_REGEX', '/^[A-Za-z0-9_\-:.]+$/');
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_OPTIONS_CACHE_KEY_PREFIX') || define('CBDC_OPTIONS_CACHE_KEY_PREFIX', 'cbdc_options_');
defined('CBDC_OPTIONS_PER_PAGE_DEFAULT') || define('CBDC_OPTIONS_PER_PAGE_DEFAULT', 50);
defined('CBDC_AUTOLOAD_WARN_BYTES') || define('CBDC_AUTOLOAD_WARN_BYTES', 1048576);
defined('CBDC_AUTOLOAD_CRITICAL_BYTES') || define('CBDC_AUTOLOAD_CRITICAL_BYTES', 3145728);

function cbdc_options_autoload_clause($autoloaded)
{
    if (!$autoloaded) {
        return '';
    }
    return "AND autoload IN ('yes','on')";
}

function cbdc_options_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_OPTIONS_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_options_cache_get($suffix)
{
    $key = cbdc_options_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_options_cache_set($suffix, $data)
{
    $key = cbdc_options_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_OPTIONS_CACHE_TTL);
}

function cbdc_flush_options_cache()
{
    wp_cache_delete(cbdc_options_cache_key() . '_site_ids', 'cbdc');
    wp_cache_flush_group('cbdc');
    wp_cache_delete('alloptions', 'options');
}

function cbdc_format_size($bytes)
{
    $bytes = (int) $bytes;
    if ($bytes <= 0) {
        return '0 B';
    }
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format_i18n($bytes / 1024, 1) . ' KB';
    }
    return number_format_i18n($bytes / 1048576, 1) . ' MB';
}

function cbdc_get_target_site_ids()
{
    $cached = cbdc_options_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($sid) {
            return $sid > 0;
        })
    );

    cbdc_options_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_options_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_options_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_options_allowed_orderby_map()
{
    return [
        'name' => 'option_name',
        'size_bytes' => 'val_len',
    ];
}

function cbdc_options_resolve_orderby($orderby, $order)
{
    $map = cbdc_options_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'option_name';
    $order_sql = strtoupper($order) === 'DESC' ? 'DESC' : 'ASC';
    return [$orderby_sql, $order_sql];
}

function cbdc_options_count_raw($site_id)
{
    global $wpdb;
    cbdc_options_switch($site_id);
    $n = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s",
            '%' . $wpdb->esc_like('_transient_') . '%',
            '%' . $wpdb->esc_like('_site_transient_') . '%'
        )
    );
    cbdc_options_restore();
    return $n;
}

function cbdc_options_get_distinct_names($site_id, $search = '')
{
    global $wpdb;
    cbdc_options_switch($site_id);
    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $names = (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s
                   AND option_name LIKE %s",
                '%' . $wpdb->esc_like('_transient_') . '%',
                '%' . $wpdb->esc_like('_site_transient_') . '%',
                $like
            )
        );
    } else {
        $names = (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s",
                '%' . $wpdb->esc_like('_transient_') . '%',
                '%' . $wpdb->esc_like('_site_transient_') . '%'
            )
        );
    }

    cbdc_options_restore();
    return $names;
}

function cbdc_options_classify_names($site_id, $search = '')
{
    $cache_suffix = 'classified_' . $site_id . '_' . md5($search);
    $cached = cbdc_options_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $buckets = [
        'used' => [],
        'not-used' => [],
        'unknown' => [],
    ];

    foreach (cbdc_options_get_distinct_names($site_id, $search) as $option_name) {
        $raw_value = '';
        if (0 === strpos($option_name, 'edd_sl_')) {
            $option_val = get_option($option_name, '');
            if (is_string($option_val)) {
                $raw_value = $option_val;
            } elseif (is_array($option_val) || is_object($option_val)) {
                $raw_value = wp_json_encode($option_val);
            }
        }

        $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($option_name, 'option', $raw_value) : [];
        $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
        $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
        $is_unknown = empty($origins_matched) || (1 === count($origins_matched) && 'Unknown' === $origin);

        if ($is_unknown) {
            $buckets['unknown'][] = $option_name;
            continue;
        }

        $installed = false;
        if (function_exists('cbdc_is_origin_installed')) {
            foreach ($origins_matched as $o) {
                if (
                    cbdc_is_origin_installed($o, [
                        'needle' => $option_name,
                        'type' => 'option',
                        'origins_matched' => $origins_matched,
                    ])
                ) {
                    $installed = true;
                    break;
                }
            }
        }

        $buckets[$installed ? 'used' : 'not-used'][] = $option_name;
    }

    cbdc_options_cache_set($cache_suffix, $buckets);
    return $buckets;
}

function cbdc_options_count_filtered($site_id, $search, $autoloaded = false)
{
    global $wpdb;
    cbdc_options_switch($site_id);
    $search = sanitize_text_field((string) $search);
    $autoload_clause = cbdc_options_autoload_clause($autoloaded);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $n = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s
                   AND option_name LIKE %s
                   {$autoload_clause}",
                '%' . $wpdb->esc_like('_transient_') . '%',
                '%' . $wpdb->esc_like('_site_transient_') . '%',
                $like
            )
        );
    } else {
        $n = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s
                   {$autoload_clause}",
                '%' . $wpdb->esc_like('_transient_') . '%',
                '%' . $wpdb->esc_like('_site_transient_') . '%'
            )
        );
    }

    cbdc_options_restore();
    return $n;
}

function cbdc_options_count_by_names($site_id, array $option_names, $search = '', $autoloaded = false)
{
    global $wpdb;

    if (empty($option_names)) {
        return 0;
    }

    cbdc_options_switch($site_id);
    $option_names = array_map('sanitize_text_field', $option_names);
    $placeholders = implode(',', array_fill(0, count($option_names), '%s'));
    $search = sanitize_text_field((string) $search);
    $autoload_clause = cbdc_options_autoload_clause($autoloaded);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge(['%' . $wpdb->esc_like('_transient_') . '%', '%' . $wpdb->esc_like('_site_transient_') . '%', $like], $option_names);
        $n = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s
                   AND option_name LIKE %s
                   AND option_name IN ($placeholders)
                   {$autoload_clause}",
                $params
            )
        );
    } else {
        $params = array_merge(['%' . $wpdb->esc_like('_transient_') . '%', '%' . $wpdb->esc_like('_site_transient_') . '%'], $option_names);
        $n = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s
                   AND option_name NOT LIKE %s
                   AND option_name IN ($placeholders)
                   {$autoload_clause}",
                $params
            )
        );
    }

    cbdc_options_restore();
    return $n;
}

function cbdc_options_autoload_bytes($site_id)
{
    global $wpdb;
    cbdc_options_switch($site_id);
    $bytes = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COALESCE(SUM(LENGTH(option_value)),0)
             FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s
               AND option_name NOT LIKE %s
               AND autoload IN ('yes','on')",
            '%' . $wpdb->esc_like('_transient_') . '%',
            '%' . $wpdb->esc_like('_site_transient_') . '%'
        )
    );
    cbdc_options_restore();
    return $bytes;
}

function cbdc_options_fetch_page($site_id, $limit, $offset, $orderby, $order, $search, $autoloaded = false)
{
    global $wpdb;
    cbdc_options_switch($site_id);

    list($orderby_sql, $order_sql) = cbdc_options_resolve_orderby($orderby, $order);

    $limit = (int) $limit;
    $offset = (int) $offset;
    $search = sanitize_text_field((string) $search);
    $autoload_clause = cbdc_options_autoload_clause($autoloaded);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $sql = $wpdb->prepare(
            "SELECT option_name, LENGTH(option_value) AS val_len, autoload
             FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s
               AND option_name NOT LIKE %s
               AND option_name LIKE %s
               {$autoload_clause}
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            '%' . $wpdb->esc_like('_transient_') . '%',
            '%' . $wpdb->esc_like('_site_transient_') . '%',
            $like,
            $limit,
            $offset
        );
    } else {
        $sql = $wpdb->prepare(
            "SELECT option_name, LENGTH(option_value) AS val_len, autoload
             FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s
               AND option_name NOT LIKE %s
               {$autoload_clause}
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            '%' . $wpdb->esc_like('_transient_') . '%',
            '%' . $wpdb->esc_like('_site_transient_') . '%',
            $limit,
            $offset
        );
    }

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);
    cbdc_options_restore();
    return $rows;
}

function cbdc_options_fetch_page_by_names($site_id, $limit, $offset, $orderby, $order, array $option_names, $search = '', $autoloaded = false)
{
    global $wpdb;

    if (empty($option_names)) {
        return [];
    }

    cbdc_options_switch($site_id);
    $option_names = array_map('sanitize_text_field', $option_names);
    $names_placeholders = implode(',', array_fill(0, count($option_names), '%s'));
    $search = sanitize_text_field((string) $search);
    $autoload_clause = cbdc_options_autoload_clause($autoloaded);

    list($orderby_sql, $order_sql) = cbdc_options_resolve_orderby($orderby, $order);

    if ('' !== $search) {
        $like = '%' . $wpdb->esc_like($search) . '%';
        $params = array_merge(['%' . $wpdb->esc_like('_transient_') . '%', '%' . $wpdb->esc_like('_site_transient_') . '%', $like], $option_names, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT option_name, LENGTH(option_value) AS val_len, autoload
             FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s
               AND option_name NOT LIKE %s
               AND option_name LIKE %s
               AND option_name IN ($names_placeholders)
               {$autoload_clause}
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            $params
        );
    } else {
        $params = array_merge(['%' . $wpdb->esc_like('_transient_') . '%', '%' . $wpdb->esc_like('_site_transient_') . '%'], $option_names, [(int) $limit, (int) $offset]);
        $sql = $wpdb->prepare(
            "SELECT option_name, LENGTH(option_value) AS val_len, autoload
             FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s
               AND option_name NOT LIKE %s
               AND option_name IN ($names_placeholders)
               {$autoload_clause}
             ORDER BY {$orderby_sql} {$order_sql}
             LIMIT %d OFFSET %d",
            $params
        );
    }

    $rows = (array) $wpdb->get_results($sql, ARRAY_A);
    cbdc_options_restore();
    return $rows;
}

function cbdc_options_enrich_rows(array $raw_rows, $site_id)
{
    $origin_cache = [];
    $enriched = [];

    foreach ($raw_rows as $row) {
        $name = isset($row['option_name']) ? (string) $row['option_name'] : '';
        $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
        $autoload = isset($row['autoload']) ? (string) $row['autoload'] : '';

        if ('' === $name) {
            continue;
        }

        if (!isset($origin_cache[$name])) {
            $raw_value = '';
            if (0 === strpos($name, 'edd_sl_')) {
                $option_val = get_option($name, '');
                if (is_string($option_val)) {
                    $raw_value = $option_val;
                } elseif (is_array($option_val) || is_object($option_val)) {
                    $raw_value = wp_json_encode($option_val);
                }
            }

            $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($name, 'option', $raw_value) : [];
            $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
            $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];

            if (function_exists('cbdc_filter_active_origins')) {
                $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $name, 'type' => 'option', 'origins_matched' => $origins_matched]);
            }

            $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
            $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
            $installed = function_exists('cbdc_is_origin_installed')
                ? cbdc_is_origin_installed($origin, [
                    'needle' => $name,
                    'type' => 'option',
                    'origins_matched' => $origins_matched,
                ])
                : false;

            $origin_cache[$name] = compact('origin', 'pattern', 'origins_matched', 'patterns_all', 'installed');
        }

        $oc = $origin_cache[$name];

        $enriched[] = [
            'name' => $name,
            'size_bytes' => $val_len,
            'size_kb' => round($val_len / 1024, 3),
            'autoload' => $autoload,
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_all'],
            'installed' => $oc['installed'] ? 1 : 0,
            'site_id' => (int) $site_id,
        ];
    }

    return $enriched;
}

function cbdc_get_options_summary_data()
{
    $cached = cbdc_options_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $total_count = 0;
    $total_bytes = 0;
    $autoload_count = 0;
    $autoload_bytes = 0;

    foreach (cbdc_get_target_site_ids() as $site_id) {
        global $wpdb;
        cbdc_options_switch($site_id);
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT
                    COUNT(*)                                                                              AS cnt,
                    COALESCE(SUM(LENGTH(option_value)),0)                                                 AS total_bytes,
                    SUM(CASE WHEN autoload IN ('yes','on') THEN 1 ELSE 0 END)                             AS al_count,
                    SUM(CASE WHEN autoload IN ('yes','on') THEN LENGTH(option_value) ELSE 0 END)          AS al_bytes
                 FROM {$wpdb->options}
                 WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s",
                '%' . $wpdb->esc_like('_transient_') . '%',
                '%' . $wpdb->esc_like('_site_transient_') . '%'
            ),
            ARRAY_A
        );
        cbdc_options_restore();

        if ($row) {
            $total_count += (int) $row['cnt'];
            $total_bytes += (int) $row['total_bytes'];
            $autoload_count += (int) $row['al_count'];
            $autoload_bytes += (int) $row['al_bytes'];
        }
    }

    $summary = [
        'count' => $total_count,
        'total_bytes' => $total_bytes,
        'total_kb' => round($total_bytes / 1024, 3),
        'autoload_count' => $autoload_count,
        'autoload_bytes' => $autoload_bytes,
        'autoload_kb' => round($autoload_bytes / 1024, 3),
    ];

    cbdc_options_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_options_count()
{
    $s = cbdc_get_options_summary_data();
    return isset($s['count']) ? (int) $s['count'] : 0;
}

function cbdc_get_options_summary()
{
    return cbdc_get_options_summary_data();
}

function cbdc_get_options_info()
{
    $all = [];
    foreach (cbdc_get_target_site_ids() as $site_id) {
        $total = cbdc_options_count_raw($site_id);
        $offset = 0;
        while ($offset < $total) {
            $raw = cbdc_options_fetch_page($site_id, CBDC_OPTIONS_DB_CHUNK, $offset, 'name', 'asc', '');
            if (empty($raw)) {
                break;
            }
            $all = array_merge($all, cbdc_options_enrich_rows($raw, $site_id));
            $offset += CBDC_OPTIONS_DB_CHUNK;
        }
    }
    return $all;
}

function cbdc_delete_options($options_with_site)
{
    if (empty($options_with_site)) {
        return 0;
    }

    global $wpdb;
    $multisite = is_multisite();
    $deleted = 0;
    $by_site = [];

    foreach ($options_with_site as $opt) {
        $site = isset($opt['site_id']) ? absint($opt['site_id']) : get_current_blog_id();
        $name = isset($opt['name']) ? sanitize_text_field((string) $opt['name']) : '';
        if ('' !== $name) {
            $by_site[$site][] = $name;
        }
    }

    foreach ($by_site as $site_id => $names) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        $names = array_values(array_unique(array_filter($names)));
        if (!empty($names)) {
            $placeholders = implode(',', array_fill(0, count($names), '%s'));
            $sql = $wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $names);
            $res = $wpdb->query($sql);
            if ($res && $res > 0) {
                $deleted += (int) $res;
            }
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($deleted > 0) {
        cbdc_flush_options_cache();
    }

    return $deleted;
}

function cbdc_update_option_autoload($options_with_site, $autoload)
{
    $autoload_map = ['yes' => 'yes', 'on' => 'yes', 'no' => 'no', 'off' => 'no'];
    $autoload = strtolower((string) $autoload);
    if (!array_key_exists($autoload, $autoload_map)) {
        return 0;
    }
    $autoload_value = cbdc_get_autoload_db_value($autoload_map[$autoload]);

    if (empty($options_with_site)) {
        return 0;
    }

    global $wpdb;
    $multisite = is_multisite();
    $updated = 0;
    $by_site = [];

    foreach ($options_with_site as $opt) {
        $site = isset($opt['site_id']) ? absint($opt['site_id']) : get_current_blog_id();
        $name = isset($opt['name']) ? sanitize_text_field((string) $opt['name']) : '';
        if ('' !== $name) {
            $by_site[$site][] = $name;
        }
    }

    foreach ($by_site as $site_id => $names) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        $names = array_values(array_unique(array_filter($names)));
        if (!empty($names)) {
            $placeholders = implode(',', array_fill(0, count($names), '%s'));
            $params = array_merge([$autoload_value], $names);
            $sql = $wpdb->prepare("UPDATE {$wpdb->options} SET autoload = %s WHERE option_name IN ($placeholders)", $params);
            $res = $wpdb->query($sql);
            if ($res && $res > 0) {
                $updated += (int) $res;
            }
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($updated > 0) {
        cbdc_flush_options_cache();
    }

    return $updated;
}

function cbdc_get_autoload_db_value($canonical)
{
    static $uses_on_off = null;
    if (null === $uses_on_off) {
        global $wpdb;
        $sample = $wpdb->get_var("SELECT autoload FROM {$wpdb->options} LIMIT 1");
        $uses_on_off = null !== $sample && in_array(strtolower((string) $sample), ['on', 'off'], true);
    }
    return $uses_on_off ? ('yes' === $canonical ? 'on' : 'off') : $canonical;
}

trait CBDC_Admin_Options
{
    protected function resolve_option_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_option_origin_installed(array $origins, array $row)
    {
        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }
        $name = isset($row['name']) ? (string) $row['name'] : '';
        foreach ($origins as $origin) {
            if (
                cbdc_is_origin_installed($origin, [
                    'needle' => $name,
                    'type' => 'option',
                    'origins_matched' => $origins,
                ])
            ) {
                return true;
            }
        }
        return false;
    }

    protected function is_option_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_option_deletable_row(array $origins, array $row)
    {
        if ($this->is_any_option_origin_installed($origins, $row)) {
            return false;
        }
        foreach ($origins as $origin) {
            if (in_array($origin, ['Core', 'WordPress'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function get_autoload_status($autoload_bytes)
    {
        if ($autoload_bytes >= CBDC_AUTOLOAD_CRITICAL_BYTES) {
            return [
                'class' => 'cbdc-autoload-critical',
                'icon' => '❌',
                'message' => __('Critical: autoload data exceeds 3 MB. This is likely causing slow TTFB and high initial query load.', 'codingbunny-database-cleaner'),
            ];
        }
        if ($autoload_bytes >= CBDC_AUTOLOAD_WARN_BYTES) {
            return [
                'class' => 'cbdc-autoload-warning',
                'icon' => '⚠️',
                'message' => __('Warning: autoload data is between 1–3 MB. Check for plugins saving large or unnecessary autoloaded data.', 'codingbunny-database-cleaner'),
            ];
        }
        return [
            'class' => 'cbdc-autoload-ok',
            'icon' => '✅',
            'message' => __('Autoload size is optimal (under 1 MB).', 'codingbunny-database-cleaner'),
        ];
    }

    protected function get_options_tab_counts($site_id_filter = 'all', $search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter . '|' . $search);
        $cached = cbdc_options_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $site_ids = cbdc_get_target_site_ids();
        if ('all' !== (string) $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0, 'autoloaded' => 0];

        foreach ($site_ids as $site_id) {
            $counts['all'] += cbdc_options_count_filtered($site_id, $search, false);
            $counts['autoloaded'] += cbdc_options_count_filtered($site_id, $search, true);
            $buckets = cbdc_options_classify_names($site_id, $search);
            $counts['used'] += cbdc_options_count_by_names($site_id, $buckets['used'], $search, false);
            $counts['not-used'] += cbdc_options_count_by_names($site_id, $buckets['not-used'], $search, false);
            $counts['unknown'] += cbdc_options_count_by_names($site_id, $buckets['unknown'], $search, false);
        }

        cbdc_options_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_options_count()
    {
        $counts = $this->get_options_tab_counts('all', '');
        return isset($counts['not-used']) ? (int) $counts['not-used'] : 0;
    }

    protected function collect_deletable_unused_options()
    {
        $result = [];
        foreach (cbdc_get_target_site_ids() as $site_id) {
            $buckets = cbdc_options_classify_names($site_id, '');
            $names = $buckets['not-used'];
            if (empty($names)) {
                continue;
            }
            $total = count($names);
            $offset = 0;
            while ($offset < $total) {
                $raw = cbdc_options_fetch_page_by_names($site_id, CBDC_OPTIONS_DB_CHUNK, $offset, 'name', 'asc', $names);
                if (empty($raw)) {
                    break;
                }
                foreach (cbdc_options_enrich_rows($raw, $site_id) as $row) {
                    if ($this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
                        $result[] = $row;
                    }
                }
                $offset += CBDC_OPTIONS_DB_CHUNK;
            }
        }
        return $result;
    }

    protected function filter_deletable_options(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $by_site = [];
        foreach ($items as $item) {
            $site_id = absint($item['site_id']);
            $by_site[$site_id][] = (string) $item['name'];
        }

        $allowed = [];
        foreach ($by_site as $site_id => $names) {
            $names = array_values(array_unique(array_filter($names)));
            if (empty($names)) {
                continue;
            }
            $raw = cbdc_options_fetch_page_by_names($site_id, count($names), 0, 'name', 'asc', $names);
            foreach (cbdc_options_enrich_rows($raw, $site_id) as $row) {
                if ($this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
                    $allowed[] = [
                        'name' => $row['name'],
                        'site_id' => absint($row['site_id']),
                    ];
                }
            }
        }

        return $allowed;
    }

    protected function find_option_row($option_name, $site_id = null)
    {
        global $wpdb;
        $target_sites = is_null($site_id) ? cbdc_get_target_site_ids() : [absint($site_id)];
        foreach ($target_sites as $sid) {
            cbdc_options_switch($sid);
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT option_name, LENGTH(option_value) AS val_len, autoload
                     FROM {$wpdb->options} WHERE option_name = %s",
                    sanitize_text_field($option_name)
                ),
                ARRAY_A
            );
            cbdc_options_restore();
            if (!empty($row)) {
                $enriched = cbdc_options_enrich_rows([$row], $sid);
                return !empty($enriched) ? $enriched[0] : false;
            }
        }
        return false;
    }

    protected function get_site_filter_options()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $blog_details = get_blog_details($site_id);
            $options[$site_id] = $blog_details ? sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $blog_details->blogname) : sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function print_sortable_header_options($col, $label, $orderby, $order, $status, $site_id_filter)
    {
        $is_active = $col === $orderby;
        $next_order = $is_active && 'asc' === $order ? 'desc' : 'asc';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';

        $icon = $is_active ? ('asc' === $order ? '&#9650;' : '&#9660;') : '<span class="cbdc-sort-icon-inactive">&#9650;&#9660;</span>';

        $args = array_filter([
            'page' => 'codingbunny-database-cleaner',
            'tab' => 'options',
            'orderby' => $col,
            'order' => $next_order,
            'paged' => 1,
            'status' => $status,
            'cbdc_search' => '' !== $search ? $search : null,
            'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            'cbdc_nonce_view' => is_multisite() && 'all' !== $site_id_filter ? wp_create_nonce('cbdc_options_view') : null,
        ]);

        printf(
            '<th class="%s"><a class="cbdc-sort-link" href="%s">%s <span class="cbdc-sort-icon">%s</span></a></th>',
            esc_attr($is_active ? 'cbdc-col-sorted' : ''),
            esc_url(add_query_arg($args, admin_url('admin.php'))),
            esc_html($label),
            $icon
        );
    }

    protected function render_options_page($orderby, $order, $paged, $status)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_options_view')) {
            $nonce_view_value = '';
        }

        $allowed_cols = ['name', 'size_bytes'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown', 'autoloaded'];

        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'name');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';

        $raw_site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        if ('all' !== $raw_site_id_filter && !$nonce_view_value) {
            wp_safe_redirect(
                add_query_arg(
                    [
                        'page' => 'codingbunny-database-cleaner',
                        'tab' => 'options',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_options_view'),
                    ],
                    admin_url('admin.php')
                )
            );
            exit();
        }

        $site_id_filter = $raw_site_id_filter;
        $orderby = in_array($orderby, $allowed_cols, true) ? $orderby : 'name';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = CBDC_OPTIONS_PER_PAGE_DEFAULT;
        $autoloaded = 'autoloaded' === $filter;

        $site_ids = cbdc_get_target_site_ids();
        if ('all' !== $site_id_filter) {
            $sid = absint($site_id_filter);
            $site_ids = $sid > 0 ? [$sid] : $site_ids;
        }

        $counts = $this->get_options_tab_counts($site_id_filter, $search);
        $autoload_bytes = 0;
        foreach ($site_ids as $site_id) {
            $autoload_bytes += cbdc_options_autoload_bytes($site_id);
        }

        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : 0;
        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $is_multisite_all = is_multisite() && count($site_ids) > 1;

        if ($is_multisite_all) {
            $all_enriched = [];
            foreach ($site_ids as $site_id) {
                $site_total = cbdc_options_count_filtered($site_id, $search, $autoloaded);
                $site_offset = 0;
                while ($site_offset < $site_total) {
                    if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                        $buckets = cbdc_options_classify_names($site_id, $search);
                        $names = $buckets[$filter];
                        $raw = cbdc_options_fetch_page_by_names($site_id, CBDC_OPTIONS_DB_CHUNK, $site_offset, 'name', 'asc', $names, $search, $autoloaded);
                    } else {
                        $raw = cbdc_options_fetch_page($site_id, CBDC_OPTIONS_DB_CHUNK, $site_offset, 'name', 'asc', $search, $autoloaded);
                    }
                    if (empty($raw)) {
                        break;
                    }
                    $all_enriched = array_merge($all_enriched, cbdc_options_enrich_rows($raw, $site_id));
                    $site_offset += CBDC_OPTIONS_DB_CHUNK;
                }
            }

            $order_mult = 'desc' === strtolower($order) ? -1 : 1;
            usort($all_enriched, static function ($a, $b) use ($orderby, $order_mult) {
                $va = isset($a[$orderby]) ? $a[$orderby] : '';
                $vb = isset($b[$orderby]) ? $b[$orderby] : '';
                if (is_numeric($va) && is_numeric($vb)) {
                    return ($va - $vb) * $order_mult;
                }
                return strnatcasecmp((string) $va, (string) $vb) * $order_mult;
            });

            $page_rows = array_slice($all_enriched, $offset, $per_page);
        } else {
            $site_id = $site_ids[0];
            if (in_array($filter, ['used', 'not-used', 'unknown'], true)) {
                $buckets = cbdc_options_classify_names($site_id, $search);
                $names = $buckets[$filter];
                $raw = cbdc_options_fetch_page_by_names($site_id, $per_page, $offset, $orderby, $order, $names, $search, $autoloaded);
            } else {
                $raw = cbdc_options_fetch_page($site_id, $per_page, $offset, $orderby, $order, $search, $autoloaded);
            }
            $page_rows = cbdc_options_enrich_rows($raw, $site_id);
        }

        $count_unused = $this->get_unused_options_count();
        $site_opts = $this->get_site_filter_options();
        $autoload_status = $this->get_autoload_status($autoload_bytes);

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Options', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Options?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'The options system is the control center for your website configuration. Stored in the wp_options table, it holds essential global settings such as your site URL, active theme configurations, plugin preferences, and core security settings.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Many options are configured to "autoload," meaning WordPress pulls them into memory on every single page load. When old plugins leave behind massive, unused configuration settings, this autoloaded data swells. A bloated wp_options table forces your server to waste memory and processing power, drastically slowing down response times for both visitors and the admin dashboard.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('options');

        $filter_options = [
            'all' => __('All options', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused options', 'codingbunny-database-cleaner'),
            'autoloaded' => __('Autoloaded options', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'options',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_options_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;justify-content:flex-start;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Options', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Options', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(
                [
                    'status' => $filter,
                    'orderby' => $orderby,
                    'order' => $order,
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_options_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-options-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_options_bulk" />';
        wp_nonce_field('cbdc_delete_options_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-options" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected options', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected options?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected options', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-options-count" style="margin-left:6px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_unused > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all unused options? This cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        echo esc_html(sprintf(__('Delete unused options (%d)', 'codingbunny-database-cleaner'), $count_unused));
        echo '</button>';

        echo '<span class="cbdc-autoload-info ' . esc_attr($autoload_status['class']) . '" title="' . esc_attr($autoload_status['message']) . '">';
        echo '<span class="dashicons dashicons-database" style="vertical-align:middle;margin-right:4px;"></span>';
        echo esc_html__('Autoload size: ', 'codingbunny-database-cleaner') . esc_html(cbdc_format_size($autoload_bytes));
        echo ' <span class="cbdc-autoload-status-icon">' . esc_html($autoload_status['icon']) . '</span>';
        echo '</span>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'options', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 6 : 5;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-options');
        $this->print_sortable_header_options('name', __('Option name', 'codingbunny-database-cleaner'), $orderby, $order, $filter, $site_id_filter);
        $this->print_sortable_header_options('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, $filter, $site_id_filter);
        echo '<th>' . esc_html__('Autoload', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        $autoload_forms_html = '';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No options found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            $autoload_index = 0;
            foreach ($page_rows as $row) {
                ++$autoload_index;
                $autoload_forms_html .= $this->render_autoload_form($row, $autoload_index);
                $this->render_option_row($row, $autoload_index);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo wp_kses_post($autoload_forms_html);
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'options', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_autoload_form(array $row, $autoload_index)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $form_id = 'cbdc-autoload-form-' . (int) $autoload_index;
        $site_id = isset($row['site_id']) ? absint($row['site_id']) : (int) get_current_blog_id();

        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="' . esc_attr($form_id) . '">';
        $html .= '<input type="hidden" name="action" value="cbdc_set_autoload_single" />';
        $html .= wp_nonce_field('cbdc_set_autoload_single', 'cbdc_nonce', true, false);
        $html .= '<input type="hidden" name="option_name" value="' . esc_attr($name) . '" />';
        if (is_multisite()) {
            $html .= '<input type="hidden" name="site_id" value="' . esc_attr((string) $site_id) . '" />';
        }
        $html .= '</form>';

        return $html;
    }

    protected function render_option_row(array $row, $autoload_index)
    {
        $name = isset($row['name']) ? (string) $row['name'] : '';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $autoload_raw = isset($row['autoload']) ? (string) $row['autoload'] : '';
        $autoload_cur = in_array(strtolower($autoload_raw), ['yes', 'on', '1', 'true'], true) ? 'yes' : 'no';
        $form_id = 'cbdc-autoload-form-' . (int) $autoload_index;
        $origins = $this->resolve_option_origins($row);
        $is_deletable = $this->is_option_deletable_row($origins, $row);
        $site_id = isset($row['site_id']) ? absint($row['site_id']) : (int) get_current_blog_id();

        $allowed_kses = ['span' => ['class' => [], 'title' => []], 'br' => []];

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;">';
            echo '<input type="checkbox" class="cbdc-bulk-check-item-options" name="items[]" value="' . esc_attr($name) . '" form="cbdc-form-options-bulk" />';
            if (is_multisite()) {
                echo '<input type="hidden" name="site_ids[]" value="' . esc_attr((string) $site_id) . '" form="cbdc-form-options-bulk" />';
            }
            echo '</td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono"><a href="#" class="cbdc-preview-trigger" data-entity="option" data-key="' . esc_attr($name) . '" data-site-id="' . esc_attr((string) $site_id) . '">' . esc_html($name) . '</a></td>';
        echo '<td>' . esc_html(cbdc_format_size($size_bytes)) . '</td>';

        echo '<td>';
        echo '<select name="autoload" class="cbdc-autoload-select" form="' . esc_attr($form_id) . '" onchange="document.getElementById(\'' . esc_attr($form_id) . '\').submit();">';
        echo '<option value="yes"' . selected($autoload_cur, 'yes', false) . '>AUTO</option>';
        echo '<option value="no"' . selected($autoload_cur, 'no', false) . '>OFF</option>';
        echo '</select>';
        echo '</td>';

        echo '<td>' . wp_kses($this->render_option_origin_badges($row, $name, $origins), $allowed_kses) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        $this->render_option_row_delete_action($name, $is_deletable, $site_id);
        echo '</div></td>';
        echo '</tr>';
    }

    protected function render_option_origin_badges(array $row, $name, array $origins)
    {
        $allowed_kses = ['span' => ['class' => [], 'title' => []], 'br' => []];
        $html = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $html[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            $patterns = isset($row['patterns_matched']) && is_array($row['patterns_matched']) ? array_values(array_filter($row['patterns_matched'])) : [];
            $pattern_text = !empty($patterns) ? implode(', ', $patterns) : '';

            foreach ($origins as $origin) {
                $origin_label = (string) $origin;
                $installed = function_exists('cbdc_is_origin_installed')
                    ? cbdc_is_origin_installed($origin, [
                        'needle' => $name,
                        'type' => 'option',
                        'origins_matched' => $origins,
                    ])
                    : false;
                $origin_class = method_exists($this, 'get_origin_class') ? $this->get_origin_class($origin_label, $installed) : '';
                $badge_class = $installed ? 'cbdc-origin-badge-installed' : 'cbdc-origin-badge-not-installed';
                $title_attr = $pattern_text ? sprintf(__('Patterns: %s', 'codingbunny-database-cleaner'), $pattern_text) : '';
                $html[] = '<span class="' . esc_attr($origin_class) . '" title="' . esc_attr($title_attr) . '"><span class="' . esc_attr($badge_class) . '"></span> ' . esc_html($origin_label) . '</span>';
            }
        }

        return wp_kses(implode('<br/>', $html), $allowed_kses);
    }

    protected function render_option_row_delete_action($name, $is_deletable, $site_id)
    {
        if ($is_deletable) {
            $args = [
                'action' => 'cbdc_delete_option',
                'option_name' => $name,
                'cbdc_nonce' => wp_create_nonce('cbdc_delete_option'),
            ];
            if (is_multisite()) {
                $args['site_id'] = absint($site_id);
            }
            $del_url = add_query_arg($args, admin_url('admin-post.php'));
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete" onclick="return confirm(\'' .
                esc_js(__('Confirm option deletion?', 'codingbunny-database-cleaner')) .
                '\');"><span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
    }

    public function handle_delete_option()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_option', 'cbdc_nonce');

        $option_name = isset($_GET['option_name']) ? sanitize_text_field(wp_unslash($_GET['option_name'])) : '';
        $site_id = isset($_GET['site_id']) ? absint(wp_unslash($_GET['site_id'])) : get_current_blog_id();

        if ('' === $option_name) {
            wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
            exit();
        }

        $row = $this->find_option_row($option_name, $site_id);
        if (!$row || !$this->is_option_deletable_row($this->resolve_option_origins($row), $row)) {
            wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
            exit();
        }

        cbdc_delete_options([['name' => $option_name, 'site_id' => $site_id]]);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('options', 'option_deleted'));
        exit();
    }

    public function handle_set_autoload_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_set_autoload_single', 'cbdc_nonce');

        $option_name = isset($_POST['option_name']) ? sanitize_text_field(wp_unslash($_POST['option_name'])) : '';
        $site_id = isset($_POST['site_id']) ? absint(wp_unslash($_POST['site_id'])) : get_current_blog_id();
        $autoload = isset($_POST['autoload']) ? sanitize_text_field(wp_unslash($_POST['autoload'])) : 'no';
        $autoload = in_array($autoload, ['yes', 'no', 'on', 'off'], true) ? $autoload : 'no';

        if ('' === $option_name) {
            wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
            exit();
        }

        cbdc_update_option_autoload([['name' => $option_name, 'site_id' => $site_id]], $autoload);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('options', 'autoload_updated'));
        exit();
    }

    public function handle_delete_options_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_options_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_unused' === $bulk_action) {
            foreach ($this->collect_deletable_unused_options() as $row) {
                $to_delete[] = [
                    'name' => isset($row['name']) ? sanitize_text_field((string) $row['name']) : '',
                    'site_id' => isset($row['site_id']) ? absint($row['site_id']) : get_current_blog_id(),
                ];
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : [];
            $site_ids_raw = isset($_POST['site_ids']) ? array_map('wp_unslash', (array) $_POST['site_ids']) : [];

            foreach ($items_raw as $k => $name) {
                $to_delete[] = [
                    'name' => sanitize_text_field((string) $name),
                    'site_id' => isset($site_ids_raw[$k]) ? absint($site_ids_raw[$k]) : get_current_blog_id(),
                ];
            }
        }

        $to_delete = array_values(
            array_filter($to_delete, static function ($item) {
                return !empty($item['name']);
            })
        );

        $to_delete = $this->filter_deletable_options($to_delete);

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('options', 'invalid_request'));
            exit();
        }

        cbdc_delete_options($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('options', 'option_deleted'));
        exit();
    }
}