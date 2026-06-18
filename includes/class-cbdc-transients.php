<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_TR_DB_CHUNK') || define('CBDC_TR_DB_CHUNK', 1000);
defined('CBDC_TR_CACHE_TTL') || define('CBDC_TR_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_TR_DELETE_BATCH') || define('CBDC_TR_DELETE_BATCH', 200);
defined('CBDC_TR_MAX_DELETES_PER_OPERATION') || define('CBDC_TR_MAX_DELETES_PER_OPERATION', 10000);
defined('CBDC_MULTISITE_MAX_SITES') || define('CBDC_MULTISITE_MAX_SITES', 200);
defined('CBDC_TR_CACHE_KEY_PREFIX') || define('CBDC_TR_CACHE_KEY_PREFIX', 'cbdc_transients_cache_');
defined('CBDC_TR_PER_PAGE_DEFAULT') || define('CBDC_TR_PER_PAGE_DEFAULT', 50);

function cbdc_transient_like_patterns()
{
    global $wpdb;
    return [
        'transient' => $wpdb->esc_like('_transient_') . '%',
        'site_transient' => $wpdb->esc_like('_site_transient_') . '%',
        'transient_timeout' => $wpdb->esc_like('_transient_timeout_') . '%',
        'site_transient_timeout' => $wpdb->esc_like('_site_transient_timeout_') . '%',
    ];
}

function cbdc_transients_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_TR_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_transients_cache_get($suffix = 'rows')
{
    $key = cbdc_transients_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_transients_cache_set($suffix, array $data)
{
    $key = cbdc_transients_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_TR_CACHE_TTL);
}

function cbdc_flush_transients_cache()
{
    wp_cache_flush_group('cbdc');
}

function cbdc_build_transients_data($search = '')
{
    global $wpdb;

    $search = sanitize_text_field((string) $search);
    $multisite = is_multisite();
    $like = cbdc_transient_like_patterns();
    $info = [];
    $total = 0;

    $sites = $multisite ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    foreach ((array) $sites as $site_id) {
        $site_id = (int) $site_id;

        if ($multisite) {
            switch_to_blog($site_id);
        }

        $search_clause = '';
        $search_params = [];

        if ('' !== $search) {
            $search_clause = ' AND option_name LIKE %s';
            $search_params[] = '%' . $wpdb->esc_like($search) . '%';
        }

        $count_sql = "SELECT COUNT(*) FROM {$wpdb->options}
            WHERE ( option_name LIKE %s OR option_name LIKE %s )
            AND option_name NOT LIKE %s
            AND option_name NOT LIKE %s{$search_clause}";

        $count_params = array_merge([$like['transient'], $like['site_transient'], $like['transient_timeout'], $like['site_transient_timeout']], $search_params);

        $this_total = (int) $wpdb->get_var($wpdb->prepare($count_sql, ...$count_params));

        $total += $this_total;
        $offset = 0;

        while ($offset < $this_total) {
            $list_sql = "SELECT option_name, option_value, LENGTH(option_value) AS val_len, autoload, option_id
                FROM {$wpdb->options}
                WHERE ( option_name LIKE %s OR option_name LIKE %s )
                AND option_name NOT LIKE %s
                AND option_name NOT LIKE %s{$search_clause}
                ORDER BY option_id ASC
                LIMIT %d OFFSET %d";

            $list_params = array_merge([$like['transient'], $like['site_transient'], $like['transient_timeout'], $like['site_transient_timeout']], $search_params, [CBDC_TR_DB_CHUNK, $offset]);

            $rows = $wpdb->get_results($wpdb->prepare($list_sql, ...$list_params), ARRAY_A);

            if (empty($rows)) {
                break;
            }

            $timeout_keys = [];
            foreach ($rows as $row) {
                $option_name = isset($row['option_name']) ? (string) $row['option_name'] : '';
                if ('' === $option_name) {
                    continue;
                }
                if (0 === strpos($option_name, '_site_transient_')) {
                    $name = substr($option_name, strlen('_site_transient_'));
                    $timeout_key = '_site_transient_timeout_' . $name;
                } else {
                    $name = substr($option_name, strlen('_transient_'));
                    $timeout_key = '_transient_timeout_' . $name;
                }
                $timeout_keys[$timeout_key] = $timeout_key;
            }

            if (!empty($timeout_keys)) {
                $placeholders = implode(',', array_fill(0, count($timeout_keys), '%s'));
                $trows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)", array_values($timeout_keys)), ARRAY_A);
                foreach ((array) $trows as $t) {
                    $timeout_map[(string) $t['option_name']] = (int) $t['option_value'];
                }
            }

            foreach ($rows as $row) {
                $option_name = isset($row['option_name']) ? (string) $row['option_name'] : '';
                if ('' === $option_name) {
                    continue;
                }
                if (0 === strpos($option_name, '_site_transient_')) {
                    $type = 'site_transient';
                    $name = substr($option_name, strlen('_site_transient_'));
                    $full_name = '_site_transient_' . $name;
                    $timeout_key = '_site_transient_timeout_' . $name;
                } else {
                    $type = 'transient';
                    $name = substr($option_name, strlen('_transient_'));
                    $full_name = '_transient_' . $name;
                    $timeout_key = '_transient_timeout_' . $name;
                }

                $val_len = isset($row['val_len']) ? (int) $row['val_len'] : 0;
                $autoload = isset($row['autoload']) ? (string) $row['autoload'] : '';
                $raw_value = isset($row['option_value']) ? (string) $row['option_value'] : '';
                $preview = mb_strlen($raw_value, 'UTF-8') > 80 ? mb_substr($raw_value, 0, 80, 'UTF-8') . '…' : $raw_value;
                $expiry = isset($timeout_map[$timeout_key]) ? $timeout_map[$timeout_key] : 0;

                if (preg_match('/^[a-f0-9]{32}$/', $name)) {
                    $det_all = ['origins' => ['WordPress core'], 'patterns' => []];
                } else {
                    $det_all = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($name, 'transient') : [];
                }

                $origins_matched = isset($det_all['origins']) ? (array) $det_all['origins'] : [];

                if (function_exists('cbdc_filter_active_origins')) {
                    $origins_matched = cbdc_filter_active_origins($origins_matched, ['needle' => $name, 'type' => 'transient']);
                }

                $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
                $installed_any = false;

                if (function_exists('cbdc_is_origin_installed')) {
                    foreach ($origins_matched as $om) {
                        if (cbdc_is_origin_installed($om, ['needle' => $name, 'type' => 'transient'])) {
                            $installed_any = true;
                            break;
                        }
                    }
                }

                $info[] = [
                    'name' => $name,
                    'full_name' => $full_name,
                    'type' => $type,
                    'value' => $preview,
                    'size_bytes' => $val_len,
                    'autoload' => $autoload,
                    'expiry' => $expiry,
                    'origin' => $origin,
                    'origins_matched' => $origins_matched,
                    'installed' => $installed_any ? 1 : 0,
                    'id' => isset($row['option_id']) ? (int) $row['option_id'] : 0,
                    'site_id' => $site_id,
                ];
            }

            $offset += CBDC_TR_DB_CHUNK;
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    return [
        'rows' => $info,
        'total' => $total,
    ];
}

function cbdc_get_transients_payload($search = '')
{
    $search = sanitize_text_field((string) $search);
    $suffix = '' === $search ? 'rows' : 'rows_' . md5($search);

    $cached = cbdc_transients_cache_get($suffix);
    if (false !== $cached) {
        return $cached;
    }

    $data = cbdc_build_transients_data($search);
    cbdc_transients_cache_set($suffix, $data);
    return $data;
}

function cbdc_get_transients_info($search = '')
{
    return cbdc_get_transients_payload($search)['rows'];
}

function cbdc_get_transients_count()
{
    return (int) cbdc_get_transients_payload('')['total'];
}

function cbdc_delete_transients_by_name($items)
{
    global $wpdb;

    $multisite = is_multisite();
    $items = array_values(
        array_filter((array) $items, static function ($i) {
            return is_array($i) && isset($i['name'], $i['type']);
        })
    );

    if (empty($items)) {
        return 0;
    }

    $max = (int) apply_filters('cbdc_tr_max_items_per_operation', CBDC_TR_MAX_DELETES_PER_OPERATION);
    if (count($items) > $max) {
        $items = array_slice($items, 0, $max);
    }

    $by_site = [];
    foreach ($items as $item) {
        $site = isset($item['site_id']) ? (int) $item['site_id'] : get_current_blog_id();
        $by_site[$site][] = $item;
    }

    $deleted = 0;

    foreach ($by_site as $site_id => $site_items) {
        if ($multisite) {
            switch_to_blog($site_id);
        }

        foreach ($site_items as $item) {
            $name = (string) $item['name'];
            $type = (string) $item['type'];

            if ('' === $name) {
                continue;
            }

            if ('site_transient' === $type && is_multisite()) {
                $option_name = '_site_transient_' . $name;
                $option_timeout_name = '_site_transient_timeout_' . $name;
                $table = $wpdb->sitemeta;
                $col = 'meta_key';
            } else {
                $option_name = 'site_transient' === $type ? '_site_transient_' . $name : '_transient_' . $name;
                $option_timeout_name = 'site_transient' === $type ? '_site_transient_timeout_' . $name : '_transient_timeout_' . $name;
                $table = $wpdb->options;
                $col = 'option_name';
            }

            $rows_deleted = $wpdb->delete($table, [$col => $option_name], ['%s']);

            $wpdb->delete($table, [$col => $option_timeout_name], ['%s']);

            wp_cache_delete($name, 'transient');
            wp_cache_delete($name, 'site-transient');

            if ($rows_deleted) {
                $deleted++;
            }
        }

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($deleted > 0) {
        cbdc_flush_transients_cache();
    }

    return $deleted;
}

function cbdc_delete_expired_transients()
{
    global $wpdb;

    $multisite = is_multisite();
    $deleted = 0;
    $batch = (int) apply_filters('cbdc_tr_delete_batch', CBDC_TR_DELETE_BATCH);
    $max = (int) apply_filters('cbdc_tr_max_deletes_per_operation', CBDC_TR_MAX_DELETES_PER_OPERATION);
    $sites = $multisite ? get_sites(['fields' => 'ids', 'number' => CBDC_MULTISITE_MAX_SITES]) : [get_current_blog_id()];

    foreach ((array) $sites as $site_id) {
        $site_id = (int) $site_id;

        if ($multisite) {
            switch_to_blog($site_id);
        }

        $like = cbdc_transient_like_patterns();
        $now = time();

        do {
            $expired_keys = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options}
                    WHERE ( option_name LIKE %s OR option_name LIKE %s )
                    AND option_value > 0
                    AND option_value < %d
                    ORDER BY option_id ASC
                    LIMIT %d",
                    $like['transient_timeout'],
                    $like['site_transient_timeout'],
                    $now,
                    $batch
                )
            );

            if (empty($expired_keys)) {
                break;
            }

            foreach ((array) $expired_keys as $timeout_key) {
                $timeout_key = (string) $timeout_key;

                if (0 === strpos($timeout_key, '_site_transient_timeout_') && is_multisite()) {
                    $name = substr($timeout_key, strlen('_site_transient_timeout_'));
                    $value_key = '_site_transient_' . $name;
                    $table = $wpdb->sitemeta;
                    $col = 'meta_key';
                } else {
                    $name = 0 === strpos($timeout_key, '_site_transient_timeout_') ? substr($timeout_key, strlen('_site_transient_timeout_')) : substr($timeout_key, strlen('_transient_timeout_'));
                    $value_key = 0 === strpos($timeout_key, '_site_transient_timeout_') ? '_site_transient_' . $name : '_transient_' . $name;
                    $table = $wpdb->options;
                    $col = 'option_name';
                }

                $rows_deleted = $wpdb->delete($table, [$col => $timeout_key], ['%s']);
                $wpdb->delete($table, [$col => $value_key], ['%s']);

                wp_cache_delete($name, 'transient');
                wp_cache_delete($name, 'site-transient');

                if ($rows_deleted) {
                    $deleted++;
                }

                if ($max > 0 && $deleted >= $max) {
                    break 2;
                }
            }
        } while (count($expired_keys) >= $batch);

        if ($multisite) {
            restore_current_blog();
        }
    }

    if ($deleted > 0) {
        cbdc_flush_transients_cache();
    }

    return $deleted;
}

trait CBDC_Admin_Transients
{
    protected function flush_transients_tab_cache()
    {
        wp_cache_delete('cbdc_cleanup_summary', 'transient');
        wp_cache_delete('cbdc_cleanup_summary_by_tab', 'transient');
        cbdc_flush_transients_cache();
    }

    protected function get_site_filter_options_transients()
    {
        if (!is_multisite()) {
            return [];
        }

        $sites = get_sites(['fields' => 'ids', 'number' => 0]);
        $options = [];

        foreach ($sites as $site_id) {
            $site_id = (int) $site_id;
            $site_obj = get_site($site_id);
            $label = $site_obj ? sprintf('Site %d — %s', $site_id, $site_obj->blogname) : sprintf('Site %d', $site_id);
            $options[$site_id] = $label;
        }

        return $options;
    }

    protected function render_transients_page($orderby, $order, $paged, $status)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['name', 'size_bytes', 'autoload', 'expiry'];
        $allowed_filters = ['all', 'expired', 'used', 'not-used', 'unknown'];

        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'expiry';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($status, $allowed_filters, true) ? $status : 'all';
        $paged = max(1, (int) $paged);
        $per_page = CBDC_TR_PER_PAGE_DEFAULT;
        $now = time();

        $site_id_filter = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all';

        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';

        $all_rows = cbdc_get_transients_info('');
        $site_options = $this->get_site_filter_options_transients();

        $counts = [
            'all' => 0,
            'expired' => 0,
            'used' => 0,
            'not-used' => 0,
            'unknown' => 0,
        ];

        foreach ($all_rows as $row) {
            if ('all' !== $site_id_filter && (string) $row['site_id'] !== (string) $site_id_filter) {
                continue;
            }
            $origin = isset($row['origin']) ? (string) $row['origin'] : 'Unknown';
            $installed = !empty($row['installed']);
            $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
            $expired = $expiry > 0 && $expiry < $now;

            $counts['all']++;
            if ($expired) {
                $counts['expired']++;
            }
            if ('Unknown' === $origin) {
                $counts['unknown']++;
            } elseif ($installed) {
                $counts['used']++;
            } else {
                $counts['not-used']++;
            }
        }

        $all_unused = array_values(
            array_filter($all_rows, function ($r) use ($site_id_filter) {
                if ('all' !== $site_id_filter && (string) $r['site_id'] !== (string) $site_id_filter) {
                    return false;
                }
                $installed = !empty($r['installed']);
                $origin = isset($r['origin']) ? (string) $r['origin'] : 'Unknown';
                return !$installed && 'Unknown' !== $origin && !in_array($origin, ['Core', 'WordPress', 'WordPress core'], true);
            })
        );
        $count_unused = count($all_unused);

        $filtered = $all_rows;

        if ('all' !== $site_id_filter) {
            $filtered = array_values(
                array_filter($filtered, function ($r) use ($site_id_filter) {
                    return (string) $r['site_id'] === (string) $site_id_filter;
                })
            );
        }

        if ('expired' === $filter) {
            $filtered = array_values(
                array_filter($filtered, function ($r) use ($now) {
                    $expiry = isset($r['expiry']) ? (int) $r['expiry'] : 0;
                    return $expiry > 0 && $expiry < $now;
                })
            );
        } elseif ('used' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return !empty($r['installed']);
                })
            );
        } elseif ('not-used' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return empty($r['installed']) && 'Unknown' !== (isset($r['origin']) ? (string) $r['origin'] : 'Unknown');
                })
            );
        } elseif ('unknown' === $filter) {
            $filtered = array_values(
                array_filter($filtered, static function ($r) {
                    return 'Unknown' === (isset($r['origin']) ? (string) $r['origin'] : 'Unknown');
                })
            );
        }

        if ('' !== $search) {
            $search_lc = mb_strtolower($search, 'UTF-8');
            $filtered = array_values(
                array_filter($filtered, static function ($r) use ($search_lc) {
                    return false !== mb_strpos(mb_strtolower(isset($r['full_name']) ? $r['full_name'] : '', 'UTF-8'), $search_lc, 0, 'UTF-8');
                })
            );
        }

        usort($filtered, static function ($a, $b) use ($orderby, $order) {
            if (in_array($orderby, ['size_bytes', 'expiry', 'site_id'], true)) {
                $cmp = intval(isset($a[$orderby]) ? $a[$orderby] : 0) <=> intval(isset($b[$orderby]) ? $b[$orderby] : 0);
            } else {
                $cmp = strcasecmp((string) (isset($a[$orderby]) ? $a[$orderby] : ''), (string) (isset($b[$orderby]) ? $b[$orderby] : ''));
            }
            return 'asc' === $order ? $cmp : -$cmp;
        });

        $total = count($filtered);
        $pages = max(1, (int) ceil($total / $per_page));
        $paged = min($paged, $pages);
        $rows = array_slice($filtered, ($paged - 1) * $per_page, $per_page);

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Transients', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What are WordPress Transients?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Transients are a temporary caching mechanism used by WordPress and plugins to store data with an expiration time. By saving resource-heavy information—such as external API responses, complex database queries, or remote weather data—transients prevent your site from recalculating or fetching this data on every page load.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How do they impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Transients are saved in the wp_options table, and while they are supposed to expire, WordPress does not automatically delete them from the database once they run out of time. Instead, expired transients often linger indefinitely unless triggered by a specific event. This creates massive database bloat, resulting in a cluttered wp_options table and slower database query times.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('transients');

        $filter_options = [
            'all' => __('All transients', 'codingbunny-database-cleaner'),
            'expired' => __('Expired transients', 'codingbunny-database-cleaner'),
            'not-used' => __('Unused transients', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'transients',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => '' !== $search ? $search : null,
                'cbdc_site_id' => is_multisite() && 'all' !== $site_id_filter ? $site_id_filter : null,
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Transients', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr($redirect_base) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Transients', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' . ' value="' . esc_attr($search) . '"' . ' placeholder="' . esc_attr__('Search by name…', 'codingbunny-database-cleaner') . '"' . ' autocomplete="off" />';
        echo '</label>';

        if (is_multisite() && !empty($site_options)) {
            $base_url = add_query_arg(['status' => $filter, 'orderby' => $orderby, 'order' => $order], remove_query_arg('cbdc_site_id'));
            echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
            echo '<span>' . esc_html__('Filter by site:', 'codingbunny-database-cleaner') . '</span>';
            echo '<select id="cbdc-site-filter-transients" onchange="window.location=\'' . esc_js($base_url) . '&cbdc_site_id=\'+this.value;">';
            echo '<option value="all"' . selected($site_id_filter, 'all', false) . '>' . esc_html__('All sites', 'codingbunny-database-cleaner') . '</option>';
            foreach ($site_options as $sid => $slabel) {
                echo '<option value="' . esc_attr($sid) . '"' . selected((string) $site_id_filter, (string) $sid, false) . '>' . esc_html($slabel) . '</option>';
            }
            echo '</select>';
            echo '</label>';
        }

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;margin-left:auto;">';
        echo '<span>' . esc_html__('Auto Clean', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('transients');
        echo '</label>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-transients-bulk">';
        echo '<input type="hidden" name="action" value="cbdc_delete_transients_bulk" />';
        wp_nonce_field('cbdc_delete_transients_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;align-items:center;gap:8px;margin:0;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-transient" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected transients', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected transients?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected transients', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-transient-count" style="margin-left:6px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        $has_unused = $count_unused > 0;
        $del_onclick = $has_unused ? "return confirm('" . esc_js(__('Delete all unused transients?', 'codingbunny-database-cleaner')) . "');" : '';

        echo '<button type="submit" name="cbdc-bulk-action" value="delete_unused"' .
            ' class="button button-small button-link-delete"' .
            (!$has_unused ? ' disabled="disabled"' : '') .
            ($del_onclick ? ' onclick="' . esc_attr($del_onclick) . '"' : '') .
            '>';
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: number of unused transients */
        echo esc_html(sprintf(__('Delete unused transients (%d)', 'codingbunny-database-cleaner'), $count_unused));
        echo '</button>';

        $has_expired = $counts['expired'] > 0;
        $exp_onclick = $has_expired ? "return confirm('" . esc_js(__('Delete all expired transients? This cannot be undone.', 'codingbunny-database-cleaner')) . "');" : '';

        echo '<button type="submit" name="cbdc-bulk-action" value="delete_expired"' .
            ' class="button button-small button-link-delete"' .
            (!$has_expired ? ' disabled="disabled"' : '') .
            ($exp_onclick ? ' onclick="' . esc_attr($exp_onclick) . '"' : '') .
            '>';
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: number of expired transients */
        echo esc_html(sprintf(__('Delete expired transients (%d)', 'codingbunny-database-cleaner'), $counts['expired']));
        echo '</button>';

        echo '</div>';

        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'transients', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        $colspan = is_multisite() ? 8 : 7;
        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-transient');
        $this->print_sortable_header('name', __('Transient name', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('size_bytes', __('Size', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('autoload', __('Autoload', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        $this->print_sortable_header('expiry', __('Expiry', 'codingbunny-database-cleaner'), $orderby, $order, 'transients', $filter);
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        if (is_multisite()) {
            echo '<th>' . esc_html__('Site', 'codingbunny-database-cleaner') . '</th>';
        }
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        $allowed_badge_tags = [
            'span' => ['class' => true],
        ];

        if (empty($rows)) {
            echo '<tr><td colspan="' . esc_attr($colspan) . '">' . esc_html__('No transients found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            $date_format = get_option('date_format') . ' ' . get_option('time_format');

            foreach ($rows as $row) {
                $name = isset($row['name']) ? (string) $row['name'] : '';
                $full_name = isset($row['full_name']) ? (string) $row['full_name'] : $name;
                $type = isset($row['type']) ? (string) $row['type'] : 'transient';
                $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
                $autoload_raw = isset($row['autoload']) ? (string) $row['autoload'] : '';
                $expiry = isset($row['expiry']) ? (int) $row['expiry'] : 0;
                $site_id = isset($row['site_id']) ? $row['site_id'] : get_main_site_id();
                $expired = $expiry > 0 && $expiry < $now;
                $installed = !empty($row['installed']);
                $is_deletable = !$installed || $expired;
                $autoload_label = function_exists('cbdc_autoload_label') ? cbdc_autoload_label($autoload_raw) : $autoload_raw;

                $row_classes = [];
                if ($expired) {
                    $row_classes[] = 'cbdc-row-expired';
                }
                $row_class_attr = !empty($row_classes) ? ' class="' . esc_attr(implode(' ', $row_classes)) . '"' : '';

                echo '<tr' . $row_class_attr . '>';

                if ($is_deletable) {
                    $item_value = wp_json_encode([
                        'name' => $name,
                        'type' => $type,
                        'site_id' => $site_id,
                    ]);
                    echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-transient" name="items[]" value="' . esc_attr($item_value) . '" /></td>';
                } else {
                    echo '<td style="text-align:center;"></td>';
                }

                echo '<td class="cbdc-mono">' .
                    '<a href="#"' .
                    ' class="cbdc-preview-trigger"' .
                    ' data-entity="' .
                    esc_attr($type) .
                    '"' .
                    ' data-key="' .
                    esc_attr($full_name) .
                    '"' .
                    ' data-site-id="' .
                    esc_attr((string) $site_id) .
                    '">' .
                    esc_html($full_name) .
                    '</a></td>';

                echo '<td>';
                echo esc_html(cbdc_format_size($size_bytes));
                echo '</td>';

                echo '<td>';
                if ('AUTO' === $autoload_label) {
                    echo '<span class="cbdc-autoload-on">' . esc_html__('AUTO', 'codingbunny-database-cleaner') . '</span>';
                } else {
                    echo '<span class="cbdc-autoload-off">' . esc_html($autoload_label) . '</span>';
                }
                echo '</td>';

                echo '<td>';
                if ($expiry > 0) {
                    echo '<span class="cbdc-expiry cbdc-expiry--valid">' . esc_html(wp_date($date_format, $expiry)) . '</span>';
                } else {
                    echo '<span class="cbdc-expiry cbdc-expiry--none">' . esc_html__('No expiry', 'codingbunny-database-cleaner') . '</span>';
                }
                echo '</td>';

                $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
                if (empty($origins) && isset($row['origin'])) {
                    $origins = [$row['origin']];
                }
                $origins = array_values(array_unique(array_filter($origins)));
                $origin_html_arr = [];

                if (empty($origins)) {
                    $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
                    $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
                } else {
                    foreach ($origins as $o) {
                        $o_label = (string) $o;
                        $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $name, 'type' => 'transient']) : false;
                        $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                        $badge = $o_installed ? '<span class="cbdc-origin-badge-installed"></span>' : '<span class="cbdc-origin-badge-not-installed"></span>';
                        $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . wp_kses($badge, $allowed_badge_tags) . ' ' . esc_html($o_label) . '</span>';
                    }
                }

                echo '<td>';
                echo implode('<br/>', $origin_html_arr);
                echo '</td>';

                if (is_multisite()) {
                    echo '<td>' . esc_html((string) $site_id) . '</td>';
                }

                echo '<td><div class="cbdc-actions-group">';
                if ($is_deletable) {
                    $del_url = add_query_arg(
                        [
                            'action' => 'cbdc_delete_transient_single',
                            'name' => $name,
                            'type' => $type,
                            'site_id' => $site_id,
                            'cbdc_nonce' => wp_create_nonce('cbdc_delete_transient_single_' . $type . '_' . $name),
                        ],
                        admin_url('admin-post.php')
                    );
                    echo '<a href="' .
                        esc_url($del_url) .
                        '"' .
                        ' class="button button-small button-link-delete"' .
                        ' onclick="return confirm(\'' .
                        esc_js(__('Delete this transient?', 'codingbunny-database-cleaner')) .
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
        }

        echo '</tbody></table>';

        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'transients', $orderby, $order, $filter);
        echo '</div>';

        echo '</form>';
    }

    public function handle_delete_transients_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_transients_bulk', 'cbdc_nonce_bulk');

        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : 'delete_selected';

        if ('delete_expired' === $bulk_action) {
            $deleted = cbdc_delete_expired_transients();
            $this->flush_transients_tab_cache();
            $this->flush_all_caches();
            wp_safe_redirect($this->get_admin_redirect_url('transients', $deleted > 0 ? 'transients_deleted' : 'invalid_request'));
            exit();
        }

        $all_rows = cbdc_get_transients_info('');
        $indexed = [];
        foreach ($all_rows as $r) {
            $indexed[$r['type'] . '|' . $r['name'] . '|' . $r['site_id']] = $r;
        }

        $to_delete = [];
        $skipped_locked = 0;

        if ('delete_unused' === $bulk_action) {
            foreach ($all_rows as $r) {
                $r_origin = isset($r['origin']) ? (string) $r['origin'] : 'Unknown';
                if (empty($r['installed']) && 'Unknown' !== $r_origin && !in_array($r_origin, ['Core', 'WordPress', 'WordPress core'], true)) {
                    $to_delete[] = [
                        'name' => $r['name'],
                        'type' => $r['type'],
                        'site_id' => $r['site_id'],
                    ];
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('sanitize_text_field', array_map('wp_unslash', (array) $_POST['items'])) : [];

            foreach ($items_raw as $raw) {
                $decoded = json_decode((string) $raw, true);
                if (!is_array($decoded) || !isset($decoded['name'], $decoded['type'])) {
                    continue;
                }
                $site_id = isset($decoded['site_id']) ? $decoded['site_id'] : get_current_blog_id();
                $ikey = sanitize_text_field($decoded['type']) . '|' . sanitize_text_field($decoded['name']) . '|' . $site_id;

                if (!isset($indexed[$ikey])) {
                    continue;
                }

                $irow = $indexed[$ikey];
                $i_expiry = isset($irow['expiry']) ? (int) $irow['expiry'] : 0;
                $i_expired = $i_expiry > 0 && $i_expiry < time();

                if (!empty($irow['installed']) && !$i_expired) {
                    $skipped_locked++;
                    continue;
                }

                $to_delete[] = [
                    'name' => $indexed[$ikey]['name'],
                    'type' => $indexed[$ikey]['type'],
                    'site_id' => $indexed[$ikey]['site_id'],
                ];
            }
        }

        if (empty($to_delete)) {
            $notice = $skipped_locked > 0 ? 'nothing_to_delete' : 'invalid_request';
            wp_safe_redirect($this->get_admin_redirect_url('transients', $notice));
            exit();
        }

        $deleted = cbdc_delete_transients_by_name($to_delete);
        $this->flush_transients_tab_cache();
        wp_safe_redirect($this->get_admin_redirect_url('transients', $deleted > 0 ? 'transients_deleted' : 'invalid_request'));
        exit();
    }

    public function handle_delete_transient_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $name = isset($_GET['name']) ? sanitize_text_field(wp_unslash($_GET['name'])) : '';
        $type = isset($_GET['type']) && 'site_transient' === $_GET['type'] ? 'site_transient' : 'transient';
        $site_id = isset($_GET['site_id']) ? sanitize_text_field(wp_unslash($_GET['site_id'])) : (string) get_current_blog_id();

        check_admin_referer('cbdc_delete_transient_single_' . $type . '_' . $name, 'cbdc_nonce');

        if ('' === $name) {
            wp_safe_redirect($this->get_admin_redirect_url('transients', 'invalid_request'));
            exit();
        }

        $all_rows = cbdc_get_transients_info('');
        $deleted = 0;

        foreach ($all_rows as $r) {
            $r_expiry = isset($r['expiry']) ? (int) $r['expiry'] : 0;
            $r_expired = $r_expiry > 0 && $r_expiry < time();

            if ($r['name'] === $name && $r['type'] === $type && (string) $r['site_id'] === (string) $site_id && (empty($r['installed']) || $r_expired)) {
                $deleted = cbdc_delete_transients_by_name([
                    [
                        'name' => $r['name'],
                        'type' => $r['type'],
                        'site_id' => $r['site_id'],
                    ],
                ]);
                break;
            }
        }

        $this->flush_transients_tab_cache();
        wp_safe_redirect($this->get_admin_redirect_url('transients', $deleted > 0 ? 'transients_deleted' : 'invalid_request'));
        exit();
    }
}