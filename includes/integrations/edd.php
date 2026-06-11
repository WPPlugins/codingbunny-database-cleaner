<?php
if (!defined('ABSPATH')) {
    exit();
}

function cbdc_edd_basename_from_json($raw)
{
    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return '';
    }
    if (isset($decoded['value']) && is_string($decoded['value'])) {
        $decoded = json_decode($decoded['value'], true);
        if (!is_array($decoded)) {
            return '';
        }
    }
    if (!empty($decoded['plugin']) && is_string($decoded['plugin'])) {
        return $decoded['plugin'];
    }
    return '';
}

function cbdc_get_edd_host_plugins()
{
    $key = 'cbdc_edd_hosts_' . get_current_blog_id();
    $hosts = wp_cache_get($key, 'cbdc');
    if (false !== $hosts && is_array($hosts)) {
        return $hosts;
    }
    $hosts = [];
    $active_plugins = (array) get_option('active_plugins', []);
    cbdc_load_get_plugins();
    $all_plugins = function_exists('get_plugins') ? get_plugins() : [];
    foreach ($active_plugins as $basename) {
        $dir = dirname($basename);
        $plugin_dir = '.' === $dir ? WP_PLUGIN_DIR : WP_PLUGIN_DIR . '/' . $dir;
        $name = cbdc_name_from_basename($basename, $all_plugins);
        $has_edd_updater = file_exists($plugin_dir . '/EDD_SL_Plugin_Updater.php') || file_exists($plugin_dir . '/includes/EDD_SL_Plugin_Updater.php') || !empty(glob($plugin_dir . '/*/EDD_SL_Plugin_Updater.php'));
        if ($has_edd_updater) {
            $hosts[] = $name;
        }
    }
    global $wpdb;
    $edd_sl_keys = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 200", 'edd_sl_%'));
    if (!empty($edd_sl_keys)) {
        foreach ($active_plugins as $basename) {
            $slug_lc = cbdc_slug_lc_from_basename($basename);
            if ('' === $slug_lc) {
                continue;
            }
            $name = cbdc_name_from_basename($basename, $all_plugins);
            if (in_array($name, $hosts, true)) {
                continue;
            }
            foreach ($edd_sl_keys as $edd_key) {
                if (false !== mb_strpos(mb_strtolower((string) $edd_key, 'UTF-8'), $slug_lc, 0, 'UTF-8')) {
                    $hosts[] = $name;
                    break;
                }
            }
        }
        $hashed_keys = array_values(
            array_filter($edd_sl_keys, static function ($k) {
                return (bool) preg_match('/^edd_sl_[a-f0-9]{32}$/', (string) $k);
            })
        );
        if (!empty($hashed_keys)) {
            $placeholders = implode(',', array_fill(0, count($hashed_keys), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $hashed_keys), ARRAY_A);
            foreach ($rows as $row) {
                $raw = $row['option_value'];
                if (empty($raw)) {
                    continue;
                }
                $plugin_basename = cbdc_edd_basename_from_json($raw);
                if ('' === $plugin_basename) {
                    continue;
                }
                $target_slug_lc = cbdc_slug_lc_from_basename($plugin_basename);
                if ('' === $target_slug_lc) {
                    continue;
                }
                foreach ($all_plugins as $basename => $plugin_data) {
                    if (cbdc_slug_lc_from_basename($basename) !== $target_slug_lc) {
                        continue;
                    }
                    $name = cbdc_name_from_basename($basename, $all_plugins);
                    if (!in_array($name, $hosts, true)) {
                        $hosts[] = $name;
                    }
                    break;
                }
            }
        }
    }
    $hosts = array_values(array_unique($hosts));
    wp_cache_set($key, $hosts, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);
    return $hosts;
}

function cbdc_edd_resolve_host_from_value($raw_value)
{
    $plugin_basename = cbdc_edd_basename_from_json($raw_value);
    if ('' === $plugin_basename) {
        return '';
    }
    $target_slug_lc = cbdc_slug_lc_from_basename($plugin_basename);
    if ('' === $target_slug_lc) {
        return '';
    }
    $display_name = cbdc_resolve_display_name_from_slug_lc($target_slug_lc);
    return $display_name;
}