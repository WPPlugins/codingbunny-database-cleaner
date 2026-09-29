<?php
if (!defined('ABSPATH')) {
    exit();
}

function cbdc_softaculous_author_markers()
{
    return (array) apply_filters('cbdc_softaculous_author_markers', ['softaculous', 'softwp', 'loginizer', 'backuply']);
}

function cbdc_softaculous_is_author($plugin_data)
{
    if (!is_array($plugin_data)) {
        return false;
    }

    $haystack = mb_strtolower(trim((string) (isset($plugin_data['Author']) ? $plugin_data['Author'] : '') . ' ' . (string) (isset($plugin_data['AuthorName']) ? $plugin_data['AuthorName'] : '') . ' ' . (string) (isset($plugin_data['AuthorURI']) ? $plugin_data['AuthorURI'] : '')), 'UTF-8');

    if ('' === $haystack) {
        return false;
    }

    foreach (cbdc_softaculous_author_markers() as $marker) {
        $marker = mb_strtolower(trim((string) $marker), 'UTF-8');

        if ('' !== $marker && false !== mb_strpos($haystack, $marker, 0, 'UTF-8')) {
            return true;
        }
    }

    return false;
}

function cbdc_softaculous_is_own_slug($slug_lc)
{
    $slug_lc = mb_strtolower(trim((string) $slug_lc), 'UTF-8');

    foreach (['softaculous', 'softwp'] as $own) {
        if ($slug_lc === $own || 0 === strpos($slug_lc, $own . '-') || 0 === strpos($slug_lc, $own . '_')) {
            return true;
        }
    }

    return false;
}

function cbdc_get_softaculous_plugin_map()
{
    $key = 'cbdc_softaculous_map_' . get_current_blog_id();
    $map = wp_cache_get($key, 'cbdc');

    if (false !== $map && is_array($map)) {
        return $map;
    }

    $map = [];

    cbdc_load_get_plugins();
    $all_plugins = function_exists('get_plugins') ? get_plugins() : [];

    foreach ($all_plugins as $basename => $plugin_data) {
        $slug_lc = cbdc_slug_lc_from_basename($basename);

        if ('' === $slug_lc) {
            continue;
        }

        $is_softaculous = cbdc_softaculous_is_author($plugin_data) || cbdc_softaculous_is_own_slug($slug_lc);

        if (!$is_softaculous) {
            continue;
        }

        $map[$slug_lc] = cbdc_name_from_basename($basename, $all_plugins);
    }

    wp_cache_set($key, $map, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);

    return $map;
}

function cbdc_get_softaculous_host_plugins()
{
    return array_values(array_unique(array_filter(cbdc_get_softaculous_plugin_map())));
}

function cbdc_softaculous_resolve_hosts_from_needle($needle_lc)
{
    $needle_lc = mb_strtolower(trim((string) $needle_lc), 'UTF-8');

    if ('' === $needle_lc) {
        return [];
    }

    foreach (['softaculous_', 'softwp_'] as $prefix) {
        if (0 !== strpos($needle_lc, $prefix)) {
            continue;
        }

        $remainder = substr($needle_lc, strlen($prefix));
        $map = cbdc_get_softaculous_plugin_map();

        foreach ($map as $slug_lc => $name) {
            if ('' === $slug_lc || '' === (string) $name) {
                continue;
            }

            if ($remainder === $slug_lc || 0 === strpos($remainder, $slug_lc . '_') || 0 === strpos($remainder, $slug_lc . '-')) {
                return [$name];
            }
        }

        $own = rtrim($prefix, '_');

        if (isset($map[$own])) {
            return [$map[$own]];
        }

        return cbdc_get_softaculous_host_plugins();
    }

    return [];
}
