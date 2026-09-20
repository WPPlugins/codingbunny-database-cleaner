<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PREVIEW_MASK') || define('CBDC_PREVIEW_MASK', '••••••••');
defined('CBDC_TRM_PER_PAGE') || define('CBDC_TRM_PER_PAGE', 50);
defined('CBDC_TRM_MAX_CELL_BYTES') || define('CBDC_TRM_MAX_CELL_BYTES', 2048);

add_action('wp_ajax_cbdc_fetch_table_rows', 'cbdc_ajax_fetch_table_rows');

function cbdc_trm_quote_identifier($name): string
{
    return '`' . str_replace('`', '``', (string) $name) . '`';
}

function cbdc_trm_masked_columns(): array
{
    $defaults = ['user_pass', 'user_activation_key', 'session_tokens'];

    return array_map('strtolower', array_map('strval', (array) apply_filters('cbdc_trm_masked_columns', $defaults)));
}

function cbdc_trm_column_is_always_masked($column): bool
{
    return in_array(strtolower((string) $column), cbdc_trm_masked_columns(), true);
}

function cbdc_trm_row_key($row): string
{
    foreach (['meta_key', 'option_name'] as $candidate) {
        if (isset($row[$candidate])) {
            return (string) $row[$candidate];
        }
    }

    return '';
}

function cbdc_trm_mask_row(array $row): array
{
    if (!apply_filters('cbdc_trm_mask_sensitive', true)) {
        return $row;
    }

    $row_key = cbdc_trm_row_key($row);
    $key_is_sensitive = '' !== $row_key && function_exists('cbdc_preview_is_sensitive_key') && cbdc_preview_is_sensitive_key($row_key);

    foreach ($row as $column => $value) {
        if (cbdc_trm_column_is_always_masked($column)) {
            $row[$column] = CBDC_PREVIEW_MASK;
            continue;
        }

        if ($key_is_sensitive && in_array(strtolower((string) $column), ['meta_value', 'option_value'], true)) {
            $row[$column] = CBDC_PREVIEW_MASK;
        }
    }

    return $row;
}

function cbdc_trm_truncate_cell($value)
{
    if (!is_string($value)) {
        return $value;
    }

    $max = (int) apply_filters('cbdc_trm_max_cell_bytes', CBDC_TRM_MAX_CELL_BYTES);
    $max = $max > 0 ? $max : CBDC_TRM_MAX_CELL_BYTES;

    if (strlen($value) <= $max) {
        return $value;
    }

    $cut = function_exists('mb_strcut') ? mb_strcut($value, 0, $max, 'UTF-8') : substr($value, 0, $max);

    return $cut . '…';
}

function cbdc_trm_primary_key(string $table)
{
    global $wpdb;

    $rows = $wpdb->get_results('SHOW KEYS FROM ' . cbdc_trm_quote_identifier($table) . " WHERE Key_name = 'PRIMARY'", ARRAY_A); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if (empty($rows)) {
        return '';
    }

    $columns = [];

    foreach ($rows as $row) {
        if (isset($row['Column_name'])) {
            $columns[] = cbdc_trm_quote_identifier($row['Column_name']);
        }
    }

    return implode(', ', $columns);
}

function cbdc_ajax_fetch_table_rows(): void
{
    $cap = is_multisite() ? 'manage_network' : 'manage_options';

    if (!current_user_can($cap)) {
        wp_send_json_error(['message' => __('Access denied', 'codingbunny-database-cleaner')], 403);
    }

    check_ajax_referer('cbdc_fetch_table_rows', 'nonce');

    $table_name = isset($_POST['table_name']) ? sanitize_text_field(wp_unslash($_POST['table_name'])) : '';
    $paged = isset($_POST['paged']) ? max(1, absint(wp_unslash($_POST['paged']))) : 1;

    if ('' === $table_name) {
        wp_send_json_error(['message' => __('Missing table_name', 'codingbunny-database-cleaner')], 400);
    }

    if (!function_exists('cbdc_sanitize_table_list')) {
        wp_send_json_error(['message' => __('Table inspection is not available.', 'codingbunny-database-cleaner')], 500);
    }

    $sanitized = cbdc_sanitize_table_list([$table_name]);

    if (empty($sanitized)) {
        wp_send_json_error(['message' => __('Invalid or unauthorized table', 'codingbunny-database-cleaner')], 403);
    }

    $table_name = (string) $sanitized[0];

    if (!apply_filters('cbdc_trm_can_read_table', true, $table_name)) {
        wp_send_json_error(['message' => __('Invalid or unauthorized table', 'codingbunny-database-cleaner')], 403);
    }

    global $wpdb;

    $quoted = cbdc_trm_quote_identifier($table_name);
    $per_page = max(1, (int) apply_filters('cbdc_trm_per_page', CBDC_TRM_PER_PAGE));

    $total = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $quoted); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    if ($wpdb->last_error) {
        wp_send_json_error(['message' => __('Query error', 'codingbunny-database-cleaner')], 500);
    }

    $pages = max(1, (int) ceil($total / $per_page));
    $paged = min($paged, $pages);
    $offset = ($paged - 1) * $per_page;

    $order_by = cbdc_trm_primary_key($table_name);
    $order_sql = '' !== $order_by ? ' ORDER BY ' . $order_by . ' ASC' : '';

    $rows = $wpdb->get_results(
        $wpdb->prepare('SELECT * FROM ' . $quoted . $order_sql . ' LIMIT %d OFFSET %d', $per_page, $offset), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        ARRAY_A
    );

    if ($wpdb->last_error) {
        wp_send_json_error(['message' => __('Query error', 'codingbunny-database-cleaner')], 500);
    }

    $rows = is_array($rows) ? $rows : [];
    $columns = !empty($rows) ? array_keys($rows[0]) : [];

    $out = [];

    foreach ($rows as $row) {
        $row = cbdc_trm_mask_row((array) $row);

        foreach ($row as $column => $value) {
            $row[$column] = cbdc_trm_truncate_cell($value);
        }

        $out[] = $row;
    }

    wp_send_json_success([
        'table' => $table_name,
        'columns' => $columns,
        'rows' => $out,
        'total' => $total,
        'paged' => $paged,
        'pages' => $pages,
        'per_page' => $per_page,
    ]);
}
