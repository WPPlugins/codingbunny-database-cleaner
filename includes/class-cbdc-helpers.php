<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('CBDC_STATE_CACHE_GROUP')) {
    define('CBDC_STATE_CACHE_GROUP', 'cbdc');
}

if (!defined('CBDC_ANALYZE_LOCK_OPTION')) {
    define('CBDC_ANALYZE_LOCK_OPTION', 'cbdc_analyze_tables_last_run');
}

if (!defined('CBDC_ANALYZE_DEFAULT_INTERVAL')) {
    define('CBDC_ANALYZE_DEFAULT_INTERVAL', 43200);
}

if (!defined('CBDC_SUMMARY_TRANSIENT')) {
    define('CBDC_SUMMARY_TRANSIENT', 'cbdc_cleanup_summary_v2');
}

if (!defined('CBDC_INSIGHT_TRANSIENT')) {
    define('CBDC_INSIGHT_TRANSIENT', 'cbdc_insight_cache_v2');
}

if (!function_exists('cbdc_data_cache_signature')) {
    function cbdc_data_cache_signature($refresh = false)
    {
        static $signature = null;

        if (!$refresh && null !== $signature) {
            return $signature;
        }

        $parts = [];

        $versions = [
            'cbdc_tables_cache_version',
            'cbdc_options_cache_version',
            'cbdc_postmeta_cache_version',
            'cbdc_usermeta_cache_version',
            'cbdc_termmeta_cache_version',
            'cbdc_commentmeta_cache_version',
            'cbdc_transients_cache_version',
            'cbdc_cron_cache_version',
            'cbdc_as_cache_version',
            'cbdc_as_log_cache_version',
            'cbdc_posttypes_cache_version',
            'cbdc_posts_cache_version',
            'cbdc_comments_cache_version',
            'cbdc_term_relationships_cache_version',
            'cbdc_oembed_cache_version',
            'cbdc_get_origin_cache_version',
        ];

        foreach ($versions as $fn) {
            $parts[] = function_exists($fn) ? (string) $fn() : '0';
        }

        $parts[] = is_multisite() ? (string) get_current_blog_id() : '0';

        $signature = md5(implode('|', $parts));

        return $signature;
    }
}

trait CBDC_Admin_Helpers
{
    private static $cbdc_state_cache = [];

    private function get_tab_meta_key_map()
    {
        return [
            'tables' => self::META_TABLES_STATE,
            'options' => self::META_OPTIONS_STATE,
            'postmeta' => self::META_POSTMETA_STATE,
            'usermeta' => self::META_USERMETA_STATE,
            'termmeta' => self::META_TERMMETA_STATE,
            'commentmeta' => self::META_COMMENTMETA_STATE,
            'transients' => self::META_TRANSIENTS_STATE,
            'cron' => self::META_CRON_STATE,
            'action-scheduler' => self::META_ACTION_SCHEDULER_STATE,
            'action-scheduler-logs' => self::META_ACTION_SCHEDULER_LOGS_STATE,
            'posttypes' => self::META_POSTTYPES_STATE,
            'posts' => self::META_POSTS_STATE,
            'comments' => self::META_COMMENTS_STATE,
            'term-relationships' => self::META_TERM_RELATIONSHIPS_STATE,
            'oembed' => self::META_OEMBED_STATE,
        ];
    }

    private function get_tab_state_defaults()
    {
        return [
            'tables' => ['orderby' => 'size_bytes', 'order' => 'desc', 'paged' => 1],
            'options' => ['orderby' => 'name', 'order' => 'asc', 'paged' => 1],
            'postmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'usermeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'termmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'commentmeta' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
            'transients' => ['orderby' => 'expiry', 'order' => 'asc', 'paged' => 1],
            'cron' => ['orderby' => 'timestamp', 'order' => 'asc', 'paged' => 1],
            'action-scheduler' => ['orderby' => 'date', 'order' => 'asc', 'paged' => 1],
            'action-scheduler-logs' => ['orderby' => 'log_id', 'order' => 'desc', 'paged' => 1],
            'posttypes' => ['orderby' => 'total', 'order' => 'desc', 'paged' => 1],
            'posts' => ['orderby' => 'post_id', 'order' => 'desc', 'paged' => 1],
            'comments' => ['orderby' => 'comment_id', 'order' => 'desc', 'paged' => 1],
            'term-relationships' => ['orderby' => 'object_id', 'order' => 'asc', 'paged' => 1],
            'oembed' => ['orderby' => 'meta_key', 'order' => 'asc', 'paged' => 1],
        ];
    }

    private function normalize_persisted_state($state, array $default)
    {
        if (!is_array($state)) {
            $state = [];
        }

        $state = array_merge($default, $state);

        $orderby = isset($state['orderby']) ? sanitize_key((string) $state['orderby']) : '';
        $order = isset($state['order']) ? strtolower(sanitize_key((string) $state['order'])) : '';

        return [
            'orderby' => '' !== $orderby ? $orderby : (string) $default['orderby'],
            'order' => in_array($order, ['asc', 'desc'], true) ? $order : (string) $default['order'],
            'paged' => max(1, absint(isset($state['paged']) ? $state['paged'] : 1)),
        ];
    }

    protected function get_persisted_state($tab)
    {
        $tab = (string) $tab;
        $defaults = $this->get_tab_state_defaults();
        $default = isset($defaults[$tab]) ? $defaults[$tab] : $defaults['tables'];

        $meta_keys = $this->get_tab_meta_key_map();
        $key = isset($meta_keys[$tab]) ? $meta_keys[$tab] : self::META_TABLES_STATE;

        if (isset(self::$cbdc_state_cache[$key])) {
            return self::$cbdc_state_cache[$key];
        }

        $meta = get_user_meta(get_current_user_id(), $key, true);
        self::$cbdc_state_cache[$key] = $this->normalize_persisted_state($meta, $default);

        return self::$cbdc_state_cache[$key];
    }

    protected function set_persisted_state($tab, $state)
    {
        if (!is_array($state)) {
            return;
        }

        $tab = (string) $tab;
        $defaults = $this->get_tab_state_defaults();
        $default = isset($defaults[$tab]) ? $defaults[$tab] : $defaults['tables'];

        $meta_keys = $this->get_tab_meta_key_map();
        $key = isset($meta_keys[$tab]) ? $meta_keys[$tab] : self::META_TABLES_STATE;

        $normalized = $this->normalize_persisted_state($state, $default);
        $current = $this->get_persisted_state($tab);

        if ($current === $normalized) {
            return;
        }

        $user_id = get_current_user_id();

        if ($user_id > 0) {
            update_user_meta($user_id, $key, $normalized);
        }

        self::$cbdc_state_cache[$key] = $normalized;
    }

    protected function flush_all_caches()
    {
        wp_cache_delete('cbdc_cleanup_summary', 'transient');
        wp_cache_delete('cbdc_cleanup_summary_by_tab', 'transient');

        delete_site_transient(CBDC_SUMMARY_TRANSIENT);
        delete_site_transient(CBDC_INSIGHT_TRANSIENT);

        $flush_functions = function_exists('cbdc_data_cache_flushers') ? (array) cbdc_data_cache_flushers() : [
            'cbdc_flush_tables_cache',
            'cbdc_flush_options_cache',
            'cbdc_flush_transients_cache',
            'cbdc_flush_postmeta_cache',
            'cbdc_flush_usermeta_cache',
            'cbdc_flush_termmeta_cache',
            'cbdc_flush_commentmeta_cache',
            'cbdc_flush_cron_cache',
            'cbdc_flush_as_cache',
            'cbdc_flush_as_log_cache',
            'cbdc_flush_posttypes_cache',
            'cbdc_flush_posts_cache',
            'cbdc_flush_comments_cache',
            'cbdc_flush_term_relationships_cache',
            'cbdc_flush_oembed_cache',
        ];

        foreach ($flush_functions as $fn) {
            if (function_exists($fn)) {
                $fn();
            }
        }

        if (function_exists('cbdc_data_cache_signature')) {
            cbdc_data_cache_signature(true);
        }

        if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
            wp_cache_flush_group(CBDC_STATE_CACHE_GROUP);
        }

        if ((bool) apply_filters('cbdc_run_analyze_after_flush', true)) {
            $this->run_analyze_tables();
        }
    }

    protected function run_analyze_tables()
    {
        $interval = (int) apply_filters('cbdc_analyze_tables_interval', CBDC_ANALYZE_DEFAULT_INTERVAL);
        $last = (int) get_site_option(CBDC_ANALYZE_LOCK_OPTION, 0);
        $now = time();

        if ($interval > 0 && $last > 0 && $now - $last < $interval) {
            return;
        }

        update_site_option(CBDC_ANALYZE_LOCK_OPTION, $now);

        global $wpdb;

        $prefix = $wpdb->esc_like($wpdb->prefix);

        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $prefix . '%')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (empty($tables)) {
            return;
        }

        $max = (int) apply_filters('cbdc_analyze_tables_max', 50);

        if ($max > 0) {
            $tables = array_slice($tables, 0, $max);
        }

        $known = array_flip(array_map('strval', $tables));

        foreach ($tables as $table) {
            $table = (string) $table;

            if (!isset($known[$table]) || 1 !== preg_match('/^[A-Za-z0-9_$]+$/', $table)) {
                continue;
            }

            $wpdb->query('ANALYZE TABLE `' . $table . '`'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    protected function get_admin_notice_map()
    {
        return [
            'table_deleted' => ['updated', __('Table deleted.', 'codingbunny-database-cleaner')],
            'tables_deleted' => ['updated', __('Selected tables have been deleted.', 'codingbunny-database-cleaner')],
            'option_deleted' => ['updated', __('Option deleted.', 'codingbunny-database-cleaner')],
            'autoload_updated' => ['updated', __('Autoload updated.', 'codingbunny-database-cleaner')],
            'table_optimized' => ['updated', __('Table optimized.', 'codingbunny-database-cleaner')],
            'tables_optimized' => ['updated', __('Selected tables have been optimized.', 'codingbunny-database-cleaner')],
            'table_converted' => ['updated', __('Table converted to InnoDB.', 'codingbunny-database-cleaner')],
            'tables_converted' => ['updated', __('Selected tables have been converted to InnoDB.', 'codingbunny-database-cleaner')],
            'table_repaired' => ['updated', __('Table repaired.', 'codingbunny-database-cleaner')],
            'tables_repaired' => ['updated', __('Selected tables have been repaired.', 'codingbunny-database-cleaner')],
            'postmeta_deleted' => ['updated', __('Post meta deleted.', 'codingbunny-database-cleaner')],
            'usermeta_deleted' => ['updated', __('User meta deleted.', 'codingbunny-database-cleaner')],
            'termmeta_deleted' => ['updated', __('Term meta deleted.', 'codingbunny-database-cleaner')],
            'commentmeta_deleted' => ['updated', __('Comment meta deleted.', 'codingbunny-database-cleaner')],
            'transients_deleted' => ['updated', __('Transients deleted.', 'codingbunny-database-cleaner')],
            'cron_deleted' => ['updated', __('Cron events deleted.', 'codingbunny-database-cleaner')],
            'as_deleted' => ['updated', __('Action Scheduler actions deleted.', 'codingbunny-database-cleaner')],
            'as_log_deleted' => ['updated', __('Action Scheduler logs deleted.', 'codingbunny-database-cleaner')],
            'posts_deleted' => ['updated', __('Posts deleted.', 'codingbunny-database-cleaner')],
            'posttypes_deleted' => ['updated', __('Post types cleaned up.', 'codingbunny-database-cleaner')],
            'comments_deleted' => ['updated', __('Comments deleted.', 'codingbunny-database-cleaner')],
            'tr_deleted' => ['updated', __('Term relationships deleted.', 'codingbunny-database-cleaner')],
            'oembed_deleted' => ['updated', __('oEmbed cache deleted.', 'codingbunny-database-cleaner')],
            'cache_flushed' => ['updated', __('Data refreshed successfully.', 'codingbunny-database-cleaner')],
            'enhanced_cleanup_done' => ['updated', __('Enhanced cleanup completed successfully. Your database has been optimized.', 'codingbunny-database-cleaner')],
            'enhanced_cleanup_partial' => ['notice notice-warning', __('Enhanced cleanup ran within its time budget and did not finish. Run it again to continue.', 'codingbunny-database-cleaner')],
            'nothing_to_delete' => ['notice notice-warning', __('Nothing to delete.', 'codingbunny-database-cleaner')],
            'invalid_request' => ['notice notice-error', __('Invalid request.', 'codingbunny-database-cleaner')],
        ];
    }

    protected function print_admin_notice($notice)
    {
        $notice = sanitize_key((string) $notice);
        $map = $this->get_admin_notice_map();

        if (!isset($map[$notice])) {
            $notice = 'invalid_request';
        }

        $entry = $map[$notice];
        $auto_dismiss = (int) apply_filters('cbdc_notice_autodismiss_ms', 'autoload_updated' === $notice ? 2000 : 0, $notice);
        $attr = $auto_dismiss > 0 ? ' data-cbdc-autodismiss="' . esc_attr((string) $auto_dismiss) . '"' : '';

        echo '<div class="notice ' . esc_attr($entry[0]) . ' is-dismissible"' . $attr . '><p>' . esc_html($entry[1]) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    protected function is_cbdc_admin_screen()
    {
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ('' === $page) {
            return false;
        }

        return false !== strpos($page, 'codingbunny-database-cleaner') || false !== strpos($page, 'cbdc-report-match') || false !== strpos($page, 'cbdc-prefix-finder');
    }

    public function render_admin_notices()
    {
        if (!$this->is_cbdc_admin_screen()) {
            return;
        }

        $notice = isset($_GET['cbdc_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ('' === $notice) {
            return;
        }

        $this->print_admin_notice($notice);
    }

    protected function get_current_site_id_filter()
    {
        if (!is_multisite()) {
            return 'all';
        }

        $raw = isset($_GET['cbdc_site_id']) ? sanitize_text_field(wp_unslash($_GET['cbdc_site_id'])) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ('all' === $raw || '' === $raw) {
            return 'all';
        }

        $site_id = absint($raw);

        return $site_id > 0 ? (string) $site_id : 'all';
    }

    protected function maybe_add_site_id_arg(array $args, $site_id_filter)
    {
        if (is_multisite() && 'all' !== (string) $site_id_filter && '' !== (string) $site_id_filter) {
            $args['cbdc_site_id'] = (string) $site_id_filter;
        }

        return $args;
    }

    protected function get_current_search_term()
    {
        return isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    }

    protected function build_tab_url(array $overrides = [], $tab = '', $orderby = '', $order = '', $status = '', $paged = 1)
    {
        $args = [
            'page' => 'codingbunny-database-cleaner',
            'tab' => $tab,
            'orderby' => $orderby,
            'order' => $order,
            'paged' => max(1, (int) $paged),
            'status' => $status,
        ];

        $search = $this->get_current_search_term();

        if ('' !== $search) {
            $args['cbdc_search'] = $search;
        }

        $args = $this->maybe_add_site_id_arg($args, $this->get_current_site_id_filter());
        $args = array_merge($args, $overrides);

        return add_query_arg(array_filter($args, static function ($value) {
            return null !== $value && '' !== $value;
        }), admin_url('admin.php'));
    }

    protected function get_search_placeholder($tab)
    {
        $placeholder_map = [
            'tables' => __('Search by name…', 'codingbunny-database-cleaner'),
            'options' => __('Search by name…', 'codingbunny-database-cleaner'),
            'postmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'usermeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'termmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'commentmeta' => __('Search by meta key…', 'codingbunny-database-cleaner'),
            'transients' => __('Search by name…', 'codingbunny-database-cleaner'),
            'cron' => __('Search by hook…', 'codingbunny-database-cleaner'),
            'action-scheduler' => __('Search by hook…', 'codingbunny-database-cleaner'),
            'action-scheduler-logs' => __('Search by message…', 'codingbunny-database-cleaner'),
            'posttypes' => __('Search by post type…', 'codingbunny-database-cleaner'),
            'posts' => __('Search by title…', 'codingbunny-database-cleaner'),
            'comments' => __('Search by author…', 'codingbunny-database-cleaner'),
            'term-relationships' => __('Search by term or taxonomy…', 'codingbunny-database-cleaner'),
            'oembed' => __('Search by meta key…', 'codingbunny-database-cleaner'),
        ];

        return isset($placeholder_map[$tab]) ? $placeholder_map[$tab] : __('Search…', 'codingbunny-database-cleaner');
    }

    protected function print_search_bar($tab, $orderby, $order, $filter)
    {
        $tab = (string) $tab;
        $search = $this->get_current_search_term();
        $site_id_filter = $this->get_current_site_id_filter();

        $base_args = $this->maybe_add_site_id_arg(
            [
                'page' => 'codingbunny-database-cleaner',
                'tab' => $tab,
                'orderby' => (string) $orderby,
                'order' => (string) $order,
                'paged' => 1,
                'status' => (string) $filter,
            ],
            $site_id_filter
        );

        $placeholder = $this->get_search_placeholder($tab);

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="cbdc-search-form">';

        foreach ($base_args as $arg_name => $arg_value) {
            echo '<input type="hidden" name="' . esc_attr($arg_name) . '" value="' . esc_attr((string) $arg_value) . '" />';
        }

        echo '<div class="cbdc-search-wrap">';

        printf(
            '<input type="search" name="cbdc_search" id="cbdc-search-input" class="cbdc-search-input" value="%s" placeholder="%s" autocomplete="off" />',
            esc_attr($search),
            esc_attr($placeholder)
        );

        echo '<button type="submit" class="button cbdc-search-btn">' . esc_html__('Search', 'codingbunny-database-cleaner') . '</button>';

        if ('' !== $search) {
            echo '<a href="' . esc_url(add_query_arg($base_args, admin_url('admin.php'))) . '" class="button cbdc-search-clear">' . esc_html__('Clear', 'codingbunny-database-cleaner') . '</a>';
        }

        echo '</div></form>';
    }

    protected function print_filter_links($filters, $counts, $current_filter, $tab, $orderby, $order)
    {
        $filters = (array) $filters;
        $counts = (array) $counts;

        echo '<div class="cbdc-filters" role="navigation" aria-label="' . esc_attr__('Filters', 'codingbunny-database-cleaner') . '">';

        foreach ($filters as $key => $data) {
            $classes = 'cbdc-filter-link ' . (isset($data['class']) ? (string) $data['class'] : '');

            if ((string) $current_filter === (string) $key) {
                $classes .= ' is-active';
            }

            printf(
                '<a class="%1$s" href="%2$s"%3$s>%4$s <span class="cbdc-filter-count">(%5$s)</span></a>',
                esc_attr($classes),
                esc_url($this->build_tab_url(['status' => $key], $tab, $orderby, $order, $key, 1)),
                (string) $current_filter === (string) $key ? ' aria-current="true"' : '',
                esc_html(isset($data['label']) ? (string) $data['label'] : (string) $key),
                esc_html(number_format_i18n((int) ($counts[$key] ?? 0)))
            );
        }

        echo '</div>';
    }

    protected function print_sortable_header($col, $label, $orderby, $order, $tab, $status)
    {
        $is_active = (string) $col === (string) $orderby;
        $next_order = $is_active && 'asc' === $order ? 'desc' : 'asc';

        $icon = $is_active ? ('asc' === $order ? '&#9650;' : '&#9660;') : '<span class="cbdc-sort-icon-inactive">&#9650;&#9660;</span>';
        $aria = $is_active ? ('asc' === $order ? 'ascending' : 'descending') : 'none';

        printf(
            '<th class="%s" aria-sort="%s"><a class="cbdc-sort-link" href="%s">%s <span class="cbdc-sort-icon">%s</span></a></th>',
            esc_attr($is_active ? 'cbdc-col-sorted' : ''),
            esc_attr($aria),
            esc_url($this->build_tab_url(['orderby' => $col, 'order' => $next_order], $tab, $col, $next_order, $status, 1)),
            esc_html($label),
            wp_kses($icon, ['span' => ['class' => []]])
        );
    }

    protected function build_pagination_pages($current, $total, $window = 2)
    {
        $current = max(1, (int) $current);
        $total = max(1, (int) $total);
        $window = max(0, (int) $window);

        $pages = [1, $total];

        for ($i = max(2, $current - $window); $i <= min($total - 1, $current + $window); $i++) {
            $pages[] = $i;
        }

        $pages = array_values(array_unique(array_map('intval', $pages)));
        sort($pages, SORT_NUMERIC);

        return $pages;
    }

    protected function print_pagination($current, $total, $tab, $orderby, $order, $status)
    {
        $total = (int) $total;

        if ($total < 2) {
            return;
        }

        $current = min(max(1, (int) $current), $total);
        $search = $this->get_current_search_term();
        $site_id_filter = $this->get_current_site_id_filter();

        $build_url = function ($page) use ($tab, $orderby, $order, $status) {
            return $this->build_tab_url([], $tab, $orderby, $order, $status, $page);
        };

        echo '<nav class="cbdc-pagination" role="navigation" aria-label="' . esc_attr__('Pagination', 'codingbunny-database-cleaner') . '">';

        if ($current > 1) {
            printf('<a href="%s" rel="prev" class="cbdc-page-link cbdc-page-prev" aria-label="%s">&#8592;</a>', esc_url($build_url($current - 1)), esc_attr__('Previous page', 'codingbunny-database-cleaner'));
        } else {
            echo '<span class="cbdc-page-link cbdc-page-disabled" aria-disabled="true">&#8592;</span>';
        }

        $prev_page = null;

        foreach ($this->build_pagination_pages($current, $total) as $page) {
            if (null !== $prev_page && $page - $prev_page > 1) {
                echo '<span class="cbdc-page-gap">&hellip;</span>';
            }

            if ($page === $current) {
                printf('<span class="current" aria-current="page">%s</span>', esc_html(number_format_i18n($page)));
            } else {
                printf('<a href="%s" class="cbdc-page-link">%s</a>', esc_url($build_url($page)), esc_html(number_format_i18n($page)));
            }

            $prev_page = $page;
        }

        if ($current < $total) {
            printf('<a href="%s" rel="next" class="cbdc-page-link cbdc-page-next" aria-label="%s">&#8594;</a>', esc_url($build_url($current + 1)), esc_attr__('Next page', 'codingbunny-database-cleaner'));
        } else {
            echo '<span class="cbdc-page-link cbdc-page-disabled" aria-disabled="true">&#8594;</span>';
        }

        $hidden_fields = [
            'page' => 'codingbunny-database-cleaner',
            'tab' => (string) $tab,
            'orderby' => (string) $orderby,
            'order' => (string) $order,
            'status' => (string) $status,
        ];

        if ('' !== $search) {
            $hidden_fields['cbdc_search'] = $search;
        }

        $hidden_fields = $this->maybe_add_site_id_arg($hidden_fields, $site_id_filter);

        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="cbdc-page-jump">';

        foreach ($hidden_fields as $field_name => $field_value) {
            echo '<input type="hidden" name="' . esc_attr($field_name) . '" value="' . esc_attr((string) $field_value) . '" />';
        }

        printf(
            '<label class="cbdc-page-jump-label">%s<input type="number" name="paged" class="cbdc-page-jump-input" value="%d" min="1" max="%d" /></label>',
            esc_html__('Go to page:', 'codingbunny-database-cleaner'),
            (int) $current,
            (int) $total
        );

        echo '<button type="submit" class="button button-small cbdc-page-jump-btn">' . esc_html__('Go', 'codingbunny-database-cleaner') . '</button>';
        echo '</form>';
        echo '</nav>';
    }

    protected function get_origin_class($origin, $installed)
    {
        $class = 'cbdc-origin-text';
        $origin_norm = trim((string) $origin);

        if ('Unknown' === $origin_norm) {
            $class .= ' cbdc-origin-unknown';
        } elseif ($installed) {
            $class .= ' cbdc-origin-installed';
        } else {
            $class .= ' cbdc-origin-not-installed';
        }

        if (0 === strcasecmp($origin_norm, 'WordPress core') || 0 === strcasecmp($origin_norm, 'WordPress')) {
            $class .= ' cbdc-origin-wordpress-core';
        }

        if (0 === strcasecmp($origin_norm, 'WooCommerce')) {
            $class .= ' cbdc-origin-woocommerce';
        }

        return $class;
    }

    protected function get_engine_class($engine)
    {
        $upper = strtoupper(trim((string) $engine));
        $class = 'cbdc-engine-badge';

        if ('INNODB' === $upper) {
            $class .= ' cbdc-engine-innodb';
        } elseif ('MYISAM' === $upper) {
            $class .= ' cbdc-engine-myisam';
        } else {
            $class .= ' cbdc-engine-other';
        }

        return $class;
    }

    protected function get_admin_redirect_url($tab, $notice)
    {
        return add_query_arg(
            [
                'page' => 'codingbunny-database-cleaner',
                'tab' => sanitize_key((string) $tab),
                'cbdc_notice' => sanitize_key((string) $notice),
            ],
            admin_url('admin.php')
        );
    }

    protected function sanitize_string($value)
    {
        return sanitize_text_field(wp_unslash($value));
    }

    protected function sanitize_items_post()
    {
        $items_raw = isset($_POST['items']) ? (array) wp_unslash($_POST['items']) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $items = [];
        $seen = [];

        foreach ($items_raw as $item) {
            if (is_array($item)) {
                continue;
            }

            $item = sanitize_text_field((string) $item);

            if ('' === $item || isset($seen[$item])) {
                continue;
            }

            $seen[$item] = true;
            $items[] = $item;
        }

        return $items;
    }

    protected function print_bulk_checkbox_column_header($id = 'cbdc-bulk-check-all', $width = '30')
    {
        printf(
            '<th style="width:%1$spx;text-align:center;"><input type="checkbox" id="%2$s" aria-label="%3$s" /></th>',
            esc_attr($width),
            esc_attr($id),
            esc_attr__('Select all', 'codingbunny-database-cleaner')
        );
    }

    protected function print_bulk_checkbox_column_cell($item_value, $name = 'items[]', $class = 'cbdc-bulk-item', $form = '')
    {
        printf(
            '<td style="text-align:center;"><input type="checkbox" class="%1$s" name="%2$s" value="%3$s"%4$s aria-label="%5$s" /></td>',
            esc_attr($class),
            esc_attr($name),
            esc_attr($item_value),
            '' !== $form ? ' form="' . esc_attr($form) . '"' : '',
            esc_attr__('Select item', 'codingbunny-database-cleaner')
        );
    }

    protected function print_bulk_action_button($label, $confirm = '', $css_class = 'button button-small button-link-delete')
    {
        printf(
            '<button type="submit" class="%1$s"%2$s>%3$s</button>',
            esc_attr($css_class),
            '' !== (string) $confirm ? ' data-cbdc-confirm="' . esc_attr($confirm) . '"' : '',
            esc_html($label)
        );
    }
}
