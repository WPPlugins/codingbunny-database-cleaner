<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WCS_PER_PAGE_DEFAULT') || define('CBDC_WCS_PER_PAGE_DEFAULT', 50);
defined('CBDC_WCS_DELETE_BATCH') || define('CBDC_WCS_DELETE_BATCH', 200);
defined('CBDC_WCS_PREVIEW_ROWS') || define('CBDC_WCS_PREVIEW_ROWS', 20);

function cbdc_wcs_available()
{
    return function_exists('cbdc_wc_section_available') && cbdc_wc_section_available();
}

function cbdc_wcs_groups()
{
    $groups = [
        'sessions' => [
            'label' => __('Expired customer sessions', 'codingbunny-database-cleaner'),
            'kind' => 'session',
            'expired_only' => true,
        ],
        'sessions_active' => [
            'label' => __('Active customer sessions', 'codingbunny-database-cleaner'),
            'kind' => 'session',
            'expired_only' => false,
        ],
        'transients' => [
            'label' => __('WooCommerce transients', 'codingbunny-database-cleaner'),
            'kind' => 'option',
            'patterns' => ['wc_', 'woocommerce_'],
        ],
        'analytics' => [
            'label' => __('Analytics and report cache', 'codingbunny-database-cleaner'),
            'kind' => 'option',
            'patterns' => ['wc_report_', 'wc_admin_report_', 'woocommerce_report_', 'wc_admin_'],
        ],
        'marketplace' => [
            'label' => __('WooCommerce.com cache', 'codingbunny-database-cleaner'),
            'kind' => 'option',
            'patterns' => ['woocommerce_helper_', 'wc_helper_', 'woocommerce_addons_', 'woocommerce_extensions_', 'woocommerce_marketplace_'],
        ],
        'theme' => [
            'label' => __('Theme and template cache', 'codingbunny-database-cleaner'),
            'kind' => 'option',
            'patterns' => ['wc_theme_', 'woocommerce_theme_', 'wc_template_', 'woocommerce_template_'],
        ],
        'rate_limits' => [
            'label' => __('Expired rate limits', 'codingbunny-database-cleaner'),
            'kind' => 'table',
            'table' => 'rate_limits',
            'id_column' => 'rate_limit_id',
            'expiry_column' => 'rate_limit_expiry',
        ],
        'reserved_stock' => [
            'label' => __('Expired reserved stock', 'codingbunny-database-cleaner'),
            'kind' => 'table',
            'table' => 'reserved_stock',
            'id_column' => 'order_id',
            'expiry_column' => 'expires',
        ],
    ];

    return (array) apply_filters('cbdc_wcs_groups', $groups);
}

function cbdc_wcs_group_keys()
{
    return array_keys(cbdc_wcs_groups());
}

function cbdc_wcs_group($key)
{
    $groups = cbdc_wcs_groups();
    $key = (string) $key;

    return isset($groups[$key]) ? $groups[$key] : null;
}

function cbdc_wcs_expiry_enforced()
{
    return !(function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode());
}

function cbdc_wcs_deletable_groups()
{
    $groups = ['sessions', 'transients', 'analytics', 'marketplace', 'theme', 'rate_limits', 'reserved_stock'];

    if (!cbdc_wcs_expiry_enforced()) {
        array_splice($groups, 1, 0, ['sessions_active']);
    }

    return (array) apply_filters('cbdc_wcs_deletable_groups', $groups);
}

function cbdc_wcs_group_is_deletable($key)
{
    return in_array((string) $key, cbdc_wcs_deletable_groups(), true);
}

function cbdc_wcs_shared_groups()
{
    return (array) apply_filters('cbdc_wcs_shared_groups', []);
}

function cbdc_wcs_group_is_shared($key)
{
    return in_array((string) $key, cbdc_wcs_shared_groups(), true);
}

function cbdc_wcs_summary_groups()
{
    return array_values(array_diff(cbdc_wcs_deletable_groups(), cbdc_wcs_shared_groups()));
}

function cbdc_wcs_transient_prefixes()
{
    $prefixes = [];

    foreach (cbdc_wcs_groups() as $group_key => $group) {
        if ('option' === $group['kind']) {
            $prefixes = array_merge($prefixes, cbdc_wcs_group_patterns($group_key));
        }
    }

    return array_values(array_unique($prefixes));
}

function cbdc_wcs_exclude_from_transients($prefixes)
{
    if (!cbdc_wcs_available()) {
        return (array) $prefixes;
    }

    return array_values(array_unique(array_merge((array) $prefixes, cbdc_wcs_transient_prefixes())));
}
add_filter('cbdc_transients_excluded_prefixes', 'cbdc_wcs_exclude_from_transients');

function cbdc_wcs_bytes_deletable($group_key, $site_id)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || !cbdc_wcs_group_is_deletable($group_key)) {
        return 0;
    }

    if ('option' !== $group['kind']) {
        return cbdc_wcs_bytes_group($group_key, $site_id);
    }

    $suffix = 'bytes_deletable_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $where = cbdc_wcs_option_where($group_key, '', true);
    $bytes = 0;

    if ('' !== $where['sql']) {
        $sql = 'SELECT COALESCE(SUM(LENGTH(option_name) + LENGTH(option_value)), 0) FROM ' . $wpdb->options . ' o' . $where['sql'];
        $bytes = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wcs_option_timeout_name($option_name)
{
    $option_name = (string) $option_name;

    foreach (cbdc_wcs_option_prefixes() as $prefix) {
        if (0 === strpos($option_name, $prefix)) {
            return substr($prefix, 0, -1) . '_timeout_' . substr($option_name, strlen($prefix));
        }
    }

    return '';
}

function cbdc_wcs_attach_option_expiry(array $rows)
{
    if (empty($rows)) {
        return $rows;
    }

    $timeouts = [];

    foreach ($rows as $index => $row) {
        $timeout = cbdc_wcs_option_timeout_name($row['name']);

        if ('' !== $timeout) {
            $timeouts[$timeout][] = $index;
        }
    }

    if (empty($timeouts)) {
        return $rows;
    }

    global $wpdb;

    foreach (array_chunk(array_keys($timeouts), max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        $found = (array) $wpdb->get_results(
            $wpdb->prepare('SELECT option_name, option_value FROM ' . $wpdb->options . ' WHERE option_name IN (' . $placeholders . ')', $chunk), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            ARRAY_A
        );

        foreach ($found as $entry) {
            $name = (string) $entry['option_name'];

            if (!isset($timeouts[$name])) {
                continue;
            }

            foreach ($timeouts[$name] as $index) {
                $rows[$index]['expires'] = (int) $entry['option_value'];
            }
        }
    }

    return $rows;
}

function cbdc_wcs_option_prefixes()
{
    return ['_transient_', '_site_transient_'];
}

function cbdc_wcs_group_patterns($group_key)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || 'option' !== $group['kind']) {
        return [];
    }

    $patterns = [];

    foreach ((array) (isset($group['patterns']) ? $group['patterns'] : []) as $pattern) {
        $pattern = (string) $pattern;

        if ('' !== $pattern) {
            $patterns[] = $pattern;
        }
    }

    return array_values(array_unique($patterns));
}

function cbdc_wcs_group_exclusions($group_key)
{
    $own = cbdc_wcs_group_patterns($group_key);

    if (empty($own)) {
        return [];
    }

    $exclusions = [];

    foreach (cbdc_wcs_groups() as $other_key => $other) {
        if ((string) $other_key === (string) $group_key || 'option' !== $other['kind']) {
            continue;
        }

        foreach (cbdc_wcs_group_patterns($other_key) as $candidate) {
            foreach ($own as $pattern) {
                if ($candidate !== $pattern && 0 === strpos($candidate, $pattern)) {
                    $exclusions[] = $candidate;
                    break;
                }
            }
        }
    }

    return array_values(array_unique($exclusions));
}

function cbdc_wcs_option_where($group_key, $search = '', $expired_only = false)
{
    global $wpdb;

    $patterns = cbdc_wcs_group_patterns($group_key);

    if (empty($patterns)) {
        return ['sql' => '', 'params' => []];
    }

    $prefixes = cbdc_wcs_option_prefixes();
    $clauses = [];
    $params = [];

    foreach ($patterns as $pattern) {
        foreach ($prefixes as $prefix) {
            $clauses[] = 'option_name LIKE %s';
            $params[] = $wpdb->esc_like($prefix . $pattern) . '%';
        }
    }

    $parts = ['(' . implode(' OR ', $clauses) . ')'];

    foreach (cbdc_wcs_group_exclusions($group_key) as $exclusion) {
        foreach ($prefixes as $prefix) {
            $parts[] = 'option_name NOT LIKE %s';
            $params[] = $wpdb->esc_like($prefix . $exclusion) . '%';
        }
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'option_name LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    if ($expired_only && cbdc_wcs_expiry_enforced()) {
        $expired = cbdc_wcs_option_expired_clause();
        $parts[] = $expired['sql'];
        $params = array_merge($params, $expired['params']);
    }

    return ['sql' => ' WHERE ' . implode(' AND ', $parts), 'params' => $params];
}

function cbdc_wcs_option_expired_clause()
{
    global $wpdb;

    $now = time();
    $clauses = [];
    $params = [];

    foreach (cbdc_wcs_option_prefixes() as $prefix) {
        $clauses[] =
            '(o.option_name LIKE %s AND EXISTS (SELECT 1 FROM ' .
            $wpdb->options .
            ' t WHERE t.option_name = CONCAT(%s, SUBSTRING(o.option_name, %d)) AND t.option_value + 0 > 0 AND t.option_value + 0 < %d))';
        $params[] = $wpdb->esc_like($prefix) . '%';
        $params[] = substr($prefix, 0, -1) . '_timeout_';
        $params[] = strlen($prefix) + 1;
        $params[] = $now;
    }

    return ['sql' => '(' . implode(' OR ', $clauses) . ')', 'params' => $params];
}

function cbdc_wcs_filter_expired_options(array $option_names)
{
    $rows = [];

    foreach (array_values(array_unique(array_map('strval', $option_names))) as $name) {
        $rows[] = ['name' => $name, 'expires' => 0];
    }

    $now = time();
    $expired = [];

    foreach (cbdc_wcs_attach_option_expiry($rows) as $row) {
        if ($row['expires'] > 0 && $row['expires'] < $now) {
            $expired[] = $row['name'];
        }
    }

    return $expired;
}

function cbdc_wcs_row_is_deletable($row)
{
    if (!is_array($row) || empty($row['group']) || !cbdc_wcs_group_is_deletable($row['group'])) {
        return false;
    }

    if ('option' !== (isset($row['kind']) ? $row['kind'] : '') || !cbdc_wcs_expiry_enforced()) {
        return true;
    }

    $expires = isset($row['expires']) ? (int) $row['expires'] : 0;

    return $expires > 0 && $expires < time();
}

function cbdc_wcs_option_matches_group($option_name, $group_key)
{
    $option_name = (string) $option_name;
    $patterns = cbdc_wcs_group_patterns($group_key);

    if ('' === $option_name || empty($patterns)) {
        return false;
    }

    $prefixes = cbdc_wcs_option_prefixes();
    $matched = false;

    foreach ($prefixes as $prefix) {
        foreach ($patterns as $pattern) {
            if (0 === strpos($option_name, $prefix . $pattern)) {
                $matched = true;
                break 2;
            }
        }
    }

    if (!$matched) {
        return false;
    }

    foreach ($prefixes as $prefix) {
        foreach (cbdc_wcs_group_exclusions($group_key) as $exclusion) {
            if (0 === strpos($option_name, $prefix . $exclusion)) {
                return false;
            }
        }
    }

    return true;
}

function cbdc_wcs_session_where($group_key, $search = '')
{
    global $wpdb;

    $group = cbdc_wcs_group($group_key);

    if (!$group || 'session' !== $group['kind']) {
        return ['sql' => '', 'params' => []];
    }

    $parts = [];
    $params = [];

    if (!empty($group['expired_only'])) {
        $parts[] = 'session_expiry < %d';
        $params[] = time();
    } else {
        $parts[] = 'session_expiry >= %d';
        $params[] = time();
    }

    $search = sanitize_text_field((string) $search);

    if ('' !== $search) {
        $parts[] = 'session_key LIKE %s';
        $params[] = '%' . $wpdb->esc_like($search) . '%';
    }

    return ['sql' => ' WHERE ' . implode(' AND ', $parts), 'params' => $params];
}

function cbdc_wcs_table_where($group_key)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || 'table' !== $group['kind']) {
        return ['sql' => '', 'params' => []];
    }

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['expiry_column']);

    if ('' === $column) {
        return ['sql' => '', 'params' => []];
    }

    if (!cbdc_wcs_expiry_enforced()) {
        return ['sql' => ' WHERE 1 = %d', 'params' => [1]];
    }

    if ('reserved_stock' === $group_key) {
        return ['sql' => ' WHERE `' . $column . '` < %s', 'params' => [gmdate('Y-m-d H:i:s')]];
    }

    return ['sql' => ' WHERE `' . $column . '` < %d', 'params' => [time()]];
}

function cbdc_wcs_count_group($group_key, $site_id, $search = '')
{
    $group = cbdc_wcs_group($group_key);

    if (!$group) {
        return 0;
    }

    $suffix = 'count_' . sanitize_key($group_key) . '_' . (int) $site_id . '_' . md5((string) $search);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $count = 0;

    if ('option' === $group['kind']) {
        $where = cbdc_wcs_option_where($group_key, $search);

        if ('' !== $where['sql']) {
            $sql = 'SELECT COUNT(*) FROM ' . $wpdb->options . ' o' . $where['sql'];
            $count = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    } elseif ('session' === $group['kind'] && cbdc_wc_table_exists('sessions')) {
        $where = cbdc_wcs_session_where($group_key, $search);
        $sql = 'SELECT COUNT(*) FROM ' . cbdc_wc_quote_table(cbdc_wc_table('sessions')) . $where['sql'];
        $count = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    } elseif ('table' === $group['kind'] && cbdc_wc_table_exists($group['table'])) {
        $where = cbdc_wcs_table_where($group_key);

        if ('' !== $where['sql']) {
            $sql = 'SELECT COUNT(*) FROM ' . cbdc_wc_quote_table(cbdc_wc_table($group['table'])) . $where['sql'];
            $count = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wcs_count_deletable($group_key, $site_id)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || !cbdc_wcs_group_is_deletable($group_key)) {
        return 0;
    }

    if ('option' !== $group['kind']) {
        return cbdc_wcs_count_group($group_key, $site_id, '');
    }

    $suffix = 'count_deletable_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $where = cbdc_wcs_option_where($group_key, '', true);
    $count = 0;

    if ('' !== $where['sql']) {
        $sql = 'SELECT COUNT(*) FROM ' . $wpdb->options . ' o' . $where['sql'];
        $count = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wcs_deletable_counts($site_id_filter = 'all')
{
    $counts = [];

    foreach (cbdc_wcs_deletable_groups() as $group_key) {
        $counts[$group_key] = 0;
    }

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (cbdc_wcs_deletable_groups() as $group_key) {
            $counts[$group_key] += cbdc_wcs_count_deletable($group_key, $site_id);
        }
    }

    return $counts;
}

function cbdc_wcs_bytes_group($group_key, $site_id)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group) {
        return 0;
    }

    $suffix = 'bytes_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $bytes = 0;

    if ('option' === $group['kind']) {
        $where = cbdc_wcs_option_where($group_key, '');

        if ('' !== $where['sql']) {
            $sql = 'SELECT COALESCE(SUM(LENGTH(option_name) + LENGTH(option_value)), 0) FROM ' . $wpdb->options . ' o' . $where['sql'];
            $bytes = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    } elseif ('session' === $group['kind'] && cbdc_wc_table_exists('sessions')) {
        $where = cbdc_wcs_session_where($group_key, '');
        $sql = 'SELECT COALESCE(SUM(LENGTH(session_key) + LENGTH(session_value)), 0) FROM ' . cbdc_wc_quote_table(cbdc_wc_table('sessions')) . $where['sql'];
        $bytes = (int) $wpdb->get_var($wpdb->prepare($sql, $where['params'])); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wcs_fetch_page($group_key, $site_id, $per_page, $offset, $orderby = 'size', $order = 'desc', $search = '')
{
    $group = cbdc_wcs_group($group_key);

    if (!$group) {
        return [];
    }

    global $wpdb;

    $per_page = max(1, (int) $per_page);
    $offset = max(0, (int) $offset);
    $order = 'asc' === strtolower((string) $order) ? 'ASC' : 'DESC';

    $switched = cbdc_wc_switch($site_id);
    $rows = [];

    if ('option' === $group['kind']) {
        $where = cbdc_wcs_option_where($group_key, $search);

        if ('' !== $where['sql']) {
            $order_sql = 'name' === $orderby ? ' ORDER BY option_name ' . $order : ' ORDER BY LENGTH(option_name) + LENGTH(option_value) ' . $order . ', option_id ASC';
            $sql = 'SELECT option_id AS id, option_name AS name, LENGTH(option_name) + LENGTH(option_value) AS sz FROM ' . $wpdb->options . ' o' . $where['sql'] . $order_sql . ' LIMIT %d OFFSET %d';
            $params = array_merge($where['params'], [$per_page, $offset]);

            foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $rows[] = [
                    'kind' => 'option',
                    'group' => $group_key,
                    'id' => (int) $row['id'],
                    'name' => (string) $row['name'],
                    'size_bytes' => (int) $row['sz'],
                    'expires' => 0,
                    'site_id' => (int) get_current_blog_id(),
                ];
            }

            $rows = cbdc_wcs_attach_option_expiry($rows);
        }
    } elseif ('session' === $group['kind'] && cbdc_wc_table_exists('sessions')) {
        $where = cbdc_wcs_session_where($group_key, $search);
        $order_sql = 'name' === $orderby ? ' ORDER BY session_key ' . $order : ' ORDER BY LENGTH(session_key) + LENGTH(session_value) ' . $order . ', session_id ASC';
        $sql =
            'SELECT session_id AS id, session_key AS name, LENGTH(session_key) + LENGTH(session_value) AS sz, session_expiry AS expires FROM ' .
            cbdc_wc_quote_table(cbdc_wc_table('sessions')) .
            $where['sql'] .
            $order_sql .
            ' LIMIT %d OFFSET %d';
        $params = array_merge($where['params'], [$per_page, $offset]);

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows[] = [
                'kind' => 'session',
                'group' => $group_key,
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'size_bytes' => (int) $row['sz'],
                'expires' => (int) $row['expires'],
                'site_id' => (int) get_current_blog_id(),
            ];
        }
    } elseif ('table' === $group['kind'] && cbdc_wc_table_exists($group['table'])) {
        $where = cbdc_wcs_table_where($group_key);

        if ('' !== $where['sql']) {
            $id_column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);
            $expiry_column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['expiry_column']);
            $sql =
                'SELECT `' . $id_column . '` AS id, `' . $expiry_column . '` AS expires FROM ' .
                cbdc_wc_quote_table(cbdc_wc_table($group['table'])) .
                $where['sql'] .
                ' ORDER BY `' . $expiry_column . '` ' . $order .
                ' LIMIT %d OFFSET %d';
            $params = array_merge($where['params'], [$per_page, $offset]);

            foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $expires = (string) $row['expires'];

                $rows[] = [
                    'kind' => 'table',
                    'group' => $group_key,
                    'id' => (int) $row['id'],
                    'name' => sprintf('#%d', (int) $row['id']),
                    'size_bytes' => 0,
                    'expires' => is_numeric($expires) ? (int) $expires : (int) strtotime($expires),
                    'site_id' => (int) get_current_blog_id(),
                ];
            }
        }
    }

    cbdc_wc_restore($switched);

    return $rows;
}

function cbdc_wcs_transient_name_from_option($option_name)
{
    $option_name = (string) $option_name;

    foreach (['_site_transient_timeout_' => 'site', '_site_transient_' => 'site', '_transient_timeout_' => 'site_off', '_transient_' => 'site_off'] as $prefix => $scope) {
        if (0 === strpos($option_name, $prefix)) {
            return ['name' => substr($option_name, strlen($prefix)), 'site' => 'site' === $scope];
        }
    }

    return null;
}

function cbdc_wcs_delete_options(array $option_names, $group_key = '')
{
    $deleted = 0;
    $group_key = (string) $group_key;
    $names = array_values(array_filter(array_unique(array_map('strval', $option_names)), 'strlen'));
    $expired = '' !== $group_key ? array_flip(cbdc_wcs_filter_expired_options($names)) : [];

    foreach ($names as $option_name) {
        if ('' !== $group_key && !cbdc_wcs_option_matches_group($option_name, $group_key)) {
            cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + 1);
            continue;
        }

        if ('' !== $group_key && cbdc_wcs_expiry_enforced() && !isset($expired[$option_name])) {
            cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + 1);
            continue;
        }

        $transient = cbdc_wcs_transient_name_from_option($option_name);

        if (null === $transient) {
            if (delete_option($option_name)) {
                $deleted++;
            }

            continue;
        }

        $removed = $transient['site'] ? delete_site_transient($transient['name']) : delete_transient($transient['name']);

        if ($removed) {
            $deleted++;
            continue;
        }

        if (delete_option($option_name)) {
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_wcs_delete_sessions(array $session_ids, $group_key = 'sessions')
{
    if (empty($session_ids) || !cbdc_wcs_group_is_deletable($group_key) || !cbdc_wc_table_exists('sessions')) {
        return 0;
    }

    $where = cbdc_wcs_session_where($group_key, '');

    if ('' === $where['sql']) {
        return 0;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table('sessions'));
    $ids = array_values(array_unique(array_map('intval', $session_ids)));
    $deleted = 0;

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $params = array_merge($where['params'], $chunk);

        $keys = (array) $wpdb->get_col(
            $wpdb->prepare('SELECT session_key FROM ' . $table . $where['sql'] . ' AND session_id IN (' . $placeholders . ')', $params) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . $where['sql'] . ' AND session_id IN (' . $placeholders . ')', $params) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }

        foreach ($keys as $key) {
            wp_cache_delete((string) $key, 'wc_session_id');
        }
    }

    return $deleted;
}

function cbdc_wcs_delete_table_rows($group_key, array $ids)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || 'table' !== $group['kind'] || empty($ids) || !cbdc_wcs_group_is_deletable($group_key)) {
        return 0;
    }

    if (!cbdc_wc_table_exists($group['table'])) {
        return 0;
    }

    $where = cbdc_wcs_table_where($group_key);
    $id_column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ('' === $where['sql'] || '' === $id_column) {
        return 0;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $deleted = 0;

    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . $where['sql'] . ' AND `' . $id_column . '` IN (' . $placeholders . ')', array_merge($where['params'], $chunk)) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }
    }

    return $deleted;
}

function cbdc_wcs_delete_group($group_key, $site_id_filter = 'all')
{
    if (!cbdc_wcs_group_is_deletable($group_key)) {
        return 0;
    }

    $group = cbdc_wcs_group($group_key);

    if (!$group) {
        return 0;
    }

    global $wpdb;

    $deleted = 0;
    $budget = cbdc_wc_delete_budget();

    foreach (cbdc_wc_target_site_ids($site_id_filter) as $site_id) {
        if ($deleted >= $budget) {
            break;
        }

        $switched = cbdc_wc_switch($site_id);

        if ('option' === $group['kind']) {
            $where = cbdc_wcs_option_where($group_key, '', true);

            if ('' !== $where['sql']) {
                $deleted += cbdc_wc_run_batched(
                    static function ($take) use ($wpdb, $where) {
                        $sql = 'SELECT option_name FROM ' . $wpdb->options . ' o' . $where['sql'] . ' LIMIT %d';

                        return (array) $wpdb->get_col($wpdb->prepare($sql, array_merge($where['params'], [$take]))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    },
                    static function ($names) use ($group_key) {
                        return cbdc_wcs_delete_options($names, $group_key);
                    },
                    CBDC_WCS_DELETE_BATCH,
                    $budget - $deleted
                );
            }
        } elseif ('session' === $group['kind'] && cbdc_wc_table_exists('sessions')) {
            $where = cbdc_wcs_session_where($group_key, '');
            $table = cbdc_wc_quote_table(cbdc_wc_table('sessions'));

            $deleted += cbdc_wc_run_batched(
                static function ($take) use ($wpdb, $where, $table) {
                    $sql = 'SELECT session_id FROM ' . $table . $where['sql'] . ' LIMIT %d';

                    return array_map('intval', (array) $wpdb->get_col($wpdb->prepare($sql, array_merge($where['params'], [$take])))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                },
                static function ($ids) use ($group_key) {
                    return cbdc_wcs_delete_sessions($ids, $group_key);
                },
                CBDC_WCS_DELETE_BATCH,
                $budget - $deleted
            );
        } elseif ('table' === $group['kind'] && cbdc_wc_table_exists($group['table'])) {
            $where = cbdc_wcs_table_where($group_key);

            if ('' !== $where['sql']) {
                $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
                $affected = $wpdb->query($wpdb->prepare('DELETE FROM ' . $table . $where['sql'] . ' LIMIT %d', array_merge($where['params'], [$budget - $deleted]))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

                if (is_numeric($affected)) {
                    $deleted += (int) $affected;
                }
            }
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
        cbdc_wc_log(sprintf('deleted %d rows for group %s', $deleted, $group_key));
    }

    return $deleted;
}

function cbdc_wcs_delete_items(array $items)
{
    $by_site = [];

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['group'])) {
            continue;
        }

        if (!cbdc_wcs_group_is_deletable($item['group'])) {
            cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + 1);
            continue;
        }

        $site_id = cbdc_wc_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);

        if ($site_id <= 0) {
            cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + 1);
            continue;
        }

        $by_site[$site_id][] = $item;
    }

    $deleted = 0;

    foreach ($by_site as $site_id => $site_items) {
        $switched = cbdc_wc_switch($site_id);

        $option_names = [];
        $session_ids = [];
        $table_ids = [];

        foreach ($site_items as $item) {
            $group = cbdc_wcs_group($item['group']);

            if (!$group) {
                continue;
            }

            if ('option' === $group['kind'] && !empty($item['name'])) {
                $option_names[$item['group']][] = (string) $item['name'];
                continue;
            }

            if ('session' === $group['kind'] && !empty($item['id'])) {
                $session_ids[$item['group']][] = (int) $item['id'];
                continue;
            }

            if ('table' === $group['kind'] && !empty($item['id'])) {
                $table_ids[$item['group']][] = (int) $item['id'];
            }
        }

        foreach ($option_names as $group_key => $names) {
            $deleted += cbdc_wcs_delete_options($names, $group_key);
        }

        foreach ($session_ids as $group_key => $ids) {
            $deleted += cbdc_wcs_delete_sessions($ids, $group_key);
        }

        foreach ($table_ids as $group_key => $ids) {
            $deleted += cbdc_wcs_delete_table_rows($group_key, $ids);
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
    }

    return $deleted;
}

function cbdc_wcs_preview_target($row)
{
    if (!is_array($row) || empty($row['kind'])) {
        return null;
    }

    if ('option' === $row['kind']) {
        $name = (string) $row['name'];

        if (0 === strpos($name, '_site_transient_')) {
            return ['entity' => 'site_transient', 'key' => $name, 'id' => 0];
        }

        if (0 === strpos($name, '_transient_')) {
            return ['entity' => 'transient', 'key' => $name, 'id' => 0];
        }

        return ['entity' => 'option', 'key' => $name, 'id' => 0];
    }

    if ('session' === $row['kind']) {
        return ['entity' => 'wc_session', 'key' => (string) $row['name'], 'id' => (int) $row['id']];
    }

    if ('table' === $row['kind']) {
        return ['entity' => 'wcs_row', 'key' => (string) $row['group'], 'id' => (int) $row['id']];
    }

    return null;
}

function cbdc_wcs_preview_session($session_key, $session_id)
{
    if (!cbdc_wc_table_exists('sessions')) {
        return false;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table('sessions'));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT session_key, session_value, session_expiry FROM ' . $table . ' WHERE session_id = %d', (int) $session_id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    $row = $rows[0];
    $session_key = (string) $session_key;

    if ('' !== $session_key && $session_key !== (string) $row['session_key']) {
        return false;
    }

    $data = maybe_unserialize($row['session_value']);

    if (is_array($data)) {
        foreach ($data as $name => $entry) {
            $data[$name] = is_string($entry) ? maybe_unserialize($entry) : $entry;
        }
    }

    $expiry = (int) $row['session_expiry'];

    return [
        'session_key' => (string) $row['session_key'],
        'expires' => $expiry > 0 ? gmdate('Y-m-d H:i:s', $expiry) . ' GMT' : '',
        'expired' => $expiry > 0 && $expiry < time(),
        'data' => $data,
    ];
}

function cbdc_wcs_preview_row($group_key, $id)
{
    $group = cbdc_wcs_group($group_key);

    if (!$group || 'table' !== $group['kind'] || !cbdc_wc_table_exists($group['table'])) {
        return false;
    }

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return false;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT * FROM ' . $table . ' WHERE `' . $column . '` = %d LIMIT %d', (int) $id, (int) CBDC_WCS_PREVIEW_ROWS), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    return 1 === count($rows) ? $rows[0] : $rows;
}

function cbdc_wcs_preview_resolve_value($value, $entity, $key, $id)
{
    if ('wc_session' === $entity) {
        return cbdc_wcs_preview_session($key, $id);
    }

    if ('wcs_row' === $entity) {
        return cbdc_wcs_preview_row($key, $id);
    }

    return $value;
}
add_filter('cbdc_preview_resolve_value', 'cbdc_wcs_preview_resolve_value', 10, 4);

function cbdc_wcs_tab_counts($site_id_filter = 'all', $search = '')
{
    $counts = [];

    foreach (cbdc_wcs_group_keys() as $group_key) {
        $counts[$group_key] = 0;
    }

    $counts['all'] = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (cbdc_wcs_group_keys() as $group_key) {
            $counts[$group_key] += cbdc_wcs_count_group($group_key, $site_id, $search);
        }
    }

    foreach (cbdc_wcs_group_keys() as $group_key) {
        $counts['all'] += $counts[$group_key];
    }

    return $counts;
}

function cbdc_wcs_cleanup_summary($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (cbdc_wcs_summary_groups() as $group_key) {
            $count += cbdc_wcs_count_deletable($group_key, $site_id);
            $bytes += cbdc_wcs_bytes_deletable($group_key, $site_id);
        }
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_wc_sessions_summary()
{
    $summary = cbdc_wcs_cleanup_summary('all');
    $counts = cbdc_wcs_tab_counts('all', '');

    return [
        'total' => (int) $counts['all'],
        'count' => (int) $summary['count'],
        'bytes' => (int) $summary['bytes'],
        'expired_sessions' => (int) $counts['sessions'],
        'active_sessions' => (int) $counts['sessions_active'],
    ];
}

trait CBDC_Admin_WC_Sessions
{
    protected function get_wc_sessions_tab_counts($site_id_filter = 'all', $search = '')
    {
        return cbdc_wcs_tab_counts($site_id_filter, $search);
    }

    protected function resolve_wc_sessions_filter($filter)
    {
        $filter = sanitize_key((string) $filter);
        $allowed = array_merge(['all'], cbdc_wcs_group_keys());

        return in_array($filter, $allowed, true) ? $filter : 'all';
    }

    protected function get_wc_sessions_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $groups = 'all' === $filter ? cbdc_wcs_group_keys() : [$filter];
        $rows = [];
        $remaining = $offset;

        foreach ($site_ids as $site_id) {
            foreach ($groups as $group_key) {
                if (count($rows) >= $per_page) {
                    break 2;
                }

                $count = cbdc_wcs_count_group($group_key, $site_id, $search);

                if ($count <= 0) {
                    continue;
                }

                if ($remaining >= $count) {
                    $remaining -= $count;
                    continue;
                }

                $need = $per_page - count($rows);

                foreach (cbdc_wcs_fetch_page($group_key, $site_id, $need, $remaining, $orderby, $order, $search) as $row) {
                    $rows[] = $row;
                }

                $remaining = 0;
            }
        }

        return $rows;
    }

    protected function get_wc_sessions_site_filter_options()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];

        foreach (cbdc_wc_store_site_ids('all') as $site_id) {
            $options[(int) $site_id] = sprintf(
                /* translators: %d: site ID in the network. */
                __('Site %d', 'codingbunny-database-cleaner'),
                (int) $site_id
            );
        }

        return $options;
    }

    public function render_wc_sessions_page($orderby = '', $order = '', $paged = 1, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        echo '<div class="cbdc-wc-sessions-screen">';

        if (!cbdc_wcs_available()) {
            $this->render_wc_sessions_missing_notice();
            echo '</div>';

            return;
        }

        $filter = $this->resolve_wc_sessions_filter($status);
        $orderby = in_array($orderby, ['name', 'size'], true) ? $orderby : 'size';
        $order = 'asc' === strtolower((string) $order) ? 'asc' : 'desc';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_wcs_per_page', CBDC_WCS_PER_PAGE_DEFAULT));

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_opts = $this->get_wc_sessions_site_filter_options();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $counts = $this->get_wc_sessions_tab_counts($site_id_filter, $search);
        $total = 'all' === $filter ? (int) $counts['all'] : (int) ($counts[$filter] ?? 0);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $site_ids = cbdc_wc_store_site_ids($site_id_filter);
        $rows = $this->get_wc_sessions_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $this->enqueue_wc_sessions_inline_script();
        $this->print_wc_sessions_about();
        cbdc_wc_render_residue_notice();
        $this->render_tab_summary_notice('wc-sessions');

        $this->print_wc_sessions_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter);
        $this->print_wc_sessions_actions(cbdc_wcs_deletable_counts($site_id_filter), $filter);
        $this->print_wc_sessions_table($rows, $orderby, $order, $filter);
        $this->print_pagination($paged, $pages, 'wc-sessions', $orderby, $order, $filter);
        $this->print_wc_sessions_hidden_forms();

        echo '</div>';
    }

    protected function print_wc_sessions_about()
    {
        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About WooCommerce Sessions and Cache', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What does WooCommerce store here?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every visitor who adds something to the cart gets a customer session in the woocommerce_sessions table, holding the cart and checkout details. WooCommerce also keeps a number of caches as transients in the wp_options table, and uses two small tables to limit repeated requests and to hold stock while a checkout is in progress.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Groups in this tab', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Expired customer sessions', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('carts of visitors who left. WooCommerce removes them on its own schedule, but on busy stores they pile up faster than they are cleared.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Active customer sessions', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('carts of shoppers who may still come back. They are shown for reference and never deleted.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('WooCommerce transients', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('general WooCommerce cache. Only the expired entries can be deleted. WooCommerce transients are managed only in this tab and are left out of the Transients tab.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Analytics and report cache', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('cached results of reports and WooCommerce Admin queries, with the same rule.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('WooCommerce.com cache', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('cached data about extensions and updates from WooCommerce.com, with the same rule.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Theme and template cache', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('cached information about theme support and template overrides, with the same rule.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Expired rate limits', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('limits that protected an action such as a password reset, and no longer apply.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Expired reserved stock', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('stock held for checkouts that were never completed.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How does this affect your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Sessions carry the whole cart, so thousands of abandoned ones can take a noticeable amount of space and slow down the queries WooCommerce runs on that table. Expired cache entries are pure waste. Deleting either one never affects orders, products or customers.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
    }

    protected function render_wc_sessions_missing_notice()
    {
        echo '<div class="cbdc-ai-insight cbdc-ai-insight--info">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . esc_html__('No WooCommerce data was found on this site, so there is nothing to clean up here.', 'codingbunny-database-cleaner') . '</p>';
        echo '</div>';
    }

    protected function print_wc_sessions_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter)
    {
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'wc-sessions',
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
                'tab' => 'wc-sessions',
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
        echo '<span>' . esc_html__('Filter entries', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        echo '<option value="all"' . selected($filter, 'all', false) . '>' . esc_html__('All', 'codingbunny-database-cleaner') . ' (' . esc_html(number_format_i18n((int) $counts['all'])) . ')</option>';

        foreach (cbdc_wcs_groups() as $group_key => $group) {
            printf(
                '<option value="%1$s"%2$s>%3$s (%4$s)</option>',
                esc_attr($group_key),
                selected($filter, $group_key, false),
                esc_html($group['label']),
                esc_html(number_format_i18n((int) ($counts[$group_key] ?? 0)))
            );
        }

        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '" autocomplete="off" />';
        echo '</label>';

        if (!empty($site_opts)) {
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-wc-sessions" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';

            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }

            echo '</select>';
            echo '</label>';
        }

        if (function_exists('cbdc_auto_clean_render_select')) {
            echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span title="' . esc_attr__('Deletes expired sessions, expired WooCommerce transients, expired rate limits and expired reserved stock. Active carts and valid cache are never touched.', 'codingbunny-database-cleaner') . '">' .
                esc_html__('Auto Clean', 'codingbunny-database-cleaner') .
                '</span>';
            cbdc_auto_clean_render_select('wc-sessions');
            echo '</label>';
            echo '</div>';
        }

        echo '</div>';
    }

    protected function print_wc_sessions_actions($counts, $filter)
    {
        $post_url = esc_url($this->get_wc_sessions_admin_post_url());

        echo '<div class="cbdc-actions-group" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-wc-sessions" form="cbdc-form-wc-sessions-bulk" name="cbdc-bulk-action" value="delete_selected" formaction="%1$s" class="button button-small button-link-delete" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s<span id="cbdc-bulk-selected-wc-sessions-count" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span></button>',
            $post_url,
            esc_attr__('Delete the selected entries? This cannot be undone.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected', 'codingbunny-database-cleaner')
        );

        foreach (cbdc_wcs_deletable_groups() as $group_key) {
            $group = cbdc_wcs_group($group_key);
            $count = (int) ($counts[$group_key] ?? 0);

            if (!$group || ($count <= 0 && $filter !== $group_key)) {
                continue;
            }

            $is_cache = 'option' === $group['kind'] && cbdc_wcs_expiry_enforced();

            if ($is_cache) {
                $confirm = sprintf(
                    /* translators: %s: name of the group being cleared. */
                    __('Delete the expired entries in "%s"? Entries still valid are kept. This cannot be undone.', 'codingbunny-database-cleaner'),
                    $group['label']
                );
                $label = sprintf(
                    /* translators: 1: group label, 2: number of expired entries. */
                    __('Delete expired %1$s (%2$s)', 'codingbunny-database-cleaner'),
                    cbdc_wc_button_label($group['label']),
                    number_format_i18n($count)
                );
            } else {
                $confirm = sprintf(
                    /* translators: %s: name of the group being cleared. */
                    __('Delete everything in "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
                    $group['label']
                );
                $label = sprintf(
                    /* translators: 1: group label, 2: number of entries. */
                    __('Delete %1$s (%2$s)', 'codingbunny-database-cleaner'),
                    cbdc_wc_button_label($group['label']),
                    number_format_i18n($count)
                );
            }

            printf(
                '<button type="submit" form="cbdc-form-wc-sessions-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small button-link-delete"%3$s%4$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %5$s</button>',
                esc_attr('delete_group_' . $group_key),
                $post_url,
                $count > 0 ? '' : ' disabled',
                $count > 0 ? ' data-cbdc-confirm="' . esc_attr($confirm) . '"' : '',
                esc_html($label)
            );
        }

        echo '</div>';
    }

    protected function print_wc_sessions_table($rows, $orderby, $order, $filter)
    {
        $groups = cbdc_wcs_groups();

        echo '<table class="widefat cbdc-table"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-wc-sessions');
        $this->print_sortable_header('name', __('Name', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-sessions', $filter);
        echo '<th>' . esc_html__('Group', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('size', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-sessions', $filter);
        echo '<th>' . esc_html__('Expires', 'codingbunny-database-cleaner') . '</th>';

        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }

        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($rows)) {
            $colspan = is_multisite() ? 7 : 6;
            echo '<tr><td colspan="' . (int) $colspan . '">' . esc_html__('Nothing to clean up here.', 'codingbunny-database-cleaner') . '</td></tr>';
        }

        foreach ($rows as $row) {
            $group = isset($groups[$row['group']]) ? $groups[$row['group']] : null;
            $deletable = cbdc_wcs_row_is_deletable($row);
            $value = $row['site_id'] . '|' . $row['group'] . '|' . $row['id'] . '|' . rawurlencode($row['name']);

            echo '<tr>';

            echo '<td style="text-align:center;">';

            if ($deletable) {
                printf(
                    '<input type="checkbox" class="cbdc-bulk-check-item-wc-sessions" name="items[]" value="%s" form="cbdc-form-wc-sessions-bulk" aria-label="%s" />',
                    esc_attr($value),
                    esc_attr__('Select entry', 'codingbunny-database-cleaner')
                );
            }

            echo '</td>';

            echo '<td class="cbdc-mono">';
            $this->print_wc_sessions_name_cell($row);
            echo '</td>';
            echo '<td>' . esc_html($group ? $group['label'] : $row['group']) . '</td>';
            echo '<td>' . esc_html($row['size_bytes'] > 0 ? cbdc_format_size($row['size_bytes']) : '—') . '</td>';
            echo '<td>';
            $this->print_wc_sessions_expiry_cell($row);
            echo '</td>';

            if (is_multisite()) {
                echo '<td>' . esc_html(number_format_i18n((int) $row['site_id'])) . '</td>';
            }

            echo '<td><div class="cbdc-actions-group">';

            if ($deletable) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-sessions-single" formaction="%1$s" name="item" value="%2$s" class="button button-small button-link-delete" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_sessions_admin_post_url('cbdc_delete_wc_session_single')),
                    esc_attr($value),
                    esc_attr__('Delete this entry? This cannot be undone.', 'codingbunny-database-cleaner'),
                    esc_html__('Delete', 'codingbunny-database-cleaner')
                );
            } else {
                echo '<button type="button" class="button button-small button-link-delete" disabled><span class="dashicons dashicons-trash" aria-hidden="true"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
            }

            echo '</div></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    protected function print_wc_sessions_expiry_cell($row)
    {
        $expires = (int) $row['expires'];

        if ($expires <= 0) {
            echo 'option' === $row['kind']
                ? esc_html__('No expiry', 'codingbunny-database-cleaner')
                : esc_html('—');

            return;
        }

        $label = function_exists('wp_date')
            ? (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $expires)
            : cbdc_wc_format_date(gmdate('Y-m-d H:i:s', $expires));

        $now = time();
        $relative = '';

        if (function_exists('human_time_diff')) {
            $relative = $expires < $now
                ? sprintf(
                    /* translators: %s: how long ago the entry expired, e.g. "2 hours". */
                    __('expired %s ago', 'codingbunny-database-cleaner'),
                    human_time_diff($expires, $now)
                )
                : sprintf(
                    /* translators: %s: time left before the entry expires, e.g. "37 mins". */
                    __('expires in %s', 'codingbunny-database-cleaner'),
                    human_time_diff($now, $expires)
                );
        }

        $text = '' !== $relative ? $label . ' (' . $relative . ')' : $label;

        if ($expires < $now) {
            printf('<span class="cbdc-status-orphaned">%s</span>', esc_html($text));

            return;
        }

        echo esc_html($text);
    }

    protected function print_wc_sessions_name_cell($row)
    {
        $label = $this->shorten_wc_sessions_name($row['name']);
        $preview = cbdc_wcs_preview_target($row);

        if (null === $preview) {
            echo esc_html($label);

            return;
        }

        printf(
            '<a href="#" class="cbdc-preview-trigger" data-entity="%1$s" data-key="%2$s" data-id="%3$s" data-site-id="%4$s" title="%5$s">%6$s</a>',
            esc_attr($preview['entity']),
            esc_attr($preview['key']),
            esc_attr((string) $preview['id']),
            esc_attr((string) $row['site_id']),
            esc_attr__('Show the stored value', 'codingbunny-database-cleaner'),
            esc_html($label)
        );
    }

    protected function shorten_wc_sessions_name($name)
    {
        $name = (string) $name;

        if (mb_strlen($name) <= 64) {
            return $name;
        }

        return mb_substr($name, 0, 61) . '…';
    }

    protected function get_wc_sessions_admin_post_url($action = 'cbdc_delete_wc_sessions_bulk')
    {
        return add_query_arg('action', sanitize_key($action), admin_url('admin-post.php'));
    }

    protected function print_wc_sessions_hidden_forms()
    {
        $post_url = esc_url($this->get_wc_sessions_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-sessions-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_wc_sessions_bulk" />';
        wp_nonce_field('cbdc_delete_wc_sessions_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-sessions-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_wc_session_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function enqueue_wc_sessions_inline_script()
    {
        if (wp_script_is('cbdc-wc-sessions-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-wc-sessions-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-wc-sessions-screen');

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
        var screen = document.querySelector(".cbdc-wc-sessions-screen");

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

        var checkAll = document.getElementById("cbdc-bulk-check-all-wc-sessions");
        var deleteButton = document.getElementById("cbdc-bulk-delete-selected-wc-sessions");
        var counter = document.getElementById("cbdc-bulk-selected-wc-sessions-count");

        function items() {
            return document.querySelectorAll(".cbdc-bulk-check-item-wc-sessions");
        }

        function refresh() {
            var list = items();
            var selected = 0;
            var i;

            for (i = 0; i < list.length; i++) {
                if (list[i].checked) {
                    selected++;
                }
            }

            if (deleteButton) {
                deleteButton.disabled = 0 === selected;
            }

            if (counter) {
                counter.textContent = selected > 0 ? "(" + selected + ")" : "";
                counter.style.display = selected > 0 ? "" : "none";
            }

            if (checkAll) {
                checkAll.checked = list.length > 0 && selected === list.length;
                checkAll.indeterminate = selected > 0 && selected < list.length;
            }
        }

        if (checkAll) {
            checkAll.addEventListener("change", function () {
                var list = items();
                var i;

                for (i = 0; i < list.length; i++) {
                    list[i].checked = checkAll.checked;
                }

                refresh();
            });
        }

        screen.addEventListener("change", function (event) {
            if (event.target && event.target.classList && event.target.classList.contains("cbdc-bulk-check-item-wc-sessions")) {
                refresh();
            }
        });

        refresh();

        var siteFilter = document.getElementById("cbdc-site-filter-wc-sessions");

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

        wp_add_inline_script('cbdc-wc-sessions-screen', $script);
    }

    protected function parse_wc_sessions_items(array $raw)
    {
        $items = [];

        foreach ($raw as $value) {
            $parts = explode('|', (string) $value, 4);

            if (count($parts) < 4) {
                continue;
            }

            $items[] = [
                'site_id' => absint($parts[0]),
                'group' => sanitize_key($parts[1]),
                'id' => absint($parts[2]),
                'name' => rawurldecode($parts[3]),
            ];
        }

        return $items;
    }

    protected function redirect_wc_sessions_result($notice)
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'wc-sessions'];

        if ('' !== $notice) {
            $args['cbdc_notice'] = $notice;
        }

        $skipped = (int) cbdc_wc_state('protected') + (int) cbdc_wc_state('skipped');

        if ($skipped > 0) {
            $args['cbdc_wc_skipped'] = $skipped;
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit();
    }

    public function handle_delete_wc_sessions_bulk()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_sessions_bulk', 'cbdc_nonce_bulk');

        cbdc_wc_reset_state();

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (0 === strpos($bulk_action, 'delete_group_')) {
            $group_key = substr($bulk_action, strlen('delete_group_'));
            $deleted = cbdc_wcs_delete_group($group_key, 'all');

            $this->redirect_wc_sessions_result($deleted > 0 ? 'wc_sessions_deleted' : 'nothing_to_delete');
        }

        if ('delete_selected' !== $bulk_action) {
            $this->redirect_wc_sessions_result('invalid_request');
        }

        $items = $this->parse_wc_sessions_items($this->sanitize_items_post());

        if (empty($items)) {
            $this->redirect_wc_sessions_result('invalid_request');
        }

        $deleted = cbdc_wcs_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_sessions_result($deleted > 0 ? 'wc_sessions_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_wc_session_single()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_session_single', 'cbdc_nonce');

        cbdc_wc_reset_state();

        $raw = isset($_POST['item']) ? sanitize_text_field(wp_unslash($_POST['item'])) : '';
        $items = $this->parse_wc_sessions_items([$raw]);

        if (empty($items)) {
            $this->redirect_wc_sessions_result('invalid_request');
        }

        $deleted = cbdc_wcs_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_sessions_result($deleted > 0 ? 'wc_sessions_deleted' : 'nothing_to_delete');
    }
}
