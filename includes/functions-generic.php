<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PATTERNS_DIR') || define('CBDC_PATTERNS_DIR', CBDC_PLUGIN_DIR . 'includes/patterns/');
defined('CBDC_PATTERNS_CACHE_TTL') || define('CBDC_PATTERNS_CACHE_TTL', DAY_IN_SECONDS);
defined('CBDC_PLUGINS_INFO_CACHE_TTL') || define('CBDC_PLUGINS_INFO_CACHE_TTL', 10 * MINUTE_IN_SECONDS);

defined('CBDC_SLUG_VARIANT_SUFFIXES') || define('CBDC_SLUG_VARIANT_SUFFIXES', [
    '-pro',
    '-premium',
    '-lite',
    '-free',
]);

require_once __DIR__ . '/integrations/as.php';
require_once __DIR__ . '/integrations/edd.php';
require_once __DIR__ . '/integrations/freemius.php';

function cbdc_get_patterns_version()
{
    $parts = [];
    if (file_exists(CBDC_PATTERNS_DIR)) {
        $stat = @stat(CBDC_PATTERNS_DIR);
        if ($stat && isset($stat['mtime'], $stat['size'])) {
            $parts[] = $stat['mtime'] . '|' . $stat['size'];
        }
    }
    return !empty($parts) ? md5(implode('||', $parts)) : md5('cbdc_default');
}

function cbdc_get_recognition_patterns()
{
    $patterns = [];
    $pattern_dir = CBDC_PATTERNS_DIR;
    if (!is_dir($pattern_dir) || !is_readable($pattern_dir)) {
        return $patterns;
    }
    $files = glob($pattern_dir . '*.php');
    if (empty($files)) {
        return $patterns;
    }
    foreach ($files as $file) {
        if (!is_readable($file)) {
            continue;
        }
        $maybe = include $file;
        if (is_array($maybe)) {
            $patterns = array_merge($patterns, $maybe);
        }
    }
    return $patterns;
}

function cbdc_load_get_plugins()
{
    if (function_exists('get_plugins')) {
        return;
    }
    $plugins_file = ABSPATH . 'wp-admin/includes/plugin.php';
    if (file_exists($plugins_file)) {
        require_once $plugins_file;
    }
}

function cbdc_collect_plugins_info()
{
    $key = 'cbdc_plugins_info_' . get_current_blog_id();
    $data = wp_cache_get($key, 'cbdc');
    if (false !== $data && is_array($data)) {
        return $data;
    }

    $names_lc = [];
    $slugs_lc = [];
    $basenames = [];
    $active_list = (array) get_option('active_plugins', []);

    cbdc_load_get_plugins();

    if (function_exists('get_plugins')) {
        $all_plugins = get_plugins();
        foreach ($all_plugins as $path => $plugin_data) {
            $basename = (string) $path;
            $basenames[] = $basename;
            $slug = dirname($path);
            if ('.' === $slug) {
                $slug = sanitize_title(str_replace('.php', '', basename($path)));
            }
            $slugs_lc[] = mb_strtolower((string) $slug, 'UTF-8');
            if (isset($plugin_data['Name'])) {
                $names_lc[] = mb_strtolower((string) $plugin_data['Name'], 'UTF-8');
            }
        }
    } else {
        foreach ($active_list as $path) {
            $basenames[] = $path;
            $slug = dirname($path);
            if ('.' === $slug) {
                $slug = sanitize_title(str_replace('.php', '', basename($path)));
            }
            $slugs_lc[] = mb_strtolower((string) $slug, 'UTF-8');
        }
    }

    $data = [
        'names' => array_values(array_unique(array_filter($names_lc))),
        'slugs' => array_values(array_unique(array_filter($slugs_lc))),
        'basenames' => array_values(array_unique(array_filter($basenames))),
        'active' => array_map('strtolower', $active_list),
    ];

    wp_cache_set($key, $data, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);
    return $data;
}

function cbdc_normalize_path_slug($path)
{
    $slug = dirname((string) $path);
    if ('.' === $slug) {
        $slug = sanitize_title(str_replace('.php', '', basename($path)));
    }
    return $slug;
}

function cbdc_is_label_installed($label)
{
    if (empty($label)) {
        return false;
    }
    $label_clean = trim((string) $label);
    $label_lc = mb_strtolower($label_clean, 'UTF-8');
    $label_slug = sanitize_title($label_clean);
    $pi = cbdc_collect_plugins_info();

    if (in_array($label_lc, $pi['names'], true)) {
        return true;
    }
    if (in_array($label_slug, $pi['slugs'], true)) {
        return true;
    }
    foreach ($pi['names'] as $pname) {
        if (false !== mb_stripos($pname, $label_lc, 0, 'UTF-8')) {
            return true;
        }
    }
    foreach ($pi['basenames'] as $basename) {
        if (mb_strtolower(cbdc_normalize_path_slug($basename), 'UTF-8') === $label_slug) {
            return true;
        }
    }
    foreach ($pi['active'] as $active_basename) {
        $active_slug = cbdc_normalize_path_slug($active_basename);
        if (mb_strtolower($active_slug, 'UTF-8') === $label_slug) {
            return true;
        }
        if (mb_strtolower($active_basename, 'UTF-8') === $label_lc) {
            return true;
        }
    }

    $theme = wp_get_theme();
    if ($theme && $theme->exists()) {
        $theme_name_lc = mb_strtolower((string) $theme->get('Name'), 'UTF-8');
        $theme_sheet = $theme->get_stylesheet();
        $theme_template = $theme->get_template();
        if ($label_lc === $theme_name_lc || $label_slug === sanitize_title($theme_name_lc)) {
            return true;
        }
        if ($label_slug === sanitize_title((string) $theme_sheet) || $label_slug === sanitize_title((string) $theme_template)) {
            return true;
        }
    }

    return false;
}

function cbdc_is_external_origin_label($label)
{
    $label = trim((string) $label);
    return '' !== $label && in_array($label, ['Freemius', 'Softaculous', 'Easy Digital Downloads'], true);
}

function cbdc_is_external_tool_active($label, $context = [], &$hosts = null)
{
    $label_lc = strtolower(trim((string) $label));
    $active_plugins = (array) get_option('active_plugins', []);

    if ('freemius' === $label_lc) {
        $is_active = class_exists('Freemius') || class_exists('FS_Plugin_Manager') || function_exists('fs_dynamic_init');
        if ($is_active && null !== $hosts) {
            $hosts = cbdc_get_freemius_host_plugins();
        }
        return $is_active;
    }

    if ('softaculous' === $label_lc) {
        foreach ($active_plugins as $basename) {
            if (false !== strpos(strtolower((string) $basename), 'softaculous')) {
                return true;
            }
        }
        return false;
    }

    if ('easy digital downloads' === $label_lc) {
        $is_active = class_exists('Easy_Digital_Downloads') || function_exists('edd_get_option') || defined('EDD_VERSION');
        if ($is_active) {
            if (null !== $hosts) {
                $hosts = cbdc_get_edd_host_plugins();
            }
            return true;
        }
        $edd_hosts = cbdc_get_edd_host_plugins();
        if (!empty($edd_hosts)) {
            if (null !== $hosts) {
                $hosts = $edd_hosts;
            }
            return true;
        }
        return false;
    }

    return false;
}

function cbdc_is_origin_installed($label, $context = [])
{
    $label_clean = trim((string) $label);
    if ('' === $label_clean) {
        return false;
    }

    if (0 === strcasecmp($label_clean, 'WordPress') || 0 === strcasecmp($label_clean, 'WordPress core')) {
        return true;
    }

    if (cbdc_is_action_scheduler_label($label_clean)) {
        return cbdc_is_action_scheduler_active();
    }

    if (cbdc_is_external_origin_label($label_clean)) {
        $label_lc = strtolower($label_clean);

        $other_origins = [];
        if (!empty($context['origins']) && is_array($context['origins'])) {
            $other_origins = $context['origins'];
        } elseif (!empty($context['origins_matched']) && is_array($context['origins_matched'])) {
            $other_origins = $context['origins_matched'];
        }

        foreach ($other_origins as $o) {
            $o_trim = trim((string) $o);
            if ('' === $o_trim || 0 === strcasecmp($o_trim, $label_clean)) {
                continue;
            }
            if (cbdc_is_action_scheduler_label($o_trim)) {
                if (cbdc_is_action_scheduler_active()) {
                    return true;
                }
            } elseif (!cbdc_is_external_origin_label($o_trim) && cbdc_is_label_installed($o_trim)) {
                return true;
            }
        }

        if ('easy digital downloads' === $label_lc) {
            foreach (cbdc_get_edd_host_plugins() as $host) {
                if (cbdc_is_label_installed($host)) {
                    return true;
                }
            }
        }

        if ('freemius' === $label_lc) {
            foreach (cbdc_get_freemius_host_plugins() as $host) {
                if (cbdc_is_label_installed($host)) {
                    return true;
                }
            }
        }

        return cbdc_is_external_tool_active($label_clean, $context);
    }

    return cbdc_is_label_installed($label_clean);
}

function cbdc_is_transient_option_name($name)
{
    $name = (string) $name;
    return 0 === strpos($name, '_transient_') || 0 === strpos($name, '_site_transient_');
}

function cbdc_pattern_match_score($p, $needle_lc, $needle_original)
{
    $p = (string) $p;
    if ('' === $p) {
        return null;
    }

    if (0 === strpos($p, '=')) {
        $target = mb_strtolower(substr($p, 1), 'UTF-8');
        return $needle_lc === $target ? ['score' => 4, 'len' => mb_strlen($target, 'UTF-8')] : null;
    }

    if (0 === strpos($p, '^')) {
        $target = mb_strtolower(substr($p, 1), 'UTF-8');
        return '' !== $target && 0 === mb_strpos($needle_lc, $target, 0, 'UTF-8') ? ['score' => 3, 'len' => mb_strlen($target, 'UTF-8')] : null;
    }

    if ('$' === substr($p, -1)) {
        $target = mb_strtolower(substr($p, 0, -1), 'UTF-8');
        $len_t = mb_strlen($target, 'UTF-8');
        return $len_t > 0 && mb_substr($needle_lc, -$len_t, $len_t, 'UTF-8') === $target ? ['score' => 2, 'len' => $len_t] : null;
    }

    if (false !== strpos($p, '*')) {
        $re = '/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/iu';
        return ((bool) @preg_match($re, $needle_original)) ? ['score' => 1, 'len' => mb_strlen($p, 'UTF-8')] : null;
    }

    $p_lc = mb_strtolower($p, 'UTF-8');
    $p_len = mb_strlen($p_lc, 'UTF-8');
    $last = substr($p_lc, -1);

    if ($needle_lc === $p_lc) {
        return ['score' => 4, 'len' => $p_len];
    }

    if ($p_len > 0 && ('_' === $last || '-' === $last)) {
        return 0 === mb_strpos($needle_lc, $p_lc, 0, 'UTF-8') ? ['score' => 3, 'len' => $p_len] : null;
    }

    if (false !== mb_strpos($needle_lc, $p_lc, 0, 'UTF-8')) {
        return ['score' => 1, 'len' => $p_len];
    }

    return null;
}

function cbdc_normalize_origin_label($label)
{
    $l_trim = trim((string) $label);
    if ('' === $l_trim) {
        return '';
    }
    return 0 === strcasecmp($l_trim, 'WordPress') ? 'WordPress core' : $l_trim;
}

function cbdc_collect_label_origins($label, array &$origins_matched, array &$patterns_matched, $pattern_key = '')
{
    $candidates = cbdc_normalize_pattern_entry($label);

    $resolved_candidates = [];
    $has_installed_match = false;
    foreach ($candidates as $candidate) {
        $resolved = cbdc_resolve_origin_candidate($candidate);
        $resolved_candidates[] = $resolved;
        if (!empty($resolved['installed'])) {
            $has_installed_match = true;
        }
    }

    foreach ($resolved_candidates as $resolved) {
        if ($has_installed_match && empty($resolved['installed'])) {
            continue;
        }

        $normalized = cbdc_normalize_origin_label($resolved['name']);

        if ('' === $normalized) {
            continue;
        }
        if (!in_array($normalized, $origins_matched, true)) {
            $origins_matched[] = $normalized;
        }
    }

    if ('' !== $pattern_key && !in_array($pattern_key, $patterns_matched, true)) {
        $patterns_matched[] = $pattern_key;
    }
}

function cbdc_name_from_basename($plugin_basename, array $all_plugins)
{
    if (isset($all_plugins[$plugin_basename]['Name'])) {
        return (string) $all_plugins[$plugin_basename]['Name'];
    }
    $dir = dirname($plugin_basename);
    return '.' === $dir ? sanitize_title(str_replace('.php', '', basename($plugin_basename))) : $dir;
}

function cbdc_slug_lc_from_basename($plugin_basename)
{
    $dir = dirname((string) $plugin_basename);
    $slug = '.' === $dir ? sanitize_title(str_replace('.php', '', basename($plugin_basename))) : $dir;
    return mb_strtolower($slug, 'UTF-8');
}

function cbdc_resolve_display_name_from_slug_lc(string $slug_lc): string
{
    if ('' === $slug_lc) {
        return '';
    }
    cbdc_load_get_plugins();
    $all_plugins = function_exists('get_plugins') ? get_plugins() : [];
    foreach ($all_plugins as $basename => $plugin_data) {
        if (cbdc_slug_lc_from_basename($basename) === $slug_lc) {
            return cbdc_name_from_basename($basename, $all_plugins);
        }
    }
    return '';
}

function cbdc_canonicalize_slug_variant($slug_lc)
{
    $slug_lc = (string) $slug_lc;
    if ('' === $slug_lc) {
        return '';
    }

    $suffixes = CBDC_SLUG_VARIANT_SUFFIXES;
    usort($suffixes, static function ($a, $b) {
        return mb_strlen((string) $b, 'UTF-8') - mb_strlen((string) $a, 'UTF-8');
    });

    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($suffixes as $suffix) {
            $len = mb_strlen((string) $suffix, 'UTF-8');
            if ($len > 0 && mb_substr($slug_lc, -$len, $len, 'UTF-8') === $suffix) {
                $slug_lc = mb_substr($slug_lc, 0, mb_strlen($slug_lc, 'UTF-8') - $len, 'UTF-8');
                $changed = true;
                break;
            }
        }
    }

    return $slug_lc;
}

function cbdc_resolve_display_name_from_slug_lc_tolerant(string $slug_lc): array
{
    $target_base = cbdc_canonicalize_slug_variant($slug_lc);
    if ('' === $target_base) {
        return [];
    }

    cbdc_load_get_plugins();
    $all_plugins = function_exists('get_plugins') ? get_plugins() : [];
    foreach ($all_plugins as $basename => $plugin_data) {
        $installed_slug = cbdc_slug_lc_from_basename($basename);
        if ('' !== $installed_slug && cbdc_canonicalize_slug_variant($installed_slug) === $target_base) {
            return [
                'name' => cbdc_name_from_basename($basename, $all_plugins),
                'slug' => $installed_slug,
            ];
        }
    }

    return [];
}

function cbdc_resolve_theme_name_from_slug_lc(string $slug_lc): string
{
    if ('' === $slug_lc) {
        return '';
    }

    $theme = wp_get_theme();
    if (!$theme || !$theme->exists()) {
        return '';
    }

    $stylesheet_lc = mb_strtolower((string) $theme->get_stylesheet(), 'UTF-8');
    $template_lc = mb_strtolower((string) $theme->get_template(), 'UTF-8');

    if ($slug_lc === $stylesheet_lc || $slug_lc === $template_lc) {
        return (string) $theme->get('Name');
    }

    return '';
}

function cbdc_normalize_pattern_entry($raw)
{
    if (is_string($raw)) {
        return [['name' => $raw, 'slug' => null]];
    }

    if (!is_array($raw)) {
        return [];
    }

    if (isset($raw['name']) && !isset($raw[0])) {
        return [[
            'name' => (string) $raw['name'],
            'slug' => !empty($raw['slug']) ? (string) $raw['slug'] : null,
        ]];
    }

    $normalized = [];
    foreach ($raw as $item) {
        if (is_string($item)) {
            $normalized[] = ['name' => $item, 'slug' => null];
        } elseif (is_array($item) && isset($item['name'])) {
            $normalized[] = [
                'name' => (string) $item['name'],
                'slug' => !empty($item['slug']) ? (string) $item['slug'] : null,
            ];
        }
    }

    return $normalized;
}

function cbdc_resolve_origin_candidate(array $candidate)
{
    $name = trim((string) ($candidate['name'] ?? ''));
    $slug = !empty($candidate['slug']) ? mb_strtolower((string) $candidate['slug'], 'UTF-8') : null;

    if (null === $slug) {
        return [
            'name' => $name,
            'slug' => null,
            'installed' => cbdc_is_label_installed($name),
        ];
    }

    $live_plugin_name = cbdc_resolve_display_name_from_slug_lc($slug);
    if ('' !== $live_plugin_name) {
        return ['name' => $live_plugin_name, 'slug' => $slug, 'installed' => true];
    }

    $live_theme_name = cbdc_resolve_theme_name_from_slug_lc($slug);
    if ('' !== $live_theme_name) {
        return ['name' => $live_theme_name, 'slug' => $slug, 'installed' => true];
    }

    $tolerant = cbdc_resolve_display_name_from_slug_lc_tolerant($slug);
    if (!empty($tolerant['name'])) {
        return ['name' => $tolerant['name'], 'slug' => $tolerant['slug'], 'installed' => true];
    }

    return ['name' => $name, 'slug' => $slug, 'installed' => false];
}

function cbdc_guess_origin_details($needle, $type = 'table', $raw_value = '')
{
    $needle_lc = mb_strtolower((string) $needle, 'UTF-8');

    if (0 === strpos($needle_lc, 'edd_sl_') && '' !== $raw_value) {
        $host_name = cbdc_edd_resolve_host_from_value($raw_value);
        if ('' !== $host_name) {
            return [
                'origins' => [$host_name, 'Easy Digital Downloads'],
                'patterns' => ['edd_sl_'],
            ];
        }
    }

    if (0 === strpos($needle_lc, 'edd_sl_')) {
        $edd_prefixes_to_strip = ['edd_sl_sdk_weekly_license_check_', 'edd_sl_sdk_license_check_', 'edd_sl_'];
        $slug_candidate = $needle_lc;
        foreach ($edd_prefixes_to_strip as $strip) {
            if (0 === strpos($slug_candidate, $strip)) {
                $slug_candidate = substr($slug_candidate, strlen($strip));
                break;
            }
        }
        if ('' !== $slug_candidate) {
            $pi = cbdc_collect_plugins_info();
            foreach ($pi['slugs'] as $slug) {
                $slug_lc = mb_strtolower($slug, 'UTF-8');
                if ('' === $slug_lc) {
                    continue;
                }
                if ($slug_lc === $slug_candidate || 0 === strpos($slug_candidate, $slug_lc) || 0 === strpos($slug_lc, $slug_candidate)) {
                    $display_name = cbdc_resolve_display_name_from_slug_lc($slug_lc);
                    if ('' === $display_name) {
                        $display_name = ucwords(str_replace(['-', '_'], ' ', $slug_candidate));
                    }
                    return [
                        'origins' => [$display_name, 'Easy Digital Downloads'],
                        'patterns' => ['edd_sl_'],
                    ];
                }
            }
        }
    }

    $hosts_from_freemius = cbdc_freemius_resolve_hosts_from_needle($needle_lc, $raw_value);
    if (!empty($hosts_from_freemius)) {
        return [
            'origins' => array_merge($hosts_from_freemius, ['Freemius']),
            'patterns' => ['fs_'],
        ];
    }

    $patterns = cbdc_get_recognition_patterns();
    $candidates = [];

    foreach ($patterns as $p => $label) {
        $result = cbdc_pattern_match_score((string) $p, $needle_lc, (string) $needle);
        if (null !== $result) {
            $candidates[] = [
                'p' => (string) $p,
                'label' => $label,
                'score' => $result['score'],
                'len' => $result['len'],
                'exact' => mb_strtolower((string) $p, 'UTF-8') === $needle_lc,
            ];
        }
    }

    $origins_matched = [];
    $patterns_matched = [];

    if (!empty($candidates)) {
        usort($candidates, static function ($a, $b) {
            return $a['score'] !== $b['score'] ? $b['score'] - $a['score'] : $b['len'] - $a['len'];
        });

        $best = $candidates[0];
        $best_score = $best['score'];
        $best_len = $best['len'];

        $same_score = array_filter($candidates, static function ($c) use ($best_score, $best_len) {
            return $c['score'] === $best_score && $c['len'] === $best_len;
        });

        foreach ($same_score as $c) {
            cbdc_collect_label_origins($c['label'], $origins_matched, $patterns_matched, $c['p']);
        }

        $best_labels_normalized = [];
        $best_p = $best['p'];
        cbdc_collect_label_origins($best['label'], $best_labels_normalized, $patterns_matched, $best_p);

        $origins_matched = array_values(array_unique(array_merge($best_labels_normalized, array_diff($origins_matched, $best_labels_normalized))));
        $patterns_matched = array_values(array_unique(array_merge([$best_p], array_diff($patterns_matched, [$best_p]))));

        foreach ($candidates as $c) {
            if (!empty($c['exact']) && is_array($c['label'])) {
                cbdc_collect_label_origins($c['label'], $origins_matched, $patterns_matched);
            }
        }

        $external_origins = $origins_matched;
        foreach ($external_origins as $orig) {
            $orig_lc = strtolower(trim((string) $orig));
            if (!cbdc_is_external_origin_label($orig)) {
                continue;
            }
            if ('freemius' === $orig_lc) {
                foreach (cbdc_get_freemius_host_plugins() as $host) {
                    if (!in_array($host, $origins_matched, true)) {
                        $origins_matched[] = $host;
                    }
                }
                $pi = cbdc_collect_plugins_info();
                foreach ($pi['slugs'] as $slug) {
                    $slug_lc_cmp = mb_strtolower($slug, 'UTF-8');
                    if ('' !== $slug_lc_cmp && false !== mb_strpos($needle_lc, $slug_lc_cmp, 0, 'UTF-8')) {
                        $host_from_needle = cbdc_resolve_display_name_from_slug_lc($slug_lc_cmp);
                        if ('' !== $host_from_needle && !in_array($host_from_needle, $origins_matched, true)) {
                            $origins_matched[] = $host_from_needle;
                        }
                    }
                }
            }
            if ('easy digital downloads' === $orig_lc) {
                foreach (cbdc_get_edd_host_plugins() as $host) {
                    if (!in_array($host, $origins_matched, true)) {
                        $origins_matched[] = $host;
                    }
                }
                if ('' !== $raw_value) {
                    $host_name = cbdc_edd_resolve_host_from_value($raw_value);
                    if ('' !== $host_name && !in_array($host_name, $origins_matched, true)) {
                        $origins_matched[] = $host_name;
                    }
                }
            }
        }

        return ['origins' => $origins_matched, 'patterns' => $patterns_matched];
    }

    $plugins = cbdc_collect_plugins_info();
    $slug_candidates = [];

    foreach ($plugins['slugs'] as $slug) {
        $slug_lc = mb_strtolower($slug, 'UTF-8');
        if ('' === $slug_lc) {
            continue;
        }
        if (0 === mb_strpos($needle_lc, $slug_lc, 0, 'UTF-8')) {
            $slug_candidates[] = ['slug' => $slug, 'score' => 2, 'len' => mb_strlen($slug_lc, 'UTF-8')];
        } elseif (false !== mb_strpos($needle_lc, $slug_lc, 0, 'UTF-8')) {
            $slug_candidates[] = ['slug' => $slug, 'score' => 1, 'len' => mb_strlen($slug_lc, 'UTF-8')];
        }
    }

    if (!empty($slug_candidates)) {
        usort($slug_candidates, static function ($a, $b) {
            return $a['score'] !== $b['score'] ? $b['score'] - $a['score'] : $b['len'] - $a['len'];
        });
        $slug_choice = cbdc_normalize_origin_label($slug_candidates[0]['slug']);
        if ('' !== $slug_choice) {
            $origins_matched[] = $slug_choice;
            $patterns_matched[] = $slug_choice;
        }
    }

    if (empty($origins_matched)) {
        $theme = wp_get_theme();
        if ($theme && $theme->exists()) {
            $theme_slug = sanitize_title((string) $theme->get('Name'));
            if ('' !== $theme_slug && false !== mb_strpos($needle_lc, $theme_slug, 0, 'UTF-8')) {
                $origins_matched[] = (string) $theme->get('Name');
                $patterns_matched[] = $theme_slug;
            }
        }
    }

    foreach ($patterns as $p => $label) {
        if (!is_array($label)) {
            continue;
        }
        $res = cbdc_pattern_match_score((string) $p, $needle_lc, (string) $needle);
        if (null !== $res) {
            cbdc_collect_label_origins($label, $origins_matched, $patterns_matched, (string) $p);
        }
    }

    return ['origins' => $origins_matched, 'patterns' => $patterns_matched];
}

function cbdc_guess_origin_detail($needle, $type = 'table', $raw_value = '')
{
    $all = cbdc_guess_origin_details($needle, $type, $raw_value);
    if (!empty($all['origins'])) {
        return [
            'origin' => (string) $all['origins'][0],
            'pattern' => isset($all['patterns'][0]) ? (string) $all['patterns'][0] : '',
        ];
    }
    return ['origin' => 'Unknown', 'pattern' => ''];
}

function cbdc_autoload_label($val)
{
    $raw = (string) $val;
    $al = strtolower(trim($raw));
    if (in_array($al, ['yes', 'on', '1', 'true'], true)) {
        return 'AUTO';
    }
    if ('' === $raw) {
        return 'OFF';
    }
    return strtoupper($raw);
}

function cbdc_get_force_deletable_patterns($type = '*')
{
    static $cache = null;
    if (null === $cache) {
        $file = CBDC_PATTERNS_DIR . 'deletable.php';
        $cache = file_exists($file) && is_readable($file) ? include $file : [];
        $cache = isset($cache['deletable_patterns']) && is_array($cache['deletable_patterns']) ? $cache['deletable_patterns'] : [];
    }

    if ('*' === $type) {
        return $cache;
    }

    return array_values(
        array_filter($cache, static function ($item) use ($type) {
            return $item['type'] === $type;
        })
    );
}

function cbdc_is_force_deletable($needle, $type)
{
    $needle = (string) $needle;
    if ('' === $needle || '' === $type) {
        return false;
    }

    $needle_lc = mb_strtolower($needle, 'UTF-8');

    foreach (cbdc_get_force_deletable_patterns($type) as $entry) {
        if (empty($entry['pattern'])) {
            continue;
        }
        if (null !== cbdc_pattern_match_score((string) $entry['pattern'], $needle_lc, $needle)) {
            return true;
        }
    }

    return false;
}

function cbdc_filter_active_origins(array $origins, array $context = []): array
{
    if (empty($origins)) {
        return $origins;
    }

    $context_with_origins = array_merge($context, ['origins' => $origins]);

    $active = array_values(
        array_filter($origins, static function (string $label) use ($context_with_origins): bool {
            return cbdc_is_origin_installed($label, $context_with_origins);
        })
    );

    return !empty($active) ? $active : $origins;
}