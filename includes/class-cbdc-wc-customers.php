<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WCC_PER_PAGE_DEFAULT') || define('CBDC_WCC_PER_PAGE_DEFAULT', 50);
defined('CBDC_WCC_DELETE_BATCH') || define('CBDC_WCC_DELETE_BATCH', 50);
defined('CBDC_WCC_PREVIEW_ROWS') || define('CBDC_WCC_PREVIEW_ROWS', 20);

function cbdc_wcc_available()
{
    return function_exists('cbdc_wc_section_available') && cbdc_wc_section_available();
}

function cbdc_wcc_inactive_days()
{
    return max(1, (int) apply_filters('cbdc_wcc_inactive_days', cbdc_wc_min_order_age_days()));
}

function cbdc_wcc_quote_date($gmt)
{
    return "'" . preg_replace('/[^0-9: \-]/', '', (string) $gmt) . "'";
}

function cbdc_wcc_capabilities_key()
{
    global $wpdb;

    $prefix = method_exists($wpdb, 'get_blog_prefix') ? (string) $wpdb->get_blog_prefix() : (string) $wpdb->prefix;

    return preg_replace('/[^A-Za-z0-9_]/', '', $prefix) . 'capabilities';
}

function cbdc_wcc_customer_role_value()
{
    return (string) apply_filters('cbdc_wcc_customer_role_value', serialize(['customer' => true]));
}

function cbdc_wcc_quote_string($value)
{
    return "'" . preg_replace('/[^A-Za-z0-9_:;{}".\-]/', '', (string) $value) . "'";
}

function cbdc_wcc_orders_in_posts()
{
    if (!function_exists('cbdc_wc_hpos_enabled') || !cbdc_wc_hpos_enabled()) {
        return true;
    }

    return function_exists('cbdc_wc_sync_enabled') && cbdc_wc_sync_enabled();
}

function cbdc_wcc_inactive_with_orders_days()
{
    return max(1, (int) apply_filters('cbdc_wcc_inactive_with_orders_days', CBDC_WC_INACTIVE_CUSTOMER_DAYS));
}

function cbdc_wcc_customer_base_conditions($days)
{
    $cutoff = cbdc_wc_retention_cutoff($days);
    $cutoff_ts = time() - $days * DAY_IN_SECONDS;

    return [
        'EXISTS (SELECT 1 FROM {usermeta} cap WHERE cap.user_id = u.ID AND cap.meta_key = ' . cbdc_wcc_quote_string(cbdc_wcc_capabilities_key()) . ' AND cap.meta_value = ' . cbdc_wcc_quote_string(cbdc_wcc_customer_role_value()) . ')',
        'u.user_registered < ' . cbdc_wcc_quote_date($cutoff),
        'NOT EXISTS (SELECT 1 FROM {usermeta} act WHERE act.user_id = u.ID AND act.meta_key = \'wc_last_active\' AND act.meta_value + 0 >= ' . (int) $cutoff_ts . ')',
        'NOT EXISTS (SELECT 1 FROM {posts} ap WHERE ap.post_author = u.ID)',
    ];
}

function cbdc_wcc_order_exists_clauses($since_gmt = '')
{
    $clauses = [];

    if (cbdc_wcc_orders_in_posts()) {
        $recent = '' === $since_gmt ? '' : ' AND cp.post_date_gmt >= ' . cbdc_wcc_quote_date($since_gmt);
        $clauses[] = 'EXISTS (SELECT 1 FROM {postmeta} cm INNER JOIN {posts} cp ON cp.ID = cm.post_id WHERE cm.meta_key = \'_customer_user\' AND cm.meta_value = CAST(u.ID AS CHAR)' . $recent . ')';
    }

    if (cbdc_wc_table_exists('orders')) {
        $recent = '' === $since_gmt ? '' : ' AND co.date_created_gmt >= ' . cbdc_wcc_quote_date($since_gmt);
        $clauses[] = 'EXISTS (SELECT 1 FROM {orders} co WHERE co.customer_id = u.ID' . $recent . ')';
    }

    return $clauses;
}

function cbdc_wcc_user_group_fields()
{
    return [
        'kind' => 'user',
        'from' => '{users} u',
        'id' => 'u.ID',
        'name' => 'CONCAT(u.user_login, \' · \', u.user_email)',
        'size' => 'LENGTH(u.user_login) + LENGTH(u.user_email) + LENGTH(u.display_name) + (SELECT COALESCE(SUM(LENGTH(um.meta_key) + LENGTH(um.meta_value)), 0) FROM {usermeta} um WHERE um.user_id = u.ID)',
        'date' => 'u.user_registered',
        'date_type' => 'gmt',
        'search' => 'CONCAT(u.user_login, \' \', u.user_email, \' \', u.display_name)',
    ];
}

function cbdc_wcc_customers_group()
{
    $conditions = cbdc_wcc_customer_base_conditions(cbdc_wcc_inactive_days());

    foreach (cbdc_wcc_order_exists_clauses() as $clause) {
        $conditions[] = 'NOT ' . $clause;
    }

    return array_merge(cbdc_wcc_user_group_fields(), [
        'label' => __('Customers with no orders', 'codingbunny-database-cleaner'),
        'where' => implode(' AND ', $conditions),
    ]);
}

function cbdc_wcc_inactive_group()
{
    $days = cbdc_wcc_inactive_with_orders_days();
    $conditions = cbdc_wcc_customer_base_conditions($days);
    $any = cbdc_wcc_order_exists_clauses();

    if (empty($any)) {
        $conditions[] = '1 = 0';
    } else {
        $conditions[] = '(' . implode(' OR ', $any) . ')';

        foreach (cbdc_wcc_order_exists_clauses(cbdc_wc_retention_cutoff($days)) as $clause) {
            $conditions[] = 'NOT ' . $clause;
        }
    }

    return array_merge(cbdc_wcc_user_group_fields(), [
        'label' => __('Inactive customers', 'codingbunny-database-cleaner'),
        'where' => implode(' AND ', $conditions),
    ]);
}

function cbdc_wcc_lookup_group()
{
    $where = 'cl.user_id IS NOT NULL AND cl.user_id > 0 AND NOT EXISTS (SELECT 1 FROM {users} lu WHERE lu.ID = cl.user_id)';

    if (cbdc_wc_table_exists('order_stats')) {
        $where .= ' AND NOT EXISTS (SELECT 1 FROM {order_stats} os WHERE os.customer_id = cl.customer_id)';
    }

    return [
        'label' => __('Orphaned customer analytics', 'codingbunny-database-cleaner'),
        'kind' => 'row',
        'from' => '{customer_lookup} cl',
        'where' => $where,
        'id' => 'cl.customer_id',
        'name' => 'CONCAT(COALESCE(cl.first_name, \'\'), \' \', COALESCE(cl.last_name, \'\'), \' · \', COALESCE(cl.email, \'\'))',
        'size' => 'LENGTH(COALESCE(cl.username, \'\')) + LENGTH(COALESCE(cl.first_name, \'\')) + LENGTH(COALESCE(cl.last_name, \'\')) + LENGTH(COALESCE(cl.email, \'\'))',
        'date' => 'cl.date_last_active',
        'date_type' => 'gmt',
        'search' => 'CONCAT(COALESCE(cl.username, \'\'), \' \', COALESCE(cl.first_name, \'\'), \' \', COALESCE(cl.last_name, \'\'), \' \', COALESCE(cl.email, \'\'))',
        'table' => 'customer_lookup',
        'id_column' => 'customer_id',
        'tables' => ['customer_lookup'],
        'preview_columns' => ['customer_id', 'user_id', 'username', 'first_name', 'last_name', 'email', 'date_registered', 'date_last_active', 'country', 'postcode', 'city', 'state'],
    ];
}

function cbdc_wcc_sessions_group()
{
    $residue = function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode();

    return [
        'label' => $residue ? __('Customer sessions', 'codingbunny-database-cleaner') : __('Expired customer sessions', 'codingbunny-database-cleaner'),
        'kind' => 'row',
        'from' => '{sessions} s',
        'where' => $residue ? '1 = 1' : 's.session_expiry < ' . (int) time(),
        'id' => 's.session_id',
        'name' => 's.session_key',
        'size' => 'LENGTH(s.session_key) + LENGTH(COALESCE(s.session_value, \'\'))',
        'date' => 's.session_expiry',
        'date_type' => 'timestamp',
        'search' => 's.session_key',
        'table' => 'sessions',
        'id_column' => 'session_id',
        'tables' => ['sessions'],
        'preview_columns' => ['session_id', 'session_key', 'session_expiry', 'session_value'],
    ];
}

function cbdc_wcc_delete_sessions(array $session_ids)
{
    global $wpdb;

    $session_ids = array_values(array_unique(array_filter(array_map('intval', $session_ids))));

    if (empty($session_ids) || !cbdc_wc_table_exists('sessions')) {
        return 0;
    }

    $table = cbdc_wc_quote_table(cbdc_wc_table('sessions'));
    $deleted = 0;

    foreach (array_chunk($session_ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $keys = (array) $wpdb->get_col($wpdb->prepare('SELECT session_key FROM ' . $table . ' WHERE session_id IN (' . $placeholders . ')', $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $affected = $wpdb->query($wpdb->prepare('DELETE FROM ' . $table . ' WHERE session_id IN (' . $placeholders . ')', $chunk)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }

        if (function_exists('wp_cache_delete')) {
            foreach ($keys as $key) {
                wp_cache_delete((string) $key, 'wc_session_id');
            }
        }
    }

    return $deleted;
}

function cbdc_wcc_customer_meta_keys()
{
    return (array) apply_filters('cbdc_wcc_customer_meta_keys', [
        'billing_first_name',
        'billing_last_name',
        'billing_email',
        'billing_phone',
        'billing_address_1',
        'billing_city',
        'billing_postcode',
        'billing_country',
        'shipping_first_name',
        'shipping_last_name',
        'shipping_address_1',
        'shipping_city',
        'shipping_postcode',
        'shipping_country',
        'paying_customer',
        'wc_last_active',
        '_order_count',
        '_money_spent',
    ]);
}

function cbdc_wcc_customer_meta_owner_sql($column)
{
    $keys = [];

    foreach (cbdc_wcc_customer_meta_keys() as $key) {
        $clean = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $key);

        if ('' !== $clean) {
            $keys[] = "'" . $clean . "'";
        }
    }

    if (empty($keys)) {
        return '1 = 0';
    }

    return 'EXISTS (SELECT 1 FROM {usermeta} cbdc_ck WHERE cbdc_ck.user_id = ' . $column . ' AND cbdc_ck.meta_key IN (' . implode(', ', array_unique($keys)) . '))';
}

function cbdc_wcc_meta_group()
{
    return [
        'label' => __('Orphaned customer meta', 'codingbunny-database-cleaner'),
        'kind' => 'meta',
        'from' => '(SELECT um.user_id AS object_id, COUNT(*) AS metas, SUM(LENGTH(um.meta_key) + LENGTH(COALESCE(um.meta_value, \'\'))) AS bytes, MAX(CASE WHEN um.meta_key = \'billing_email\' THEN um.meta_value ELSE NULL END) AS email FROM {usermeta} um LEFT JOIN {users} cbdc_mu ON cbdc_mu.ID = um.user_id WHERE cbdc_mu.ID IS NULL AND ' . cbdc_wcc_customer_meta_owner_sql('um.user_id') . ' GROUP BY um.user_id) cbdc_umo',
        'where' => '1 = 1',
        'id' => 'cbdc_umo.object_id',
        'name' => 'CONCAT(\'#\', cbdc_umo.object_id, \' · \', COALESCE(cbdc_umo.email, \'\'))',
        'size' => 'cbdc_umo.bytes',
        'search' => 'CONCAT(cbdc_umo.object_id, \' \', COALESCE(cbdc_umo.email, \'\'))',
    ];
}

function cbdc_wcc_exclude_meta_from_usermeta($sql)
{
    if (!cbdc_wcc_available()) {
        return $sql;
    }

    global $wpdb;

    $clause = 'NOT ' . str_replace('{usermeta}', $wpdb->usermeta, cbdc_wcc_customer_meta_owner_sql('um.user_id'));
    $sql = trim((string) $sql);

    return '' === $sql ? $clause : $sql . ' AND ' . $clause;
}
add_filter('cbdc_usermeta_orphan_exclusion_sql', 'cbdc_wcc_exclude_meta_from_usermeta');

function cbdc_wcc_delete_orphan_meta(array $user_ids)
{
    global $wpdb;

    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
    $removed = 0;

    foreach ($user_ids as $user_id) {
        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $wpdb->usermeta . ' WHERE user_id = %d AND NOT EXISTS (SELECT 1 FROM ' . $wpdb->users . ' WHERE ID = %d)', $user_id, $user_id) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected) && (int) $affected > 0) {
            $removed++;
        }
    }

    if ($removed > 0 && function_exists('cbdc_flush_usermeta_cache')) {
        cbdc_flush_usermeta_cache();
    }

    return $removed;
}

function cbdc_wcc_preview_meta($user_id)
{
    global $wpdb;

    $user_id = (int) $user_id;

    if ($user_id <= 0 || null !== $wpdb->get_var($wpdb->prepare('SELECT ID FROM ' . $wpdb->users . ' WHERE ID = %d', $user_id))) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return false;
    }

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT umeta_id, meta_key, meta_value FROM ' . $wpdb->usermeta . ' WHERE user_id = %d ORDER BY umeta_id ASC LIMIT 50', $user_id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ARRAY_A
    ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return empty($rows) ? false : ['user_id' => $user_id, 'meta' => $rows];
}

function cbdc_wcc_groups()
{
    if (!cbdc_wcc_available()) {
        return [];
    }

    $lookup = cbdc_wcc_lookup_group();

    if (function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode()) {
        $lookup['label'] = __('Analytics customers left by WooCommerce', 'codingbunny-database-cleaner');
        $lookup['where'] = '1 = 1';
    }

    $groups = [
        'customers_no_orders' => cbdc_wcc_customers_group(),
        'meta_orphan' => cbdc_wcc_meta_group(),
        'customer_lookup_orphan' => $lookup,
        'inactive' => cbdc_wcc_inactive_group(),
        'sessions_expired' => cbdc_wcc_sessions_group(),
    ];

    return (array) apply_filters('cbdc_wcc_groups', $groups);
}

function cbdc_wcc_group_keys()
{
    return array_keys(cbdc_wcc_groups());
}

function cbdc_wcc_group($key)
{
    $groups = cbdc_wcc_groups();
    $key = (string) $key;

    return isset($groups[$key]) ? $groups[$key] : null;
}

function cbdc_wcc_deletable_groups()
{
    return (array) apply_filters('cbdc_wcc_deletable_groups', cbdc_wcc_group_keys());
}

function cbdc_wcc_group_is_deletable($key)
{
    return in_array((string) $key, cbdc_wcc_deletable_groups(), true);
}

function cbdc_wcc_shared_groups()
{
    return (array) apply_filters('cbdc_wcc_shared_groups', []);
}

function cbdc_wcc_review_groups()
{
    return (array) apply_filters('cbdc_wcc_review_groups', ['customers_no_orders', 'inactive']);
}

function cbdc_wcc_group_is_shared($key)
{
    return in_array((string) $key, cbdc_wcc_shared_groups(), true);
}

function cbdc_wcc_group_is_review($key)
{
    return in_array((string) $key, cbdc_wcc_review_groups(), true);
}

function cbdc_wcc_summary_groups()
{
    return array_values(array_diff(cbdc_wcc_deletable_groups(), cbdc_wcc_shared_groups(), cbdc_wcc_review_groups()));
}

function cbdc_wcc_schedulable_groups()
{
    return array_values(array_diff(cbdc_wcc_deletable_groups(), cbdc_wcc_shared_groups()));
}

function cbdc_wcc_table_tokens()
{
    global $wpdb;

    $tokens = [
        '{users}' => $wpdb->users,
        '{usermeta}' => $wpdb->usermeta,
        '{posts}' => $wpdb->posts,
        '{postmeta}' => $wpdb->postmeta,
    ];

    foreach (array_keys(cbdc_wc_table_map()) as $key) {
        $tokens['{' . $key . '}'] = cbdc_wc_table($key);
    }

    return $tokens;
}

function cbdc_wcc_resolve_tables($sql)
{
    $tokens = cbdc_wcc_table_tokens();

    return str_replace(array_keys($tokens), array_values($tokens), (string) $sql);
}

function cbdc_wcc_group_sql($group)
{
    return [
        'from' => cbdc_wcc_resolve_tables($group['from']),
        'where' => cbdc_wcc_resolve_tables($group['where']),
        'size' => empty($group['size']) ? '' : cbdc_wcc_resolve_tables($group['size']),
    ];
}

function cbdc_wcc_group_available($group_key)
{
    $group = cbdc_wcc_group($group_key);

    if (!$group) {
        return false;
    }

    foreach ((array) (isset($group['tables']) ? $group['tables'] : []) as $table_key) {
        if (!cbdc_wc_table_exists($table_key)) {
            return false;
        }
    }

    return true;
}

function cbdc_wcc_search_where($group, $search)
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search || empty($group['search'])) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => ' AND ' . $group['search'] . ' LIKE %s', 'params' => ['%' . $wpdb->esc_like($search) . '%']];
}

function cbdc_wcc_count_group($group_key, $site_id, $search = '')
{
    $suffix = 'c_count_' . sanitize_key($group_key) . '_' . (int) $site_id . '_' . md5((string) $search);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wcc_group($group_key);
    $count = 0;

    if ($group && cbdc_wcc_group_available($group_key)) {
        $sql_parts = cbdc_wcc_group_sql($group);
        $extra = cbdc_wcc_search_where($group, $search);
        $sql = 'SELECT COUNT(*) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'] . $extra['sql'];
        $count = (int) (empty($extra['params'])
            ? $wpdb->get_var($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            : $wpdb->get_var($wpdb->prepare($sql, $extra['params']))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wcc_bytes_group($group_key, $site_id)
{
    $suffix = 'c_bytes_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wcc_group($group_key);
    $bytes = 0;

    if ($group && !empty($group['size']) && cbdc_wcc_group_available($group_key)) {
        $sql_parts = cbdc_wcc_group_sql($group);
        $sql = 'SELECT COALESCE(SUM(' . $sql_parts['size'] . '), 0) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'];
        $bytes = (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wcc_order_by($group, $size_sql, $orderby, $order)
{
    $order = 'asc' === strtolower((string) $order) ? 'ASC' : 'DESC';

    if ('name' === $orderby) {
        return ' ORDER BY ' . $group['name'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('date' === $orderby && !empty($group['date'])) {
        return ' ORDER BY ' . $group['date'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('size' === $orderby && '' !== $size_sql) {
        return ' ORDER BY ' . $size_sql . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    return ' ORDER BY ' . $group['id'] . ' ' . $order;
}

function cbdc_wcc_row_timestamp($value, $type)
{
    if (null === $value || '' === (string) $value) {
        return 0;
    }

    if ('timestamp' === $type) {
        return max(0, (int) $value);
    }

    $value = (string) $value;

    if (0 === strpos($value, '0000-00-00')) {
        return 0;
    }

    if ('local' === $type && function_exists('wp_timezone')) {
        try {
            $date = new DateTimeImmutable($value, wp_timezone());

            return max(0, (int) $date->getTimestamp());
        } catch (Exception $e) {
            return 0;
        }
    }

    $timestamp = strtotime($value . ' UTC');

    return false === $timestamp ? 0 : (int) $timestamp;
}

function cbdc_wcc_fetch_page($group_key, $site_id, $per_page, $offset, $orderby = 'date', $order = 'asc', $search = '')
{
    global $wpdb;

    $per_page = max(1, (int) $per_page);
    $offset = max(0, (int) $offset);

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wcc_group($group_key);
    $rows = [];

    if ($group && cbdc_wcc_group_available($group_key)) {
        $sql_parts = cbdc_wcc_group_sql($group);
        $extra = cbdc_wcc_search_where($group, $search);

        $select = [$group['id'] . ' AS cbdc_id', $group['name'] . ' AS cbdc_name'];
        $select[] = ('' === $sql_parts['size'] ? '0' : $sql_parts['size']) . ' AS cbdc_size';
        $select[] = (empty($group['date']) ? 'NULL' : $group['date']) . ' AS cbdc_date';

        $sql =
            'SELECT ' . implode(', ', $select) .
            ' FROM ' . $sql_parts['from'] .
            ' WHERE ' . $sql_parts['where'] . $extra['sql'] .
            cbdc_wcc_order_by($group, $sql_parts['size'], $orderby, $order) .
            ' LIMIT %d OFFSET %d';

        $params = array_merge($extra['params'], [$per_page, $offset]);
        $date_type = isset($group['date_type']) ? (string) $group['date_type'] : 'gmt';

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows[] = [
                'kind' => $group['kind'],
                'group' => $group_key,
                'id' => (int) $row['cbdc_id'],
                'name' => (string) preg_replace('/^[\s·…]+|[\s·…]+$/u', '', (string) $row['cbdc_name']),
                'size_bytes' => (int) $row['cbdc_size'],
                'timestamp' => cbdc_wcc_row_timestamp($row['cbdc_date'], $date_type),
                'site_id' => (int) get_current_blog_id(),
            ];
        }
    }

    cbdc_wc_restore($switched);

    return $rows;
}

function cbdc_wcc_filter_ids($group_key, array $ids)
{
    $group = cbdc_wcc_group($group_key);

    if (!$group || empty($ids) || !cbdc_wcc_group_available($group_key)) {
        return [];
    }

    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $sql_parts = cbdc_wcc_group_sql($group);
    $valid = [];

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql =
            'SELECT DISTINCT ' . $group['id'] . ' AS cbdc_id FROM ' . $sql_parts['from'] .
            ' WHERE ' . $sql_parts['where'] . ' AND ' . $group['id'] . ' IN (' . $placeholders . ')';

        foreach ((array) $wpdb->get_col($wpdb->prepare($sql, $chunk)) as $id) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $valid[] = (int) $id;
        }
    }

    $rejected = count($ids) - count($valid);

    if ($rejected > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $rejected);
    }

    return $valid;
}

function cbdc_wcc_delete_rows($group_key, array $ids)
{
    $group = cbdc_wcc_group($group_key);

    if (!$group || empty($ids) || empty($group['table']) || empty($group['id_column'])) {
        return 0;
    }

    if (!cbdc_wc_table_exists($group['table'])) {
        return 0;
    }

    global $wpdb;

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return 0;
    }

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $deleted = 0;

    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . ' WHERE `' . $column . '` IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }
    }

    return $deleted;
}

function cbdc_wcc_delete_ids($group_key, array $ids)
{
    $group = cbdc_wcc_group($group_key);

    if (!$group || !cbdc_wcc_group_is_deletable($group_key)) {
        return 0;
    }

    $valid = cbdc_wcc_filter_ids($group_key, $ids);

    if (empty($valid)) {
        return 0;
    }

    if ('user' === $group['kind']) {
        return cbdc_wc_delete_users($valid);
    }

    if ('meta' === $group['kind']) {
        return cbdc_wcc_delete_orphan_meta($valid);
    }

    if ('sessions' === (isset($group['table']) ? $group['table'] : '')) {
        return cbdc_wcc_delete_sessions($valid);
    }

    return cbdc_wcc_delete_rows($group_key, $valid);
}

function cbdc_wcc_delete_group($group_key, $site_id_filter = 'all')
{
    if (!cbdc_wcc_group_is_deletable($group_key)) {
        return 0;
    }

    $deleted = 0;
    $budget = cbdc_wc_delete_budget();

    foreach (cbdc_wc_target_site_ids($site_id_filter) as $site_id) {
        if ($deleted >= $budget) {
            break;
        }

        $switched = cbdc_wc_switch($site_id);

        $deleted += cbdc_wc_run_batched(
            static function ($take) use ($group_key) {
                return array_values(array_unique(array_column(cbdc_wcc_fetch_page($group_key, get_current_blog_id(), $take, 0, 'id', 'asc', ''), 'id')));
            },
            static function ($ids) use ($group_key) {
                return cbdc_wcc_delete_ids($group_key, $ids);
            },
            CBDC_WCC_DELETE_BATCH,
            $budget - $deleted
        );

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
        cbdc_wc_log(sprintf('deleted %d customer entries for group %s', $deleted, $group_key));
    }

    return $deleted;
}

function cbdc_wcc_delete_items(array $items)
{
    $by_site = [];

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['group'])) {
            continue;
        }

        if (!cbdc_wcc_group_is_deletable($item['group'])) {
            cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + 1);
            continue;
        }

        $site_id = cbdc_wc_resolve_site_id(isset($item['site_id']) ? $item['site_id'] : 0);

        if ($site_id <= 0) {
            cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + 1);
            continue;
        }

        $by_site[$site_id][(string) $item['group']][] = (int) (isset($item['id']) ? $item['id'] : 0);
    }

    $deleted = 0;

    foreach ($by_site as $site_id => $groups) {
        $switched = cbdc_wc_switch($site_id);

        foreach ($groups as $group_key => $ids) {
            $deleted += cbdc_wcc_delete_ids($group_key, $ids);
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
    }

    return $deleted;
}

function cbdc_wcc_preview_target($row)
{
    if (!is_array($row) || empty($row['kind'])) {
        return null;
    }

    $map = ['user' => 'wcc_customer', 'row' => 'wcc_row', 'meta' => 'wcc_meta'];

    if (!isset($map[$row['kind']])) {
        return null;
    }

    $entity = $map[$row['kind']];
    $key = 'wcc_row' === $entity ? (string) $row['group'] : (string) $row['name'];

    if ('' === $key) {
        $key = sprintf('#%d', (int) $row['id']);
    }

    return ['entity' => $entity, 'key' => $key, 'id' => (int) $row['id']];
}

function cbdc_wcc_preview_customer($id)
{
    $id = (int) $id;

    if ($id <= 0 || !cbdc_wc_user_is_deletable($id)) {
        return false;
    }

    $user = get_userdata($id);

    if (!$user) {
        return false;
    }

    $meta = [];

    foreach (['first_name', 'last_name', 'billing_company', 'billing_country', 'billing_city', 'wc_last_active'] as $key) {
        $value = get_user_meta($id, $key, true);

        if ('' === $value || null === $value || false === $value) {
            continue;
        }

        $meta[$key] = 'wc_last_active' === $key && (int) $value > 0 ? gmdate('Y-m-d H:i:s', (int) $value) . ' GMT' : (string) $value;
    }

    return [
        'id' => (int) $user->ID,
        'login' => (string) $user->user_login,
        'email' => (string) $user->user_email,
        'display_name' => (string) $user->display_name,
        'registered' => (string) $user->user_registered . ' GMT',
        'roles' => array_values(array_map('strval', (array) $user->roles)),
        'details' => $meta,
    ];
}

function cbdc_wcc_preview_row($group_key, $id)
{
    $group = cbdc_wcc_group($group_key);

    if (!$group || 'row' !== $group['kind'] || empty($group['table']) || empty($group['id_column']) || !cbdc_wc_table_exists($group['table'])) {
        return false;
    }

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return false;
    }

    $columns = [];

    foreach ((array) (isset($group['preview_columns']) ? $group['preview_columns'] : []) as $name) {
        $clean = preg_replace('/[^A-Za-z0-9_]/', '', (string) $name);

        if ('' !== $clean && $clean === (string) $name) {
            $columns[] = '`' . $clean . '`';
        }
    }

    if (empty($columns)) {
        return false;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT ' . implode(', ', $columns) . ' FROM ' . $table . ' WHERE `' . $column . '` = %d LIMIT %d', (int) $id, (int) CBDC_WCC_PREVIEW_ROWS), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    return 1 === count($rows) ? $rows[0] : $rows;
}

function cbdc_wcc_preview_resolve_value($value, $entity, $key, $id)
{
    if ('wcc_customer' === $entity) {
        return cbdc_wcc_preview_customer($id);
    }

    if ('wcc_row' === $entity) {
        return cbdc_wcc_preview_row($key, $id);
    }

    if ('wcc_meta' === $entity) {
        return cbdc_wcc_preview_meta($id);
    }

    return $value;
}
add_filter('cbdc_preview_resolve_value', 'cbdc_wcc_preview_resolve_value', 10, 4);

function cbdc_wcc_tab_counts($site_id_filter = 'all', $search = '')
{
    $counts = [];

    foreach (cbdc_wcc_group_keys() as $group_key) {
        $counts[$group_key] = 0;
    }

    $counts['all'] = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (array_keys($counts) as $group_key) {
            if ('all' !== $group_key) {
                $counts[$group_key] += cbdc_wcc_count_group($group_key, $site_id, $search);
            }
        }
    }

    foreach (cbdc_wcc_group_keys() as $group_key) {
        $counts['all'] += $counts[$group_key];
    }

    return $counts;
}

function cbdc_wcc_cleanup_summary($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        $switched = cbdc_wc_switch($site_id);
        $groups = cbdc_wcc_summary_groups();
        cbdc_wc_restore($switched);

        foreach ($groups as $group_key) {
            $count += cbdc_wcc_count_group($group_key, $site_id, '');
            $bytes += cbdc_wcc_bytes_group($group_key, $site_id);
        }
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_wc_customers_summary()
{
    $summary = cbdc_wcc_cleanup_summary('all');
    $counts = cbdc_wcc_tab_counts('all', '');

    return [
        'total' => (int) $counts['all'],
        'count' => (int) $summary['count'],
        'bytes' => (int) $summary['bytes'],
        'customers_no_orders' => (int) $counts['customers_no_orders'],
    ];
}

trait CBDC_Admin_WC_Customers
{
    protected function get_wc_customers_tab_counts($site_id_filter = 'all', $search = '')
    {
        return cbdc_wcc_tab_counts($site_id_filter, $search);
    }

    protected function resolve_wc_customers_filter($filter)
    {
        $filter = sanitize_key((string) $filter);
        $allowed = array_merge(['all'], cbdc_wcc_group_keys());

        return in_array($filter, $allowed, true) ? $filter : 'all';
    }

    protected function get_wc_customers_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $groups = 'all' === $filter ? cbdc_wcc_group_keys() : [$filter];
        $rows = [];
        $remaining = $offset;

        foreach ($site_ids as $site_id) {
            foreach ($groups as $group_key) {
                if (count($rows) >= $per_page) {
                    break 2;
                }

                $count = cbdc_wcc_count_group($group_key, $site_id, $search);

                if ($count <= 0) {
                    continue;
                }

                if ($remaining >= $count) {
                    $remaining -= $count;
                    continue;
                }

                $need = $per_page - count($rows);

                foreach (cbdc_wcc_fetch_page($group_key, $site_id, $need, $remaining, $orderby, $order, $search) as $row) {
                    $rows[] = $row;
                }

                $remaining = 0;
            }
        }

        return $rows;
    }

    protected function get_wc_customers_site_filter_options()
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

    public function render_wc_customers_page($orderby = '', $order = '', $paged = 1, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        echo '<div class="cbdc-wc-customers-screen">';

        if (!cbdc_wcc_available()) {
            $this->render_wc_customers_missing_notice();
            echo '</div>';

            return;
        }

        $filter = $this->resolve_wc_customers_filter($status);
        $orderby = in_array($orderby, ['name', 'size', 'date'], true) ? $orderby : 'date';
        $order = 'desc' === strtolower((string) $order) ? 'desc' : 'asc';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_wcc_per_page', CBDC_WCC_PER_PAGE_DEFAULT));

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_opts = $this->get_wc_customers_site_filter_options();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $counts = $this->get_wc_customers_tab_counts($site_id_filter, $search);
        $total = 'all' === $filter ? (int) $counts['all'] : (int) ($counts[$filter] ?? 0);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $site_ids = cbdc_wc_store_site_ids($site_id_filter);
        $rows = $this->get_wc_customers_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $this->enqueue_wc_customers_inline_script();
        $this->print_wc_customers_about();
        cbdc_wc_render_residue_notice();
        $this->render_tab_summary_notice('wc-customers');

        $this->print_wc_customers_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter);
        $this->print_wc_customers_actions($counts, $filter);
        $this->print_wc_customers_table($rows, $orderby, $order, $filter);
        $this->print_pagination($paged, $pages, 'wc-customers', $orderby, $order, $filter);
        $this->print_wc_customers_hidden_forms();

        echo '</div>';
    }

    protected function print_wc_customers_about()
    {
        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About WooCommerce Customers', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is cleaned here?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every visitor who adds something to the cart gets a customer session that WooCommerce keeps until it expires. WooCommerce also stores billing and shipping details as user meta and keeps a copy of every customer for its analytics. When users are deleted outside of WordPress, by an import or a plugin that goes straight to the database, those rows stay behind. Stores with open registration also collect customer accounts that never placed an order.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Groups in this tab', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Customers with no orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('accounts with only the Customer role, no orders or subscriptions, no posts and no recent activity. They are real accounts, so they are listed for you to review and are never removed automatically.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned customer meta', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('billing, shipping and store data of customer accounts that no longer exist. It is managed only in this tab and is left out of the User Meta tab.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned customer analytics', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('customer rows of registered users that no longer exist and that no order in the analytics refers to.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Inactive customers', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('accounts with only the Customer role that ordered in the past but have not logged in or ordered for a long time. Deleting the account keeps their orders, which become guest orders. They are listed for you to review and are never removed automatically.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Expired customer sessions', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('carts of visitors who left, stored in the woocommerce_sessions table. WooCommerce removes them on its own schedule, but on busy stores they pile up faster than they are cleared. Active carts are never touched.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How safe is it?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Administrators, shop managers, editors and anyone who can manage the site or the store are never touched, and neither is your own account. Accounts are deleted through WordPress, so their meta and the WooCommerce data linked to them go with them. On a multisite network the account is only removed from the current site.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
    }

    protected function render_wc_customers_missing_notice()
    {
        echo '<div class="cbdc-ai-insight cbdc-ai-insight--info">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . esc_html__('No WooCommerce data was found on this site, so there is nothing to clean up here.', 'codingbunny-database-cleaner') . '</p>';
        echo '</div>';
    }

    protected function print_wc_customers_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter)
    {
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'wc-customers',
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
                'tab' => 'wc-customers',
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

        foreach (cbdc_wcc_groups() as $group_key => $group) {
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
            echo '<select id="cbdc-site-filter-wc-customers" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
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
            echo '<span title="' . esc_attr__('Deletes the customer meta and analytics left behind by deleted users and expired customer sessions. Customer accounts are never removed automatically.', 'codingbunny-database-cleaner') . '">' .
                esc_html__('Auto Clean', 'codingbunny-database-cleaner') .
                '</span>';
            cbdc_auto_clean_render_select('wc-customers');
            echo '</label>';
            echo '</div>';
        }

        echo '</div>';
    }

    protected function print_wc_customers_actions($counts, $filter)
    {
        $post_url = esc_url($this->get_wc_customers_admin_post_url());

        echo '<div class="cbdc-actions-group" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-wc-customers" form="cbdc-form-wc-customers-bulk" name="cbdc-bulk-action" value="delete_selected" formaction="%1$s" class="button button-small button-link-delete" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s<span id="cbdc-bulk-selected-wc-customers-count" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span></button>',
            $post_url,
            esc_attr__('Delete the selected entries? This cannot be undone.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected', 'codingbunny-database-cleaner')
        );

        foreach (cbdc_wcc_deletable_groups() as $group_key) {
            $group = cbdc_wcc_group($group_key);
            $count = (int) ($counts[$group_key] ?? 0);

            if (!$group || ($count <= 0 && $filter !== $group_key)) {
                continue;
            }

            printf(
                '<button type="submit" form="cbdc-form-wc-customers-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small button-link-delete"%3$s%4$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %5$s</button>',
                esc_attr('delete_group_' . $group_key),
                $post_url,
                $count > 0 ? '' : ' disabled',
                $count > 0 ? ' data-cbdc-confirm="' . esc_attr($this->get_wc_customers_group_confirm($group)) . '"' : '',
                esc_html(sprintf(
                    /* translators: 1: group label, 2: number of entries. */
                    __('Delete %1$s (%2$s)', 'codingbunny-database-cleaner'),
                    cbdc_wc_button_label($group['label']),
                    number_format_i18n($count)
                ))
            );
        }

        echo '</div>';
    }

    protected function get_wc_customers_group_confirm($group)
    {
        if ('user' === $group['kind']) {
            return sprintf(
                /* translators: %s: name of the group of customer accounts being deleted. */
                __('Permanently delete every customer account in "%s", together with its meta? This cannot be undone.', 'codingbunny-database-cleaner'),
                $group['label']
            );
        }

        return sprintf(
            /* translators: %s: name of the group being cleared. */
            __('Delete everything in "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
            $group['label']
        );
    }

    protected function print_wc_customers_table($rows, $orderby, $order, $filter)
    {
        $groups = cbdc_wcc_groups();

        echo '<table class="widefat cbdc-table"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-wc-customers');
        $this->print_sortable_header('name', __('Name', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-customers', $filter);
        echo '<th>' . esc_html__('Group', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('size', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-customers', $filter);
        $this->print_sortable_header('date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-customers', $filter);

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
            $deletable = cbdc_wcc_group_is_deletable($row['group']);
            $value = $row['site_id'] . '|' . $row['group'] . '|' . $row['id'];
            $name = '' !== $row['name'] ? $row['name'] : sprintf('#%d', (int) $row['id']);

            echo '<tr>';

            echo '<td style="text-align:center;">';

            if ($deletable) {
                printf(
                    '<input type="checkbox" class="cbdc-bulk-check-item-wc-customers" name="items[]" value="%s" form="cbdc-form-wc-customers-bulk" aria-label="%s" />',
                    esc_attr($value),
                    esc_attr__('Select entry', 'codingbunny-database-cleaner')
                );
            }

            echo '</td>';

            echo '<td class="cbdc-mono">';
            $this->print_wc_customers_name_cell($row, $name);
            echo '</td>';
            echo '<td>' . esc_html($group ? $group['label'] : $row['group']) . '</td>';
            echo '<td>' . esc_html($row['size_bytes'] > 0 ? cbdc_format_size($row['size_bytes']) : '—') . '</td>';
            echo '<td>' . esc_html($this->format_wc_customers_timestamp((int) $row['timestamp'])) . '</td>';

            if (is_multisite()) {
                echo '<td>' . esc_html(number_format_i18n((int) $row['site_id'])) . '</td>';
            }

            echo '<td><div class="cbdc-actions-group">';

            if ($deletable) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-customers-single" formaction="%1$s" name="item" value="%2$s" class="button button-small button-link-delete" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_customers_admin_post_url('cbdc_delete_wc_customer_single')),
                    esc_attr($value),
                    esc_attr__('Delete this entry? This cannot be undone.', 'codingbunny-database-cleaner'),
                    esc_html__('Delete', 'codingbunny-database-cleaner')
                );
            } else {
                echo '<span class="cbdc-origin-text">' . esc_html__('Kept', 'codingbunny-database-cleaner') . '</span>';
            }

            echo '</div></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    protected function print_wc_customers_name_cell($row, $name)
    {
        $label = $this->shorten_wc_customers_name($name);
        $preview = cbdc_wcc_preview_target($row);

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
            esc_attr__('Show the stored record', 'codingbunny-database-cleaner'),
            esc_html($label)
        );
    }

    protected function format_wc_customers_timestamp($timestamp)
    {
        if ($timestamp <= 0) {
            return '—';
        }

        $format = get_option('date_format') . ' ' . get_option('time_format');

        return function_exists('wp_date') ? (string) wp_date($format, $timestamp) : gmdate($format, $timestamp);
    }

    protected function shorten_wc_customers_name($name)
    {
        $name = (string) $name;

        if (mb_strlen($name) <= 64) {
            return $name;
        }

        return mb_substr($name, 0, 61) . '…';
    }

    protected function get_wc_customers_admin_post_url($action = 'cbdc_delete_wc_customers_bulk')
    {
        return add_query_arg('action', sanitize_key($action), admin_url('admin-post.php'));
    }

    protected function print_wc_customers_hidden_forms()
    {
        $post_url = esc_url($this->get_wc_customers_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-customers-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_wc_customers_bulk" />';
        wp_nonce_field('cbdc_delete_wc_customers_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-customers-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_wc_customer_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function enqueue_wc_customers_inline_script()
    {
        if (wp_script_is('cbdc-wc-customers-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-wc-customers-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-wc-customers-screen');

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
        var screen = document.querySelector(".cbdc-wc-customers-screen");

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

        var checkAll = document.getElementById("cbdc-bulk-check-all-wc-customers");
        var deleteButton = document.getElementById("cbdc-bulk-delete-selected-wc-customers");
        var counter = document.getElementById("cbdc-bulk-selected-wc-customers-count");

        function items() {
            return document.querySelectorAll(".cbdc-bulk-check-item-wc-customers");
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
            if (event.target && event.target.classList && event.target.classList.contains("cbdc-bulk-check-item-wc-customers")) {
                refresh();
            }
        });

        refresh();

        var siteFilter = document.getElementById("cbdc-site-filter-wc-customers");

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

        wp_add_inline_script('cbdc-wc-customers-screen', $script);
    }

    protected function parse_wc_customers_items(array $raw)
    {
        $items = [];

        foreach ($raw as $value) {
            $parts = explode('|', (string) $value, 3);

            if (count($parts) < 3) {
                continue;
            }

            $items[] = [
                'site_id' => absint($parts[0]),
                'group' => sanitize_key($parts[1]),
                'id' => absint($parts[2]),
            ];
        }

        return $items;
    }

    protected function redirect_wc_customers_result($notice)
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'wc-customers'];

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

    public function handle_delete_wc_customers_bulk()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_customers_bulk', 'cbdc_nonce_bulk');

        cbdc_wc_reset_state();

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (0 === strpos($bulk_action, 'delete_group_')) {
            $group_key = substr($bulk_action, strlen('delete_group_'));
            $deleted = cbdc_wcc_delete_group($group_key, 'all');
            $this->flush_all_caches();

            $this->redirect_wc_customers_result($deleted > 0 ? 'wc_customers_deleted' : 'nothing_to_delete');
        }

        if ('delete_selected' !== $bulk_action) {
            $this->redirect_wc_customers_result('invalid_request');
        }

        $items = $this->parse_wc_customers_items($this->sanitize_items_post());

        if (empty($items)) {
            $this->redirect_wc_customers_result('invalid_request');
        }

        $deleted = cbdc_wcc_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_customers_result($deleted > 0 ? 'wc_customers_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_wc_customer_single()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_customer_single', 'cbdc_nonce');

        cbdc_wc_reset_state();

        $raw = isset($_POST['item']) ? sanitize_text_field(wp_unslash($_POST['item'])) : '';
        $items = $this->parse_wc_customers_items([$raw]);

        if (empty($items)) {
            $this->redirect_wc_customers_result('invalid_request');
        }

        $deleted = cbdc_wcc_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_customers_result($deleted > 0 ? 'wc_customers_deleted' : 'nothing_to_delete');
    }
}
