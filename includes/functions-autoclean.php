<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AUTO_CLEAN_OPTION') || define('CBDC_AUTO_CLEAN_OPTION', 'cbdc_auto_clean_schedules');
defined('CBDC_AUTO_CLEAN_BATCH') || define('CBDC_AUTO_CLEAN_BATCH', 200);
defined('CBDC_AUTO_CLEAN_MAX_PER_RUN') || define('CBDC_AUTO_CLEAN_MAX_PER_RUN', 5000);
defined('CBDC_AUTO_CLEAN_LOCK_TTL') || define('CBDC_AUTO_CLEAN_LOCK_TTL', 15 * MINUTE_IN_SECONDS);
defined('CBDC_ENABLE_DB_OPERATIONS_LOG') || define('CBDC_ENABLE_DB_OPERATIONS_LOG', false);

function cbdc_auto_clean_log($message)
{
    if (!CBDC_ENABLE_DB_OPERATIONS_LOG) {
        return;
    }

    error_log('[CBDC AutoClean] ' . (string) $message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

function cbdc_auto_clean_max_per_run($type = '')
{
    $max = (int) apply_filters('cbdc_auto_clean_max_per_run', CBDC_AUTO_CLEAN_MAX_PER_RUN, $type);
    return $max > 0 ? $max : PHP_INT_MAX;
}

function cbdc_auto_clean_batch_size($type = '')
{
    $batch = (int) apply_filters('cbdc_auto_clean_batch', CBDC_AUTO_CLEAN_BATCH, $type);
    return max(1, $batch);
}

function cbdc_auto_clean_acquire_lock($type)
{
    $key = 'cbdc_auto_clean_lock_' . sanitize_key($type);

    if (false !== get_transient($key)) {
        return false;
    }

    set_transient($key, time(), (int) apply_filters('cbdc_auto_clean_lock_ttl', CBDC_AUTO_CLEAN_LOCK_TTL, $type));

    return true;
}

function cbdc_auto_clean_release_lock($type)
{
    delete_transient('cbdc_auto_clean_lock_' . sanitize_key($type));
}

function cbdc_auto_clean_wc_group_types($prefix, $groups)
{
    $types = [$prefix];

    foreach ((array) $groups as $group) {
        $group = (string) $group;

        if ('' === $group) {
            continue;
        }

        $types[] = $prefix . '-' . str_replace('_', '-', $group);
    }

    return $types;
}

function cbdc_auto_clean_wc_types()
{
    $types = [];

    if (function_exists('cbdc_wcp_summary_groups')) {
        $types = array_merge($types, cbdc_auto_clean_wc_group_types('wc-products', cbdc_wcp_summary_groups()));
    }

    if (function_exists('cbdc_wco_schedulable_groups')) {
        $types = array_merge($types, cbdc_auto_clean_wc_group_types('wc-orders', cbdc_wco_deletable_groups()));
    }

    if (function_exists('cbdc_wccp_schedulable_groups')) {
        $types = array_merge($types, cbdc_auto_clean_wc_group_types('wc-coupons', cbdc_wccp_deletable_groups()));
    }

    if (function_exists('cbdc_wcc_schedulable_groups')) {
        $types = array_merge($types, cbdc_auto_clean_wc_group_types('wc-customers', cbdc_wcc_deletable_groups()));
    }

    return array_values(array_unique($types));
}

function cbdc_auto_clean_wc_group_from_type($type, $prefix, $groups)
{
    $type = (string) $type;
    $prefix = (string) $prefix . '-';

    if (0 !== strpos($type, $prefix)) {
        return '';
    }

    $candidate = str_replace('-', '_', substr($type, strlen($prefix)));

    foreach ((array) $groups as $group) {
        if ((string) $group === $candidate) {
            return $candidate;
        }
    }

    return '';
}

function cbdc_auto_clean_wc_site_filter()
{
    return is_multisite() ? (string) get_current_blog_id() : 'all';
}

function cbdc_auto_clean_wc_delete_groups($type, array $groups, callable $delete)
{
    if (!function_exists('cbdc_wc_section_available') || !cbdc_wc_section_available() || empty($groups)) {
        return 0;
    }

    $remaining = cbdc_auto_clean_max_per_run($type);
    $deleted = 0;

    $limiter = static function () use (&$remaining) {
        return max(1, (int) $remaining);
    };

    add_filter('cbdc_wc_max_deletes_per_operation', $limiter);

    $site_filter = cbdc_auto_clean_wc_site_filter();

    foreach ($groups as $group) {
        if ($remaining <= 0) {
            break;
        }

        $removed = (int) $delete($group, $site_filter);

        if ($removed <= 0) {
            continue;
        }

        $deleted += $removed;
        $remaining -= $removed;
    }

    remove_filter('cbdc_wc_max_deletes_per_operation', $limiter);

    return $deleted;
}

function cbdc_auto_clean_run_wc_products($type = 'wc-products')
{
    if (!function_exists('cbdc_wcp_delete_group') || !function_exists('cbdc_wcp_summary_groups')) {
        return 0;
    }

    $all = cbdc_wcp_summary_groups();
    $groups = $all;

    if ('wc-products' !== $type) {
        $group = cbdc_auto_clean_wc_group_from_type($type, 'wc-products', $all);

        if ('' === $group) {
            return 0;
        }

        $groups = [$group];
    }

    return cbdc_auto_clean_wc_delete_groups($type, $groups, static function ($group_key, $site_filter) {
        return cbdc_wcp_delete_group($group_key, $site_filter);
    });
}

function cbdc_auto_clean_run_wc_orders($type = 'wc-orders')
{
    if (!function_exists('cbdc_wco_delete_group') || !function_exists('cbdc_wco_summary_groups') || !function_exists('cbdc_wco_schedulable_groups')) {
        return 0;
    }

    $groups = cbdc_wco_summary_groups();

    if ('wc-orders' !== $type) {
        $group = cbdc_auto_clean_wc_group_from_type($type, 'wc-orders', cbdc_wco_schedulable_groups());

        if ('' === $group) {
            return 0;
        }

        $groups = [$group];
    }

    return cbdc_auto_clean_wc_delete_groups($type, $groups, static function ($group_key, $site_filter) {
        return cbdc_wco_delete_group($group_key, $site_filter);
    });
}

function cbdc_auto_clean_run_wc_coupons($type = 'wc-coupons')
{
    if (!function_exists('cbdc_wccp_delete_group') || !function_exists('cbdc_wccp_summary_groups') || !function_exists('cbdc_wccp_schedulable_groups')) {
        return 0;
    }

    $groups = cbdc_wccp_summary_groups();

    if ('wc-coupons' !== $type) {
        $group = cbdc_auto_clean_wc_group_from_type($type, 'wc-coupons', cbdc_wccp_schedulable_groups());

        if ('' === $group) {
            return 0;
        }

        $groups = [$group];
    }

    return cbdc_auto_clean_wc_delete_groups($type, $groups, static function ($group_key, $site_filter) {
        return cbdc_wccp_delete_group($group_key, $site_filter);
    });
}

function cbdc_auto_clean_run_wc_customers($type = 'wc-customers')
{
    if (!function_exists('cbdc_wcc_delete_group') || !function_exists('cbdc_wcc_summary_groups') || !function_exists('cbdc_wcc_schedulable_groups')) {
        return 0;
    }

    $groups = cbdc_wcc_summary_groups();

    if ('wc-customers' !== $type) {
        $group = cbdc_auto_clean_wc_group_from_type($type, 'wc-customers', cbdc_wcc_schedulable_groups());

        if ('' === $group) {
            return 0;
        }

        $groups = [$group];
    }

    return cbdc_auto_clean_wc_delete_groups($type, $groups, static function ($group_key, $site_filter) {
        return cbdc_wcc_delete_group($group_key, $site_filter);
    });
}

function cbdc_auto_clean_get_supported_types()
{
    return apply_filters('cbdc_auto_clean_supported_types', array_merge([
        'postmeta',
        'usermeta',
        'termmeta',
        'commentmeta',
        'term-relationships',
        'action-scheduler-complete',
        'action-scheduler-failed',
        'action-scheduler-canceled',
        'action-scheduler-logs-completed',
        'action-scheduler-logs-failed',
        'action-scheduler-logs-canceled',
        'posts',
        'post-revisions',
        'post-autodrafts',
        'post-trashed',
        'comments',
        'comments-unapproved',
        'comments-spam',
        'comments-trashed',
        'comments-orphan',
        'comments-pingbacks',
        'comments-trackbacks',
        'transients',
        'transients-expired',
        'transients-unused',
        'oembed',
        'cron',
        'cron-unused',
    ], cbdc_auto_clean_wc_types()));
}

function cbdc_auto_clean_get_schedules()
{
    return [
        'off' => __('OFF', 'codingbunny-database-cleaner'),
        'hourly' => __('Every hour', 'codingbunny-database-cleaner'),
        'twicedaily' => __('Twice a day', 'codingbunny-database-cleaner'),
        'daily' => __('Daily', 'codingbunny-database-cleaner'),
        'weekly' => __('Weekly', 'codingbunny-database-cleaner'),
        'monthly' => __('Monthly', 'codingbunny-database-cleaner'),
    ];
}

function cbdc_auto_clean_get_schedule($type)
{
    $options = get_option(CBDC_AUTO_CLEAN_OPTION, []);
    $type = sanitize_key($type);

    return isset($options[$type]) ? (string) $options[$type] : 'off';
}

function cbdc_auto_clean_set_schedule($type, $schedule)
{
    $type = sanitize_key($type);
    $allowed = array_keys(cbdc_auto_clean_get_schedules());
    $schedule = in_array($schedule, $allowed, true) ? $schedule : 'off';

    $options = get_option(CBDC_AUTO_CLEAN_OPTION, []);
    $options = is_array($options) ? $options : [];
    $previous = isset($options[$type]) ? $options[$type] : 'off';
    $options[$type] = $schedule;
    update_option(CBDC_AUTO_CLEAN_OPTION, $options, false);

    cbdc_auto_clean_reschedule($type, $schedule, $previous);

    return $schedule;
}

function cbdc_auto_clean_hook_name($type)
{
    return 'cbdc_auto_clean_run_' . sanitize_key($type);
}

function cbdc_auto_clean_reschedule($type, $new_schedule, $previous_schedule)
{
    unset($previous_schedule);

    $hook = cbdc_auto_clean_hook_name($type);

    while (($timestamp = wp_next_scheduled($hook))) {
        wp_unschedule_event($timestamp, $hook);
    }

    if ('off' === $new_schedule) {
        return;
    }

    $recurrence_map = [
        'hourly' => 'hourly',
        'twicedaily' => 'twicedaily',
        'daily' => 'daily',
        'weekly' => 'weekly',
        'monthly' => 'cbdc_monthly',
    ];

    if (!isset($recurrence_map[$new_schedule])) {
        return;
    }

    wp_schedule_event(time() + MINUTE_IN_SECONDS, $recurrence_map[$new_schedule], $hook);
}

function cbdc_auto_clean_register_cron_interval($schedules)
{
    if (!isset($schedules['weekly'])) {
        $schedules['weekly'] = [
            'interval' => 7 * DAY_IN_SECONDS,
            'display' => __('Once a week', 'codingbunny-database-cleaner'),
        ];
    }

    if (!isset($schedules['cbdc_monthly'])) {
        $schedules['cbdc_monthly'] = [
            'interval' => 30 * DAY_IN_SECONDS,
            'display' => __('Once a month', 'codingbunny-database-cleaner'),
        ];
    }

    return $schedules;
}
add_filter('cron_schedules', 'cbdc_auto_clean_register_cron_interval'); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected

function cbdc_auto_clean_register_hooks()
{
    foreach (cbdc_auto_clean_get_supported_types() as $type) {
        $hook = cbdc_auto_clean_hook_name($type);

        add_action($hook, static function () use ($type) {
            cbdc_auto_clean_run($type);
        });
    }
}
add_action('init', 'cbdc_auto_clean_register_hooks');

function cbdc_auto_clean_run($type)
{
    $type = sanitize_key($type);

    if (!in_array($type, cbdc_auto_clean_get_supported_types(), true)) {
        return 0;
    }

    if (!cbdc_auto_clean_acquire_lock($type)) {
        cbdc_auto_clean_log(sprintf('run for "%s" skipped: another pass is still in flight', $type));
        return 0;
    }

    $deleted = 0;

    do_action('cbdc_auto_clean_before_run', $type);

    try {
        switch ($type) {
            case 'postmeta':
                $deleted = cbdc_auto_clean_run_postmeta();
                break;
            case 'usermeta':
                $deleted = cbdc_auto_clean_run_usermeta();
                break;
            case 'termmeta':
                $deleted = cbdc_auto_clean_run_termmeta();
                break;
            case 'commentmeta':
                $deleted = cbdc_auto_clean_run_commentmeta();
                break;
            case 'term-relationships':
                $deleted = cbdc_auto_clean_run_term_relationships();
                break;
            case 'action-scheduler-complete':
            case 'action-scheduler-failed':
            case 'action-scheduler-canceled':
                $deleted = cbdc_auto_clean_run_action_scheduler($type);
                break;
            case 'action-scheduler-logs-completed':
            case 'action-scheduler-logs-failed':
            case 'action-scheduler-logs-canceled':
                $deleted = cbdc_auto_clean_run_action_scheduler_logs($type);
                break;
            case 'posts':
            case 'post-revisions':
            case 'post-autodrafts':
            case 'post-trashed':
                $deleted = cbdc_auto_clean_run_posts($type);
                break;
            case 'comments':
            case 'comments-unapproved':
            case 'comments-spam':
            case 'comments-trashed':
            case 'comments-orphan':
            case 'comments-pingbacks':
            case 'comments-trackbacks':
                $deleted = cbdc_auto_clean_run_comments($type);
                break;
            case 'transients':
            case 'transients-expired':
            case 'transients-unused':
                $deleted = cbdc_auto_clean_run_transients($type);
                break;
            case 'oembed':
                $deleted = cbdc_auto_clean_run_oembed();
                break;
            case 'cron':
            case 'cron-unused':
                $deleted = cbdc_auto_clean_run_cron();
                break;
            case 'wc-products':
                $deleted = cbdc_auto_clean_run_wc_products($type);
                break;
            case 'wc-orders':
                $deleted = cbdc_auto_clean_run_wc_orders($type);
                break;
            case 'wc-coupons':
                $deleted = cbdc_auto_clean_run_wc_coupons($type);
                break;
            case 'wc-customers':
                $deleted = cbdc_auto_clean_run_wc_customers($type);
                break;
            default:
                if (0 === strpos($type, 'wc-products-')) {
                    $deleted = cbdc_auto_clean_run_wc_products($type);
                    break;
                }

                if (0 === strpos($type, 'wc-orders-')) {
                    $deleted = cbdc_auto_clean_run_wc_orders($type);
                    break;
                }

                if (0 === strpos($type, 'wc-coupons-')) {
                    $deleted = cbdc_auto_clean_run_wc_coupons($type);
                    break;
                }

                if (0 === strpos($type, 'wc-customers-')) {
                    $deleted = cbdc_auto_clean_run_wc_customers($type);
                    break;
                }

                $deleted = (int) apply_filters('cbdc_auto_clean_run_custom', 0, $type);
                break;
        }
    } finally {
        cbdc_auto_clean_release_lock($type);
    }

    $deleted = (int) apply_filters('cbdc_auto_clean_deleted_count', $deleted, $type);

    cbdc_auto_clean_log(sprintf('"%s" removed %d rows', $type, $deleted));

    do_action('cbdc_auto_clean_after_run', $type, $deleted);

    return $deleted;
}

function cbdc_auto_clean_prepare_meta_ids(array $rows, $type, $id_key = 'meta_id')
{
    $budget = cbdc_auto_clean_max_per_run($type);
    $seen = [];
    $out = [];

    foreach ($rows as $row) {
        if (count($out) >= $budget) {
            break;
        }

        $id = isset($row[$id_key]) ? (int) $row[$id_key] : 0;
        $site_id = isset($row['site_id']) ? (int) $row['site_id'] : 0;

        if ($id <= 0) {
            continue;
        }

        $key = $site_id . '_' . $id;

        if (isset($seen[$key])) {
            continue;
        }

        $seen[$key] = true;
        $out[] = [$id_key => $id, 'site_id' => $site_id];
    }

    return $out;
}

function cbdc_auto_clean_run_postmeta()
{
    if (!trait_exists('CBDC_Admin_Postmeta') || !function_exists('cbdc_delete_postmeta_by_ids')) {
        return 0;
    }

    $runner = new class {
        use CBDC_Admin_Postmeta;

        protected function get_origin_class($origin, $installed)
        {
            return '';
        }

        protected function get_admin_redirect_url($section, $message)
        {
            return admin_url('admin.php');
        }

        protected function flush_all_caches()
        {
            if (function_exists('cbdc_flush_postmeta_cache')) {
                cbdc_flush_postmeta_cache();
            }
        }

        public function collect()
        {
            return array_merge($this->collect_deletable_unused_postmeta(), $this->collect_deletable_orphaned_postmeta());
        }
    };

    $to_delete = cbdc_auto_clean_prepare_meta_ids($runner->collect(), 'postmeta');

    return empty($to_delete) ? 0 : (int) cbdc_delete_postmeta_by_ids($to_delete);
}

function cbdc_auto_clean_run_usermeta()
{
    if (!trait_exists('CBDC_Admin_Usermeta') || !function_exists('cbdc_delete_usermeta_by_ids')) {
        return 0;
    }

    $runner = new class {
        use CBDC_Admin_Usermeta;

        protected function get_origin_class($origin, $installed)
        {
            return '';
        }

        protected function get_admin_redirect_url($section, $message)
        {
            return admin_url('admin.php');
        }

        protected function flush_all_caches()
        {
            if (function_exists('cbdc_flush_usermeta_cache')) {
                cbdc_flush_usermeta_cache();
            }
        }

        public function collect()
        {
            return array_merge($this->collect_deletable_unused_usermeta(), $this->collect_deletable_orphaned_usermeta());
        }
    };

    $to_delete = cbdc_auto_clean_prepare_meta_ids($runner->collect(), 'usermeta', 'umeta_id');

    return empty($to_delete) ? 0 : (int) cbdc_delete_usermeta_by_ids($to_delete);
}

function cbdc_auto_clean_run_termmeta()
{
    if (!trait_exists('CBDC_Admin_Termmeta') || !function_exists('cbdc_delete_termmeta_by_ids')) {
        return 0;
    }

    $runner = new class {
        use CBDC_Admin_Termmeta;

        protected function get_origin_class($origin, $installed)
        {
            return '';
        }

        protected function get_admin_redirect_url($section, $message)
        {
            return admin_url('admin.php');
        }

        protected function flush_all_caches()
        {
            if (function_exists('cbdc_flush_termmeta_cache')) {
                cbdc_flush_termmeta_cache();
            }
        }

        public function collect()
        {
            return array_merge($this->collect_deletable_unused_termmeta(), $this->collect_deletable_orphaned_termmeta());
        }
    };

    $to_delete = cbdc_auto_clean_prepare_meta_ids($runner->collect(), 'termmeta');

    return empty($to_delete) ? 0 : (int) cbdc_delete_termmeta_by_ids($to_delete);
}

function cbdc_auto_clean_run_commentmeta()
{
    if (!trait_exists('CBDC_Admin_Commentmeta') || !function_exists('cbdc_delete_commentmeta_by_ids')) {
        return 0;
    }

    $runner = new class {
        use CBDC_Admin_Commentmeta;

        protected function get_origin_class($origin, $installed)
        {
            return '';
        }

        protected function get_admin_redirect_url($section, $message)
        {
            return admin_url('admin.php');
        }

        protected function flush_all_caches()
        {
            if (function_exists('cbdc_flush_commentmeta_cache')) {
                cbdc_flush_commentmeta_cache();
            }
        }

        public function collect()
        {
            $rows = [];

            if (method_exists($this, 'collect_deletable_unused_commentmeta')) {
                $rows = array_merge($rows, $this->collect_deletable_unused_commentmeta());
            }

            if (method_exists($this, 'collect_deletable_orphaned_commentmeta')) {
                $rows = array_merge($rows, $this->collect_deletable_orphaned_commentmeta());
            }

            return $rows;
        }
    };

    $to_delete = cbdc_auto_clean_prepare_meta_ids($runner->collect(), 'commentmeta');

    return empty($to_delete) ? 0 : (int) cbdc_delete_commentmeta_by_ids($to_delete);
}

function cbdc_auto_clean_run_term_relationships()
{
    if (function_exists('cbdc_delete_orphan_term_relationships')) {
        return (int) cbdc_delete_orphan_term_relationships();
    }

    if (function_exists('cbdc_term_relationships_delete_orphans')) {
        return (int) cbdc_term_relationships_delete_orphans();
    }

    cbdc_auto_clean_log('term-relationships: no deletion helper available, pass skipped');

    return (int) apply_filters('cbdc_auto_clean_run_custom', 0, 'term-relationships');
}

function cbdc_auto_clean_run_action_scheduler($type = '')
{
    if (!function_exists('cbdc_as_available') || !cbdc_as_available()) {
        return 0;
    }

    if (!function_exists('cbdc_collect_as_ids_by_status') || !function_exists('cbdc_delete_as_by_ids')) {
        return 0;
    }

    $status_map = [
        'action-scheduler-complete' => 'complete',
        'action-scheduler-failed' => 'failed',
        'action-scheduler-canceled' => 'canceled',
    ];

    $statuses = isset($status_map[$type]) ? [$status_map[$type]] : ['complete', 'failed', 'canceled'];

    $budget = cbdc_auto_clean_max_per_run($type);
    $to_delete = [];
    $seen = [];

    foreach ($statuses as $status) {
        if (count($to_delete) >= $budget) {
            break;
        }

        foreach (cbdc_collect_as_ids_by_status($status) as $entry) {
            if (count($to_delete) >= $budget) {
                break;
            }

            $action_id = is_array($entry) ? (isset($entry['action_id']) ? (int) $entry['action_id'] : 0) : (int) $entry;
            $site_id = is_array($entry) && isset($entry['site_id']) ? (int) $entry['site_id'] : (int) get_current_blog_id();

            if ($action_id <= 0) {
                continue;
            }

            $key = $site_id . '_' . $action_id;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $to_delete[] = ['action_id' => $action_id, 'site_id' => $site_id];
        }
    }

    return empty($to_delete) ? 0 : (int) cbdc_delete_as_by_ids($to_delete);
}

function cbdc_auto_clean_run_action_scheduler_logs($type = '')
{
    if (!function_exists('cbdc_as_logs_available') || !cbdc_as_logs_available()) {
        return 0;
    }

    if (!function_exists('cbdc_as_log_collect_ids_by_action_status') || !function_exists('cbdc_delete_as_logs_by_ids')) {
        return 0;
    }

    $type_map = [
        'action-scheduler-logs-completed' => 'complete',
        'action-scheduler-logs-failed' => 'failed',
        'action-scheduler-logs-canceled' => 'canceled',
    ];

    $all = !isset($type_map[$type]);
    $statuses = $all ? ['complete', 'failed', 'canceled'] : [$type_map[$type]];

    $budget = cbdc_auto_clean_max_per_run($type);
    $ids = [];
    $seen = [];

    foreach ($statuses as $as_status) {
        foreach ((array) cbdc_as_log_collect_ids_by_action_status($as_status) as $id) {
            if (count($ids) >= $budget) {
                break 2;
            }

            $id = (int) $id;

            if ($id > 0 && !isset($seen[$id])) {
                $seen[$id] = true;
                $ids[] = $id;
            }
        }
    }

    if ($all && count($ids) < $budget && function_exists('cbdc_as_log_collect_orphan_ids')) {
        foreach ((array) cbdc_as_log_collect_orphan_ids() as $id) {
            if (count($ids) >= $budget) {
                break;
            }

            $id = (int) $id;

            if ($id > 0 && !isset($seen[$id])) {
                $seen[$id] = true;
                $ids[] = $id;
            }
        }
    }

    return empty($ids) ? 0 : (int) cbdc_delete_as_logs_by_ids($ids);
}

function cbdc_auto_clean_run_transients($type)
{
    $deleted = 0;
    $wants_expired = 'transients-expired' === $type || 'transients' === $type;
    $wants_unused = 'transients-unused' === $type || 'transients' === $type;

    if ($wants_expired) {
        if (function_exists('cbdc_delete_expired_transients')) {
            $deleted += (int) cbdc_delete_expired_transients();
        } else {
            $deleted += cbdc_auto_clean_delete_expired_transients_fallback($type);
        }
    }

    if ($wants_unused && function_exists('cbdc_get_transients_info') && function_exists('cbdc_delete_transients_by_name')) {
        $budget = cbdc_auto_clean_max_per_run($type);
        $to_delete = [];

        foreach ((array) cbdc_get_transients_info('') as $row) {
            if (count($to_delete) >= $budget) {
                break;
            }

            if (!cbdc_auto_clean_is_unused_transient($row)) {
                continue;
            }

            $to_delete[] = [
                'name' => isset($row['name']) ? (string) $row['name'] : '',
                'type' => isset($row['type']) ? (string) $row['type'] : 'transient',
                'site_id' => isset($row['site_id']) ? (int) $row['site_id'] : 0,
            ];
        }

        if (!empty($to_delete)) {
            $deleted += (int) cbdc_delete_transients_by_name($to_delete);
        }
    }

    if ($deleted > 0 && function_exists('cbdc_flush_transients_cache')) {
        cbdc_flush_transients_cache();
    }

    return $deleted;
}

function cbdc_auto_clean_is_unused_transient($row)
{
    if (!is_array($row) || empty($row['name'])) {
        return false;
    }

    if (!empty($row['installed'])) {
        return false;
    }

    $origin = isset($row['origin']) ? trim((string) $row['origin']) : 'Unknown';

    if ('' === $origin || 'Unknown' === $origin) {
        return false;
    }

    foreach (['core', 'wordpress', 'wordpress core'] as $reserved) {
        if (0 === strcasecmp($origin, $reserved)) {
            return false;
        }
    }

    return true;
}

function cbdc_auto_clean_delete_expired_transients_fallback($type)
{
    global $wpdb;

    $budget = cbdc_auto_clean_max_per_run($type);
    $deleted = 0;

    $pairs = [
        ['_transient_timeout_', 'delete_transient'],
        ['_site_transient_timeout_', 'delete_site_transient'],
    ];

    foreach ($pairs as $pair) {
        list($prefix, $callback) = $pair;

        if (!function_exists($callback)) {
            continue;
        }

        $keys = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT option_name FROM ' .
                    $wpdb->options .
                    ' WHERE option_name LIKE %s AND option_value + 0 > 0 AND option_value + 0 < %d ORDER BY option_id ASC LIMIT %d',
                $wpdb->esc_like($prefix) . '%',
                time(),
                max(1, (int) $budget)
            )
        );

        foreach ((array) $keys as $key) {
            $key = (string) $key;

            if (0 !== strpos($key, $prefix)) {
                continue;
            }

            $name = substr($key, strlen($prefix));

            if ('' === $name) {
                continue;
            }

            call_user_func($callback, $name);
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_posts($type)
{
    global $wpdb;

    $deleted = 0;
    $budget = cbdc_auto_clean_max_per_run($type);
    $batch = cbdc_auto_clean_batch_size($type);

    $passes = [];

    if ('post-revisions' === $type || 'posts' === $type) {
        $passes[] = ['sql' => 'post_type = %s', 'value' => 'revision', 'revision' => true];
    }

    if ('post-autodrafts' === $type || 'posts' === $type) {
        $passes[] = ['sql' => 'post_status = %s', 'value' => 'auto-draft', 'revision' => false];
    }

    if ('post-trashed' === $type || 'posts' === $type) {
        $passes[] = ['sql' => 'post_status = %s', 'value' => 'trash', 'revision' => false];
    }

    $exclusion = function_exists('cbdc_posts_type_exclusion') ? cbdc_posts_type_exclusion('post_type') : ['sql' => '', 'params' => []];

    foreach ($passes as $pass) {
        while ($deleted < $budget) {
            $take = (int) min($batch, $budget - $deleted);

            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    'SELECT ID FROM ' . $wpdb->posts . ' WHERE ' . $pass['sql'] . ('' === $exclusion['sql'] ? '' : ' AND ' . $exclusion['sql']) . ' ORDER BY ID ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    array_merge([$pass['value']], $exclusion['params'], [$take])
                )
            );

            if (empty($ids)) {
                break;
            }

            foreach ($ids as $id) {
                $result = $pass['revision'] ? wp_delete_post_revision((int) $id) : wp_delete_post((int) $id, true);

                if ($result) {
                    $deleted++;
                }
            }

            if (count($ids) < $take) {
                break;
            }
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_comments($type)
{
    global $wpdb;

    $deleted = 0;
    $budget = cbdc_auto_clean_max_per_run($type);
    $batch = cbdc_auto_clean_batch_size($type);

    $status_map = [
        'comments-unapproved' => '0',
        'comments-spam' => 'spam',
        'comments-trashed' => 'trash',
    ];

    $type_map = [
        'comments-pingbacks' => 'pingback',
        'comments-trackbacks' => 'trackback',
    ];

    $passes = [];

    if ('comments' === $type) {
        foreach (array_values($status_map) as $status) {
            $passes[] = ['sql' => 'comment_approved = %s', 'value' => $status];
        }
    } elseif (isset($status_map[$type])) {
        $passes[] = ['sql' => 'comment_approved = %s', 'value' => $status_map[$type]];
    } elseif (isset($type_map[$type])) {
        $passes[] = ['sql' => 'comment_type = %s', 'value' => $type_map[$type]];
    } elseif ('comments-orphan' === $type) {
        $passes[] = ['orphan' => true];
    }

    $exclusion = function_exists('cbdc_comments_exclusion') ? cbdc_comments_exclusion() : ['sql' => '', 'params' => []];

    foreach ($passes as $pass) {
        while ($deleted < $budget) {
            $take = (int) min($batch, $budget - $deleted);

            if (!empty($pass['orphan'])) {
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT c.comment_ID FROM ' .
                            $wpdb->comments .
                            ' c LEFT JOIN ' .
                            $wpdb->posts .
                            ' p ON c.comment_post_ID = p.ID WHERE p.ID IS NULL' .
                            ('' === $exclusion['sql'] ? '' : ' AND ' . $exclusion['sql']) .
                            ' ORDER BY c.comment_ID ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                        array_merge($exclusion['params'], [$take])
                    )
                );
            } elseif ('' !== $exclusion['sql']) {
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT c.comment_ID FROM ' . $wpdb->comments . ' c WHERE c.' . $pass['sql'] . ' AND ' . $exclusion['sql'] . ' ORDER BY c.comment_ID ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                        array_merge([$pass['value']], $exclusion['params'], [$take])
                    )
                );
            } else {
                $ids = $wpdb->get_col(
                    $wpdb->prepare(
                        'SELECT comment_ID FROM ' . $wpdb->comments . ' WHERE ' . $pass['sql'] . ' ORDER BY comment_ID ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                        $pass['value'],
                        $take
                    )
                );
            }

            if (empty($ids)) {
                break;
            }

            foreach ($ids as $id) {
                if (wp_delete_comment((int) $id, true)) {
                    $deleted++;
                }
            }

            if (count($ids) < $take) {
                break;
            }
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_oembed()
{
    global $wpdb;

    $deleted = 0;
    $budget = cbdc_auto_clean_max_per_run('oembed');
    $batch = cbdc_auto_clean_batch_size('oembed');
    $like = $wpdb->esc_like('_oembed_') . '%';

    while ($deleted < $budget) {
        $take = (int) min($batch, $budget - $deleted);

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT meta_id, post_id FROM ' . $wpdb->postmeta . ' WHERE meta_key LIKE %s ORDER BY meta_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                $like,
                $take
            ),
            ARRAY_A
        );

        if (empty($rows)) {
            break;
        }

        $post_ids = [];

        foreach ($rows as $row) {
            $meta_id = isset($row['meta_id']) ? (int) $row['meta_id'] : 0;

            if ($meta_id <= 0) {
                continue;
            }

            if (delete_metadata_by_mid('post', $meta_id)) {
                $deleted++;
                $post_ids[(int) $row['post_id']] = true;
            }
        }

        foreach (array_keys($post_ids) as $post_id) {
            wp_cache_delete($post_id, 'post_meta');
        }

        if (count($rows) < $take) {
            break;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_cron()
{
    if (!trait_exists('CBDC_Admin_Cron') || !function_exists('cbdc_delete_cron_events')) {
        cbdc_auto_clean_log('cron: no deletable-item filter available, pass skipped');
        return 0;
    }

    $runner = new class {
        use CBDC_Admin_Cron;

        protected function get_origin_class($origin, $installed)
        {
            return '';
        }

        protected function get_admin_redirect_url($section, $message)
        {
            return admin_url('admin.php');
        }

        protected function flush_all_caches()
        {
            if (function_exists('cbdc_flush_cron_cache')) {
                cbdc_flush_cron_cache();
            }
        }

        public function collect()
        {
            if (method_exists($this, 'collect_deletable_unused_cron')) {
                $items = (array) $this->collect_deletable_unused_cron();
            } elseif (method_exists($this, 'collect_deletable_cron_items')) {
                $items = (array) $this->collect_deletable_cron_items();
            } else {
                return [];
            }

            return method_exists($this, 'filter_deletable_cron_items') ? (array) $this->filter_deletable_cron_items($items) : $items;
        }
    };

    $items = $runner->collect();

    if (empty($items)) {
        return 0;
    }

    $budget = cbdc_auto_clean_max_per_run('cron');

    if (count($items) > $budget) {
        $items = array_slice($items, 0, $budget);
    }

    return (int) cbdc_delete_cron_events($items);
}

function cbdc_auto_clean_unschedule_all()
{
    foreach (cbdc_auto_clean_get_supported_types() as $type) {
        $hook = cbdc_auto_clean_hook_name($type);

        while (($timestamp = wp_next_scheduled($hook))) {
            wp_unschedule_event($timestamp, $hook);
        }

        cbdc_auto_clean_release_lock($type);
    }
}

function cbdc_auto_clean_handle_ajax()
{
    check_ajax_referer('cbdc_auto_clean_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
    }

    $type = isset($_POST['meta_type']) ? sanitize_key(wp_unslash($_POST['meta_type'])) : '';
    $schedule = isset($_POST['schedule']) ? sanitize_key(wp_unslash($_POST['schedule'])) : 'off';

    if (!in_array($type, cbdc_auto_clean_get_supported_types(), true)) {
        wp_send_json_error(['message' => __('Invalid meta type.', 'codingbunny-database-cleaner')], 400);
    }

    $saved = cbdc_auto_clean_set_schedule($type, $schedule);

    wp_send_json_success([
        'schedule' => $saved,
        'nextRun' => (int) wp_next_scheduled(cbdc_auto_clean_hook_name($type)),
    ]);
}
add_action('wp_ajax_cbdc_auto_clean_set_schedule', 'cbdc_auto_clean_handle_ajax');

function cbdc_auto_clean_render_select($type, $position = 'right')
{
    $type = sanitize_key($type);
    $current = cbdc_auto_clean_get_schedule($type);
    $schedules = cbdc_auto_clean_get_schedules();
    $nonce = wp_create_nonce('cbdc_auto_clean_nonce');
    $class = 'cbdc-auto-clean-wrapper cbdc-auto-clean-' . $position;

    echo '<div class="' . esc_attr($class) . '">';
    echo '<select id="cbdc-auto-clean-' .
        esc_attr($type) .
        '" data-cbdc-auto-clean-type="' .
        esc_attr($type) .
        '" data-cbdc-auto-clean-nonce="' .
        esc_attr($nonce) .
        '" data-cbdc-previous-value="' .
        esc_attr($current) .
        '" class="cbdc-auto-clean-select">';

    foreach ($schedules as $value => $slabel) {
        echo '<option value="' . esc_attr($value) . '"' . selected($current, $value, false) . '>' . esc_html($slabel) . '</option>';
    }

    echo '</select>';
    echo '</div>';
}

function cbdc_auto_clean_enqueue_script()
{
    if (!is_admin() || !current_user_can('manage_options')) {
        return;
    }

    $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    if (false === strpos($page, 'codingbunny-database-cleaner')) {
        return;
    }

    $version = defined('CBDC_PLUGIN_VERSION') ? CBDC_PLUGIN_VERSION : false;

    wp_register_script('cbdc-auto-clean', false, [], $version, true);
    wp_enqueue_script('cbdc-auto-clean');
    wp_add_inline_script(
        'cbdc-auto-clean',
        'var cbdcAutoClean = ' .
            wp_json_encode([
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'confirmOn' => __('Auto clean will run automatically {schedule}. The database will be cleaned without further confirmation. Proceed?', 'codingbunny-database-cleaner'),
                'confirmOff' => __('Auto clean will be disabled. No automatic cleanup will run. Proceed?', 'codingbunny-database-cleaner'),
            ]) .
            ';'
    );
}
add_action('admin_enqueue_scripts', 'cbdc_auto_clean_enqueue_script');
