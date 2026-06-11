<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AUTO_CLEAN_OPTION') || define('CBDC_AUTO_CLEAN_OPTION', 'cbdc_auto_clean_schedules');

function cbdc_auto_clean_get_supported_types()
{
    return apply_filters('cbdc_auto_clean_supported_types', [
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
    ]);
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
    $hook = cbdc_auto_clean_hook_name($type);

    if ('off' !== $previous_schedule) {
        $timestamp = wp_next_scheduled($hook);
        if ($timestamp) {
            wp_unschedule_event($timestamp, $hook);
        }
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

    if (!wp_next_scheduled($hook)) {
        wp_schedule_event(time(), $recurrence_map[$new_schedule], $hook);
    }
}

function cbdc_auto_clean_register_cron_interval($schedules)
{
    if (!isset($schedules['cbdc_monthly'])) {
        $schedules['cbdc_monthly'] = [
            'interval' => 30 * DAY_IN_SECONDS,
            'display' => __('Once a month', 'codingbunny-database-cleaner'),
        ];
    }
    return $schedules;
}
add_filter('cron_schedules', 'cbdc_auto_clean_register_cron_interval');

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
    $deleted = 0;

    do_action('cbdc_auto_clean_before_run', $type);

    switch ($type) {
        case 'postmeta':
            $deleted = cbdc_auto_clean_run_postmeta();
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
    }

    $deleted = (int) apply_filters('cbdc_auto_clean_deleted_count', $deleted, $type);

    do_action('cbdc_auto_clean_after_run', $type, $deleted);

    return $deleted;
}

function cbdc_auto_clean_run_postmeta()
{
    if (!trait_exists('CBDC_Admin_Postmeta')) {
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
            cbdc_flush_postmeta_cache();
        }
    };

    $unused_rows = $runner->collect_deletable_unused_postmeta();
    $orphaned_rows = $runner->collect_deletable_orphaned_postmeta();
    $combined = array_merge($unused_rows, $orphaned_rows);

    $to_delete = [];
    $seen = [];
    foreach ($combined as $row) {
        $k = (int) $row['meta_id'] . '_' . $row['site_id'];
        if (!isset($seen[$k])) {
            $seen[$k] = true;
            $to_delete[] = [
                'meta_id' => (int) $row['meta_id'],
                'site_id' => sanitize_text_field((string) $row['site_id']),
            ];
        }
    }

    if (empty($to_delete)) {
        return 0;
    }

    return cbdc_delete_postmeta_by_ids($to_delete);
}

function cbdc_auto_clean_run_action_scheduler($type = '')
{
    global $wpdb;

    $status_map = [
        'action-scheduler-complete' => 'complete',
        'action-scheduler-failed' => 'failed',
        'action-scheduler-canceled' => 'canceled',
    ];

    if ('' === $type || !isset($status_map[$type])) {
        $statuses = ['complete', 'failed', 'canceled'];
    } else {
        $statuses = [$status_map[$type]];
    }

    $table = esc_sql($wpdb->prefix . 'actionscheduler_actions');

    if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) {
        return 0;
    }

    $deleted = 0;
    $batch = max(1, (int) apply_filters('cbdc_pm_delete_batch', defined('CBDC_PM_DELETE_BATCH') ? CBDC_PM_DELETE_BATCH : 200));
    $delay = (int) apply_filters('cbdc_pm_batch_delay', defined('CBDC_PM_BATCH_DELAY') ? CBDC_PM_BATCH_DELAY : 0);

    foreach ($statuses as $status) {
        $offset = 0;
        while (true) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT action_id FROM {$table} WHERE status = %s LIMIT %d OFFSET %d", $status, $batch, $offset));

            if (empty($ids)) {
                break;
            }

            $ids = array_map('intval', $ids);
            $placeholders = implode(',', array_fill(0, count($ids), '%d'));
            $res = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE action_id IN ({$placeholders})", $ids));

            if (false !== $res) {
                $deleted += (int) $res;
            }

            if ($delay > 0) {
                sleep($delay);
            }

            if (count($ids) < $batch) {
                break;
            }

            $offset += $batch;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_action_scheduler_logs($type = '')
{
    if (!function_exists('cbdc_as_logs_available') || !cbdc_as_logs_available()) {
        return 0;
    }

    $type_map = [
        'action-scheduler-logs-completed' => 'complete',
        'action-scheduler-logs-failed' => 'failed',
        'action-scheduler-logs-canceled' => 'canceled',
    ];

    if ('' === $type || !isset($type_map[$type])) {
        $statuses = ['complete', 'failed', 'canceled'];
    } else {
        $statuses = [$type_map[$type]];
    }

    $ids = [];
    foreach ($statuses as $as_status) {
        foreach (cbdc_as_log_collect_ids_by_action_status($as_status) as $id) {
            $ids[] = (int) $id;
        }
    }

    if ('' === $type || !isset($type_map[$type])) {
        foreach (cbdc_as_log_collect_orphan_ids() as $id) {
            $ids[] = (int) $id;
        }
    }

    $ids = array_values(array_unique($ids));
    return empty($ids) ? 0 : cbdc_delete_as_logs_by_ids($ids);
}

function cbdc_auto_clean_run_posts($type)
{
    global $wpdb;
    $deleted = 0;

    if ('post-revisions' === $type || 'posts' === $type) {
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision'");
        foreach ((array) $ids as $id) {
            wp_delete_post_revision((int) $id);
            $deleted++;
        }
    }

    if ('post-autodrafts' === $type || 'posts' === $type) {
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft'");
        foreach ((array) $ids as $id) {
            wp_delete_post((int) $id, true);
            $deleted++;
        }
    }

    if ('post-trashed' === $type || 'posts' === $type) {
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash'");
        foreach ((array) $ids as $id) {
            wp_delete_post((int) $id, true);
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_comments($type)
{
    global $wpdb;
    $deleted = 0;

    $status_map = [
        'comments-unapproved' => '0',
        'comments-spam' => 'spam',
        'comments-trashed' => 'trash',
    ];

    $type_map = [
        'comments-pingbacks' => 'pingback',
        'comments-trackbacks' => 'trackback',
    ];

    if ('comments' === $type) {
        foreach (array_values($status_map) as $status) {
            $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = %s", $status));
            foreach ((array) $ids as $id) {
                wp_delete_comment((int) $id, true);
                $deleted++;
            }
        }
    } elseif (isset($status_map[$type])) {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = %s", $status_map[$type]));
        foreach ((array) $ids as $id) {
            wp_delete_comment((int) $id, true);
            $deleted++;
        }
    } elseif ('comments-orphan' === $type) {
        $ids = $wpdb->get_col(
            "SELECT c.comment_ID
             FROM {$wpdb->comments} c
             LEFT JOIN {$wpdb->posts} p ON c.comment_post_ID = p.ID
             WHERE p.ID IS NULL"
        );
        foreach ((array) $ids as $id) {
            wp_delete_comment((int) $id, true);
            $deleted++;
        }
    } elseif (isset($type_map[$type])) {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = %s", $type_map[$type]));
        foreach ((array) $ids as $id) {
            wp_delete_comment((int) $id, true);
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_transients($type)
{
    global $wpdb;
    $deleted = 0;
    $now = time();

    if ('transients-expired' === $type || 'transients' === $type) {
        $expired_keys = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name LIKE %s AND option_value < %d",
                $wpdb->esc_like('_transient_timeout_') . '%',
                $now
            )
        );
        foreach ((array) $expired_keys as $key) {
            delete_transient(str_replace('_transient_timeout_', '', $key));
            $deleted++;
        }

        $expired_site_keys = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options}
                 WHERE option_name LIKE %s AND option_value < %d",
                $wpdb->esc_like('_site_transient_timeout_') . '%',
                $now
            )
        );
        foreach ((array) $expired_site_keys as $key) {
            delete_site_transient(str_replace('_site_transient_timeout_', '', $key));
            $deleted++;
        }
    }

    if ('transients-unused' === $type || 'transients' === $type) {
        $orphans = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_%'
               AND option_name NOT LIKE '_transient_timeout_%'
               AND REPLACE(option_name, '_transient_', '_transient_timeout_') NOT IN (
                   SELECT option_name FROM {$wpdb->options}
                   WHERE option_name LIKE '_transient_timeout_%'
               )"
        );
        foreach ((array) $orphans as $name) {
            delete_transient(str_replace('_transient_', '', $name));
            $deleted++;
        }

        $site_orphans = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options}
             WHERE option_name LIKE '_site_transient_%'
               AND option_name NOT LIKE '_site_transient_timeout_%'
               AND REPLACE(option_name, '_site_transient_', '_site_transient_timeout_') NOT IN (
                   SELECT option_name FROM {$wpdb->options}
                   WHERE option_name LIKE '_site_transient_timeout_%'
               )"
        );
        foreach ((array) $site_orphans as $name) {
            delete_site_transient(str_replace('_site_transient_', '', $name));
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_oembed()
{
    global $wpdb;

    $ids = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like('_oembed_') . '%'));

    if (empty($ids)) {
        return 0;
    }

    $deleted = 0;
    foreach (array_unique($ids) as $post_id) {
        $keys = $wpdb->get_col($wpdb->prepare("SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s", (int) $post_id, $wpdb->esc_like('_oembed_') . '%'));
        foreach ((array) $keys as $meta_key) {
            delete_post_meta((int) $post_id, $meta_key);
            $deleted++;
        }
    }

    return $deleted;
}

function cbdc_auto_clean_run_cron()
{
    $crons = _get_cron_array();

    if (empty($crons) || !is_array($crons)) {
        return 0;
    }

    global $wp_filter;
    $registered = array_keys((array) $wp_filter);
    $deleted = 0;

    foreach ($crons as $timestamp => $hooks) {
        foreach ($hooks as $hook => $events) {
            if (!in_array($hook, $registered, true)) {
                foreach ($events as $event) {
                    wp_unschedule_event($timestamp, $hook, isset($event['args']) ? $event['args'] : []);
                    $deleted++;
                }
            }
        }
    }

    return $deleted;
}

function cbdc_auto_clean_unschedule_all()
{
    foreach (cbdc_auto_clean_get_supported_types() as $type) {
        $hook = cbdc_auto_clean_hook_name($type);
        $timestamp = wp_next_scheduled($hook);
        if ($timestamp) {
            wp_unschedule_event($timestamp, $hook);
        }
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
    wp_send_json_success(['schedule' => $saved]);
}
add_action('wp_ajax_cbdc_auto_clean_set_schedule', 'cbdc_auto_clean_handle_ajax');

function cbdc_auto_clean_render_select($type, $position = 'right')
{
    $type = sanitize_key($type);
    $current = cbdc_auto_clean_get_schedule($type);
    $schedules = cbdc_auto_clean_get_schedules();
    $nonce = wp_create_nonce('cbdc_auto_clean_nonce');
    $class = 'cbdc-auto-clean-wrapper cbdc-auto-clean-' . esc_attr($position);

    echo '<div class="' . esc_attr($class) . '">';
    echo '<select id="cbdc-auto-clean-' .
        esc_attr($type) .
        '"' .
        ' data-cbdc-auto-clean-type="' .
        esc_attr($type) .
        '"' .
        ' data-cbdc-auto-clean-nonce="' .
        esc_attr($nonce) .
        '"' .
        ' data-cbdc-previous-value="' .
        esc_attr($current) .
        '"' .
        ' class="cbdc-auto-clean-select">';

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

    $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
    if (false === strpos($page, 'codingbunny-database-cleaner')) {
        return;
    }

    wp_register_script('cbdc-auto-clean', false, [], null, true);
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