<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_AS_DB_CHUNK') || define('CBDC_AS_DB_CHUNK', 1000);
defined('CBDC_AS_CACHE_TTL') || define('CBDC_AS_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_AS_DELETE_BATCH') || define('CBDC_AS_DELETE_BATCH', 200);
defined('CBDC_AS_BATCH_DELAY') || define('CBDC_AS_BATCH_DELAY', 0);
defined('CBDC_AS_MAX_IDS_PER_OPERATION') || define('CBDC_AS_MAX_IDS_PER_OPERATION', 10000);
defined('CBDC_AS_CACHE_KEY_PREFIX') || define('CBDC_AS_CACHE_KEY_PREFIX', 'cbdc_actionscheduler_');
defined('CBDC_AS_PER_PAGE_DEFAULT') || define('CBDC_AS_PER_PAGE_DEFAULT', 50);

function cbdc_as_cache_key()
{
    $version = function_exists('cbdc_get_patterns_version') ? (string) cbdc_get_patterns_version() : '0';
    return CBDC_AS_CACHE_KEY_PREFIX . md5($version);
}

function cbdc_as_cache_get($suffix)
{
    $key = cbdc_as_cache_key() . '_' . sanitize_key((string) $suffix);
    $data = wp_cache_get($key, 'cbdc');
    return false !== $data ? $data : false;
}

function cbdc_as_cache_set($suffix, $data)
{
    $key = cbdc_as_cache_key() . '_' . sanitize_key((string) $suffix);
    wp_cache_set($key, $data, 'cbdc', CBDC_AS_CACHE_TTL);
}

function cbdc_flush_as_cache()
{
    wp_cache_delete(cbdc_as_cache_key() . '_summary', 'cbdc');
    wp_cache_flush_group('cbdc');
}

function cbdc_as_available()
{
    return function_exists('as_schedule_single_action') || class_exists('ActionScheduler');
}

function cbdc_as_get_counts()
{
    $summary = cbdc_get_as_summary();
    return [
        'complete' => isset($summary['complete']) ? (int) $summary['complete'] : 0,
        'failed' => isset($summary['failed']) ? (int) $summary['failed'] : 0,
        'canceled' => isset($summary['canceled']) ? (int) $summary['canceled'] : 0,
        'pending' => isset($summary['pending']) ? (int) $summary['pending'] : 0,
        'in-progress' => isset($summary['in-progress']) ? (int) $summary['in-progress'] : 0,
    ];
}

function cbdc_collect_as_ids_by_status($status)
{
    global $wpdb;
    $table = cbdc_as_get_table();
    $allowed = cbdc_as_allowed_statuses();
    if (!in_array($status, $allowed, true)) {
        return [];
    }
    $ids = $wpdb->get_col($wpdb->prepare("SELECT action_id FROM {$table} WHERE status = %s", $status));
    return array_map('intval', (array) $ids);
}

function cbdc_delete_as_actions(array $action_ids, $status = '')
{
    return cbdc_delete_as_by_ids($action_ids);
}

function cbdc_as_get_table()
{
    global $wpdb;
    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();
        if (method_exists($store, 'get_table_name')) {
            return $store->get_table_name('actions');
        }
    }
    return $wpdb->prefix . 'actionscheduler_actions';
}

function cbdc_as_get_groups_table()
{
    global $wpdb;
    if (class_exists('ActionScheduler_Store')) {
        $store = ActionScheduler_Store::instance();
        if (method_exists($store, 'get_table_name')) {
            return $store->get_table_name('groups');
        }
    }
    return $wpdb->prefix . 'actionscheduler_groups';
}

function cbdc_as_allowed_statuses()
{
    return ['complete', 'failed', 'canceled', 'pending', 'in-progress'];
}

function cbdc_as_allowed_orderby_map()
{
    return [
        'hook' => 'a.hook',
        'scheduled_date_gmt' => 'a.scheduled_date_gmt',
        'schedule' => 'a.schedule',
    ];
}

function cbdc_as_resolve_orderby($orderby, $order)
{
    $map = cbdc_as_allowed_orderby_map();
    $orderby_sql = isset($map[$orderby]) ? $map[$orderby] : 'a.hook';
    $order_sql = strtoupper($order) === 'DESC' ? 'DESC' : 'ASC';
    return [$orderby_sql, $order_sql];
}

function cbdc_as_count_raw()
{
    global $wpdb;
    $table = cbdc_as_get_table();
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
}

function cbdc_as_count_all_by_status()
{
    global $wpdb;
    $table = cbdc_as_get_table();
    $allowed = cbdc_as_allowed_statuses();

    $placeholders = implode(',', array_fill(0, count($allowed), '%s'));
    $rows = $wpdb->get_results($wpdb->prepare("SELECT status, COUNT(*) AS cnt FROM {$table} WHERE status IN ({$placeholders}) GROUP BY status", ...$allowed), ARRAY_A);

    $counts = array_fill_keys($allowed, 0);
    foreach ((array) $rows as $row) {
        if (isset($counts[$row['status']])) {
            $counts[$row['status']] = (int) $row['cnt'];
        }
    }
    return $counts;
}

function cbdc_as_count_by_status($status)
{
    $allowed = cbdc_as_allowed_statuses();
    if (!in_array($status, $allowed, true)) {
        return 0;
    }
    $summary = cbdc_get_as_summary();
    return isset($summary[$status]) ? (int) $summary[$status] : 0;
}

function cbdc_as_collect_unknown_origin_hooks()
{
    $cache_suffix = 'unknown_hooks';
    $cached = cbdc_as_cache_get($cache_suffix);
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    global $wpdb;
    $table = cbdc_as_get_table();
    $hooks = $wpdb->get_col("SELECT DISTINCT hook FROM {$table}");

    $unknown = [];
    foreach ((array) $hooks as $hook) {
        $oc = cbdc_as_resolve_origin((string) $hook);
        $origins = !empty($oc['origins_matched']) ? $oc['origins_matched'] : [$oc['origin']];
        $origins = array_values(array_unique(array_filter($origins)));
        if (empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0])) {
            $unknown[] = (string) $hook;
        }
    }

    cbdc_as_cache_set($cache_suffix, $unknown);
    return $unknown;
}

function cbdc_as_count_unknown_origin($search = '')
{
    $hooks = cbdc_as_collect_unknown_origin_hooks();
    if (empty($hooks)) {
        return 0;
    }

    global $wpdb;
    $table = cbdc_as_get_table();

    $hook_placeholders = implode(',', array_fill(0, count($hooks), '%s'));
    $parts = ["a.hook IN ({$hook_placeholders})"];
    $params = array_values($hooks);

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    $where = implode(' AND ', $parts);
    $sql = "SELECT COUNT(*) FROM {$table} a WHERE {$where}";

    return (int) $wpdb->get_var($wpdb->prepare($sql, ...$params));
}

function cbdc_as_build_where($search, $status)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    $allowed = cbdc_as_allowed_statuses();
    if ('all' !== $status && in_array($status, $allowed, true)) {
        $parts[] = 'a.status = %s';
        $params[] = $status;
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_build_where_with_ids($search, array $action_ids)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    if (!empty($action_ids)) {
        $placeholders = implode(',', array_fill(0, count($action_ids), '%d'));
        $parts[] = "a.action_id IN ({$placeholders})";
        $params = array_merge($params, $action_ids);
    } else {
        $parts[] = '1=0';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_build_where_with_hooks($search, array $hooks)
{
    global $wpdb;
    $parts = ['1=1'];
    $params = [];

    if (!empty($hooks)) {
        $placeholders = implode(',', array_fill(0, count($hooks), '%s'));
        $parts[] = "a.hook IN ({$placeholders})";
        $params = array_merge($params, array_values($hooks));
    } else {
        $parts[] = '1=0';
    }

    if ('' !== $search) {
        $parts[] = 'a.hook LIKE %s';
        $params[] = '%' . $wpdb->esc_like(sanitize_text_field($search)) . '%';
    }

    return ['sql' => implode(' AND ', $parts), 'params' => $params];
}

function cbdc_as_count_filtered($search, $status)
{
    global $wpdb;
    $table = cbdc_as_get_table();
    $w = cbdc_as_build_where($search, $status);
    $sql = "SELECT COUNT(*) FROM {$table} a WHERE {$w['sql']}";

    if (empty($w['params'])) {
        return (int) $wpdb->get_var($sql);
    }
    return (int) $wpdb->get_var($wpdb->prepare($sql, ...$w['params']));
}

function cbdc_as_get_deletable_size_bytes()
{
    $cached = cbdc_as_cache_get('deletable_size');
    if (false !== $cached) {
        return (int) $cached;
    }

    global $wpdb;
    $table = cbdc_as_get_table();
    $statuses = ['complete', 'failed', 'canceled'];
    $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

    $total = (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT COALESCE(SUM(LENGTH(hook) + LENGTH(COALESCE(args,'')) + LENGTH(COALESCE(schedule,''))), 0)
             FROM {$table}
             WHERE status IN ({$placeholders})",
            ...$statuses
        )
    );

    cbdc_as_cache_set('deletable_size', $total);
    return $total;
}

function cbdc_as_fetch_page($limit, $offset, $orderby, $order, $search, $status)
{
    global $wpdb;
    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where($search, $status);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = $wpdb->prepare(
        "SELECT a.action_id,
			a.hook,
			a.status,
			a.scheduled_date_gmt,
			a.schedule,
			a.args,
			a.last_attempt_gmt,
			COALESCE(g.slug, '') AS `group`
		 FROM {$table} a
		 LEFT JOIN {$groups_table} g ON g.group_id = a.group_id
		 WHERE {$w['sql']}
		 ORDER BY {$orderby_sql} {$order_sql}
		 LIMIT %d OFFSET %d",
        $params
    );

    return (array) $wpdb->get_results($sql, ARRAY_A);
}

function cbdc_as_fetch_page_by_ids($limit, $offset, $orderby, $order, array $action_ids, $search = '')
{
    global $wpdb;

    if (empty($action_ids)) {
        return [];
    }

    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where_with_ids($search, $action_ids);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = $wpdb->prepare(
        "SELECT a.action_id,
			a.hook,
			a.status,
			a.scheduled_date_gmt,
			a.schedule,
			a.args,
			a.last_attempt_gmt,
			COALESCE(g.slug, '') AS `group`
		 FROM {$table} a
		 LEFT JOIN {$groups_table} g ON g.group_id = a.group_id
		 WHERE {$w['sql']}
		 ORDER BY {$orderby_sql} {$order_sql}
		 LIMIT %d OFFSET %d",
        $params
    );

    return (array) $wpdb->get_results($sql, ARRAY_A);
}

function cbdc_as_fetch_page_by_hooks($limit, $offset, $orderby, $order, array $hooks, $search = '')
{
    global $wpdb;

    if (empty($hooks)) {
        return [];
    }

    $table = cbdc_as_get_table();
    $groups_table = cbdc_as_get_groups_table();

    list($orderby_sql, $order_sql) = cbdc_as_resolve_orderby($orderby, $order);

    $w = cbdc_as_build_where_with_hooks($search, $hooks);
    $params = array_merge($w['params'], [(int) $limit, (int) $offset]);

    $sql = $wpdb->prepare(
        "SELECT a.action_id,
			a.hook,
			a.status,
			a.scheduled_date_gmt,
			a.schedule,
			a.args,
			a.last_attempt_gmt,
			COALESCE(g.slug, '') AS `group`
		 FROM {$table} a
		 LEFT JOIN {$groups_table} g ON g.group_id = a.group_id
		 WHERE {$w['sql']}
		 ORDER BY {$orderby_sql} {$order_sql}
		 LIMIT %d OFFSET %d",
        $params
    );

    return (array) $wpdb->get_results($sql, ARRAY_A);
}

function cbdc_as_resolve_origin($hook)
{
    $det = function_exists('cbdc_guess_origin_details') ? cbdc_guess_origin_details($hook, 'actionscheduler') : [];
    $origins_matched = isset($det['origins']) ? (array) $det['origins'] : [];
    $patterns_all = isset($det['patterns']) ? (array) $det['patterns'] : [];
    $origin = !empty($origins_matched) ? (string) $origins_matched[0] : 'Unknown';
    $pattern = !empty($patterns_all) ? (string) $patterns_all[0] : '';
    $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($origin, ['needle' => $hook, 'type' => 'actionscheduler']) : false;

    return [
        'origin' => $origin,
        'installed' => $installed ? 1 : 0,
        'origins_matched' => $origins_matched,
        'patterns_matched' => $patterns_all,
        'pattern' => $pattern,
    ];
}

function cbdc_as_parse_frequency($schedule_serialized)
{
    if (empty($schedule_serialized)) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    $schedule = maybe_unserialize($schedule_serialized);

    if (!is_object($schedule) && !is_array($schedule)) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    if (is_object($schedule)) {
        $class = get_class($schedule);

        if (false !== stripos($class, 'Cron')) {
            $expr = '';
            foreach (['cron_expression', 'cron_schedule', 'expression'] as $prop) {
                if (isset($schedule->{$prop})) {
                    $expr = (string) $schedule->{$prop};
                    break;
                }
            }
            return $expr
                ? sprintf(
                    /* translators: %s: cron expression string */
                    __('Cron: %s', 'codingbunny-database-cleaner'),
                    $expr
                )
                : __('Cron', 'codingbunny-database-cleaner');
        }

        if (false !== stripos($class, 'Interval') || false !== stripos($class, 'Recurring')) {
            $interval = null;
            foreach (['interval_in_seconds', 'interval', 'recurrence'] as $prop) {
                if (isset($schedule->{$prop})) {
                    $interval = (int) $schedule->{$prop};
                    break;
                }
            }
            if (null !== $interval && $interval > 0) {
                return cbdc_as_humanise_seconds($interval);
            }
        }
    }

    return __('Once', 'codingbunny-database-cleaner');
}

function cbdc_as_humanise_seconds($seconds)
{
    $seconds = (int) $seconds;
    if ($seconds <= 0) {
        return __('Once', 'codingbunny-database-cleaner');
    }

    $minute = 60;
    $hour = 3600;
    $day = 86400;
    $week = 604800;

    if (0 === $seconds % $week) {
        $n = $seconds / $week;
        return sprintf(
            /* translators: %d: number of weeks */
            _n('Every %d week', 'Every %d weeks', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }
    if (0 === $seconds % $day) {
        $n = $seconds / $day;
        return sprintf(
            /* translators: %d: number of days */
            _n('Every %d day', 'Every %d days', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }
    if (0 === $seconds % $hour) {
        $n = $seconds / $hour;
        return sprintf(
            /* translators: %d: number of hours */
            _n('Every %d hour', 'Every %d hours', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }
    if (0 === $seconds % $minute) {
        $n = $seconds / $minute;
        return sprintf(
            /* translators: %d: number of minutes */
            _n('Every %d minute', 'Every %d minutes', $n, 'codingbunny-database-cleaner'),
            $n
        );
    }
    return sprintf(
        /* translators: %d: number of seconds */
        __('Every %d seconds', 'codingbunny-database-cleaner'),
        $seconds
    );
}

function cbdc_as_enrich_rows(array $raw_rows)
{
    $origin_cache = [];
    $enriched = [];
    $date_format = get_option('date_format') . ' ' . get_option('time_format');

    foreach ($raw_rows as $row) {
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $status = isset($row['status']) ? (string) $row['status'] : '';
        $group = isset($row['group']) ? (string) $row['group'] : '';
        $args = isset($row['args']) ? (string) $row['args'] : '';

        if ('' === $hook || $action_id <= 0) {
            continue;
        }

        $next_run_gmt = isset($row['scheduled_date_gmt']) ? (string) $row['scheduled_date_gmt'] : '';
        $next_run_ts = !empty($next_run_gmt) ? strtotime($next_run_gmt . ' UTC') : 0;
        $next_run_local = $next_run_ts > 0 ? get_date_from_gmt($next_run_gmt, $date_format) : '—';

        $last_attempt_gmt = isset($row['last_attempt_gmt']) ? (string) $row['last_attempt_gmt'] : '';
        $last_attempt_local = '';
        if (!empty($last_attempt_gmt) && '0000-00-00 00:00:00' !== $last_attempt_gmt) {
            $last_attempt_local = get_date_from_gmt($last_attempt_gmt, $date_format);
        }

        $frequency = cbdc_as_parse_frequency(isset($row['schedule']) ? $row['schedule'] : '');

        if (!isset($origin_cache[$hook])) {
            $origin_cache[$hook] = cbdc_as_resolve_origin($hook);
        }
        $oc = $origin_cache[$hook];

        $enriched[] = [
            'action_id' => $action_id,
            'hook' => $hook,
            'status' => $status,
            'next_run' => $next_run_local,
            'next_run_ts' => $next_run_ts,
            'last_attempt' => $last_attempt_local,
            'frequency' => $frequency,
            'group' => $group,
            'args' => $args,
            'size_bytes' => strlen($hook) + strlen($args) + strlen(isset($row['schedule']) ? $row['schedule'] : ''),
            'origin' => $oc['origin'],
            'pattern' => $oc['pattern'],
            'origins_matched' => $oc['origins_matched'],
            'patterns_matched' => $oc['patterns_matched'],
            'installed' => $oc['installed'],
        ];
    }

    return $enriched;
}

function cbdc_get_as_summary()
{
    $cached = cbdc_as_cache_get('summary');
    if (false !== $cached && is_array($cached)) {
        return $cached;
    }

    $by_status = cbdc_as_count_all_by_status();
    $total = array_sum($by_status);
    $summary = array_merge(['total' => $total], $by_status);

    cbdc_as_cache_set('summary', $summary);
    return $summary;
}

function cbdc_get_as_count()
{
    $s = cbdc_get_as_summary();
    return isset($s['total']) ? (int) $s['total'] : 0;
}

function cbdc_delete_as_by_ids(array $action_ids)
{
    if (empty($action_ids)) {
        return 0;
    }

    global $wpdb;
    $table = cbdc_as_get_table();
    $deleted = 0;

    $ids = array_values(array_unique(array_filter(array_map('intval', $action_ids))));
    $max = (int) apply_filters('cbdc_as_max_ids_per_operation', CBDC_AS_MAX_IDS_PER_OPERATION);
    if (count($ids) > $max) {
        $ids = array_slice($ids, 0, $max);
    }

    $batch = max(1, (int) apply_filters('cbdc_as_delete_batch', CBDC_AS_DELETE_BATCH));
    $delay = (int) apply_filters('cbdc_as_batch_delay', CBDC_AS_BATCH_DELAY);

    foreach (array_chunk($ids, $batch) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $sql = $wpdb->prepare("DELETE FROM {$table} WHERE action_id IN ($placeholders)", $chunk);
        $res = $wpdb->query($sql);
        if (false !== $res) {
            $deleted += (int) $res;
        }
        if ($delay > 0) {
            sleep($delay);
        }
    }

    if ($deleted > 0) {
        cbdc_flush_as_cache();
    }

    return $deleted;
}

trait CBDC_Admin_ActionScheduler
{
    protected function resolve_as_origins(array $row)
    {
        $origins = isset($row['origins_matched']) ? (array) $row['origins_matched'] : [];
        if (empty($origins) && isset($row['origin'])) {
            $origins = [(string) $row['origin']];
        }
        return array_values(array_unique(array_filter($origins)));
    }

    protected function is_any_as_origin_installed(array $origins, array $row)
    {
        if (!function_exists('cbdc_is_origin_installed')) {
            return false;
        }
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        foreach ($origins as $o) {
            if (cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'actionscheduler'])) {
                return true;
            }
        }
        return false;
    }

    protected function is_as_origin_unknown(array $origins)
    {
        return empty($origins) || (1 === count($origins) && 'Unknown' === (string) $origins[0]);
    }

    protected function is_as_row_deletable(array $origins, array $row)
    {
        $deletable_statuses = ['complete', 'failed', 'canceled'];
        if (isset($row['status']) && in_array($row['status'], $deletable_statuses, true)) {
            return true;
        }
        if ($this->is_any_as_origin_installed($origins, $row)) {
            return false;
        }
        foreach ($origins as $o) {
            if (in_array($o, ['Core', 'WordPress'], true)) {
                return false;
            }
        }
        return true;
    }

    protected function get_as_tab_counts($search = '')
    {
        $cache_suffix = 'tabcounts_' . md5($search);
        $cached = cbdc_as_cache_get($cache_suffix);
        if (false !== $cached && is_array($cached)) {
            return $cached;
        }

        if ('' === $search) {
            $summary = cbdc_get_as_summary();
            $counts = [
                'all' => $summary['total'],
                'complete' => $summary['complete'],
                'failed' => $summary['failed'],
                'canceled' => $summary['canceled'],
                'pending' => $summary['pending'],
                'in-progress' => $summary['in-progress'],
                'unknown' => cbdc_as_count_unknown_origin(''),
            ];
        } else {
            $counts = [
                'all' => cbdc_as_count_filtered($search, 'all'),
                'complete' => cbdc_as_count_filtered($search, 'complete'),
                'failed' => cbdc_as_count_filtered($search, 'failed'),
                'canceled' => cbdc_as_count_filtered($search, 'canceled'),
                'pending' => cbdc_as_count_filtered($search, 'pending'),
                'in-progress' => cbdc_as_count_filtered($search, 'in-progress'),
                'unknown' => cbdc_as_count_unknown_origin($search),
            ];
        }

        cbdc_as_cache_set($cache_suffix, $counts);
        return $counts;
    }

    protected function collect_deletable_as_by_status($status)
    {
        $result = [];
        $total = cbdc_as_count_by_status($status);
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_as_fetch_page(CBDC_AS_DB_CHUNK, $offset, 'hook', 'asc', '', $status);
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_as_enrich_rows($raw) as $row) {
                if ($this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
                    $result[] = $row;
                }
            }
            $offset += CBDC_AS_DB_CHUNK;
        }

        return $result;
    }

    protected function collect_deletable_as_enhanced()
    {
        $combined = array_merge($this->collect_deletable_as_by_status('complete'), $this->collect_deletable_as_by_status('failed'), $this->collect_deletable_as_by_status('canceled'));

        $seen = [];
        $result = [];
        foreach ($combined as $row) {
            $k = (int) $row['action_id'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $result[] = $row;
            }
        }
        return $result;
    }

    protected function filter_deletable_as_ids(array $items)
    {
        if (empty($items)) {
            return [];
        }

        $index = [];
        foreach ($items as $item) {
            $index[(int) $item['action_id']] = true;
        }

        $allowed = [];
        $total = cbdc_as_count_raw();
        $offset = 0;

        while ($offset < $total) {
            $raw = cbdc_as_fetch_page(CBDC_AS_DB_CHUNK, $offset, 'hook', 'asc', '', 'all');
            if (empty($raw)) {
                break;
            }
            foreach (cbdc_as_enrich_rows($raw) as $row) {
                $k = (int) $row['action_id'];
                if (isset($index[$k]) && $this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
                    $allowed[] = $k;
                }
            }
            $offset += CBDC_AS_DB_CHUNK;
        }

        return $allowed;
    }

    protected function find_as_row($action_id)
    {
        global $wpdb;
        $table = cbdc_as_get_table();
        $groups_table = cbdc_as_get_groups_table();

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT a.action_id, a.hook, a.status, a.scheduled_date_gmt, a.schedule, a.args, a.last_attempt_gmt,
				 COALESCE(g.slug, '') AS `group`
				 FROM {$table} a
				 LEFT JOIN {$groups_table} g ON g.group_id = a.group_id
				 WHERE a.action_id = %d",
                (int) $action_id
            ),
            ARRAY_A
        );

        if (empty($row)) {
            return false;
        }

        $enriched = cbdc_as_enrich_rows([$row]);
        return !empty($enriched) ? $enriched[0] : false;
    }

    protected function render_action_scheduler_page($filter = 'all', $paged = 1)
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        if (!cbdc_as_available()) {
            echo '<div class="notice notice-warning"><p>';
            esc_html_e('Action Scheduler is not available on this site.', 'codingbunny-database-cleaner');
            echo '</p></div>';
            return;
        }

        $nonce_view_value = isset($_GET['cbdc_nonce_view']) ? sanitize_text_field(wp_unslash($_GET['cbdc_nonce_view'])) : '';

        if ($nonce_view_value && !wp_verify_nonce($nonce_view_value, 'cbdc_as_view')) {
            wp_die(esc_html__('Security check failed.', 'codingbunny-database-cleaner'));
        }

        $sortable_cols = ['hook', 'scheduled_date_gmt', 'schedule', 'origin'];
        $allowed_filters = array_merge(['all', 'unknown'], cbdc_as_allowed_statuses());
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'hook';
        $order = isset($_GET['order']) ? sanitize_text_field(wp_unslash($_GET['order'])) : 'asc';
        $filter = isset($_GET['status']) ? sanitize_text_field(wp_unslash($_GET['status'])) : ($filter ?: 'all');
        $paged = isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : max(1, (int) $paged);
        $search = isset($_GET['cbdc_search']) ? sanitize_text_field(wp_unslash($_GET['cbdc_search'])) : '';
        $orderby = in_array($orderby, $sortable_cols, true) ? $orderby : 'hook';
        $order = 'desc' === strtolower($order) ? 'desc' : 'asc';
        $filter = in_array($filter, $allowed_filters, true) ? $filter : 'all';
        $paged = max(1, $paged);

        $per_page = CBDC_AS_PER_PAGE_DEFAULT;
        $counts = $this->get_as_tab_counts($search);
        $total_rows = isset($counts[$filter]) ? (int) $counts[$filter] : (isset($counts['all']) ? (int) $counts['all'] : 0);

        $pages = max(1, (int) ceil($total_rows / $per_page));
        $paged = min($paged, $pages);
        $offset = ($paged - 1) * $per_page;

        if ('unknown' === $filter) {
            $unknown_hooks = cbdc_as_collect_unknown_origin_hooks();
            $raw_rows = cbdc_as_fetch_page_by_hooks($per_page, $offset, $orderby, $order, $unknown_hooks, $search);
        } else {
            $raw_rows = cbdc_as_fetch_page($per_page, $offset, $orderby, $order, $search, $filter);
        }
        $page_rows = cbdc_as_enrich_rows($raw_rows);

        $count_enhanced = (isset($counts['complete']) ? (int) $counts['complete'] : 0) + (isset($counts['failed']) ? (int) $counts['failed'] : 0) + (isset($counts['canceled']) ? (int) $counts['canceled'] : 0);

        echo '<details class="cbdc-info">';
        echo '<summary class="cbdc-info__summary">';
        echo esc_html__('About Action Scheduler', 'codingbunny-database-cleaner');
        echo '</summary>';
        echo '<div class="cbdc-info__content">';
        echo '<h4>' . esc_html__('What is Action Scheduler?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Action Scheduler is a scalable, traceable job queue built on top of WordPress. Plugins like WooCommerce use it to run background tasks such as order processing, email delivery, and data syncing without slowing down page loads.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '<h4>' . esc_html__('How does it impact your database?', 'codingbunny-database-cleaner') . '</h4>';
        echo '<p>' .
            esc_html__(
                'Over time, completed, failed, and canceled actions accumulate in the actionscheduler_actions table. Thousands of stale rows increase query execution time and inflate your database size. Regularly cleaning up finished actions keeps the queue lean and your site responsive.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';
        echo '</div>';
        echo '</details>';
		
		$this->render_tab_summary_notice('action-scheduler');

        $filter_options = [
            'all' => __('All action scheduler', 'codingbunny-database-cleaner'),
            'complete' => __('Completed', 'codingbunny-database-cleaner'),
            'failed' => __('Failed', 'codingbunny-database-cleaner'),
            'canceled' => __('Canceled', 'codingbunny-database-cleaner'),
            'pending' => __('Pending', 'codingbunny-database-cleaner'),
            'in-progress' => __('In progress', 'codingbunny-database-cleaner'),
            'unknown' => __('Unknown origin', 'codingbunny-database-cleaner'),
        ];

        $redirect_base = add_query_arg(
            array_filter([
                'page' => 'codingbunny-database-cleaner',
                'tab' => 'action-scheduler',
                'orderby' => $orderby,
                'order' => $order,
                'paged' => 1,
                'cbdc_search' => $search !== '' ? $search : null,
                'cbdc_nonce_view' => wp_create_nonce('cbdc_as_view'),
            ]),
            admin_url('admin.php')
        );

        echo '<div class="cbdc-filters-search" style="display:flex;align-items:flex-end;gap:16px;flex-wrap:wrap;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Filter Action Scheduler', 'codingbunny-database-cleaner') . '</span>';
        echo '<select id="cbdc-as-status-filter" data-redirect-base="' . esc_attr(esc_url($redirect_base)) . '">';
        foreach ($filter_options as $val => $label) {
            $count = isset($counts[$val]) ? (int) $counts[$val] : 0;
            echo '<option value="' . esc_attr($val) . '"' . selected($filter, $val, false) . '>' . esc_html($label) . ' (' . esc_html(number_format_i18n($count)) . ')</option>';
        }
        echo '</select>';
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Search Action Scheduler', 'codingbunny-database-cleaner') . '</span>';
        echo '<input type="search" id="cbdc-search-input" class="cbdc-search-input"' . ' value="' . esc_attr($search) . '"' . ' placeholder="' . esc_attr__('Search by hook…', 'codingbunny-database-cleaner') . '"' . ' autocomplete="off" />';
        echo '</label>';

        echo '<div style="display:flex;flex-direction:row;gap:16px;margin-left:auto;">';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Completed', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-complete');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Failed', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-failed');
        echo '</label>';

        echo '<label class="cbdc-toolbar-label" style="display:flex;flex-direction:column;gap:4px;">';
        echo '<span>' . esc_html__('Auto Clean Canceled', 'codingbunny-database-cleaner') . '</span>';
        cbdc_auto_clean_render_select('action-scheduler-canceled');
        echo '</label>';

        echo '</div>';
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="cbdc-form-as-bulk" style="margin:0;">';
        echo '<input type="hidden" name="action" value="cbdc_delete_as_bulk" />';
        wp_nonce_field('cbdc_delete_as_bulk', 'cbdc_nonce_bulk');

        echo '<div class="cbdc-top-actions-pagination-wrapper" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:1em;">';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">';

        echo '<button type="submit" id="cbdc-bulk-delete-selected-as" name="cbdc-bulk-action" value="delete_selected"' .
            ' class="button button-small button-link-delete"' .
            ' title="' .
            esc_attr__('Delete selected actions scheduler', 'codingbunny-database-cleaner') .
            '"' .
            ' disabled' .
            ' onclick="return confirm(\'' .
            esc_js(__('Are you sure you want to delete the selected actions?', 'codingbunny-database-cleaner')) .
            '\');">';
        echo '<span class="dashicons dashicons-trash"></span> ' . esc_html__('Delete selected actions scheduler', 'codingbunny-database-cleaner');
        echo ' <span id="cbdc-bulk-selected-as-count" style="margin-left:2px;display:none;" class="cbdc-bulk-selected-count"></span>';
        echo '</button>';

        if ($count_enhanced > 0) {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Delete all completed, failed, and canceled actions? This action cannot be undone.', 'codingbunny-database-cleaner')) .
                '\');">';
        } else {
            echo '<button type="submit" name="cbdc-bulk-action" value="delete_enhanced" class="button button-small button-link-delete" disabled>';
        }
        echo '<span class="dashicons dashicons-trash"></span> ';
        /* translators: %d: total number of completed, failed and canceled actions */
        echo esc_html(sprintf(__('Delete completed, failed & canceled actions scheduler (%d)', 'codingbunny-database-cleaner'), $count_enhanced));
        echo '</button>';

        echo '</div>';
        echo '<div class="cbdc-top-pagination-right" style="margin-left:auto;">';
        $this->print_pagination($paged, $pages, 'action-scheduler', $orderby, $order, $filter);
        echo '</div>';
        echo '</div>';

        echo '<table class="widefat cbdc-table" cellspacing="0"><thead><tr>';
        $this->print_bulk_checkbox_column_header('cbdc-bulk-check-all-as');
        echo '<th>' . esc_html__('ID', 'codingbunny-database-cleaner') . '</th>';
        $this->print_sortable_header('hook', __('Hook', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        $this->print_sortable_header('scheduled_date_gmt', __('Next run', 'codingbunny-database-cleaner'), $orderby, $order, 'action-scheduler', $filter);
        echo '<th>' . esc_html__('Size', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Origin', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Status', 'codingbunny-database-cleaner') . '</th>';
        echo '<th>' . esc_html__('Actions', 'codingbunny-database-cleaner') . '</th>';
        echo '</tr></thead><tbody>';

        if (empty($page_rows)) {
            echo '<tr><td colspan="8">' . esc_html__('No scheduled actions found.', 'codingbunny-database-cleaner') . '</td></tr>';
        } else {
            foreach ($page_rows as $row) {
                $this->render_as_row($row);
            }
        }

        echo '</tbody></table>';
        echo '</form>';
        echo '<div class="cbdc-bottom-pagination" style="margin-top:0.5em;text-align:right;">';
        $this->print_pagination($paged, $pages, 'action-scheduler', $orderby, $order, $filter);
        echo '</div>';
    }

    protected function render_as_row(array $row)
    {
        $action_id = isset($row['action_id']) ? (int) $row['action_id'] : 0;
        $hook = isset($row['hook']) ? (string) $row['hook'] : '';
        $status = isset($row['status']) ? (string) $row['status'] : '';
        $next_run = isset($row['next_run']) ? (string) $row['next_run'] : '—';
        $size_bytes = isset($row['size_bytes']) ? (int) $row['size_bytes'] : 0;
        $args = isset($row['args']) ? (string) $row['args'] : '';
        $origins = $this->resolve_as_origins($row);
        $is_deletable = $this->is_as_row_deletable($origins, $row);

        echo '<tr>';

        if ($is_deletable) {
            echo '<td style="text-align:center;"><input type="checkbox" class="cbdc-bulk-check-item-as" name="items[]"' . ' value="' . esc_attr(wp_json_encode(['action_id' => $action_id])) . '"' . ' form="cbdc-form-as-bulk" /></td>';
        } else {
            echo '<td style="text-align:center;"></td>';
        }

        echo '<td class="cbdc-mono">' . esc_html($action_id) . '</td>';

        echo '<td class="cbdc-mono">';
        echo '<a href="#"' .
            ' class="cbdc-preview-trigger"' .
            ' data-entity="as_args"' .
            ' data-key="' .
            esc_attr($hook) .
            '"' .
            ' data-id="' .
            esc_attr((string) $action_id) .
            '"' .
            ' data-site-id="' .
            esc_attr((string) get_current_blog_id()) .
            '">' .
            esc_html($hook) .
            '</a>';
        echo '</td>';

        echo '<td>' . esc_html($next_run) . '</td>';
        echo '<td>' . esc_html($size_bytes > 0 ? size_format($size_bytes, 0) : '—') . '</td>';

        $allowed_kses = ['span' => ['class' => []], 'br' => []];
        $origin_html_arr = [];

        if (empty($origins)) {
            $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class('Unknown', false) : '';
            $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . esc_html__('Unknown', 'codingbunny-database-cleaner') . '</span>';
        } else {
            foreach ($origins as $o) {
                $o_label = (string) $o;
                $o_installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($o, ['needle' => $hook, 'type' => 'actionscheduler']) : false;
                $oclass = method_exists($this, 'get_origin_class') ? $this->get_origin_class($o_label, $o_installed) : '';
                $badge_class = $o_installed ? 'cbdc-origin-badge-installed' : 'cbdc-origin-badge-not-installed';
                $origin_html_arr[] = '<span class="' . esc_attr($oclass) . '">' . '<span class="' . esc_attr($badge_class) . '"></span> ' . esc_html($o_label) . '</span>';
            }
        }

        echo '<td>' . wp_kses(implode('<br/>', $origin_html_arr), $allowed_kses) . '</td>';
        echo '<td>' . wp_kses($this->render_as_status_badge($status), ['span' => ['class' => []]]) . '</td>';

        echo '<td><div class="cbdc-actions-group">';
        if ($is_deletable) {
            $del_url = add_query_arg(
                [
                    'action' => 'cbdc_delete_as_single',
                    'action_id' => $action_id,
                    'cbdc_nonce' => wp_create_nonce('cbdc_delete_as_single_' . $action_id),
                ],
                admin_url('admin-post.php')
            );
            echo '<a href="' .
                esc_url($del_url) .
                '" class="button button-small button-link-delete"' .
                ' onclick="return confirm(\'' .
                esc_js(__('Confirm deletion of this scheduled action?', 'codingbunny-database-cleaner')) .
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

    protected function render_as_status_badge($status)
    {
        $map = [
            'complete' => ['class' => 'cbdc-status-used', 'label' => __('Completed', 'codingbunny-database-cleaner')],
            'failed' => ['class' => 'cbdc-status-orphaned', 'label' => __('Failed', 'codingbunny-database-cleaner')],
            'canceled' => ['class' => 'cbdc-status-unused', 'label' => __('Canceled', 'codingbunny-database-cleaner')],
            'pending' => ['class' => 'cbdc-status-unknown', 'label' => __('Pending', 'codingbunny-database-cleaner')],
            'in-progress' => ['class' => 'cbdc-status-in-progress', 'label' => __('In progress', 'codingbunny-database-cleaner')],
        ];

        if (isset($map[$status])) {
            return '<span class="cbdc-status-badge ' . esc_attr($map[$status]['class']) . '">' . esc_html($map[$status]['label']) . '</span>';
        }

        return '<span class="cbdc-status-badge">' . esc_html(ucfirst($status)) . '</span>';
    }

    public function handle_delete_as_bulk()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        check_admin_referer('cbdc_delete_as_bulk', 'cbdc_nonce_bulk');

        $allowed = ['delete_selected', 'delete_enhanced'];
        $bulk_action = isset($_POST['cbdc-bulk-action']) ? sanitize_text_field(wp_unslash($_POST['cbdc-bulk-action'])) : '';

        if (!in_array($bulk_action, $allowed, true)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'invalid_request'));
            exit();
        }

        $to_delete = [];

        if ('delete_enhanced' === $bulk_action) {
            $rows = $this->collect_deletable_as_enhanced();
            $seen = [];
            foreach ($rows as $row) {
                $k = (int) $row['action_id'];
                if (!isset($seen[$k])) {
                    $seen[$k] = true;
                    $to_delete[] = $k;
                }
            }
        } else {
            $items_raw = isset($_POST['items']) ? array_map('wp_unslash', (array) $_POST['items']) : [];
            foreach ($items_raw as $json) {
                $decoded = json_decode(sanitize_text_field((string) $json), true);
                if (is_array($decoded) && isset($decoded['action_id'])) {
                    $to_delete[] = (int) $decoded['action_id'];
                }
            }
        }

        $to_delete = array_values(array_filter(array_unique($to_delete)));

        if ('delete_selected' === $bulk_action) {
            $to_delete = $this->filter_deletable_as_ids(
                array_map(static function ($id) {
                    return ['action_id' => $id];
                }, $to_delete)
            );
        }

        if (empty($to_delete)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'invalid_request'));
            exit();
        }

        cbdc_delete_as_by_ids($to_delete);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'as_deleted'));
        exit();
    }

    public function handle_delete_as_single()
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }

        $action_id = isset($_GET['action_id']) ? absint(wp_unslash($_GET['action_id'])) : 0;

        check_admin_referer('cbdc_delete_as_single_' . $action_id, 'cbdc_nonce');

        if ($action_id <= 0) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'invalid_request'));
            exit();
        }

        $row = $this->find_as_row($action_id);
        if (!$row || !$this->is_as_row_deletable($this->resolve_as_origins($row), $row)) {
            wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'invalid_request'));
            exit();
        }

        cbdc_delete_as_by_ids([$action_id]);
        $this->flush_all_caches();

        wp_safe_redirect($this->get_admin_redirect_url('action-scheduler', 'as_deleted'));
        exit();
    }
}