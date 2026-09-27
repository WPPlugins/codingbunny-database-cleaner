<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WCCP_PER_PAGE_DEFAULT') || define('CBDC_WCCP_PER_PAGE_DEFAULT', 50);
defined('CBDC_WCCP_DELETE_BATCH') || define('CBDC_WCCP_DELETE_BATCH', 50);
defined('CBDC_WCCP_UNUSED_DAYS') || define('CBDC_WCCP_UNUSED_DAYS', 90);

function cbdc_wccp_available()
{
    return function_exists('cbdc_wc_section_available') && cbdc_wc_section_available();
}

function cbdc_wccp_retention_days()
{
    return max(1, (int) apply_filters('cbdc_wccp_retention_days', cbdc_wc_min_order_age_days()));
}

function cbdc_wccp_unused_days()
{
    return max(1, (int) apply_filters('cbdc_wccp_unused_days', CBDC_WCCP_UNUSED_DAYS));
}

function cbdc_wccp_cutoff_timestamp()
{
    return time() - cbdc_wccp_retention_days() * DAY_IN_SECONDS;
}

function cbdc_wccp_local_cutoff()
{
    $timestamp = cbdc_wccp_cutoff_timestamp();

    return function_exists('wp_date') ? (string) wp_date('Y-m-d H:i:s', $timestamp) : gmdate('Y-m-d H:i:s', $timestamp);
}

function cbdc_wccp_quote_date($value)
{
    return "'" . preg_replace('/[^0-9: \-]/', '', (string) $value) . "'";
}

function cbdc_wccp_meta_number($key)
{
    return '(SELECT MAX(cbdc_m.meta_value + 0) FROM {postmeta} cbdc_m WHERE cbdc_m.post_id = p.ID AND cbdc_m.meta_key = \'' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $key) . '\')';
}

function cbdc_wccp_expired_condition()
{
    return 'EXISTS (SELECT 1 FROM {postmeta} cbdc_e WHERE cbdc_e.post_id = p.ID AND cbdc_e.meta_key = \'date_expires\' AND cbdc_e.meta_value + 0 > 0 AND cbdc_e.meta_value + 0 < ' . (int) cbdc_wccp_cutoff_timestamp() . ')';
}

function cbdc_wccp_coupon_group($label, $where, $date, $date_type)
{
    return [
        'label' => $label,
        'kind' => 'coupon',
        'from' => '{posts} p',
        'where' => 'p.post_type = \'shop_coupon\' AND ' . $where,
        'id' => 'p.ID',
        'name' => 'p.post_title',
        'size' => 'LENGTH(p.post_title) + LENGTH(p.post_excerpt) + (SELECT COALESCE(SUM(LENGTH(cbdc_s.meta_key) + LENGTH(cbdc_s.meta_value)), 0) FROM {postmeta} cbdc_s WHERE cbdc_s.post_id = p.ID)',
        'date' => $date,
        'date_type' => $date_type,
        'search' => 'p.post_title',
        'post_types' => ['shop_coupon'],
    ];
}

function cbdc_wccp_groups()
{
    if (!cbdc_wccp_available()) {
        return [];
    }

    $live = 'p.post_status NOT IN (\'trash\', \'auto-draft\')';

    $groups = [
        'expired' => cbdc_wccp_coupon_group(
            __('Expired coupons', 'codingbunny-database-cleaner'),
            $live . ' AND ' . cbdc_wccp_expired_condition(),
            cbdc_wccp_meta_number('date_expires'),
            'timestamp'
        ),
        'unused' => cbdc_wccp_coupon_group(
            __('Unused coupons', 'codingbunny-database-cleaner'),
            'p.post_status = \'publish\' AND COALESCE(' . cbdc_wccp_meta_number('usage_count') . ', 0) = 0 AND p.post_date_gmt < ' . cbdc_wccp_quote_date(gmdate('Y-m-d H:i:s', time() - cbdc_wccp_unused_days() * DAY_IN_SECONDS)) . ' AND NOT ' . cbdc_wccp_expired_condition(),
            'p.post_date',
            'local'
        ),
        'trashed' => cbdc_wccp_coupon_group(
            __('Trashed coupons', 'codingbunny-database-cleaner'),
            'p.post_status = \'trash\'',
            'p.post_modified',
            'local'
        ),
    ];

    if (function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode()) {
        $groups = [
            'leftover_coupons' => cbdc_wccp_coupon_group(
                __('Coupons left by WooCommerce', 'codingbunny-database-cleaner'),
                $live,
                'p.post_modified',
                'local'
            ),
            'trashed' => $groups['trashed'],
        ];
    }

    return (array) apply_filters('cbdc_wccp_groups', $groups);
}

function cbdc_wccp_exclude_from_posts($types)
{
    $types = (array) $types;

    if (cbdc_wccp_available() && !in_array('shop_coupon', $types, true)) {
        $types[] = 'shop_coupon';
    }

    return $types;
}
add_filter('cbdc_posts_excluded_post_types', 'cbdc_wccp_exclude_from_posts');

function cbdc_wccp_group_keys()
{
    return array_keys(cbdc_wccp_groups());
}

function cbdc_wccp_group($key)
{
    $groups = cbdc_wccp_groups();
    $key = (string) $key;

    return isset($groups[$key]) ? $groups[$key] : null;
}

function cbdc_wccp_deletable_groups()
{
    return (array) apply_filters('cbdc_wccp_deletable_groups', cbdc_wccp_group_keys());
}

function cbdc_wccp_group_is_deletable($key)
{
    return in_array((string) $key, cbdc_wccp_deletable_groups(), true);
}

function cbdc_wccp_shared_groups()
{
    return (array) apply_filters('cbdc_wccp_shared_groups', []);
}

function cbdc_wccp_review_groups()
{
    return (array) apply_filters('cbdc_wccp_review_groups', array_values(array_intersect(['expired', 'unused'], cbdc_wccp_group_keys())));
}

function cbdc_wccp_group_is_shared($key)
{
    return in_array((string) $key, cbdc_wccp_shared_groups(), true);
}

function cbdc_wccp_group_is_review($key)
{
    return in_array((string) $key, cbdc_wccp_review_groups(), true);
}

function cbdc_wccp_summary_groups()
{
    return array_values(array_diff(cbdc_wccp_deletable_groups(), cbdc_wccp_shared_groups(), cbdc_wccp_review_groups()));
}

function cbdc_wccp_schedulable_groups()
{
    return array_values(array_diff(cbdc_wccp_deletable_groups(), cbdc_wccp_shared_groups()));
}

function cbdc_wccp_table_tokens()
{
    global $wpdb;

    $tokens = [
        '{posts}' => $wpdb->posts,
        '{postmeta}' => $wpdb->postmeta,
    ];

    foreach (array_keys(cbdc_wc_table_map()) as $key) {
        $tokens['{' . $key . '}'] = cbdc_wc_table($key);
    }

    return $tokens;
}

function cbdc_wccp_resolve_tables($sql)
{
    $tokens = cbdc_wccp_table_tokens();

    return str_replace(array_keys($tokens), array_values($tokens), (string) $sql);
}

function cbdc_wccp_group_sql($group)
{
    return [
        'from' => cbdc_wccp_resolve_tables($group['from']),
        'where' => cbdc_wccp_resolve_tables($group['where']),
        'size' => empty($group['size']) ? '' : cbdc_wccp_resolve_tables($group['size']),
        'date' => empty($group['date']) ? '' : cbdc_wccp_resolve_tables($group['date']),
    ];
}

function cbdc_wccp_group_available($group_key)
{
    $group = cbdc_wccp_group($group_key);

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

function cbdc_wccp_search_where($group, $search)
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search || empty($group['search'])) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => ' AND ' . $group['search'] . ' LIKE %s', 'params' => ['%' . $wpdb->esc_like($search) . '%']];
}

function cbdc_wccp_count_group($group_key, $site_id, $search = '')
{
    $suffix = 'q_count_' . sanitize_key($group_key) . '_' . (int) $site_id . '_' . md5((string) $search);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wccp_group($group_key);
    $count = 0;

    if ($group && cbdc_wccp_group_available($group_key)) {
        $sql_parts = cbdc_wccp_group_sql($group);
        $extra = cbdc_wccp_search_where($group, $search);
        $sql = 'SELECT COUNT(*) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'] . $extra['sql'];
        $count = (int) (empty($extra['params'])
            ? $wpdb->get_var($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            : $wpdb->get_var($wpdb->prepare($sql, $extra['params']))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wccp_bytes_group($group_key, $site_id)
{
    $suffix = 'q_bytes_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wccp_group($group_key);
    $bytes = 0;

    if ($group && !empty($group['size']) && cbdc_wccp_group_available($group_key)) {
        $sql_parts = cbdc_wccp_group_sql($group);
        $sql = 'SELECT COALESCE(SUM(' . $sql_parts['size'] . '), 0) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'];
        $bytes = (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wccp_order_by($group, $size_sql, $orderby, $order)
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

function cbdc_wccp_row_timestamp($value, $type)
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

function cbdc_wccp_fetch_page($group_key, $site_id, $per_page, $offset, $orderby = 'date', $order = 'asc', $search = '')
{
    global $wpdb;

    $per_page = max(1, (int) $per_page);
    $offset = max(0, (int) $offset);

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wccp_group($group_key);
    $rows = [];

    if ($group && cbdc_wccp_group_available($group_key)) {
        $sql_parts = cbdc_wccp_group_sql($group);
        $extra = cbdc_wccp_search_where($group, $search);

        $select = [$group['id'] . ' AS cbdc_id', $group['name'] . ' AS cbdc_name'];
        $select[] = ('' === $sql_parts['size'] ? '0' : $sql_parts['size']) . ' AS cbdc_size';
        $select[] = ('' === $sql_parts['date'] ? 'NULL' : $sql_parts['date']) . ' AS cbdc_date';

        $sql =
            'SELECT ' . implode(', ', $select) .
            ' FROM ' . $sql_parts['from'] .
            ' WHERE ' . $sql_parts['where'] . $extra['sql'] .
            cbdc_wccp_order_by(array_merge($group, ['date' => $sql_parts['date']]), $sql_parts['size'], $orderby, $order) .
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
                'timestamp' => cbdc_wccp_row_timestamp($row['cbdc_date'], $date_type),
                'site_id' => (int) get_current_blog_id(),
            ];
        }
    }

    cbdc_wc_restore($switched);

    return $rows;
}

function cbdc_wccp_filter_ids($group_key, array $ids)
{
    $group = cbdc_wccp_group($group_key);

    if (!$group || empty($ids) || !cbdc_wccp_group_available($group_key)) {
        return [];
    }

    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $sql_parts = cbdc_wccp_group_sql($group);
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

function cbdc_wccp_delete_ids($group_key, array $ids)
{
    $group = cbdc_wccp_group($group_key);

    if (!$group || !cbdc_wccp_group_is_deletable($group_key)) {
        return 0;
    }

    $valid = cbdc_wccp_filter_ids($group_key, $ids);

    if (empty($valid)) {
        return 0;
    }

    if ('coupon' !== $group['kind']) {
        return 0;
    }

    return cbdc_wc_delete_posts($valid, (array) (isset($group['post_types']) ? $group['post_types'] : ['shop_coupon']));
}

function cbdc_wccp_delete_group($group_key, $site_id_filter = 'all')
{
    if (!cbdc_wccp_group_is_deletable($group_key)) {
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
                return array_values(array_unique(array_column(cbdc_wccp_fetch_page($group_key, get_current_blog_id(), $take, 0, 'id', 'asc', ''), 'id')));
            },
            static function ($ids) use ($group_key) {
                return cbdc_wccp_delete_ids($group_key, $ids);
            },
            CBDC_WCCP_DELETE_BATCH,
            $budget - $deleted
        );

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
        cbdc_wc_log(sprintf('deleted %d coupons for group %s', $deleted, $group_key));
    }

    return $deleted;
}

function cbdc_wccp_delete_items(array $items)
{
    $by_site = [];

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['group'])) {
            continue;
        }

        if (!cbdc_wccp_group_is_deletable($item['group'])) {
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
            $deleted += cbdc_wccp_delete_ids($group_key, $ids);
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
    }

    return $deleted;
}

function cbdc_wccp_preview_target($row)
{
    if (!is_array($row) || empty($row['kind']) || 'coupon' !== $row['kind']) {
        return null;
    }

    $key = (string) $row['name'];

    if ('' === $key) {
        $key = sprintf('#%d', (int) $row['id']);
    }

    return ['entity' => 'wccp_coupon', 'key' => $key, 'id' => (int) $row['id']];
}

function cbdc_wccp_preview_coupon($id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT ID, post_title, post_excerpt, post_status, post_type, post_modified FROM ' . $wpdb->posts . ' WHERE ID = %d', (int) $id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows) || 'shop_coupon' !== (string) $rows[0]['post_type']) {
        return false;
    }

    $settings = [];
    $keys = ['discount_type', 'coupon_amount', 'date_expires', 'usage_count', 'usage_limit', 'usage_limit_per_user', 'free_shipping', 'minimum_amount', 'maximum_amount', 'customer_email'];

    foreach ($keys as $key) {
        $value = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM ' . $wpdb->postmeta . ' WHERE post_id = %d AND meta_key = %s', (int) $id, $key)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (null === $value || '' === (string) $value) {
            continue;
        }

        if ('date_expires' === $key && (int) $value > 0) {
            $settings[$key] = function_exists('wp_date') ? (string) wp_date('Y-m-d H:i', (int) $value) : gmdate('Y-m-d H:i', (int) $value) . ' GMT';
            continue;
        }

        $settings[$key] = maybe_unserialize($value);
    }

    $used_by = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $wpdb->postmeta . ' WHERE post_id = %d AND meta_key = %s', (int) $id, '_used_by')); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return [
        'code' => (string) $rows[0]['post_title'],
        'description' => (string) $rows[0]['post_excerpt'],
        'status' => (string) $rows[0]['post_status'],
        'modified' => (string) $rows[0]['post_modified'],
        'settings' => $settings,
        'usage_records' => $used_by,
    ];
}

function cbdc_wccp_preview_resolve_value($value, $entity, $key, $id)
{
    if ('wccp_coupon' === $entity) {
        return cbdc_wccp_preview_coupon($id);
    }

    return $value;
}
add_filter('cbdc_preview_resolve_value', 'cbdc_wccp_preview_resolve_value', 10, 4);

function cbdc_wccp_tab_counts($site_id_filter = 'all', $search = '')
{
    $counts = [];

    foreach (cbdc_wccp_group_keys() as $group_key) {
        $counts[$group_key] = 0;
    }

    $counts['all'] = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (array_keys($counts) as $group_key) {
            if ('all' !== $group_key) {
                $counts[$group_key] += cbdc_wccp_count_group($group_key, $site_id, $search);
            }
        }
    }

    foreach (cbdc_wccp_group_keys() as $group_key) {
        $counts['all'] += $counts[$group_key];
    }

    return $counts;
}

function cbdc_wccp_cleanup_summary($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        $switched = cbdc_wc_switch($site_id);
        $groups = cbdc_wccp_summary_groups();
        cbdc_wc_restore($switched);

        foreach ($groups as $group_key) {
            $count += cbdc_wccp_count_group($group_key, $site_id, '');
            $bytes += cbdc_wccp_bytes_group($group_key, $site_id);
        }
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_wc_coupons_summary()
{
    $summary = cbdc_wccp_cleanup_summary('all');
    $counts = cbdc_wccp_tab_counts('all', '');

    return [
        'total' => (int) $counts['all'],
        'count' => (int) $summary['count'],
        'bytes' => (int) $summary['bytes'],
        'expired' => (int) ($counts['expired'] ?? 0),
    ];
}

trait CBDC_Admin_WC_Coupons
{
    protected function get_wc_coupons_tab_counts($site_id_filter = 'all', $search = '')
    {
        return cbdc_wccp_tab_counts($site_id_filter, $search);
    }

    protected function resolve_wc_coupons_filter($filter)
    {
        $filter = sanitize_key((string) $filter);
        $allowed = array_merge(['all'], cbdc_wccp_group_keys());

        return in_array($filter, $allowed, true) ? $filter : 'all';
    }

    protected function get_wc_coupons_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $groups = 'all' === $filter ? cbdc_wccp_group_keys() : [$filter];
        $rows = [];
        $remaining = $offset;

        foreach ($site_ids as $site_id) {
            foreach ($groups as $group_key) {
                if (count($rows) >= $per_page) {
                    break 2;
                }

                $count = cbdc_wccp_count_group($group_key, $site_id, $search);

                if ($count <= 0) {
                    continue;
                }

                if ($remaining >= $count) {
                    $remaining -= $count;
                    continue;
                }

                $need = $per_page - count($rows);

                foreach (cbdc_wccp_fetch_page($group_key, $site_id, $need, $remaining, $orderby, $order, $search) as $row) {
                    $rows[] = $row;
                }

                $remaining = 0;
            }
        }

        return $rows;
    }

    protected function get_wc_coupons_site_filter_options()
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

    public function render_wc_coupons_page($orderby = '', $order = '', $paged = 1, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        echo '<div class="cbdc-wc-coupons-screen">';

        if (!cbdc_wccp_available()) {
            $this->render_wc_coupons_missing_notice();
            echo '</div>';

            return;
        }

        $filter = $this->resolve_wc_coupons_filter($status);
        $orderby = in_array($orderby, ['name', 'size', 'date'], true) ? $orderby : 'date';
        $order = 'desc' === strtolower((string) $order) ? 'desc' : 'asc';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_wccp_per_page', CBDC_WCCP_PER_PAGE_DEFAULT));

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_opts = $this->get_wc_coupons_site_filter_options();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $counts = $this->get_wc_coupons_tab_counts($site_id_filter, $search);
        $total = 'all' === $filter ? (int) $counts['all'] : (int) ($counts[$filter] ?? 0);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $site_ids = cbdc_wc_store_site_ids($site_id_filter);
        $rows = $this->get_wc_coupons_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $this->enqueue_wc_coupons_inline_script();
        $this->print_wc_coupons_about();
        cbdc_wc_render_residue_notice();
        $this->render_tab_summary_notice('wc-coupons');

        $this->print_wc_coupons_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter);
        $this->print_wc_coupons_actions($counts, $filter);
        $this->print_wc_coupons_table($rows, $orderby, $order, $filter);
        $this->print_pagination($paged, $pages, 'wc-coupons', $orderby, $order, $filter);
        $this->print_wc_coupons_hidden_forms();

        echo '</div>';
    }

    protected function print_wc_coupons_about()
    {
        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About WooCommerce Coupons', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is cleaned here?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every coupon is stored as a post with its settings in the post meta, and each use adds another usage record to it. Seasonal and one-off codes stay in the database long after they stopped working, and coupons given to many customers can carry thousands of usage records.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Groups in this tab', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Expired coupons', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('coupons whose expiry date passed a while ago.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Unused coupons', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('published coupons that were never used and were created a while ago.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Trashed coupons', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('coupons moved to the trash. They are managed only in this tab and are left out of the Posts tab.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How safe is it?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Only trashed coupons are cleaned automatically. Expired and unused coupons may still be useful, for example to reactivate a seasonal code, so they are listed for you to review and are never removed automatically. Orders that used a deleted coupon keep the code and the discount they received.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
    }

    protected function render_wc_coupons_missing_notice()
    {
        echo '<div class="cbdc-ai-insight cbdc-ai-insight--info">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . esc_html__('No WooCommerce data was found on this site, so there is nothing to clean up here.', 'codingbunny-database-cleaner') . '</p>';
        echo '</div>';
    }

    protected function print_wc_coupons_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter)
    {
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'wc-coupons',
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
                'tab' => 'wc-coupons',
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

        foreach (cbdc_wccp_groups() as $group_key => $group) {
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
            echo '<select id="cbdc-site-filter-wc-coupons" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';

            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }

            echo '</select>';
            echo '</label>';
        }

        if (function_exists('cbdc_auto_clean_render_select') && !empty(cbdc_wccp_summary_groups())) {
            echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span title="' . esc_attr__('Deletes trashed coupons. Expired and unused coupons are never removed automatically.', 'codingbunny-database-cleaner') . '">' .
                esc_html__('Auto Clean', 'codingbunny-database-cleaner') .
                '</span>';
            cbdc_auto_clean_render_select('wc-coupons');
            echo '</label>';
            echo '</div>';
        }

        echo '</div>';
    }

    protected function print_wc_coupons_actions($counts, $filter)
    {
        $post_url = esc_url($this->get_wc_coupons_admin_post_url());

        echo '<div class="cbdc-actions-group" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-wc-coupons" form="cbdc-form-wc-coupons-bulk" name="cbdc-bulk-action" value="delete_selected" formaction="%1$s" class="button button-small button-link-delete" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s<span id="cbdc-bulk-selected-wc-coupons-count" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span></button>',
            $post_url,
            esc_attr__('Delete the selected entries? This cannot be undone.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected', 'codingbunny-database-cleaner')
        );

        foreach (cbdc_wccp_deletable_groups() as $group_key) {
            $group = cbdc_wccp_group($group_key);
            $count = (int) ($counts[$group_key] ?? 0);

            if (!$group || ($count <= 0 && $filter !== $group_key)) {
                continue;
            }

            printf(
                '<button type="submit" form="cbdc-form-wc-coupons-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small button-link-delete"%3$s%4$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %5$s</button>',
                esc_attr('delete_group_' . $group_key),
                $post_url,
                $count > 0 ? '' : ' disabled',
                $count > 0 ? ' data-cbdc-confirm="' . esc_attr($this->get_wc_coupons_group_confirm($group)) . '"' : '',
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

    protected function get_wc_coupons_group_confirm($group)
    {
        if ('coupon' === $group['kind']) {
            return sprintf(
                /* translators: %s: name of the group of coupons being deleted. */
                __('Permanently delete every coupon in "%s"? Orders that used them keep the code and the discount. This cannot be undone.', 'codingbunny-database-cleaner'),
                $group['label']
            );
        }

        return sprintf(
            /* translators: %s: name of the group being cleared. */
            __('Delete everything in "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
            $group['label']
        );
    }

    protected function print_wc_coupons_table($rows, $orderby, $order, $filter)
    {
        $groups = cbdc_wccp_groups();

        echo '<table class="widefat cbdc-table"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-wc-coupons');
        $this->print_sortable_header('name', __('Name', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-coupons', $filter);
        echo '<th>' . esc_html__('Group', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('size', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-coupons', $filter);
        $this->print_sortable_header('date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-coupons', $filter);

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
            $deletable = cbdc_wccp_group_is_deletable($row['group']);
            $value = $row['site_id'] . '|' . $row['group'] . '|' . $row['id'];
            $name = '' !== $row['name'] ? $row['name'] : sprintf('#%d', (int) $row['id']);

            echo '<tr>';

            echo '<td style="text-align:center;">';

            if ($deletable) {
                printf(
                    '<input type="checkbox" class="cbdc-bulk-check-item-wc-coupons" name="items[]" value="%s" form="cbdc-form-wc-coupons-bulk" aria-label="%s" />',
                    esc_attr($value),
                    esc_attr__('Select entry', 'codingbunny-database-cleaner')
                );
            }

            echo '</td>';

            echo '<td class="cbdc-mono">';
            $this->print_wc_coupons_name_cell($row, $name);
            echo '</td>';
            echo '<td>' . esc_html($group ? $group['label'] : $row['group']) . '</td>';
            echo '<td>' . esc_html($row['size_bytes'] > 0 ? cbdc_format_size($row['size_bytes']) : '—') . '</td>';
            echo '<td>' . esc_html($this->format_wc_coupons_timestamp((int) $row['timestamp'])) . '</td>';

            if (is_multisite()) {
                echo '<td>' . esc_html(number_format_i18n((int) $row['site_id'])) . '</td>';
            }

            echo '<td><div class="cbdc-actions-group">';

            if ($deletable) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-coupons-single" formaction="%1$s" name="item" value="%2$s" class="button button-small button-link-delete" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_coupons_admin_post_url('cbdc_delete_wc_coupon_single')),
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

    protected function print_wc_coupons_name_cell($row, $name)
    {
        $label = $this->shorten_wc_coupons_name($name);
        $preview = cbdc_wccp_preview_target($row);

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

    protected function format_wc_coupons_timestamp($timestamp)
    {
        if ($timestamp <= 0) {
            return '—';
        }

        $format = get_option('date_format') . ' ' . get_option('time_format');

        return function_exists('wp_date') ? (string) wp_date($format, $timestamp) : gmdate($format, $timestamp);
    }

    protected function shorten_wc_coupons_name($name)
    {
        $name = (string) $name;

        if (mb_strlen($name) <= 64) {
            return $name;
        }

        return mb_substr($name, 0, 61) . '…';
    }

    protected function get_wc_coupons_admin_post_url($action = 'cbdc_delete_wc_coupons_bulk')
    {
        return add_query_arg('action', sanitize_key($action), admin_url('admin-post.php'));
    }

    protected function print_wc_coupons_hidden_forms()
    {
        $post_url = esc_url($this->get_wc_coupons_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-coupons-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_wc_coupons_bulk" />';
        wp_nonce_field('cbdc_delete_wc_coupons_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-coupons-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_wc_coupon_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function enqueue_wc_coupons_inline_script()
    {
        if (wp_script_is('cbdc-wc-coupons-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-wc-coupons-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-wc-coupons-screen');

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
        var screen = document.querySelector(".cbdc-wc-coupons-screen");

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

        var checkAll = document.getElementById("cbdc-bulk-check-all-wc-coupons");
        var deleteButton = document.getElementById("cbdc-bulk-delete-selected-wc-coupons");
        var counter = document.getElementById("cbdc-bulk-selected-wc-coupons-count");

        function items() {
            return document.querySelectorAll(".cbdc-bulk-check-item-wc-coupons");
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
            if (event.target && event.target.classList && event.target.classList.contains("cbdc-bulk-check-item-wc-coupons")) {
                refresh();
            }
        });

        refresh();

        var siteFilter = document.getElementById("cbdc-site-filter-wc-coupons");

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

        wp_add_inline_script('cbdc-wc-coupons-screen', $script);
    }

    protected function parse_wc_coupons_items(array $raw)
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

    protected function redirect_wc_coupons_result($notice)
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'wc-coupons'];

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

    public function handle_delete_wc_coupons_bulk()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_coupons_bulk', 'cbdc_nonce_bulk');

        cbdc_wc_reset_state();

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (0 === strpos($bulk_action, 'delete_group_')) {
            $group_key = substr($bulk_action, strlen('delete_group_'));
            $deleted = cbdc_wccp_delete_group($group_key, 'all');
            $this->flush_all_caches();

            $this->redirect_wc_coupons_result($deleted > 0 ? 'wc_coupons_deleted' : 'nothing_to_delete');
        }

        if ('delete_selected' !== $bulk_action) {
            $this->redirect_wc_coupons_result('invalid_request');
        }

        $items = $this->parse_wc_coupons_items($this->sanitize_items_post());

        if (empty($items)) {
            $this->redirect_wc_coupons_result('invalid_request');
        }

        $deleted = cbdc_wccp_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_coupons_result($deleted > 0 ? 'wc_coupons_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_wc_coupon_single()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_coupon_single', 'cbdc_nonce');

        cbdc_wc_reset_state();

        $raw = isset($_POST['item']) ? sanitize_text_field(wp_unslash($_POST['item'])) : '';
        $items = $this->parse_wc_coupons_items([$raw]);

        if (empty($items)) {
            $this->redirect_wc_coupons_result('invalid_request');
        }

        $deleted = cbdc_wccp_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_coupons_result($deleted > 0 ? 'wc_coupons_deleted' : 'nothing_to_delete');
    }
}
