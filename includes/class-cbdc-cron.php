<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_CRON_CACHE_TTL') || define('CBDC_CRON_CACHE_TTL', 5 * MINUTE_IN_SECONDS);
defined('CBDC_CRON_BATCH_DELAY') || define('CBDC_CRON_BATCH_DELAY', 0);
defined('CBDC_CRON_MAX_DELETES_PER_OPERATION') || define('CBDC_CRON_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_CRON_CACHE_KEY_PREFIX') || define('CBDC_CRON_CACHE_KEY_PREFIX', 'cbdc_cron_');
defined('CBDC_CRON_PER_PAGE_DEFAULT') || define('CBDC_CRON_PER_PAGE_DEFAULT', 50);

function cbdc_cron_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_CRON_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_cron_cache_get($suffix)
{
    $key = cbdc_cron_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_cron_cache_set($suffix, $data)
{
    $key = cbdc_cron_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_CRON_CACHE_TTL);
}

function cbdc_flush_cron_cache()
{
    wp_cache_delete(cbdc_cron_cache_key() . '_rows', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_get_cron_site_ids()
{
    $cached = cbdc_cron_cache_get('site_ids');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $site_ids = is_multisite() ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    $site_ids = array_values(
        array_filter(array_map('intval', (array) $site_ids), static function ($id) {
            return $id > 0;
        })
    );

    cbdc_cron_cache_set('site_ids', $site_ids);
    return $site_ids;
}

function cbdc_cron_switch($site_id)
{
    if (is_multisite()) {
        switch_to_blog((int) $site_id);
    }
}

function cbdc_cron_restore()
{
    if (is_multisite()) {
        restore_current_blog();
    }
}

function cbdc_build_cron_data($search = '')
{
    $search = sanitize_text_field((string) $search);
    $schedules = wp_get_schedules();
    $rows = [];
    $now = time();

    foreach (cbdc_get_cron_site_ids() as $site_id) {
        cbdc_cron_switch($site_id);

        $cron_array = _get_cron_array();

        if (is_array($cron_array)) {
            foreach ($cron_array as $timestamp => $hooks) {
                if (!is_array($hooks)) {
                    continue;
                }
                foreach ($hooks as $hook => $events) {
                    if (!is_array($events)) {
                        continue;
                    }
                    if ('' !== $search && false === mb_stripos((string) $hook, $search, 0, 'UTF-8')) {
                        continue;
                    }
                    foreach ($events as $key => $event) {
                        $schedule = isset($event['schedule']) ? (string) $event['schedule'] : '';
                        $args = isset($event['args']) ? (array) $event['args'] : [];
                        $frequency = '';

                        if ('' !== $schedule) {
                            $frequency = isset($schedules[$schedule]['display']) ? (string) $schedules[$schedule]['display'] : $schedule;
                        }

                        $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'cron') : [];
                        $origins_matched = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

                        if (function_exists('cbdc_filter_active_origins')) {
                            $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $hook, 'type' => 'cron', 'origins' => $origins_matched]);
                        }

                        $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
                        $installed_any = false;

                        if (function_exists('cbdc_is_origin_installed')) {
                            foreach ($origins_matched as $om) {
                                if (cbdc_is_origin_installed($om, ['needle' => $hook, 'type' => 'cron', 'origins' => $origins_matched])) {
                                    $installed_any = true;
                                    break;
                                }
                            }
                        }

                        $rows[] = [
                            'hook' => (string) $hook,
                            'timestamp' => (int) $timestamp,
                            'schedule' => $schedule,
                            'frequency' => $frequency,
                            'args' => $args,
                            'key' => (string) $key,
                            'origin' => $origin,
                            'origins_matched' => $origins_matched,
                            'installed' => $installed_any ? 1 : 0,
                            'site_id' => $site_id,
                        ];
                    }
                }
            }
        }

        cbdc_cron_restore();
    }

    $overdue = 0;
    foreach ($rows as $r) {
        if (isset($r['timestamp']) && (int) $r['timestamp'] < $now) {
            $overdue++;
        }
    }

    return [
        'rows' => $rows,
        'summary' => ['count' => count($rows), 'overdue' => $overdue],
        'generated' => $now,
    ];
}

function cbdc_get_cron_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_cron_cache_get($suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $data = cbdc_build_cron_data($search);
    cbdc_cron_cache_set($suffix, $data);
    return $data;
}

function cbdc_get_cron_info($search = '')
{
    $payload = cbdc_get_cron_payload($search);
    return isset($payload['rows']) && is_array($payload['rows']) ? $payload['rows'] : [];
}

function cbdc_get_cron_count()
{
    $payload = cbdc_get_cron_payload('');
    return isset($payload['summary']['count']) ? (int) $payload['summary']['count'] : 0;
}

function cbdc_get_cron_summary()
{
    $payload = cbdc_get_cron_payload('');
    return isset($payload['summary']) && is_array($payload['summary']) ? $payload['summary'] : [];
}

function cbdc_delete_cron_events($items)
{
    if (empty($items)) {
        return 0;
    }

    $deleted = 0;
    $by_site = [];
    $max = (int) apply_filters('cbdc_cron_max_deletes_per_operation', CBDC_CRON_MAX_DELETES_PER_OPERATION);
    $delay = (int) apply_filters('cbdc_cron_batch_delay', CBDC_CRON_BATCH_DELAY);

    foreach ((array) $items as $item) {
        $site_id = isset($item['site_id']) ? absint($item['site_id']) : get_current_blog_id();
        $by_site[$site_id][] = $item;
    }

    foreach ($by_site as $site_id => $site_items) {
        cbdc_cron_switch($site_id);

        $cron_array = _get_cron_array();
        if (!is_array($cron_array)) {
            cbdc_cron_restore();
            continue;
        }

        $modified = false;

        foreach ($site_items as $item) {
            if ($max > 0 && $deleted >= $max) {
                break 2;
            }

            $hook = isset($item['hook']) ? (string) $item['hook'] : '';
            $timestamp = isset($item['timestamp']) ? (int) $item['timestamp'] : 0;
            $key = isset($item['key']) ? (string) $item['key'] : '';

            if ('' === $hook || $timestamp <= 0 || '' === $key) {
                continue;
            }
            if (!isset($cron_array[$timestamp][$hook][$key])) {
                continue;
            }

            if (has_action($hook)) {
                $args = $cron_array[$timestamp][$hook][$key]['args'];
                $result = wp_unschedule_event($timestamp, $hook, $args);
                if (false !== $result) {
                    unset($cron_array[$timestamp][$hook][$key]);
                    $deleted++;
                    $modified = true;
                }
            } else {
                unset($cron_array[$timestamp][$hook][$key]);
                if (empty($cron_array[$timestamp][$hook])) {
                    unset($cron_array[$timestamp][$hook]);
                }
                if (empty($cron_array[$timestamp])) {
                    unset($cron_array[$timestamp]);
                }
                $deleted++;
                $modified = true;
            }

            if ($delay > 0) {
                sleep($delay);
            }
        }

        if ($modified) {
            _set_cron_array($cron_array);
        }

        cbdc_cron_restore();
    }

    if ($deleted > 0) {
        cbdc_flush_cron_cache();
    }

    return $deleted;
}

function cbdc_format_interval($seconds)
{
    $seconds = (int) $seconds;
    if ($seconds <= 0) {
        return '';
    }
    $days = (int) floor($seconds / DAY_IN_SECONDS);
    $hours = (int) floor(($seconds % DAY_IN_SECONDS) / HOUR_IN_SECONDS);
    $minutes = (int) floor(($seconds % HOUR_IN_SECONDS) / MINUTE_IN_SECONDS);
    $secs = $seconds % MINUTE_IN_SECONDS;
    $parts = [];
    if ($days > 0) {
        /* translators: %d: Number of days */
        $parts[] = sprintf(_n('%d day', '%d days', $days, 'codingbunny-database-cleaner'), $days);
    }
    if ($hours > 0) {
        /* translators: %d: Number of hours */
        $parts[] = sprintf(_n('%d hour', '%d hours', $hours, 'codingbunny-database-cleaner'), $hours);
    }
    if ($minutes > 0) {
        /* translators: %d: Number of minutes */
        $parts[] = sprintf(_n('%d min', '%d min', $minutes, 'codingbunny-database-cleaner'), $minutes);
    }
    if ($secs > 0 && empty($parts)) {
        /* translators: %d: Number of seconds */
        $parts[] = sprintf(_n('%d sec', '%d sec', $secs, 'codingbunny-database-cleaner'), $secs);
    }
    return implode(' ', $parts);
}

trait CBDC_Admin_Cron
{
    protected function is_cron_row_deletable(array $row)
    {
        if (!empty($row['installed'])) {
            return false;
        }
        $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
        if (in_array($origin, ['Core', 'WordPress'], true)) {
            return false;
        }
        return true;
    }

    protected function get_cron_tab_counts(array $all_rows, $site_id_filter = 'all')
    {
        $cache_suffix = 'tabcounts_' . md5($site_id_filter);
        $cached = cbdc_cron_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        $counts = ['all' => 0, 'used' => 0, 'not-used' => 0, 'unknown' => 0];

        foreach ($all_rows as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
            $installed = !empty($row['installed']);

            $counts['all']++;
            if ('Unknown' === $origin) {
                $counts['unknown']++;
            } elseif ($installed) {
                $counts['used']++;
            } else {
                $counts['not-used']++;
            }
        }

        cbdc_cron_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function get_unused_cron_count($site_id_filter = 'all')
    {
        $cached = cbdc_cron_cache_get('unused_count_' . md5($site_id_filter));
        if (false !== $cached) {
            return (int) $cached;
        }
        $count = count($this->collect_deletable_unused_cron($site_id_filter));
        cbdc_cron_cache_set('unused_count_' . md5($site_id_filter), $count);
        return $count;
    }

    protected function collect_deletable_unused_cron($site_id_filter = 'all')
    {
        $rows = [];
        foreach (cbdc_get_cron_info('') as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            if ($this->is_cron_row_deletable($row)) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    protected function filter_deletable_cron_items(array $items)
    {
        $index = [];
        foreach (cbdc_get_cron_info('') as $row) {
            $id = $row['hook'] . '|' . $row['timestamp'] . '|' . $row['key'] . '|' . $row['site_id'];
            $index[$id] = $row;
        }

        $allowed = [];
        foreach ($items as $item) {
            $site_id = isset($item['site_id']) ? absint($item['site_id']) : get_current_blog_id();
            $id = $item['hook'] . '|' . $item['timestamp'] . '|' . $item['key'] . '|' . $site_id;
            if (!isset($index[$id])) {
                continue;
            }
            if ($this->is_cron_row_deletable($index[$id])) {
                $allowed[] = [
                    'hook' => $index[$id]['hook'],
                    'timestamp' => $index[$id]['timestamp'],
                    'key' => $index[$id]['key'],
                    'site_id' => $index[$id]['site_id'],
                ];
            }
        }

        return $allowed;
    }

    protected function get_site_filter_options_cron()
    {
        if (!is_multisite()) {
            return [];
        }

        $options = [];
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site_id) {
            $info = get_blog_details($site_id);
            $options[$site_id] = $info
                ? /* translators: 1: site ID, 2: site name */
                sprintf(__('Site %1$d — %2$s', 'codingbunny-database-cleaner'), $site_id, $info->blogname)
                : /* translators: %d: site ID */
                sprintf(__('Site %d', 'codingbunny-database-cleaner'), $site_id);
        }

        return $options;
    }

    protected function render_cron_page($orderby = '', $order = '', $paged = 0, $status = '')
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_cron_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['hook', 'timestamp', 'schedule'];
        $allowed_filters = ['all', 'used', 'not-used', 'unknown'];
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : ($orderby ?: 'timestamp');
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : ($order ?: 'asc');
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($status ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : ((int) $paged ?: 1);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $raw_site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        if ('all' !== $raw_site_id_filter && !$nonce_view_value) {
            wp_safe_redirect(
                add_query_arg(
                    [
                        'page' => 'codingbunny-database-cleaner',
                        'tab' => 'cron',
                        'cbdc_site_id' => $raw_site_id_filter,
                        'cbdc_nonce_view' => wp_create_nonce('cbdc_cron_view'),
                    ],
                    admin_url('admin.php')
                )
            );
            exit();
        }

        $site_id_filter = $raw_site_id_filter;
        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'timestamp';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);
        $per_page = CBDC_CRON_PER_PAGE_DEFAULT;
        $now = time();

        $all_rows_raw = cbdc_get_cron_info('');
        $site_opts = $this->get_site_filter_options_cron();
        $counts = $this->get_cron_tab_counts($all_rows_raw, $site_id_filter);
        $count_unused = $this->get_unused_cron_count($site_id_filter);

        $rows = $all_rows_raw;

        if ('all' !== $site_id_filter) {
            $rows = array_values(
                array_filter($rows, static function ($row) use ($site_id_filter) {
                    return (string) $row['site_id'] === (string) $site_id_filter;
                })
            );
        }

        switch ($filter) {
            case 'used':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return !empty($r['installed']);
                    })
                );
                break;
            case 'not-used':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        $origin = isset($r['origin']) ? (string) $r['origin'] : 'Unknown';
                        return empty($r['installed']) && 'Unknown' !== $origin;
                    })
                );
                break;
            case 'unknown':
                $rows = array_values(
                    array_filter($rows, static function ($r) {
                        return 'Unknown' === (isset($r['origin']) ? (string) $r['origin'] : 'Unknown');
                    })
                );
                break;
        }

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $rows = array_values(
                array_filter($rows, static function ($r) use ($search_lc) {
                    return false !== mb_strpos(mb_strtolower(isset($r['hook']) ? $r['hook'] : '', 'UTF-8'), $search_lc, 0, 'UTF-8');
                })
            );
        }

        usort($rows, static function ($a, $b) use ($orderby, $order) {
            if (in_array($orderby, ['timestamp', 'site_id'], true)) {
                $cmp = intval(isset($a[$orderby]) ? $a[$orderby] : 0) <=> intval(isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }
            return 'asc' === $order ? $cmp : -$cmp;
        });

        $total = count($rows);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $page_rows = array_slice($rows, ($paged - 1) * $per_page, $per_page);

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Cron Jobs', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Cron Jobs?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'WordPress uses a built-in system called WP-Cron to automate scheduled tasks. This system handles background operations such as checking for core updates, publishing scheduled posts, sending email notifications, or running backup plugins without requiring manual intervention.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'All scheduled tasks are stored inside a single option within the wp_options table. Over time, uninstalled plugins or poorly coded themes can leave behind orphaned cron jobs that continue to trigger or fail in the background. When this list grows excessively, it bloats the database, increases server overhead, and can significantly slow down your website page load times.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('cron');

        $filter_options = [
            'all' => __('All cron jobs', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused cron jobs', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'cron',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_cron_view'),
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';
        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Cron Jobs', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Cron Jobs', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' . ' value="' . esc_attr($search) . '"' . ' placeholder="' . esc_attr__('Search by hook…', 'codingbunny-database-cleaner') . '"' . ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_opts)) {
            $base_url = add_query_arg(
                [
                    'status' => $filter,
                    'orderby' => $orderby,
                    'order' => $order,
                    'cbdc_nonce_view' => wp_create_nonce('cbdc_cron_view'),
                ],
                remove_query_arg('cbdc_site_id')
            );
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-cron" onchange="window.location=\'' . esc_js(esc_url_raw($base_url)) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_opts as $sid => $label) {
                echo '<option value="' . esc_attr((string) $sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('cron');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-cron-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_cron_bulk" />';
        wp_nonce_field('cbdc_delete_cron_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-cron" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected cron jobs', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected cron jobs?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected cron jobs', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-cron-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_unused > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all unused cron jobs? This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: Number of unused cron jobs */
        echo esc_html(sprintf(__('Delete unused cron jobs (%d)', 'codingbunny-database-cleaner'), $count_unused));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'cron', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 7 : 6;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-cron');
        $this->print_sortable_header('hook', __('Hook', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        $this->print_sortable_header('timestamp', __('Next run', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        $this->print_sortable_header('schedule', __('Frequency', 'codingbunny-database-cleaner'), $orderby, $order, 'cron', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No cron events found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            $date_format = get_option('date_format') . ' ' . get_option('time_format');
            foreach ($page_rows as $row) {
                $this->render_cron_row($row, $date_format, $now);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'cron', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_cron_row(array $row, $date_format, $now)
    {
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $timestamp = isset($row['timestamp']) ? (int) $row['timestamp'] : 0;
        $key = isset($row['key']) ? (string) $row['key'] : '';
        $schedule = isset($row['schedule']) ? (string) $row['schedule'] : '';
        $frequency = isset($row['frequency']) ? (string) $row['frequency'] : '';
        $site_id = isset($row['site_id']) ? $row['site_id'] : get_main_site_id();
        $is_deletable = $this->is_cron_row_deletable($row);
        $is_overdue = $timestamp > 0 && $timestamp < $now;

        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        $origins = array_values(array_unique(array_filter($origins)));

        $allowed_kses = ['span' => ['class' => []], 'br' => []];
        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'cron']) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge_class = $o_installed ? 'cbdc-origin-badge-installed' : 'cbdc-origin-badge-not-installed';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . '<span class="' . esc_attr($badge_class) . '"></span> ' . esc_html($o_label) . '</span>';
            }
        }

        $next_run_label = $timestamp > 0 ? wp_date($date_format, $timestamp) : '';
        $row_id = $hook . '|' . $timestamp . '|' . $key . '|' . $site_id;

        echo $is_overdue ? '<tr class="cbdc-row-overdue">' : '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-cron" name="items[]"' .
                ' value="' .
                esc_attr(wp_json_encode(['hook' => $hook, 'timestamp' => $timestamp, 'key' => $key, 'site_id' => $site_id])) .
                '"' .
                ' form="cbdc-form-cron-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">';
        echo '<a href="#"' .
            ' class="cbdc-preview-trigger"' .
            ' data-entity="cron"' .
            ' data-key="' .
            esc_attr($hook) .
            '"' .
            ' data-id="' .
            esc_attr((string) $timestamp) .
            '"' .
            ' data-site-id="' .
            esc_attr((string) $site_id) .
            '">' .
            esc_html($hook) .
            '</a>';
        echo '</td>';

        echo '<td>';
        if ('' !== $next_run_label) {
            echo esc_html($next_run_label);
            if ($is_overdue) {
                echo ' <span class="cbdc-overdue-badge">' . esc_html__('Overdue', 'codingbunny-database-cleaner') . '</span>';
            }
        } else {
            echo '&mdash;';
        }
        echo '</td>';

        echo '<td>';
        if ('' !== $frequency) {
            echo esc_html($frequency);
        } elseif ('' === $schedule) {
            echo '<span class="cbdc-cron-onetime">' . esc_html__('One-time', 'codingbunny-database-cleaner') . '</span>';
        } else {
            echo esc_html($schedule);
        }
        echo '</td>';

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';

        if (is_multisite()) {
            echo '<td>' . esc_html((string) $site_id) . '</td>';
        }

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_cron_single',
                    'cron_id' => rawurlencode($row_id),
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_cron_single_' . $row_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete this cron event?', 'codingbunny-database-cleaner')) .
                '\');">' .
                '<span class="dashicons dashicons-trash"></span> ' .
                esc_html__('Delete', 'codingbunny-database-cleaner') .
                '</a>';
        } else {
            echo '<button type="button" class="button button-small button-link-delete" disabled>' . '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete', 'codingbunny-database-cleaner') . '</button>';
        }
        echo '</div></td>';
        echo '</tr>';
    }

    public function handle_delete_cron_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_cron_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_unused'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_unused' === $bulk_action) {
            foreach ($this->collect_deletable_unused_cron() as $row) {
                $to_delete[] = [
                    'hook' => $row['hook'],
                    'timestamp' => $row['timestamp'],
                    'key' => $row['key'],
                    'site_id' => $row['site_id'],
                ];
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field((string) $json), true);
                if (is_array($decoded) && isset($decoded['hook'], $decoded['timestamp'], $decoded['key'], $decoded['site_id'])) {
                    $to_delete[] = [
                        'hook' => sanitize_text_field((string) $decoded['hook']),
                        'timestamp' => (int) $decoded['timestamp'],
                        'key' => sanitize_text_field((string) $decoded['key']),
                        'site_id' => absint($decoded['site_id']),
                    ];
                }
            }
        }

        $to_delete = array_values(
            array_filter($to_delete, static function ($item) {
                return !empty($item['hook']) && !empty($item['timestamp']) && !empty($item['key']);
            })
        );

        $to_delete = $this->filter_deletable_cron_items($to_delete);

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
            exit();
        }

        $deleted = cbdc_delete_cron_events($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('cron', $deleted > 0 ? 'cron_deleted' : 'nothing_to_delete'));
        exit();
    }

    public function handle_delete_cron_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $cron_id_raw = isset($_GET['cron_id']) ? sanitize_text_field(wp_unslash($_GET['cron_id'])) : '';
        $cron_id = rawurldecode($cron_id_raw);

        check_admin_referer('cbdc_delete_cron_single_' . $cron_id, 'cbdc_nonce');

        if ('' === $cron_id) {
            wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
            exit();
        }

        $parts = explode('|', $cron_id, 4);
        if (count($parts) < 4) {
            wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
            exit();
        }

        $candidate = [
            'hook' => sanitize_text_field((string) $parts[0]),
            'timestamp' => (int) $parts[1],
            'key' => sanitize_text_field((string) $parts[2]),
            'site_id' => absint($parts[3]),
        ];

        $allowed = $this->filter_deletable_cron_items([$candidate]);

        if (empty($allowed)) {
            wp_safe_redirect($this->get_admin_redirect_url('cron', 'invalid_request'));
            exit();
        }

        $deleted = cbdc_delete_cron_events($allowed);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('cron', $deleted > 0 ? 'cron_deleted' : 'invalid_request'));
        exit();
    }
}