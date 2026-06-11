<?php
if (!defined('ABSPATH')) {
    exit();
}

add_action('wp_ajax_cbdc_fetch_table_rows', 'cbdc_ajax_fetch_table_rows');

function cbdc_ajax_fetch_table_rows(): void
{
    $cap = is_multisite() ? 'manage_network' : 'manage_options';
    if (!current_user_can($cap)) {
        wp_send_json_error(['message' => 'Access denied'], 403);
    }

    check_ajax_referer('cbdc_fetch_table_rows', 'nonce');

    $table_name = isset($_POST['table_name']) ? sanitize_text_field(wp_unslash($_POST['table_name'])) : '';

    $paged = isset($_POST['paged']) ? max(1, absint($_POST['paged'])) : 1;

    if ('' === $table_name) {
        wp_send_json_error(['message' => 'Missing table_name'], 400);
    }

    $sanitized = cbdc_sanitize_table_list([$table_name]);
    if (empty($sanitized)) {
        wp_send_json_error(['message' => 'Invalid or unauthorized table'], 403);
    }

    $table_name = $sanitized[0];

    global $wpdb;

    $per_page = 50;

    $total = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM `' . esc_sql($table_name) . '`'));

    if ($wpdb->last_error) {
        wp_send_json_error(['message' => 'Query error: ' . $wpdb->last_error], 500);
    }

    $pages = max(1, (int) ceil($total / $per_page));
    $paged = min($paged, $pages);
    $offset = ($paged - 1) * $per_page;

    $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM `' . esc_sql($table_name) . '` LIMIT %d OFFSET %d', $per_page, $offset), ARRAY_A);

    if ($wpdb->last_error) {
        wp_send_json_error(['message' => 'Query error: ' . $wpdb->last_error], 500);
    }

    $columns = !empty($rows) ? array_keys($rows[0]) : [];

    wp_send_json_success([
        'table' => $table_name,
        'columns' => $columns,
        'rows' => $rows ?? [],
        'total' => $total,
        'paged' => $paged,
        'pages' => $pages,
        'per_page' => $per_page,
    ]);
}