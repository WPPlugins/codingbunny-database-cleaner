<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_WCO_PER_PAGE_DEFAULT') || define('CBDC_WCO_PER_PAGE_DEFAULT', 50);
defined('CBDC_WCO_DELETE_BATCH') || define('CBDC_WCO_DELETE_BATCH', 50);
defined('CBDC_WCO_PREVIEW_ROWS') || define('CBDC_WCO_PREVIEW_ROWS', 20);
defined('CBDC_WCO_DRAFT_AGE_DAYS') || define('CBDC_WCO_DRAFT_AGE_DAYS', 1);

function cbdc_wco_available()
{
    return function_exists('cbdc_wc_section_available') && cbdc_wc_section_available();
}

function cbdc_wco_orders_in_hpos()
{
    return function_exists('cbdc_wc_hpos_enabled') && cbdc_wc_hpos_enabled();
}

function cbdc_wco_orders_in_posts()
{
    if (!cbdc_wco_orders_in_hpos()) {
        return true;
    }

    return function_exists('cbdc_wc_sync_enabled') && cbdc_wc_sync_enabled();
}

function cbdc_wco_quote_date($gmt)
{
    return "'" . preg_replace('/[^0-9: \-]/', '', (string) $gmt) . "'";
}

function cbdc_wco_table_name_exists($table)
{
    $table = (string) $table;

    if ('' === $table) {
        return false;
    }

    $suffix = 'o_table_' . md5($table);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (bool) $cached;
    }

    global $wpdb;

    $found = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $exists = $found === $table;

    cbdc_wc_cache_set($suffix, $exists ? 1 : 0, HOUR_IN_SECONDS);

    return $exists;
}

function cbdc_wco_row_length_for_key($table_key, $alias)
{
    if (!cbdc_wc_table_exists($table_key)) {
        return '0';
    }

    return cbdc_wco_row_length($alias, cbdc_wc_table($table_key));
}

function cbdc_wco_length_token($table_key, $alias)
{
    return '{len:' . sanitize_key((string) $table_key) . ':' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $alias) . '}';
}

function cbdc_wco_table_columns($table)
{
    static $memo = [];

    $table = (string) $table;

    if ('' === $table) {
        return [];
    }

    if (isset($memo[$table])) {
        return $memo[$table];
    }

    $suffix = 'o_cols_' . md5($table);
    $cached = cbdc_wc_cache_get($suffix);

    if (is_array($cached)) {
        return $memo[$table] = $cached;
    }

    if (!cbdc_wco_table_name_exists($table)) {
        return $memo[$table] = [];
    }

    global $wpdb;

    $columns = [];

    foreach ((array) $wpdb->get_col('SHOW COLUMNS FROM ' . cbdc_wc_quote_table($table)) as $column) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $column = (string) $column;

        if ('' !== $column && preg_match('/^[A-Za-z0-9_]+$/', $column)) {
            $columns[] = $column;
        }
    }

    if (!empty($columns)) {
        cbdc_wc_cache_set($suffix, $columns, HOUR_IN_SECONDS);
    }

    return $memo[$table] = $columns;
}

function cbdc_wco_row_length($alias, $table)
{
    $parts = [];

    foreach (cbdc_wco_table_columns($table) as $column) {
        $parts[] = 'LENGTH(COALESCE(CAST(' . $alias . '.`' . $column . '` AS CHAR), \'\'))';
    }

    return empty($parts) ? '0' : '(' . implode(' + ', $parts) . ')';
}

function cbdc_wco_meta_length($alias)
{
    return 'LENGTH(COALESCE(' . $alias . '.meta_key, \'\')) + LENGTH(COALESCE(' . $alias . '.meta_value, \'\'))';
}

function cbdc_wco_items_length($order_column)
{
    $parts = [];

    if (cbdc_wc_table_exists('order_items')) {
        $parts[] = '(SELECT COALESCE(SUM(' . cbdc_wco_row_length_for_key('order_items', 'cbdc_sz_oi') . '), 0) FROM {order_items} cbdc_sz_oi WHERE cbdc_sz_oi.order_id = ' . $order_column . ')';

        if (cbdc_wc_table_exists('order_itemmeta')) {
            $parts[] = '(SELECT COALESCE(SUM(' . cbdc_wco_meta_length('cbdc_sz_im') . '), 0) FROM {order_itemmeta} cbdc_sz_im INNER JOIN {order_items} cbdc_sz_ii ON cbdc_sz_ii.order_item_id = cbdc_sz_im.order_item_id WHERE cbdc_sz_ii.order_id = ' . $order_column . ')';
        }
    }

    return $parts;
}

function cbdc_wco_order_size($hpos)
{
    if ($hpos) {
        $parts = [cbdc_wco_row_length_for_key('orders', 'o')];

        if (cbdc_wc_table_exists('orders_meta')) {
            $parts[] = '(SELECT COALESCE(SUM(' . cbdc_wco_meta_length('cbdc_sz_om') . '), 0) FROM {orders_meta} cbdc_sz_om WHERE cbdc_sz_om.order_id = o.id)';
        }

        foreach (['order_addresses' => 'cbdc_sz_oa', 'order_operational_data' => 'cbdc_sz_od'] as $table_key => $alias) {
            if (cbdc_wc_table_exists($table_key)) {
                $parts[] = '(SELECT COALESCE(SUM(' . cbdc_wco_row_length_for_key($table_key, $alias) . '), 0) FROM {' . $table_key . '} ' . $alias . ' WHERE ' . $alias . '.order_id = o.id)';
            }
        }

        return implode(' + ', array_merge($parts, cbdc_wco_items_length('o.id')));
    }

    global $wpdb;

    $parts = [
        cbdc_wco_row_length('p', $wpdb->posts),
        '(SELECT COALESCE(SUM(' . cbdc_wco_meta_length('cbdc_sz_pm') . '), 0) FROM {postmeta} cbdc_sz_pm WHERE cbdc_sz_pm.post_id = p.ID)',
    ];

    return implode(' + ', array_merge($parts, cbdc_wco_items_length('p.ID')));
}

function cbdc_wco_order_group($label, $status, $retention_days)
{
    $cutoff = null === $retention_days ? '' : cbdc_wc_retention_cutoff($retention_days);

    if (cbdc_wco_orders_in_hpos()) {
        $where = 'o.type = \'shop_order\' AND o.status = \'' . $status . '\'';

        if ('' !== $cutoff) {
            $where .= ' AND o.date_updated_gmt < ' . cbdc_wco_quote_date($cutoff);
        }

        return [
            'label' => $label,
            'kind' => 'order',
            'from' => '{orders} o',
            'where' => $where,
            'id' => 'o.id',
            'name' => 'CONCAT(\'#\', o.id, \' \', COALESCE(o.billing_email, \'\'))',
            'date' => 'o.date_updated_gmt',
            'date_type' => 'gmt',
            'size' => '{order_size:hpos}',
            'search' => 'CONCAT(o.id, \' \', COALESCE(o.billing_email, \'\'))',
            'status' => $status,
            'tables' => ['orders'],
        ];
    }

    $where = 'p.post_type = \'shop_order\' AND p.post_status = \'' . $status . '\'';

    if ('' !== $cutoff) {
        $where .= ' AND p.post_modified_gmt < ' . cbdc_wco_quote_date($cutoff);
    }

    return [
        'label' => $label,
        'kind' => 'order',
        'from' => '{posts} p',
        'where' => $where,
        'id' => 'p.ID',
        'name' => 'CONCAT(\'#\', p.ID)',
        'date' => 'p.post_modified_gmt',
        'date_type' => 'gmt',
        'size' => '{order_size:posts}',
        'search' => 'CAST(p.ID AS CHAR)',
        'status' => $status,
    ];
}

function cbdc_wco_missing_order($column, $both_stores)
{
    $joins = [];
    $conditions = [];

    if (cbdc_wc_table_exists('orders')) {
        $joins[] = ' LEFT JOIN {orders} cbdc_wo ON cbdc_wo.id = ' . $column;
        $conditions[] = 'cbdc_wo.id IS NULL';
    }

    if ($both_stores || empty($joins)) {
        $joins[] = ' LEFT JOIN {posts} cbdc_po ON cbdc_po.ID = ' . $column;
        $conditions[] = 'cbdc_po.ID IS NULL';
    }

    return ['join' => implode('', $joins), 'where' => implode(' AND ', $conditions)];
}

function cbdc_wco_row_group($label, $table_key, $alias, $id_column, $order_column, $name, $extra = [])
{
    $both_stores = !in_array($table_key, ['orders_meta', 'order_addresses', 'order_operational_data'], true);
    $flag = $both_stores ? '1' : '0';
    $column = $alias . '.' . $order_column;

    return array_merge(
        [
            'label' => $label,
            'kind' => 'row',
            'size' => cbdc_wco_length_token($table_key, $alias),
            'from' => '{' . $table_key . '} ' . $alias . '{missing_join:' . $column . ':' . $flag . '}',
            'where' => '{missing_where:' . $column . ':' . $flag . '}',
            'id' => $alias . '.' . $id_column,
            'name' => $name,
            'table' => $table_key,
            'id_column' => $id_column,
            'tables' => $both_stores ? [$table_key] : [$table_key, 'orders'],
        ],
        $extra
    );
}

function cbdc_wco_order_notes_group()
{
    return [
        'label' => __('Order notes without an order', 'codingbunny-database-cleaner'),
        'kind' => 'note',
        'from' => '{comments} cn{missing_join:cn.comment_post_ID:1}',
        'where' => 'cn.comment_type = \'order_note\' AND {missing_where:cn.comment_post_ID:1}',
        'id' => 'cn.comment_ID',
        'name' => 'CONCAT(\'#\', cn.comment_post_ID, \' \', SUBSTRING(cn.comment_content, 1, 60))',
        'size' => 'LENGTH(cn.comment_content) + LENGTH(cn.comment_author) + (SELECT COALESCE(SUM(LENGTH(cbdc_ncm.meta_key) + LENGTH(cbdc_ncm.meta_value)), 0) FROM {commentmeta} cbdc_ncm WHERE cbdc_ncm.comment_id = cn.comment_ID)',
        'date' => 'cn.comment_date_gmt',
        'date_type' => 'gmt',
        'search' => 'cn.comment_content',
    ];
}

function cbdc_wco_delete_notes(array $comment_ids)
{
    if (empty($comment_ids) || !function_exists('wp_delete_comment')) {
        return 0;
    }

    $deleted = 0;

    foreach (array_values(array_unique(array_map('intval', $comment_ids))) as $comment_id) {
        if ($comment_id > 0 && wp_delete_comment($comment_id, true)) {
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_wco_preview_note($id)
{
    global $wpdb;

    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT comment_ID, comment_post_ID, comment_author, comment_date_gmt, comment_type, comment_content FROM ' . $wpdb->comments . ' WHERE comment_ID = %d', (int) $id), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows) || 'order_note' !== (string) $rows[0]['comment_type']) {
        return false;
    }

    return $rows[0];
}

function cbdc_wco_exclude_from_comments($types)
{
    $types = (array) $types;

    if (cbdc_wco_available() && !in_array('order_note', $types, true)) {
        $types[] = 'order_note';
    }

    return $types;
}
add_filter('cbdc_comments_excluded_types', 'cbdc_wco_exclude_from_comments');

function cbdc_wco_missing_user_group()
{
    $label = __('Orders with missing user', 'codingbunny-database-cleaner');

    if (cbdc_wco_orders_in_hpos()) {
        return [
            'label' => $label,
            'kind' => 'guest',
            'from' => '{orders} o LEFT JOIN {users} cbdc_u ON cbdc_u.ID = o.customer_id',
            'where' => 'o.type = \'shop_order\' AND o.customer_id > 0 AND cbdc_u.ID IS NULL',
            'id' => 'o.id',
            'name' => 'CONCAT(\'#\', o.id, \' \', COALESCE(o.billing_email, \'\'))',
            'date' => 'o.date_created_gmt',
            'date_type' => 'gmt',
            'search' => 'CONCAT(o.id, \' \', COALESCE(o.billing_email, \'\'))',
            'tables' => ['orders'],
        ];
    }

    return [
        'label' => $label,
        'kind' => 'guest',
        'from' => '{posts} p INNER JOIN {postmeta} cbdc_cu ON cbdc_cu.post_id = p.ID AND cbdc_cu.meta_key = \'_customer_user\' LEFT JOIN {users} cbdc_u ON cbdc_u.ID = cbdc_cu.meta_value + 0',
        'where' => 'p.post_type = \'shop_order\' AND cbdc_cu.meta_value + 0 > 0 AND cbdc_u.ID IS NULL',
        'id' => 'p.ID',
        'name' => 'CONCAT(\'#\', p.ID)',
        'date' => 'p.post_date_gmt',
        'date_type' => 'gmt',
        'search' => 'CAST(p.ID AS CHAR)',
    ];
}

function cbdc_wco_residue_mode()
{
    return function_exists('cbdc_wc_residue_mode') && cbdc_wc_residue_mode();
}

function cbdc_wco_order_post_types()
{
    return ['shop_order', 'shop_order_refund', 'shop_order_placehold'];
}

function cbdc_wco_leftover_hpos_group()
{
    return [
        'label' => __('Orders left by WooCommerce', 'codingbunny-database-cleaner'),
        'kind' => 'order',
        'from' => '{orders} o',
        'where' => 'o.status <> \'trash\'',
        'id' => 'o.id',
        'name' => 'CONCAT(\'#\', o.id, \' \', COALESCE(o.billing_email, \'\'))',
        'date' => 'o.date_created_gmt',
        'date_type' => 'gmt',
        'size' => '{order_size:hpos}',
        'search' => 'CONCAT(o.id, \' \', COALESCE(o.billing_email, \'\'))',
        'tables' => ['orders'],
    ];
}

function cbdc_wco_leftover_posts_group()
{
    $where = 'p.post_type IN (\'shop_order\', \'shop_order_refund\', \'shop_order_placehold\') AND p.post_status <> \'trash\' AND {missing_where:p.ID:0}';
    $from = '{posts} p{missing_join:p.ID:0}';

    return [
        'label' => __('Order posts left by WooCommerce', 'codingbunny-database-cleaner'),
        'kind' => 'order',
        'from' => $from,
        'where' => $where,
        'id' => 'p.ID',
        'name' => 'CONCAT(\'#\', p.ID, \' \', p.post_type)',
        'date' => 'p.post_date_gmt',
        'date_type' => 'gmt',
        'size' => '{order_size:posts}',
        'search' => 'CAST(p.ID AS CHAR)',
    ];
}

function cbdc_wco_order_status_raw($order_id)
{
    global $wpdb;

    $status = null;

    if (cbdc_wc_table_exists('orders')) {
        $status = $wpdb->get_var($wpdb->prepare('SELECT status FROM ' . cbdc_wc_quote_table(cbdc_wc_table('orders')) . ' WHERE id = %d', (int) $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    if (null === $status) {
        $types = cbdc_wco_order_post_types();
        $status = $wpdb->get_var($wpdb->prepare('SELECT post_status FROM ' . $wpdb->posts . ' WHERE ID = %d AND post_type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')', array_merge([(int) $order_id], $types))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    return null === $status ? null : (string) $status;
}

function cbdc_wco_delete_order_raw($order_id)
{
    global $wpdb;

    $order_id = (int) $order_id;
    $removed = 0;

    $child_tables = [
        'orders_meta' => 'order_id',
        'order_addresses' => 'order_id',
        'order_operational_data' => 'order_id',
        'order_stats' => 'order_id',
        'order_product_lookup' => 'order_id',
        'order_tax_lookup' => 'order_id',
        'order_coupon_lookup' => 'order_id',
    ];

    if (cbdc_wc_table_exists('order_items')) {
        $item_ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare('SELECT order_item_id FROM ' . cbdc_wc_quote_table(cbdc_wc_table('order_items')) . ' WHERE order_id = %d', $order_id))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (!empty($item_ids) && cbdc_wc_table_exists('order_itemmeta')) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . cbdc_wc_quote_table(cbdc_wc_table('order_itemmeta')) . ' WHERE order_item_id IN (' . implode(',', array_fill(0, count($item_ids), '%d')) . ')', $item_ids)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        $wpdb->query($wpdb->prepare('DELETE FROM ' . cbdc_wc_quote_table(cbdc_wc_table('order_items')) . ' WHERE order_id = %d', $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    foreach ($child_tables as $table_key => $column) {
        if (cbdc_wc_table_exists($table_key)) {
            $wpdb->query($wpdb->prepare('DELETE FROM ' . cbdc_wc_quote_table(cbdc_wc_table($table_key)) . ' WHERE `' . $column . '` = %d', $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    if (cbdc_wc_table_exists('orders')) {
        $removed += (int) $wpdb->query($wpdb->prepare('DELETE FROM ' . cbdc_wc_quote_table(cbdc_wc_table('orders')) . ' WHERE id = %d', $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    $note_ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare('SELECT comment_ID FROM ' . $wpdb->comments . ' WHERE comment_post_ID = %d AND comment_type = %s', $order_id, 'order_note'))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    foreach ($note_ids as $note_id) {
        wp_delete_comment($note_id, true);
    }

    $post_type = (string) $wpdb->get_var($wpdb->prepare('SELECT post_type FROM ' . $wpdb->posts . ' WHERE ID = %d', $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if (in_array($post_type, cbdc_wco_order_post_types(), true) && wp_delete_post($order_id, true)) {
        $removed++;
    }

    return $removed > 0;
}

function cbdc_wco_delete_orders_raw(array $order_ids)
{
    $protected_statuses = cbdc_wco_residue_mode() ? [] : ['wc-processing', 'wc-on-hold', 'wc-completed', 'wc-refunded', 'processing', 'on-hold', 'completed', 'refunded'];
    $deleted = 0;
    $skipped = 0;
    $protected = 0;

    foreach (array_values(array_unique(array_map('intval', $order_ids))) as $order_id) {
        $status = $order_id > 0 ? cbdc_wco_order_status_raw($order_id) : null;

        if (null === $status) {
            $skipped++;
            continue;
        }

        if (in_array($status, $protected_statuses, true)) {
            $protected++;
            continue;
        }

        if (cbdc_wco_delete_order_raw($order_id)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    if ($protected > 0) {
        cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + $protected);
    }

    return $deleted;
}

function cbdc_wco_convert_to_guest_raw(array $order_ids)
{
    global $wpdb;

    $converted = 0;

    foreach (array_values(array_unique(array_map('intval', $order_ids))) as $order_id) {
        if ($order_id <= 0) {
            continue;
        }

        $changed = 0;

        if (cbdc_wc_table_exists('orders')) {
            $changed += (int) $wpdb->query($wpdb->prepare('UPDATE ' . cbdc_wc_quote_table(cbdc_wc_table('orders')) . ' SET customer_id = 0 WHERE id = %d AND customer_id > 0', $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        $changed += (int) $wpdb->query($wpdb->prepare('UPDATE ' . $wpdb->postmeta . ' SET meta_value = %s WHERE post_id = %d AND meta_key = %s', '0', $order_id, '_customer_user')); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if ($changed > 0) {
            $converted++;
        }
    }

    return $converted;
}

function cbdc_wco_convert_to_guest(array $order_ids)
{
    if (empty($order_ids)) {
        return 0;
    }

    if (!function_exists('wc_get_order')) {
        return cbdc_wco_convert_to_guest_raw($order_ids);
    }

    $converted = 0;
    $skipped = 0;

    foreach (array_values(array_unique(array_map('intval', $order_ids))) as $order_id) {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;

        if (!$order || !method_exists($order, 'set_customer_id') || !method_exists($order, 'save')) {
            $skipped++;
            continue;
        }

        $order->set_customer_id(0);

        if ($order->save()) {
            $converted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    return $converted;
}

function cbdc_wco_group_converts($key)
{
    $group = cbdc_wco_group($key);

    return is_array($group) && 'guest' === $group['kind'];
}

function cbdc_wco_groups()
{
    if (!cbdc_wco_available()) {
        return [];
    }

    $retention = cbdc_wc_min_order_age_days();
    $draft_days = max(0, (int) apply_filters('cbdc_wco_draft_age_days', CBDC_WCO_DRAFT_AGE_DAYS));

    $groups = [
        'pending' => cbdc_wco_order_group(__('Pending orders', 'codingbunny-database-cleaner'), 'wc-pending', $retention),
        'checkout_draft' => cbdc_wco_order_group(__('Abandoned guest orders', 'codingbunny-database-cleaner'), 'wc-checkout-draft', $draft_days),
        'failed' => cbdc_wco_order_group(__('Failed orders', 'codingbunny-database-cleaner'), 'wc-failed', $retention),
        'cancelled' => cbdc_wco_order_group(__('Canceled orders', 'codingbunny-database-cleaner'), 'wc-cancelled', $retention),
        'trashed' => cbdc_wco_order_group(__('Trashed orders', 'codingbunny-database-cleaner'), 'trash', null),
        'order_items_orphan' => cbdc_wco_row_group(
            __('Orphaned order items', 'codingbunny-database-cleaner'),
            'order_items',
            'oi',
            'order_item_id',
            'order_id',
            'CONCAT(\'#\', oi.order_id, \' \', oi.order_item_name)',
            [
                'size' => cbdc_wco_length_token('order_items', 'oi') . ' + {itemmeta_sum:oi.order_item_id}',
                'search' => 'oi.order_item_name',
            ]
        ),
        'order_itemmeta_orphan' => [
            'label' => __('Orphaned order itemmeta', 'codingbunny-database-cleaner'),
            'kind' => 'row',
            'from' => '{order_itemmeta} im LEFT JOIN {order_items} oi ON oi.order_item_id = im.order_item_id',
            'where' => 'oi.order_item_id IS NULL',
            'id' => 'im.meta_id',
            'name' => 'im.meta_key',
            'size' => cbdc_wco_meta_length('im'),
            'search' => 'im.meta_key',
            'table' => 'order_itemmeta',
            'id_column' => 'meta_id',
            'tables' => ['order_itemmeta', 'order_items'],
        ],
        'addresses_orphan' => cbdc_wco_row_group(
            __('Orphaned addresses', 'codingbunny-database-cleaner'),
            'order_addresses',
            'oa',
            'id',
            'order_id',
            'CONCAT(\'#\', oa.order_id, \' \', oa.address_type)'
        ),
        'operational_orphan' => cbdc_wco_row_group(
            __('Orphaned operational data', 'codingbunny-database-cleaner'),
            'order_operational_data',
            'od',
            'id',
            'order_id',
            'CONCAT(\'#\', od.order_id)'
        ),
        'missing_user' => cbdc_wco_missing_user_group(),
    ];

    if (cbdc_wco_residue_mode()) {
        $residue = [];

        if (cbdc_wc_table_exists('orders')) {
            $residue['leftover_orders'] = cbdc_wco_leftover_hpos_group();
        }

        $residue['leftover_order_posts'] = cbdc_wco_leftover_posts_group();
        $residue['trashed'] = $groups['trashed'];

        foreach ($groups as $key => $group) {
            if ('row' === $group['kind'] || 'note' === $group['kind']) {
                $residue[$key] = $group;
            }
        }

        $groups = $residue;
    }

    return (array) apply_filters('cbdc_wco_groups', $groups);
}

function cbdc_wco_exclude_from_posts($types)
{
    $types = (array) $types;

    if (cbdc_wco_available()) {
        foreach (['shop_order', 'shop_order_placehold', 'shop_order_refund'] as $type) {
            if (!in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
    }

    return $types;
}
add_filter('cbdc_posts_excluded_post_types', 'cbdc_wco_exclude_from_posts');

function cbdc_wco_group_keys()
{
    return array_keys(cbdc_wco_groups());
}

function cbdc_wco_group($key)
{
    $groups = cbdc_wco_groups();
    $key = (string) $key;

    return isset($groups[$key]) ? $groups[$key] : null;
}

function cbdc_wco_deletable_groups()
{
    return (array) apply_filters('cbdc_wco_deletable_groups', cbdc_wco_group_keys());
}

function cbdc_wco_group_is_deletable($key)
{
    return in_array((string) $key, cbdc_wco_deletable_groups(), true);
}

function cbdc_wco_shared_groups()
{
    return (array) apply_filters('cbdc_wco_shared_groups', []);
}

function cbdc_wco_review_groups()
{
    return (array) apply_filters('cbdc_wco_review_groups', array_values(array_intersect(['failed', 'cancelled', 'pending', 'missing_user', 'leftover_orders', 'leftover_order_posts'], cbdc_wco_group_keys())));
}

function cbdc_wco_group_is_shared($key)
{
    return in_array((string) $key, cbdc_wco_shared_groups(), true);
}

function cbdc_wco_group_is_review($key)
{
    return in_array((string) $key, cbdc_wco_review_groups(), true);
}

function cbdc_wco_summary_groups()
{
    return array_values(array_diff(cbdc_wco_deletable_groups(), cbdc_wco_shared_groups(), cbdc_wco_review_groups()));
}

function cbdc_wco_schedulable_groups()
{
    return array_values(array_diff(cbdc_wco_deletable_groups(), cbdc_wco_shared_groups()));
}

function cbdc_wco_table_tokens()
{
    global $wpdb;

    $tokens = [
        '{posts}' => $wpdb->posts,
        '{postmeta}' => $wpdb->postmeta,
        '{users}' => $wpdb->users,
        '{comments}' => $wpdb->comments,
        '{commentmeta}' => $wpdb->commentmeta,
    ];

    foreach (array_keys(cbdc_wc_table_map()) as $key) {
        $tokens['{' . $key . '}'] = cbdc_wc_table($key);
    }

    return $tokens;
}

function cbdc_wco_resolve_fragments($sql)
{
    $sql = (string) $sql;

    if (false === strpos($sql, '{')) {
        return $sql;
    }

    $sql = preg_replace_callback('/\{len:([a-z0-9_]+):([A-Za-z0-9_]+)\}/', static function ($m) {
        return cbdc_wco_row_length_for_key($m[1], $m[2]);
    }, $sql);

    $sql = preg_replace_callback('/\{order_size:(hpos|posts)\}/', static function ($m) {
        return cbdc_wco_order_size('hpos' === $m[1]);
    }, $sql);

    $sql = preg_replace_callback('/\{itemmeta_sum:([A-Za-z0-9_.]+)\}/', static function ($m) {
        return cbdc_wco_itemmeta_sum($m[1]);
    }, $sql);

    $sql = preg_replace_callback('/\{missing_(join|where):([A-Za-z0-9_.]+):([01])\}/', static function ($m) {
        $missing = cbdc_wco_missing_order($m[2], '1' === $m[3]);

        return 'join' === $m[1] ? $missing['join'] : $missing['where'];
    }, $sql);

    return $sql;
}

function cbdc_wco_itemmeta_sum($column)
{
    if (!cbdc_wc_table_exists('order_itemmeta')) {
        return '0';
    }

    return '(SELECT COALESCE(SUM(' . cbdc_wco_meta_length('cbdc_sz_im') . '), 0) FROM {order_itemmeta} cbdc_sz_im WHERE cbdc_sz_im.order_item_id = ' . $column . ')';
}

function cbdc_wco_resolve_tables($sql)
{
    $tokens = cbdc_wco_table_tokens();

    return str_replace(array_keys($tokens), array_values($tokens), cbdc_wco_resolve_fragments($sql));
}

function cbdc_wco_group_available($group_key)
{
    $group = cbdc_wco_group($group_key);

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

function cbdc_wco_group_sql($group)
{
    return [
        'from' => cbdc_wco_resolve_tables($group['from']),
        'where' => cbdc_wco_resolve_tables($group['where']),
        'size' => empty($group['size']) ? '' : cbdc_wco_resolve_tables($group['size']),
    ];
}

function cbdc_wco_search_where($group, $search)
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);

    if ('' === $search || empty($group['search'])) {
        return ['sql' => '', 'params' => []];
    }

    return ['sql' => ' AND ' . $group['search'] . ' LIKE %s', 'params' => ['%' . $wpdb->esc_like($search) . '%']];
}

function cbdc_wco_count_group($group_key, $site_id, $search = '')
{
    $suffix = 'o_count_' . sanitize_key($group_key) . '_' . (int) $site_id . '_' . md5((string) $search);
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wco_group($group_key);
    $count = 0;

    if ($group && cbdc_wco_group_available($group_key)) {
        $extra = cbdc_wco_search_where($group, $search);
        $sql_parts = cbdc_wco_group_sql($group);
        $sql = 'SELECT COUNT(*) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'] . $extra['sql'];
        $count = (int) (empty($extra['params'])
            ? $wpdb->get_var($sql) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            : $wpdb->get_var($wpdb->prepare($sql, $extra['params']))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $count, CBDC_WC_COUNTS_CACHE_TTL);

    return $count;
}

function cbdc_wco_bytes_group($group_key, $site_id)
{
    $suffix = 'o_bytes_' . sanitize_key($group_key) . '_' . (int) $site_id;
    $cached = cbdc_wc_cache_get($suffix);

    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wco_group($group_key);
    $bytes = 0;

    if ($group && !empty($group['size']) && cbdc_wco_group_available($group_key)) {
        $sql_parts = cbdc_wco_group_sql($group);
        $sql = 'SELECT COALESCE(SUM(' . $sql_parts['size'] . '), 0) FROM ' . $sql_parts['from'] . ' WHERE ' . $sql_parts['where'];
        $bytes = (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    cbdc_wc_restore($switched);

    cbdc_wc_cache_set($suffix, $bytes, CBDC_WC_COUNTS_CACHE_TTL);

    return $bytes;
}

function cbdc_wco_order_by($group, $orderby, $order)
{
    $order = 'asc' === strtolower((string) $order) ? 'ASC' : 'DESC';

    if ('name' === $orderby) {
        return ' ORDER BY ' . $group['name'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('date' === $orderby && !empty($group['date'])) {
        return ' ORDER BY ' . $group['date'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    if ('size' === $orderby && !empty($group['size'])) {
        return ' ORDER BY ' . $group['size'] . ' ' . $order . ', ' . $group['id'] . ' ASC';
    }

    return ' ORDER BY ' . $group['id'] . ' ' . $order;
}

function cbdc_wco_row_timestamp($value, $type)
{
    if (null === $value || '' === (string) $value) {
        return 0;
    }

    if ('timestamp' === $type) {
        return max(0, (int) $value);
    }

    $value = (string) $value;

    if ('0000-00-00 00:00:00' === $value) {
        return 0;
    }

    $timestamp = strtotime($value . ' UTC');

    return false === $timestamp ? 0 : (int) $timestamp;
}

function cbdc_wco_fetch_page($group_key, $site_id, $per_page, $offset, $orderby = 'date', $order = 'asc', $search = '')
{
    global $wpdb;

    $per_page = max(1, (int) $per_page);
    $offset = max(0, (int) $offset);

    $switched = cbdc_wc_switch($site_id);
    $group = cbdc_wco_group($group_key);
    $rows = [];

    if ($group && cbdc_wco_group_available($group_key)) {
        $extra = cbdc_wco_search_where($group, $search);
        $sql_parts = cbdc_wco_group_sql($group);

        $select = [$group['id'] . ' AS cbdc_id', $group['name'] . ' AS cbdc_name'];
        $select[] = ('' === $sql_parts['size'] ? '0' : $sql_parts['size']) . ' AS cbdc_size';
        $select[] = (empty($group['date']) ? 'NULL' : $group['date']) . ' AS cbdc_date';

        $sql =
            'SELECT ' . implode(', ', $select) .
            ' FROM ' . $sql_parts['from'] .
            ' WHERE ' . $sql_parts['where'] . $extra['sql'] .
            cbdc_wco_order_by(array_merge($group, ['size' => $sql_parts['size']]), $orderby, $order) .
            ' LIMIT %d OFFSET %d';

        $params = array_merge($extra['params'], [$per_page, $offset]);
        $date_type = isset($group['date_type']) ? (string) $group['date_type'] : 'gmt';

        foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows[] = [
                'kind' => $group['kind'],
                'group' => $group_key,
                'id' => (int) $row['cbdc_id'],
                'name' => (string) $row['cbdc_name'],
                'size_bytes' => (int) $row['cbdc_size'],
                'timestamp' => cbdc_wco_row_timestamp($row['cbdc_date'], $date_type),
                'site_id' => (int) get_current_blog_id(),
            ];
        }
    }

    cbdc_wc_restore($switched);

    return $rows;
}

function cbdc_wco_filter_ids($group_key, array $ids)
{
    $group = cbdc_wco_group($group_key);

    if (!$group || empty($ids) || !cbdc_wco_group_available($group_key)) {
        return [];
    }

    global $wpdb;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $valid = [];

    foreach (array_chunk($ids, max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql_parts = cbdc_wco_group_sql($group);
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

function cbdc_wco_delete_orders(array $order_ids)
{
    if (empty($order_ids)) {
        return 0;
    }

    if (!function_exists('wc_get_order')) {
        return cbdc_wco_delete_orders_raw($order_ids);
    }

    $deleted = 0;
    $skipped = 0;
    $protected = 0;

    foreach (array_values(array_unique(array_map('intval', $order_ids))) as $order_id) {
        $order = $order_id > 0 ? wc_get_order($order_id) : false;

        if (!$order || !method_exists($order, 'delete')) {
            $skipped++;
            continue;
        }

        if (cbdc_wc_order_is_protected($order)) {
            $protected++;
            continue;
        }

        if ($order->delete(true)) {
            $deleted++;
            continue;
        }

        $skipped++;
    }

    if ($skipped > 0) {
        cbdc_wc_state('skipped', (int) cbdc_wc_state('skipped') + $skipped);
    }

    if ($protected > 0) {
        cbdc_wc_state('protected', (int) cbdc_wc_state('protected') + $protected);
    }

    return $deleted;
}

function cbdc_wco_delete_rows($group_key, array $ids)
{
    $group = cbdc_wco_group($group_key);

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
    $with_meta = 'order_items' === $group['table'] && cbdc_wc_table_exists('order_itemmeta');
    $meta_table = $with_meta ? cbdc_wc_quote_table(cbdc_wc_table('order_itemmeta')) : '';
    $deleted = 0;

    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), max(1, (int) CBDC_WC_LOOKUP_CHUNK)) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

        $affected = $wpdb->query(
            $wpdb->prepare('DELETE FROM ' . $table . ' WHERE `' . $column . '` IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_numeric($affected)) {
            $deleted += (int) $affected;
        }

        if ($with_meta) {
            $wpdb->query(
                $wpdb->prepare('DELETE FROM ' . $meta_table . ' WHERE order_item_id IN (' . $placeholders . ')', $chunk) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    return $deleted;
}

function cbdc_wco_delete_ids($group_key, array $ids)
{
    $group = cbdc_wco_group($group_key);

    if (!$group || !cbdc_wco_group_is_deletable($group_key)) {
        return 0;
    }

    $valid = cbdc_wco_filter_ids($group_key, $ids);

    if (empty($valid)) {
        return 0;
    }

    if ('order' === $group['kind']) {
        return cbdc_wco_delete_orders($valid);
    }

    if ('guest' === $group['kind']) {
        return cbdc_wco_convert_to_guest($valid);
    }

    if ('note' === $group['kind']) {
        return cbdc_wco_delete_notes($valid);
    }

    return cbdc_wco_delete_rows($group_key, $valid);
}

function cbdc_wco_delete_group($group_key, $site_id_filter = 'all')
{
    if (!cbdc_wco_group_is_deletable($group_key)) {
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
                return array_values(array_unique(array_column(cbdc_wco_fetch_page($group_key, get_current_blog_id(), $take, 0, 'id', 'asc', ''), 'id')));
            },
            static function ($ids) use ($group_key) {
                return cbdc_wco_delete_ids($group_key, $ids);
            },
            CBDC_WCO_DELETE_BATCH,
            $budget - $deleted
        );

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
        cbdc_wc_log(sprintf('deleted %d order entries for group %s', $deleted, $group_key));
    }

    return $deleted;
}

function cbdc_wco_delete_items(array $items)
{
    $by_site = [];

    foreach ($items as $item) {
        if (!is_array($item) || empty($item['group'])) {
            continue;
        }

        if (!cbdc_wco_group_is_deletable($item['group'])) {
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
            $deleted += cbdc_wco_delete_ids($group_key, $ids);
        }

        cbdc_wc_restore($switched);
    }

    if ($deleted > 0) {
        cbdc_flush_wc_cache();
    }

    return $deleted;
}

function cbdc_wco_preview_target($row)
{
    if (!is_array($row) || empty($row['kind'])) {
        return null;
    }

    $map = ['order' => 'wco_order', 'guest' => 'wco_guest', 'note' => 'wco_note', 'row' => 'wco_row'];

    if (!isset($map[$row['kind']])) {
        return null;
    }

    $entity = $map[$row['kind']];
    $key = 'wco_row' === $entity ? (string) $row['group'] : (string) $row['name'];

    if ('' === $key) {
        $key = sprintf('#%d', (int) $row['id']);
    }

    return ['entity' => $entity, 'key' => $key, 'id' => (int) $row['id']];
}

function cbdc_wco_preview_statuses()
{
    return (array) apply_filters('cbdc_wco_preview_statuses', ['trash', 'checkout-draft', 'failed', 'cancelled', 'pending']);
}

function cbdc_wco_preview_order_raw($id)
{
    global $wpdb;

    $id = (int) $id;
    $digest = null;

    if (cbdc_wc_table_exists('orders')) {
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . cbdc_wc_quote_table(cbdc_wc_table('orders')) . ' WHERE id = %d', $id), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (!empty($rows)) {
            $row = $rows[0];
            $field = static function ($key) use ($row) {
                return isset($row[$key]) ? (string) $row[$key] : '';
            };

            $digest = [
                'id' => (int) $field('id'),
                'status' => preg_replace('/^wc-/', '', $field('status')),
                'type' => $field('type'),
                'created' => $field('date_created_gmt'),
                'total' => trim($field('total_amount') . ' ' . $field('currency')),
                'customer' => $field('billing_email'),
                'payment_method' => $field('payment_method_title'),
            ];
        }
    }

    if (null === $digest) {
        $types = cbdc_wco_order_post_types();
        $rows = (array) $wpdb->get_results($wpdb->prepare('SELECT ID, post_type, post_status, post_date_gmt FROM ' . $wpdb->posts . ' WHERE ID = %d AND post_type IN (' . implode(', ', array_fill(0, count($types), '%s')) . ')', array_merge([$id], $types)), ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (empty($rows)) {
            return false;
        }

        $meta = [];

        foreach (['_order_total', '_order_currency', '_billing_email', '_payment_method_title'] as $key) {
            $meta[$key] = (string) $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM ' . $wpdb->postmeta . ' WHERE post_id = %d AND meta_key = %s', $id, $key)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }

        $digest = [
            'id' => (int) $rows[0]['ID'],
            'status' => preg_replace('/^wc-/', '', (string) $rows[0]['post_status']),
            'type' => (string) $rows[0]['post_type'],
            'created' => (string) $rows[0]['post_date_gmt'],
            'total' => trim($meta['_order_total'] . ' ' . $meta['_order_currency']),
            'customer' => $meta['_billing_email'],
            'payment_method' => $meta['_payment_method_title'],
        ];
    }

    if (!cbdc_wco_residue_mode() && !in_array((string) $digest['status'], cbdc_wco_preview_statuses(), true)) {
        return false;
    }

    $digest['items'] = [];

    if (cbdc_wc_table_exists('order_items')) {
        $digest['items'] = array_map('strval', (array) $wpdb->get_col($wpdb->prepare('SELECT order_item_name FROM ' . cbdc_wc_quote_table(cbdc_wc_table('order_items')) . ' WHERE order_id = %d LIMIT 50', $id))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    return $digest;
}

function cbdc_wco_preview_order($id)
{
    if (!function_exists('wc_get_order')) {
        return cbdc_wco_preview_order_raw($id);
    }

    $order = wc_get_order((int) $id);

    if (!$order || !method_exists($order, 'get_status')) {
        return false;
    }

    if (!in_array((string) $order->get_status(), cbdc_wco_preview_statuses(), true)) {
        return false;
    }

    return cbdc_wco_order_digest($order);
}

function cbdc_wco_preview_guest_order($id)
{
    if (!function_exists('wc_get_order')) {
        return false;
    }

    $order = wc_get_order((int) $id);

    if (!$order || !method_exists($order, 'get_customer_id')) {
        return false;
    }

    $customer_id = (int) $order->get_customer_id();

    if ($customer_id <= 0 || (function_exists('get_userdata') && get_userdata($customer_id))) {
        return false;
    }

    return array_merge(cbdc_wco_order_digest($order), ['deleted_customer_id' => $customer_id]);
}

function cbdc_wco_order_digest($order)
{
    $items = [];

    if (method_exists($order, 'get_items')) {
        foreach ((array) $order->get_items() as $item) {
            if (is_object($item) && method_exists($item, 'get_name')) {
                $items[] = $item->get_name() . ' × ' . (method_exists($item, 'get_quantity') ? (int) $item->get_quantity() : 1);
            }
        }
    }

    $date = static function ($value) {
        return is_object($value) && method_exists($value, 'date') ? $value->date('Y-m-d H:i:s') : '';
    };

    return [
        'id' => (int) $order->get_id(),
        'status' => (string) $order->get_status(),
        'created' => method_exists($order, 'get_date_created') ? $date($order->get_date_created()) : '',
        'modified' => method_exists($order, 'get_date_modified') ? $date($order->get_date_modified()) : '',
        'total' => method_exists($order, 'get_total') ? trim($order->get_total() . ' ' . (method_exists($order, 'get_currency') ? $order->get_currency() : '')) : '',
        'customer' => method_exists($order, 'get_billing_email') ? (string) $order->get_billing_email() : '',
        'payment_method' => method_exists($order, 'get_payment_method_title') ? (string) $order->get_payment_method_title() : '',
        'items' => $items,
    ];
}

function cbdc_wco_preview_row($group_key, $id)
{
    $group = cbdc_wco_group($group_key);

    if (!$group || 'row' !== $group['kind'] || empty($group['table']) || empty($group['id_column']) || !cbdc_wc_table_exists($group['table'])) {
        return false;
    }

    $column = preg_replace('/[^A-Za-z0-9_]/', '', (string) $group['id_column']);

    if ($column !== (string) $group['id_column']) {
        return false;
    }

    global $wpdb;

    $table = cbdc_wc_quote_table(cbdc_wc_table($group['table']));
    $rows = (array) $wpdb->get_results(
        $wpdb->prepare('SELECT * FROM ' . $table . ' WHERE `' . $column . '` = %d LIMIT %d', (int) $id, (int) CBDC_WCO_PREVIEW_ROWS), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if (empty($rows)) {
        return false;
    }

    return 1 === count($rows) ? $rows[0] : $rows;
}

function cbdc_wco_preview_resolve_value($value, $entity, $key, $id)
{
    if ('wco_order' === $entity) {
        return cbdc_wco_preview_order($id);
    }

    if ('wco_guest' === $entity) {
        return cbdc_wco_preview_guest_order($id);
    }

    if ('wco_note' === $entity) {
        return cbdc_wco_preview_note($id);
    }

    if ('wco_row' === $entity) {
        return cbdc_wco_preview_row($key, $id);
    }

    return $value;
}
add_filter('cbdc_preview_resolve_value', 'cbdc_wco_preview_resolve_value', 10, 4);

function cbdc_wco_tab_counts($site_id_filter = 'all', $search = '')
{
    $counts = [];

    foreach (cbdc_wco_group_keys() as $group_key) {
        $counts[$group_key] = 0;
    }

    $counts['all'] = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        foreach (array_keys($counts) as $group_key) {
            if ('all' !== $group_key) {
                $counts[$group_key] += cbdc_wco_count_group($group_key, $site_id, $search);
            }
        }
    }

    foreach (cbdc_wco_group_keys() as $group_key) {
        $counts['all'] += $counts[$group_key];
    }

    return $counts;
}

function cbdc_wco_cleanup_summary($site_id_filter = 'all')
{
    $count = 0;
    $bytes = 0;

    foreach (cbdc_wc_store_site_ids($site_id_filter) as $site_id) {
        $switched = cbdc_wc_switch($site_id);
        $groups = cbdc_wco_summary_groups();
        cbdc_wc_restore($switched);

        foreach ($groups as $group_key) {
            $count += cbdc_wco_count_group($group_key, $site_id, '');
            $bytes += cbdc_wco_bytes_group($group_key, $site_id);
        }
    }

    return ['count' => $count, 'bytes' => $bytes];
}

function cbdc_get_wc_orders_summary()
{
    $summary = cbdc_wco_cleanup_summary('all');
    $counts = cbdc_wco_tab_counts('all', '');

    return [
        'total' => (int) $counts['all'],
        'count' => (int) $summary['count'],
        'bytes' => (int) $summary['bytes'],
        'trashed' => (int) $counts['trashed'],
        'orphan_items' => (int) $counts['order_items_orphan'],
    ];
}

trait CBDC_Admin_WC_Orders
{
    protected function get_wc_orders_tab_counts($site_id_filter = 'all', $search = '')
    {
        return cbdc_wco_tab_counts($site_id_filter, $search);
    }

    protected function resolve_wc_orders_filter($filter)
    {
        $filter = sanitize_key((string) $filter);
        $allowed = array_merge(['all'], cbdc_wco_group_keys());

        return in_array($filter, $allowed, true) ? $filter : 'all';
    }

    protected function get_wc_orders_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page)
    {
        $groups = 'all' === $filter ? cbdc_wco_group_keys() : [$filter];
        $rows = [];
        $remaining = $offset;

        foreach ($site_ids as $site_id) {
            foreach ($groups as $group_key) {
                if (count($rows) >= $per_page) {
                    break 2;
                }

                $count = cbdc_wco_count_group($group_key, $site_id, $search);

                if ($count <= 0) {
                    continue;
                }

                if ($remaining >= $count) {
                    $remaining -= $count;
                    continue;
                }

                $need = $per_page - count($rows);

                foreach (cbdc_wco_fetch_page($group_key, $site_id, $need, $remaining, $orderby, $order, $search) as $row) {
                    $rows[] = $row;
                }

                $remaining = 0;
            }
        }

        return $rows;
    }

    protected function get_wc_orders_site_filter_options()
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

    public function render_wc_orders_page($orderby = '', $order = '', $paged = 1, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        echo '<div class="cbdc-wc-orders-screen">';

        if (!cbdc_wco_available()) {
            $this->render_wc_orders_missing_notice();
            echo '</div>';

            return;
        }

        $filter = $this->resolve_wc_orders_filter($status);
        $orderby = in_array($orderby, ['name', 'size', 'date'], true) ? $orderby : 'date';
        $order = 'desc' === strtolower((string) $order) ? 'desc' : 'asc';
        $paged = max(1, (int) $paged);
        $per_page = max(1, (int) apply_filters('cbdc_wco_per_page', CBDC_WCO_PER_PAGE_DEFAULT));

        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $site_opts = $this->get_wc_orders_site_filter_options();

        if ('all' !== $site_id_filter) {
            $candidate = absint($site_id_filter);
            $site_id_filter = $candidate > 0 && isset($site_opts[$candidate]) ? (string) $candidate : 'all';
        }

        $counts = $this->get_wc_orders_tab_counts($site_id_filter, $search);
        $total = 'all' === $filter ? (int) $counts['all'] : (int) ($counts[$filter] ?? 0);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        $site_ids = cbdc_wc_store_site_ids($site_id_filter);
        $rows = $this->get_wc_orders_page_rows($site_ids, $filter, $search, $orderby, $order, $offset, $per_page);

        $this->enqueue_wc_orders_inline_script();
        $this->print_wc_orders_about();
        cbdc_wc_render_residue_notice();
        $this->render_tab_summary_notice('wc-orders');

        $this->print_wc_orders_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter);
        $this->print_wc_orders_actions($counts, $filter);
        $this->print_wc_orders_table($rows, $orderby, $order, $filter);
        $this->print_pagination($paged, $pages, 'wc-orders', $orderby, $order, $filter);
        $this->print_wc_orders_hidden_forms();

        echo '</div>';
    }

    protected function print_wc_orders_about()
    {
        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About WooCommerce Orders', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is cleaned here?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Every order is stored together with its items, addresses and operational data. When orders are deleted outside of WooCommerce, by an import or a plugin that goes straight to the database, those rows are left behind. Old orders that never went through, such as failed payments and abandoned checkouts, also pile up over time.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('Groups in this tab', 'codingbunny-database-cleaner') . '</h4>';
        echo '<ul style="list-style:disc;padding-left:1.5em;">';
        echo '<li><strong>' . esc_html__('Pending orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('orders still waiting for payment that have not changed for a while. They are real orders, so they are listed for you to review and are never removed automatically.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Abandoned guest orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('checkout drafts created by the block checkout for visitors who never completed the purchase.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Failed orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('orders whose payment failed and that have not changed for a while. They are listed for you to review and are never removed automatically.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Canceled orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('orders that were canceled and have not changed for a while. They are listed for you to review and are never removed automatically.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Trashed orders', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('orders moved to the trash.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned order items', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('order items whose order no longer exists, together with their meta.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned order itemmeta', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('item meta whose order item no longer exists.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned addresses', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('billing and shipping addresses whose order no longer exists.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orphaned operational data', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('operational data whose order no longer exists.', 'codingbunny-database-cleaner') . '</li>';
        echo '<li><strong>' . esc_html__('Orders with missing user', 'codingbunny-database-cleaner') . '</strong> — ' . esc_html__('orders still linked to a user account that no longer exists. They are never deleted: they can be turned into guest orders, keeping every detail of the order.', 'codingbunny-database-cleaner') . '</li>';
        echo '</ul>';
        echo '<h4>' . esc_html__('How safe is it?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Orders that are processing, on hold, completed or refunded are never touched. Orders are deleted through WooCommerce itself, so their items, notes and synchronised copies go with them, whichever order storage the store uses. A row is considered without an order only when the order is missing from every place WooCommerce may keep it.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
    }

    protected function render_wc_orders_missing_notice()
    {
        echo '<div class="cbdc-ai-insight cbdc-ai-insight--info">';
        echo '<span class="cbdc-ai-insight__icon dashicons dashicons-info" aria-hidden="true"></span>';
        echo '<p class="cbdc-ai-insight__text">' . esc_html__('No WooCommerce data was found on this site, so there is nothing to clean up here.', 'codingbunny-database-cleaner') . '</p>';
        echo '</div>';
    }

    protected function print_wc_orders_toolbar($counts, $filter, $orderby, $order, $search, $site_opts, $site_id_filter)
    {
        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'wc-orders',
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
                'tab' => 'wc-orders',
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

        foreach (cbdc_wco_groups() as $group_key => $group) {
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
            echo '<select id="cbdc-site-filter-wc-orders" data-cbdc-redirect-base="' . esc_attr($site_redirect_base) . '">';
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
            echo '<span title="' . esc_attr__('Deletes abandoned guest orders, trashed orders and the rows left behind by deleted orders. Pending, failed and canceled orders are never removed automatically.', 'codingbunny-database-cleaner') . '">' .
                esc_html__('Auto Clean', 'codingbunny-database-cleaner') .
                '</span>';
            cbdc_auto_clean_render_select('wc-orders');
            echo '</label>';
            echo '</div>';
        }

        echo '</div>';
    }

    protected function print_wc_orders_actions($counts, $filter)
    {
        $post_url = esc_url($this->get_wc_orders_admin_post_url());

        echo '<div class="cbdc-actions-group" style="display:flex;gap:8px;flex-wrap:wrap;margin:12px 0;">';

        printf(
            '<button type="submit" id="cbdc-bulk-delete-selected-wc-orders" form="cbdc-form-wc-orders-bulk" name="cbdc-bulk-action" value="delete_selected" formaction="%1$s" class="button button-small button-link-delete" disabled data-cbdc-confirm="%2$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %3$s<span id="cbdc-bulk-selected-wc-orders-count" class="cbdc-bulk-selected-count" style="display:none;margin-left:6px;"></span></button>',
            $post_url,
            esc_attr__('Delete the selected entries? This cannot be undone.', 'codingbunny-database-cleaner'),
            esc_html__('Delete selected', 'codingbunny-database-cleaner')
        );

        foreach (cbdc_wco_deletable_groups() as $group_key) {
            $group = cbdc_wco_group($group_key);
            $count = (int) ($counts[$group_key] ?? 0);

            if (!$group || ($count <= 0 && $filter !== $group_key)) {
                continue;
            }

            if ('guest' === $group['kind']) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-orders-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small cbdc-convert-guest"%3$s%4$s><span class="dashicons dashicons-admin-users" aria-hidden="true"></span> %5$s</button>',
                    esc_attr('delete_group_' . $group_key),
                    $post_url,
                    $count > 0 ? '' : ' disabled',
                    $count > 0 ? ' data-cbdc-confirm="' . esc_attr($this->get_wc_orders_group_confirm($group)) . '"' : '',
                    esc_html(sprintf(
                        /* translators: %s: number of orders. */
                        __('Convert to guest orders (%s)', 'codingbunny-database-cleaner'),
                        number_format_i18n($count)
                    ))
                );

                continue;
            }

            printf(
                '<button type="submit" form="cbdc-form-wc-orders-bulk" name="cbdc-bulk-action" value="%1$s" formaction="%2$s" class="button button-small button-link-delete"%3$s%4$s><span class="dashicons dashicons-trash" aria-hidden="true"></span> %5$s</button>',
                esc_attr('delete_group_' . $group_key),
                $post_url,
                $count > 0 ? '' : ' disabled',
                $count > 0 ? ' data-cbdc-confirm="' . esc_attr($this->get_wc_orders_group_confirm($group)) . '"' : '',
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

    protected function get_wc_orders_group_confirm($group)
    {
        if ('guest' === $group['kind']) {
            return __('Turn every order linked to a deleted customer into a guest order? The orders and all their data are kept; only the link to the deleted account is removed.', 'codingbunny-database-cleaner');
        }

        if ('order' === $group['kind']) {
            return sprintf(
                /* translators: %s: name of the group of orders being deleted. */
                __('Permanently delete every order in "%s", together with its items and notes? This cannot be undone.', 'codingbunny-database-cleaner'),
                $group['label']
            );
        }

        return sprintf(
            /* translators: %s: name of the group being cleared. */
            __('Delete everything in "%s"? This cannot be undone.', 'codingbunny-database-cleaner'),
            $group['label']
        );
    }

    protected function print_wc_orders_table($rows, $orderby, $order, $filter)
    {
        $groups = cbdc_wco_groups();

        echo '<table class="widefat cbdc-table"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-wc-orders');
        $this->print_sortable_header('name', __('Name', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-orders', $filter);
        echo '<th>' . esc_html__('Group', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('size', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-orders', $filter);
        $this->print_sortable_header('date', __('Date', 'codingbunny-database-cleaner'), $orderby, $order, 'wc-orders', $filter);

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
            $deletable = cbdc_wco_group_is_deletable($row['group']);
            $value = $row['site_id'] . '|' . $row['group'] . '|' . $row['id'];
            $name = '' !== $row['name'] ? $row['name'] : sprintf('#%d', (int) $row['id']);

            echo '<tr>';

            echo '<td style="text-align:center;">';

            if ($deletable && 'guest' !== $row['kind']) {
                printf(
                    '<input type="checkbox" class="cbdc-bulk-check-item-wc-orders" name="items[]" value="%s" form="cbdc-form-wc-orders-bulk" aria-label="%s" />',
                    esc_attr($value),
                    esc_attr__('Select entry', 'codingbunny-database-cleaner')
                );
            }

            echo '</td>';

            echo '<td class="cbdc-mono">';
            $this->print_wc_orders_name_cell($row, $name);
            echo '</td>';
            echo '<td>' . esc_html($group ? $group['label'] : $row['group']) . '</td>';
            echo '<td>' . esc_html($row['size_bytes'] > 0 ? cbdc_format_size($row['size_bytes']) : '—') . '</td>';
            echo '<td>' . esc_html($this->format_wc_orders_timestamp((int) $row['timestamp'])) . '</td>';

            if (is_multisite()) {
                echo '<td>' . esc_html(number_format_i18n((int) $row['site_id'])) . '</td>';
            }

            echo '<td><div class="cbdc-actions-group">';

            if ($deletable && 'guest' === $row['kind']) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-orders-single" formaction="%1$s" name="item" value="%2$s" class="button button-small cbdc-convert-guest" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-admin-users" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_orders_admin_post_url('cbdc_delete_wc_order_single')),
                    esc_attr($value),
                    esc_attr__('Turn this order into a guest order? The order and all its data are kept; only the link to the deleted customer is removed.', 'codingbunny-database-cleaner'),
                    esc_html__('Convert to guest', 'codingbunny-database-cleaner')
                );
            } elseif ($deletable) {
                printf(
                    '<button type="submit" form="cbdc-form-wc-orders-single" formaction="%1$s" name="item" value="%2$s" class="button button-small button-link-delete" data-cbdc-confirm="%3$s"><span class="dashicons dashicons-trash" aria-hidden="true"></span> %4$s</button>',
                    esc_url($this->get_wc_orders_admin_post_url('cbdc_delete_wc_order_single')),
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

    protected function print_wc_orders_name_cell($row, $name)
    {
        $label = $this->shorten_wc_orders_name($name);
        $preview = cbdc_wco_preview_target($row);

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

    protected function format_wc_orders_timestamp($timestamp)
    {
        if ($timestamp <= 0) {
            return '—';
        }

        $format = get_option('date_format') . ' ' . get_option('time_format');

        return function_exists('wp_date') ? (string) wp_date($format, $timestamp) : gmdate($format, $timestamp);
    }

    protected function shorten_wc_orders_name($name)
    {
        $name = (string) $name;

        if (mb_strlen($name) <= 64) {
            return $name;
        }

        return mb_substr($name, 0, 61) . '…';
    }

    protected function get_wc_orders_admin_post_url($action = 'cbdc_delete_wc_orders_bulk')
    {
        return add_query_arg('action', sanitize_key($action), admin_url('admin-post.php'));
    }

    protected function print_wc_orders_hidden_forms()
    {
        $post_url = esc_url($this->get_wc_orders_admin_post_url());

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-orders-bulk" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '<input type="hidden" name="action" value="cbdc_delete_wc_orders_bulk" />';
        wp_nonce_field('cbdc_delete_wc_orders_bulk', 'cbdc_nonce_bulk');
        echo '</form>';

        echo '<form method="post" action="' . $post_url . '" id="cbdc-form-wc-orders-single" style="display:none;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        wp_nonce_field('cbdc_delete_wc_order_single', 'cbdc_nonce');
        echo '</form>';
    }

    protected function enqueue_wc_orders_inline_script()
    {
        if (wp_script_is('cbdc-wc-orders-screen', 'enqueued')) {
            return;
        }

        wp_register_script('cbdc-wc-orders-screen', false, [], CBDC_PLUGIN_VERSION, true);
        wp_enqueue_script('cbdc-wc-orders-screen');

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
        var screen = document.querySelector(".cbdc-wc-orders-screen");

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

        var checkAll = document.getElementById("cbdc-bulk-check-all-wc-orders");
        var deleteButton = document.getElementById("cbdc-bulk-delete-selected-wc-orders");
        var counter = document.getElementById("cbdc-bulk-selected-wc-orders-count");

        function items() {
            return document.querySelectorAll(".cbdc-bulk-check-item-wc-orders");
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
            if (event.target && event.target.classList && event.target.classList.contains("cbdc-bulk-check-item-wc-orders")) {
                refresh();
            }
        });

        refresh();

        var siteFilter = document.getElementById("cbdc-site-filter-wc-orders");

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

        wp_add_inline_script('cbdc-wc-orders-screen', $script);
    }

    protected function parse_wc_orders_items(array $raw)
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

    protected function redirect_wc_orders_result($notice)
    {
        $args = ['page' => 'codingbunny-database-cleaner', 'tab' => 'wc-orders'];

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

    public function handle_delete_wc_orders_bulk()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_orders_bulk', 'cbdc_nonce_bulk');

        cbdc_wc_reset_state();

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if (0 === strpos($bulk_action, 'delete_group_')) {
            $group_key = substr($bulk_action, strlen('delete_group_'));
            $deleted = cbdc_wco_delete_group($group_key, 'all');
            $this->flush_all_caches();

            $this->redirect_wc_orders_result($deleted > 0 ? (cbdc_wco_group_converts($group_key) ? 'wc_orders_converted' : 'wc_orders_deleted') : 'nothing_to_delete');
        }

        if ('delete_selected' !== $bulk_action) {
            $this->redirect_wc_orders_result('invalid_request');
        }

        $items = $this->parse_wc_orders_items($this->sanitize_items_post());

        if (empty($items)) {
            $this->redirect_wc_orders_result('invalid_request');
        }

        $deleted = cbdc_wco_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_orders_result($deleted > 0 ? 'wc_orders_deleted' : 'nothing_to_delete');
    }

    public function handle_delete_wc_order_single()
    {
        if (!current_user_can(cbdc_wc_capability())) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_wc_order_single', 'cbdc_nonce');

        cbdc_wc_reset_state();

        $raw = isset($_POST['item']) ? sanitize_text_field(wp_unslash($_POST['item'])) : '';
        $items = $this->parse_wc_orders_items([$raw]);

        if (empty($items)) {
            $this->redirect_wc_orders_result('invalid_request');
        }

        $deleted = cbdc_wco_delete_items($items);
        $this->flush_all_caches();

        $this->redirect_wc_orders_result($deleted > 0 ? (cbdc_wco_group_converts($items[0]['group']) ? 'wc_orders_converted' : 'wc_orders_deleted') : 'nothing_to_delete');
    }
}
