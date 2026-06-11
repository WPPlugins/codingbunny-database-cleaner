<?php
if (!defined('ABSPATH')) {
    exit();
}

function cbdc_get_freemius_host_plugins()
{
    $key = 'cbdc_freemius_hosts_' . get_current_blog_id();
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

        $has_freemius = is_dir($plugin_dir . '/freemius') || file_exists($plugin_dir . '/freemius/start.php') || is_dir($plugin_dir . '/vendor/freemius') || file_exists($plugin_dir . '/vendor/freemius/start.php');

        if ($has_freemius) {
            $name = isset($all_plugins[$basename]['Name']) ? (string) $all_plugins[$basename]['Name'] : ('.' === $dir ? basename($basename, '.php') : $dir);
            $hosts[] = $name;
        }
    }

    $theme = wp_get_theme();
    if ($theme && $theme->exists()) {
        $theme_dir = $theme->get_stylesheet_directory();
        if (is_dir($theme_dir . '/freemius') || file_exists($theme_dir . '/freemius/start.php') || is_dir($theme_dir . '/vendor/freemius') || file_exists($theme_dir . '/vendor/freemius/start.php')) {
            $hosts[] = (string) $theme->get('Name');
        }
    }

    $hosts = array_values(array_unique($hosts));
    wp_cache_set($key, $hosts, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);
    return $hosts;
}

function cbdc_freemius_global_option_slugs(): array
{
    return [
        'accounts',
        'active_plugins',
        'admin_notices',
        'all_licenses',
        'api_cache',
        'debug_mode',
        'file_slug_map',
        'gdpr',
        'id_slug_type_path_map',
        'plans',
        'plugin_data',
        'plugins',
        'sites',
        'theme_data',
        'unique_id',
        'updates',
        'user_id_license_ids_map',
        'users',
    ];
}

function cbdc_freemius_hosts_from_accounts(array $decoded): array
{
    $hosts = [];

    if (!empty($decoded['plugins']) && is_array($decoded['plugins'])) {
        foreach ($decoded['plugins'] as $slug => $plugin_info) {
            if (!empty($plugin_info['title']) && is_string($plugin_info['title'])) {
                $hosts[] = $plugin_info['title'];
            } elseif (is_string($slug) && '' !== $slug) {
                $display_name = cbdc_resolve_display_name_from_slug_lc(mb_strtolower($slug, 'UTF-8'));
                $hosts[] = '' !== $display_name ? $display_name : ucwords(str_replace(['-', '_'], ' ', $slug));
            }
        }
    }

    if (empty($hosts) && !empty($decoded['id_slug_type_path_map']) && is_array($decoded['id_slug_type_path_map'])) {
        foreach ($decoded['id_slug_type_path_map'] as $entry) {
            if (empty($entry['slug']) || !is_string($entry['slug'])) {
                continue;
            }
            $slug_lc = mb_strtolower($entry['slug'], 'UTF-8');
            $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc);
            $hosts[] = '' !== $display_name ? $display_name : ucwords(str_replace(['-', '_'], ' ', $entry['slug']));
        }
    }

    if (empty($hosts) && !empty($decoded['plugin_data']) && is_array($decoded['plugin_data'])) {
        foreach (array_keys($decoded['plugin_data']) as $slug) {
            if (!is_string($slug) || '' === $slug) {
                continue;
            }
            $slug_lc = mb_strtolower($slug, 'UTF-8');
            $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc);
            $hosts[] = '' !== $display_name ? $display_name : ucwords(str_replace(['-', '_'], ' ', $slug));
        }
    }

    if (empty($hosts) && !empty($decoded['sites']) && is_array($decoded['sites'])) {
        foreach (array_keys($decoded['sites']) as $slug) {
            if (!is_string($slug) || '' === $slug) {
                continue;
            }
            $slug_lc = mb_strtolower($slug, 'UTF-8');
            $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc);
            $hosts[] = '' !== $display_name ? $display_name : ucwords(str_replace(['-', '_'], ' ', $slug));
        }
    }

    return $hosts;
}

function cbdc_freemius_hosts_from_active_plugins(array $decoded): array
{
    $plugin_paths = [];

    if (!empty($decoded['newest']['plugin_path']) && is_string($decoded['newest']['plugin_path'])) {
        $plugin_paths[] = $decoded['newest']['plugin_path'];
    }

    if (!empty($decoded['plugins']) && is_array($decoded['plugins'])) {
        foreach ($decoded['plugins'] as $plugin_info) {
            if (!empty($plugin_info['plugin_path']) && is_string($plugin_info['plugin_path'])) {
                $plugin_paths[] = $plugin_info['plugin_path'];
            }
        }
    }

    if (empty($plugin_paths)) {
        return [];
    }

    $hosts = [];
    foreach (array_unique($plugin_paths) as $path) {
        $target_slug_lc = cbdc_slug_lc_from_basename($path);
        if ('' === $target_slug_lc) {
            continue;
        }
        $display_name = cbdc_resolve_display_name_from_slug_lc($target_slug_lc);
        if ('' !== $display_name) {
            $hosts[] = $display_name;
        }
    }

    return $hosts;
}

function cbdc_freemius_hosts_from_api_cache(array $decoded): array
{
    $premium_slugs = [];

    foreach ($decoded as $cache_entry) {
        if (!is_array($cache_entry) || empty($cache_entry['result']) || !is_array($cache_entry['result'])) {
            continue;
        }
        $result = $cache_entry['result'];
        if (!empty($result['premium_slug']) && is_string($result['premium_slug'])) {
            $premium_slugs[] = $result['premium_slug'];
        }
    }

    if (empty($premium_slugs)) {
        return [];
    }

    $hosts = [];
    foreach (array_unique($premium_slugs) as $pslug) {
        $slug_lc = mb_strtolower($pslug, 'UTF-8');
        $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc);
        $hosts[] = '' !== $display_name ? $display_name : ucwords(str_replace(['-', '_'], ' ', $pslug));
    }

    return $hosts;
}

function cbdc_freemius_decode_raw_value($raw_value)
{
    $decoded = json_decode((string) $raw_value, true);
    if (!is_array($decoded)) {
        return [];
    }
    if (isset($decoded['value']) && is_string($decoded['value'])) {
        $inner = json_decode($decoded['value'], true);
        if (is_array($inner)) {
            return $inner;
        }
    }
    return $decoded;
}

function cbdc_freemius_resolve_hosts_from_aggregate_value(string $global_slug, $raw_value): array
{
    $fallback = cbdc_get_freemius_host_plugins();

    if (empty($raw_value)) {
        return $fallback;
    }

    $decoded = cbdc_freemius_decode_raw_value($raw_value);
    if (empty($decoded)) {
        return $fallback;
    }

    switch ($global_slug) {
        case 'accounts':
        case 'id_slug_type_path_map':
        case 'plugin_data':
        case 'file_slug_map':
        case 'sites':
        case 'plans':
        case 'plugins':
        case 'users':
        case 'user_id_license_ids_map':
        case 'updates':
        case 'all_licenses':
            $hosts = cbdc_freemius_hosts_from_accounts($decoded);
            break;

        case 'active_plugins':
            $hosts = cbdc_freemius_hosts_from_active_plugins($decoded);
            break;

        case 'api_cache':
            $hosts = cbdc_freemius_hosts_from_api_cache($decoded);
            break;

        default:
            $hosts = [];
            break;
    }

    $hosts = array_values(array_unique(array_filter($hosts)));
    return !empty($hosts) ? $hosts : $fallback;
}

function cbdc_freemius_resolve_hosts_from_needle(string $needle_lc, string $raw_value = ''): array
{
    $freemius_prefixes = ['fs_data_sync_', 'fs_cron_', 'fs_sync_', 'freemius_data_sync_', 'fs_'];

    $slug_candidate = '';
    foreach ($freemius_prefixes as $fs_prefix) {
        if (0 === strpos($needle_lc, $fs_prefix)) {
            $slug_candidate = substr($needle_lc, strlen($fs_prefix));
            break;
        }
    }

    if ('' === $slug_candidate) {
        return [];
    }

    if (in_array($slug_candidate, cbdc_freemius_global_option_slugs(), true)) {
        return cbdc_freemius_resolve_hosts_from_aggregate_value($slug_candidate, $raw_value);
    }

    $pi = cbdc_collect_plugins_info();
    foreach ($pi['slugs'] as $slug) {
        $slug_lc_cmp = mb_strtolower($slug, 'UTF-8');
        if ('' === $slug_lc_cmp) {
            continue;
        }
        if ($slug_lc_cmp === $slug_candidate || 0 === strpos($slug_candidate, $slug_lc_cmp . '_') || 0 === strpos($slug_candidate, $slug_lc_cmp . '-') || 0 === strpos($slug_lc_cmp, $slug_candidate)) {
            $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc_cmp);
            if ('' === $display_name) {
                $display_name = ucwords(str_replace(['-', '_'], ' ', $slug_candidate));
            }
            return [$display_name];
        }
    }

    return [];
}