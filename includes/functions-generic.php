<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PATTERNS_DIR') || define('CBDC_PATTERNS_DIR', CBDC_PLUGIN_DIR . 'includes/patterns/');
defined('CBDC_PATTERNS_CACHE_TTL') || define('CBDC_PATTERNS_CACHE_TTL', DAY_IN_SECONDS);
defined('CBDC_PLUGINS_INFO_CACHE_TTL') || define('CBDC_PLUGINS_INFO_CACHE_TTL', 10 * MINUTE_IN_SECONDS);
defined('CBDC_ORIGIN_CACHE_TTL') || define('CBDC_ORIGIN_CACHE_TTL', CBDC_PLUGINS_INFO_CACHE_TTL);
defined('CBDC_ORIGIN_MEMO_MAX') || define('CBDC_ORIGIN_MEMO_MAX', 5000);
defined('CBDC_ORIGIN_MEMO_TTL') || define('CBDC_ORIGIN_MEMO_TTL', HOUR_IN_SECONDS);
defined('CBDC_PLUGINS_INFO_TRANSIENT') || define('CBDC_PLUGINS_INFO_TRANSIENT', 'cbdc_plugins_info');
defined('CBDC_ORIGIN_MEMO_TRANSIENT') || define('CBDC_ORIGIN_MEMO_TRANSIENT', 'cbdc_origin_memo');
defined('CBDC_LEGACY_TRANSIENTS_GC_OPTION') || define('CBDC_LEGACY_TRANSIENTS_GC_OPTION', 'cbdc_legacy_transients_gc');
defined('CBDC_LEGACY_TRANSIENTS_GC_INTERVAL') || define('CBDC_LEGACY_TRANSIENTS_GC_INTERVAL', 12 * HOUR_IN_SECONDS);

defined('CBDC_SLUG_VARIANT_SUFFIXES') || define('CBDC_SLUG_VARIANT_SUFFIXES', [
    '-pro',
    '-premium',
    '-lite',
    '-free',
]);

require_once __DIR__ . '/integrations/as.php';
require_once __DIR__ . '/integrations/edd.php';
require_once __DIR__ . '/integrations/freemius.php';
require_once __DIR__ . '/integrations/softaculous.php';
require_once __DIR__ . '/integrations/acf.php';
require_once __DIR__ . '/integrations/jetengine.php';

function cbdc_get_patterns_version()
{
    static $version = null;

    if (null !== $version) {
        return $version;
    }

    $parts = [defined('CBDC_PLUGIN_VERSION') ? (string) CBDC_PLUGIN_VERSION : '0', 'merged-keys-2'];

    if (is_dir(CBDC_PATTERNS_DIR)) {
        $mtime = filemtime(CBDC_PATTERNS_DIR);
        $parts[] = false !== $mtime ? (string) $mtime : '0';

        foreach ((array) glob(CBDC_PATTERNS_DIR . '*.php') as $file) {
            $file_mtime = filemtime($file);
            $parts[] = basename($file) . ':' . (false !== $file_mtime ? $file_mtime : '0') . ':' . (int) filesize($file);
        }
    }

    return $version = md5(implode('||', $parts));
}

function cbdc_get_pattern_files_to_skip()
{
    return (array) apply_filters('cbdc_pattern_files_to_skip', ['deletable.php']);
}

function cbdc_get_recognition_patterns()
{
    static $cache = null;

    if (null !== $cache) {
        return $cache;
    }

    $version = cbdc_get_patterns_version();
    $transient_key = 'cbdc_recognition_patterns';
    $stored = get_site_transient($transient_key);

    if (is_array($stored) && isset($stored['version'], $stored['patterns']) && $stored['version'] === $version && is_array($stored['patterns'])) {
        return $cache = $stored['patterns'];
    }

    $patterns = [];
    $pattern_dir = CBDC_PATTERNS_DIR;

    if (!is_dir($pattern_dir) || !is_readable($pattern_dir)) {
        return $cache = $patterns;
    }

    $files = glob($pattern_dir . '*.php');

    if (empty($files)) {
        return $cache = $patterns;
    }

    $skip = array_map('strtolower', cbdc_get_pattern_files_to_skip());

    foreach ($files as $file) {
        if (!is_readable($file) || in_array(strtolower(basename($file)), $skip, true)) {
            continue;
        }

        $maybe = cbdc_read_pattern_file($file);

        if (!empty($maybe)) {
            $patterns = cbdc_merge_pattern_sets($patterns, $maybe);
        }
    }

    set_site_transient($transient_key, ['version' => $version, 'patterns' => $patterns], CBDC_PATTERNS_CACHE_TTL);

    return $cache = $patterns;
}

function cbdc_read_pattern_file($file): array
{
    $data = include $file;

    if (!is_array($data)) {
        return [];
    }

    $source = file_get_contents($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

    if (false === $source || !preg_match('/=>/', $source)) {
        return $data;
    }

    try {
        $entries = cbdc_parse_pattern_source($source);
    } catch (\Throwable $e) {
        $entries = null;
    }

    if (null === $entries) {
        return $data;
    }

    $merged = [];

    foreach ($entries as [$key, $label]) {
        if (!is_string($key) && !is_int($key)) {
            continue;
        }

        $merged[$key] = array_key_exists($key, $merged) ? cbdc_merge_pattern_labels($merged[$key], $label) : $label;
    }

    foreach ($data as $key => $label) {
        if (!array_key_exists($key, $merged)) {
            $merged[$key] = $label;
        }
    }

    return $merged;
}

function cbdc_parse_pattern_source(string $source): ?array
{
    $tokens = [];

    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML], true)) {
            continue;
        }

        $tokens[] = $t;
    }

    $n = count($tokens);
    $pos = null;

    for ($i = $n - 1; $i >= 0; $i--) {
        if (is_array($tokens[$i]) && T_RETURN === $tokens[$i][0]) {
            $pos = $i + 1;
            break;
        }
    }

    if (null === $pos) {
        return null;
    }

    $result = cbdc_parse_pattern_array($tokens, $pos, true);

    return null === $result ? null : $result[0];
}

function cbdc_parse_pattern_array(array $tokens, int &$pos, bool $keep_pairs = false): ?array
{
    $open = $tokens[$pos] ?? null;

    if ('[' === $open) {
        $close = ']';
        $pos++;
    } elseif (is_array($open) && T_ARRAY === $open[0] && '(' === ($tokens[$pos + 1] ?? null)) {
        $close = ')';
        $pos += 2;
    } else {
        return null;
    }

    $pairs = [];
    $list = [];
    $n = count($tokens);

    while ($pos < $n) {
        if ($close === $tokens[$pos]) {
            $pos++;

            return [$keep_pairs ? $pairs : $list];
        }

        $first = cbdc_parse_pattern_value($tokens, $pos);

        if (null === $first) {
            return null;
        }

        if (is_array($tokens[$pos] ?? null) && T_DOUBLE_ARROW === $tokens[$pos][0]) {
            $pos++;
            $second = cbdc_parse_pattern_value($tokens, $pos);

            if (null === $second) {
                return null;
            }

            $key = is_bool($first[0]) || null === $first[0] ? (int) $first[0] : $first[0];

            if (!is_int($key) && !is_string($key)) {
                return null;
            }

            $pairs[] = [$key, $second[0]];
            $list[$key] = $second[0];
        } else {
            $pairs[] = [count($list), $first[0]];
            $list[] = $first[0];
        }

        if (',' === ($tokens[$pos] ?? null)) {
            $pos++;
        } elseif ($close !== ($tokens[$pos] ?? null)) {
            return null;
        }
    }

    return null;
}

function cbdc_parse_pattern_value(array $tokens, int &$pos): ?array
{
    $value = cbdc_parse_pattern_scalar($tokens, $pos);

    if (null === $value) {
        return null;
    }

    while ('.' === ($tokens[$pos] ?? null)) {
        $pos++;
        $next = cbdc_parse_pattern_scalar($tokens, $pos);

        if (null === $next || !is_scalar($value[0]) || !is_scalar($next[0])) {
            return null;
        }

        $value = [(string) $value[0] . (string) $next[0]];
    }

    return $value;
}

function cbdc_parse_pattern_scalar(array $tokens, int &$pos): ?array
{
    $t = $tokens[$pos] ?? null;

    if (null === $t) {
        return null;
    }

    if ('[' === $t || (is_array($t) && T_ARRAY === $t[0])) {
        return cbdc_parse_pattern_array($tokens, $pos);
    }

    if ('-' === $t && is_array($tokens[$pos + 1] ?? null) && in_array($tokens[$pos + 1][0], [T_LNUMBER, T_DNUMBER], true)) {
        $pos++;
        $number = cbdc_parse_pattern_scalar($tokens, $pos);

        return null === $number ? null : [-$number[0]];
    }

    if (!is_array($t)) {
        return null;
    }

    $pos++;

    switch ($t[0]) {
        case T_CONSTANT_ENCAPSED_STRING:
            $quote = $t[1][0];
            $body = substr($t[1], 1, -1);

            return ['"' === $quote ? stripcslashes($body) : str_replace(["\\'", '\\\\'], ["'", '\\'], $body)];
        case T_LNUMBER:
            return [(int) $t[1]];
        case T_DNUMBER:
            return [(float) $t[1]];
        case T_STRING:
            $lc = strtolower($t[1]);

            if ('true' === $lc || 'false' === $lc) {
                return ['true' === $lc];
            }

            if ('null' === $lc) {
                return [null];
            }

            if (T_DOUBLE_COLON === ($tokens[$pos][0] ?? null)) {
                return null;
            }

            return defined($t[1]) ? [constant($t[1])] : null;
    }

    if (defined('T_NAME_FULLY_QUALIFIED') && T_NAME_FULLY_QUALIFIED === $t[0]) {
        $name = ltrim($t[1], '\\');

        return defined($name) ? [constant($name)] : null;
    }

    return null;
}

function cbdc_merge_pattern_sets(array $patterns, array $incoming): array
{
    foreach ($incoming as $key => $label) {
        $patterns[$key] = array_key_exists($key, $patterns) ? cbdc_merge_pattern_labels($patterns[$key], $label) : $label;
    }

    return $patterns;
}

function cbdc_merge_pattern_labels($existing, $incoming)
{
    $merged = [];

    foreach (array_merge(cbdc_normalize_pattern_entry($existing), cbdc_normalize_pattern_entry($incoming)) as $entry) {
        $name = trim((string) $entry['name']);

        if ('' === $name) {
            continue;
        }

        $slug = !empty($entry['slug']) ? (string) $entry['slug'] : '';
        $id = mb_strtolower($name, 'UTF-8');

        if (isset($merged[$id])) {
            $kept_slug = $merged[$id]['slug'] ?? '';

            if ('' === $slug || mb_strtolower($kept_slug, 'UTF-8') === mb_strtolower($slug, 'UTF-8')) {
                continue;
            }

            if ('' === $kept_slug) {
                $merged[$id]['slug'] = $slug;
                continue;
            }

            $id .= '|' . mb_strtolower($slug, 'UTF-8');

            if (isset($merged[$id])) {
                continue;
            }
        }

        $merged[$id] = '' !== $slug ? ['name' => $name, 'slug' => $slug] : ['name' => $name];
    }

    $merged = array_values($merged);

    return 1 === count($merged) ? $merged[0] : $merged;
}

function cbdc_compile_patterns()
{
    static $compiled = null;

    if (null !== $compiled) {
        return $compiled;
    }

    $compiled = [
        'equals' => [],
        'prefix' => [],
        'suffix' => [],
        'wild' => [],
        'contains' => [],
    ];

    $index = 0;

    foreach (cbdc_get_recognition_patterns() as $raw => $label) {
        $p = (string) $raw;
        $index++;

        if ('' === $p) {
            continue;
        }

        $p_lc = mb_strtolower($p, 'UTF-8');
        $entry = ['p' => $p, 'p_lc' => $p_lc, 'label' => $label, 'idx' => $index];

        if (0 === strpos($p, '=')) {
            $target = mb_strtolower(substr($p, 1), 'UTF-8');

            if ('' === $target) {
                continue;
            }

            $entry['target'] = $target;
            $entry['len'] = mb_strlen($target, 'UTF-8');
            $entry['kind'] = 'explicit';
            $compiled['equals'][$target][] = $entry;
            continue;
        }

        if (0 === strpos($p, '^')) {
            $target = mb_strtolower(substr($p, 1), 'UTF-8');

            if ('' === $target) {
                continue;
            }

            $entry['target'] = $target;
            $entry['len'] = mb_strlen($target, 'UTF-8');
            $entry['kind'] = 'caret';
            $compiled['prefix'][$target[0]][] = $entry;
            continue;
        }

        if ('$' === substr($p, -1)) {
            $target = mb_strtolower(substr($p, 0, -1), 'UTF-8');

            if ('' === $target) {
                continue;
            }

            $entry['target'] = $target;
            $entry['len'] = mb_strlen($target, 'UTF-8');
            $entry['kind'] = 'suffix';
            $compiled['suffix'][] = $entry;
            continue;
        }

        if (false !== strpos($p, '*')) {
            $entry['regex'] = '/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/iu';
            $entry['len'] = mb_strlen($p, 'UTF-8');
            $entry['kind'] = 'wild';
            $compiled['wild'][] = $entry;
            continue;
        }

        $entry['target'] = $p_lc;
        $entry['len'] = mb_strlen($p_lc, 'UTF-8');
        $last = substr($p_lc, -1);

        $entry['kind'] = 'literal';
        $compiled['equals'][$p_lc][] = $entry;

        if ('_' === $last || '-' === $last) {
            $compiled['prefix'][$p_lc[0]][] = $entry;
            continue;
        }

        $compiled['contains'][$p_lc[0]][] = $entry;
    }

    return $compiled;
}

function cbdc_pattern_entry_to_candidate(array $entry, $score, $needle_lc)
{
    return [
        'p' => $entry['p'],
        'label' => $entry['label'],
        'score' => $score,
        'len' => $entry['len'],
        'idx' => $entry['idx'],
        'exact' => $entry['p_lc'] === $needle_lc,
    ];
}

function cbdc_collect_pattern_candidates($needle_lc, $needle_original)
{
    $compiled = cbdc_compile_patterns();
    $candidates = [];

    if ('' === $needle_lc) {
        return $candidates;
    }

    if (isset($compiled['equals'][$needle_lc])) {
        foreach ($compiled['equals'][$needle_lc] as $entry) {
            $candidates[] = cbdc_pattern_entry_to_candidate($entry, 4, $needle_lc);
        }
    }

    $first = $needle_lc[0];

    if (isset($compiled['prefix'][$first])) {
        foreach ($compiled['prefix'][$first] as $entry) {
            if ('literal' === $entry['kind'] && $needle_lc === $entry['target']) {
                continue;
            }

            if (0 === strncmp($needle_lc, $entry['target'], strlen($entry['target']))) {
                $candidates[] = cbdc_pattern_entry_to_candidate($entry, 3, $needle_lc);
            }
        }
    }

    $needle_len = strlen($needle_lc);

    foreach ($compiled['suffix'] as $entry) {
        $target_len = strlen($entry['target']);

        if ($target_len > 0 && $target_len <= $needle_len && 0 === substr_compare($needle_lc, $entry['target'], -$target_len, $target_len)) {
            $candidates[] = cbdc_pattern_entry_to_candidate($entry, 2, $needle_lc);
        }
    }

    foreach ($compiled['wild'] as $entry) {
        if (1 === preg_match($entry['regex'], $needle_original)) {
            $candidates[] = cbdc_pattern_entry_to_candidate($entry, 1, $needle_lc);
        }
    }

    if (!empty($compiled['contains'])) {
        foreach (str_split(count_chars($needle_lc, 3)) as $char) {
            if (!isset($compiled['contains'][$char])) {
                continue;
            }

            foreach ($compiled['contains'][$char] as $entry) {
                if ($needle_lc === $entry['target']) {
                    continue;
                }

                if (strlen($entry['target']) <= $needle_len && false !== strpos($needle_lc, $entry['target'])) {
                    $candidates[] = cbdc_pattern_entry_to_candidate($entry, 1, $needle_lc);
                }
            }
        }
    }

    usort($candidates, static function ($a, $b) {
        if ($a['score'] !== $b['score']) {
            return $b['score'] - $a['score'];
        }

        if ($a['len'] !== $b['len']) {
            return $b['len'] - $a['len'];
        }

        return $a['idx'] - $b['idx'];
    });

    return $candidates;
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
        return '' !== $target && 0 === strncmp($needle_lc, $target, strlen($target)) ? ['score' => 3, 'len' => mb_strlen($target, 'UTF-8')] : null;
    }

    if ('$' === substr($p, -1)) {
        $target = mb_strtolower(substr($p, 0, -1), 'UTF-8');
        $target_len = strlen($target);

        if ($target_len < 1 || $target_len > strlen($needle_lc)) {
            return null;
        }

        return 0 === substr_compare($needle_lc, $target, -$target_len, $target_len) ? ['score' => 2, 'len' => mb_strlen($target, 'UTF-8')] : null;
    }

    if (false !== strpos($p, '*')) {
        static $regex_cache = [];

        if (!isset($regex_cache[$p])) {
            $regex_cache[$p] = '/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/iu';
        }

        return 1 === preg_match($regex_cache[$p], $needle_original) ? ['score' => 1, 'len' => mb_strlen($p, 'UTF-8')] : null;
    }

    $p_lc = mb_strtolower($p, 'UTF-8');
    $p_len = mb_strlen($p_lc, 'UTF-8');
    $last = substr($p_lc, -1);

    if ($needle_lc === $p_lc) {
        return ['score' => 4, 'len' => $p_len];
    }

    if ('' !== $p_lc && ('_' === $last || '-' === $last)) {
        return 0 === strncmp($needle_lc, $p_lc, strlen($p_lc)) ? ['score' => 3, 'len' => $p_len] : null;
    }

    if ('' !== $p_lc && false !== strpos($needle_lc, $p_lc)) {
        return ['score' => 1, 'len' => $p_len];
    }

    return null;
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

function cbdc_get_active_plugin_basenames()
{
    $active = (array) get_option('active_plugins', []);

    if (is_multisite()) {
        $network = get_site_option('active_sitewide_plugins', []);

        if (is_array($network) && !empty($network)) {
            $active = array_merge($active, array_keys($network));
        }
    }

    return array_values(array_unique(array_filter(array_map('strval', $active))));
}

function cbdc_get_plugins_dir_fingerprint()
{
    static $fingerprint = null;

    if (null !== $fingerprint) {
        return $fingerprint;
    }

    if (!defined('WP_PLUGIN_DIR') || !is_dir(WP_PLUGIN_DIR)) {
        return $fingerprint = '0';
    }

    $mtime = filemtime(WP_PLUGIN_DIR);

    return $fingerprint = false !== $mtime ? (string) $mtime : '0';
}

function cbdc_collect_plugins_info()
{
    static $memo = null;

    if (null !== $memo) {
        return $memo;
    }

    $active_list = cbdc_get_active_plugin_basenames();
    $signature = md5(get_current_blog_id() . '|' . cbdc_get_plugins_dir_fingerprint() . '|' . implode(',', $active_list));
    $key = 'cbdc_plugins_info_' . $signature;

    $data = wp_cache_get($key, 'cbdc');

    if (false === $data) {
        $stored = get_transient(CBDC_PLUGINS_INFO_TRANSIENT);
        $data = is_array($stored) && isset($stored['sig'], $stored['data']) && $stored['sig'] === $signature ? $stored['data'] : false;

        if (false !== $data) {
            wp_cache_set($key, $data, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);
        }
    }

    if (is_array($data) && isset($data['names_map'], $data['slugs_map'], $data['slug_to_name'])) {
        return $memo = $data;
    }

    $names_lc = [];
    $slugs_lc = [];
    $basenames = [];
    $slug_to_name = [];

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

            $slug_lc = mb_strtolower((string) $slug, 'UTF-8');
            $slugs_lc[] = $slug_lc;
            $name = isset($plugin_data['Name']) ? (string) $plugin_data['Name'] : '';

            if ('' !== $name) {
                $names_lc[] = mb_strtolower($name, 'UTF-8');
            }

            if ('' !== $slug_lc && !isset($slug_to_name[$slug_lc])) {
                $slug_to_name[$slug_lc] = '' !== $name ? $name : cbdc_name_from_basename($basename, $all_plugins);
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

    $names_lc = array_values(array_unique(array_filter($names_lc)));
    $slugs_lc = array_values(array_unique(array_filter($slugs_lc)));
    $basenames = array_values(array_unique(array_filter($basenames)));
    $active_lc = array_map('strtolower', $active_list);

    $basename_slug_map = [];

    foreach ($basenames as $basename) {
        $basename_slug_map[mb_strtolower(cbdc_normalize_path_slug($basename), 'UTF-8')] = true;
    }

    $active_slug_map = [];
    $active_basename_map = [];

    foreach ($active_lc as $active_basename) {
        $active_basename_map[mb_strtolower($active_basename, 'UTF-8')] = true;
        $active_slug_map[mb_strtolower(cbdc_normalize_path_slug($active_basename), 'UTF-8')] = true;
    }

    $canonical_slug_map = [];

    foreach ($slug_to_name as $slug_lc => $display_name) {
        $canonical = cbdc_canonicalize_slug_variant($slug_lc);

        if ('' !== $canonical && !isset($canonical_slug_map[$canonical])) {
            $canonical_slug_map[$canonical] = ['name' => $display_name, 'slug' => $slug_lc];
        }
    }

    $data = [
        'names' => $names_lc,
        'slugs' => $slugs_lc,
        'basenames' => $basenames,
        'active' => $active_lc,
        'names_map' => array_fill_keys($names_lc, true),
        'slugs_map' => array_fill_keys($slugs_lc, true),
        'basename_slug_map' => $basename_slug_map,
        'active_slug_map' => $active_slug_map,
        'active_basename_map' => $active_basename_map,
        'slug_to_name' => $slug_to_name,
        'canonical_slug_map' => $canonical_slug_map,
    ];

    wp_cache_set($key, $data, 'cbdc', CBDC_PLUGINS_INFO_CACHE_TTL);
    set_transient(CBDC_PLUGINS_INFO_TRANSIENT, ['sig' => $signature, 'data' => $data], CBDC_PLUGINS_INFO_CACHE_TTL);

    return $memo = $data;
}

function cbdc_normalize_path_slug($path)
{
    $slug = dirname((string) $path);

    if ('.' === $slug) {
        $slug = sanitize_title(str_replace('.php', '', basename($path)));
    }

    return $slug;
}

function cbdc_get_active_theme_info()
{
    static $info = null;

    if (null !== $info) {
        return $info;
    }

    $info = ['name' => '', 'name_lc' => '', 'name_slug' => '', 'stylesheet' => '', 'template' => ''];
    $theme = wp_get_theme();

    if (!$theme || !$theme->exists()) {
        return $info;
    }

    $name = (string) $theme->get('Name');

    $info = [
        'name' => $name,
        'name_lc' => mb_strtolower($name, 'UTF-8'),
        'name_slug' => sanitize_title($name),
        'stylesheet' => mb_strtolower((string) $theme->get_stylesheet(), 'UTF-8'),
        'template' => mb_strtolower((string) $theme->get_template(), 'UTF-8'),
    ];

    return $info;
}

function cbdc_get_themes_dir_fingerprint()
{
    static $fingerprint = null;

    if (null !== $fingerprint) {
        return $fingerprint;
    }

    if (!function_exists('get_theme_root')) {
        return $fingerprint = '0';
    }

    $root = get_theme_root();

    if (!is_string($root) || '' === $root || !is_dir($root)) {
        return $fingerprint = '0';
    }

    $mtime = filemtime($root);

    return $fingerprint = false !== $mtime ? (string) $mtime : '0';
}

function cbdc_get_installed_themes_info()
{
    static $memo = null;

    if (null !== $memo) {
        return $memo;
    }

    $active = cbdc_get_active_theme_info();
    $info = ['slugs' => [], 'names' => [], 'slug_to_name' => []];

    foreach ([$active['stylesheet'], $active['template']] as $active_slug) {
        if ('' === (string) $active_slug) {
            continue;
        }

        $info['slugs'][$active_slug] = true;
        $info['slugs'][sanitize_title($active_slug)] = true;

        if ('' !== $active['name']) {
            $info['slug_to_name'][$active_slug] = $active['name'];
            $info['slug_to_name'][sanitize_title($active_slug)] = $active['name'];
        }
    }

    if ('' !== $active['name']) {
        $info['names'][$active['name_lc']] = true;
        $info['names'][$active['name_slug']] = true;
    }

    if (!function_exists('wp_get_themes')) {
        return $memo = $info;
    }

    $cache_key = 'cbdc_installed_themes_' . md5((string) cbdc_get_themes_dir_fingerprint());
    $cached = wp_cache_get($cache_key, 'cbdc');

    if (is_array($cached) && isset($cached['slugs'], $cached['names'], $cached['slug_to_name'])) {
        return $memo = $cached;
    }

    $themes = wp_get_themes(['errors' => null]);

    if (!is_array($themes)) {
        $themes = [];
    }

    foreach ($themes as $stylesheet => $theme) {
        $name = is_object($theme) && method_exists($theme, 'get') ? (string) $theme->get('Name') : '';
        $slugs = [mb_strtolower((string) $stylesheet, 'UTF-8')];

        if (is_object($theme) && method_exists($theme, 'get_template')) {
            $slugs[] = mb_strtolower((string) $theme->get_template(), 'UTF-8');
        }

        foreach ($slugs as $slug) {
            if ('' === $slug) {
                continue;
            }

            $info['slugs'][$slug] = true;
            $info['slugs'][sanitize_title($slug)] = true;

            if ('' !== $name && !isset($info['slug_to_name'][$slug])) {
                $info['slug_to_name'][$slug] = $name;
                $info['slug_to_name'][sanitize_title($slug)] = $name;
            }
        }

        if ('' !== $name) {
            $info['names'][mb_strtolower($name, 'UTF-8')] = true;
            $info['names'][sanitize_title($name)] = true;
        }
    }

    wp_cache_set($cache_key, $info, 'cbdc', HOUR_IN_SECONDS);

    return $memo = $info;
}

function cbdc_theme_slug_is_installed($slug)
{
    $slug = mb_strtolower(trim((string) $slug), 'UTF-8');

    if ('' === $slug) {
        return false;
    }

    $themes = cbdc_get_installed_themes_info();

    return isset($themes['slugs'][$slug]) || isset($themes['slugs'][sanitize_title($slug)]);
}

function cbdc_is_label_installed($label)
{
    if (empty($label)) {
        return false;
    }

    static $memo = [];

    $memo_key = (string) $label;

    if (array_key_exists($memo_key, $memo)) {
        return $memo[$memo_key];
    }

    $label_clean = trim((string) $label);
    $label_lc = mb_strtolower($label_clean, 'UTF-8');
    $label_slug = sanitize_title($label_clean);
    $pi = cbdc_collect_plugins_info();

    $result =
        isset($pi['names_map'][$label_lc]) ||
        isset($pi['slugs_map'][$label_slug]) ||
        isset($pi['basename_slug_map'][$label_slug]) ||
        isset($pi['active_slug_map'][$label_slug]) ||
        isset($pi['active_basename_map'][$label_lc]);

    if (!$result && '' !== $label_lc) {
        foreach ($pi['names'] as $pname) {
            if (false !== strpos($pname, $label_lc)) {
                $result = true;
                break;
            }
        }
    }

    if (!$result) {
        $theme = cbdc_get_active_theme_info();

        if ('' !== $theme['name']) {
            if ($label_lc === $theme['name_lc'] || $label_slug === $theme['name_slug']) {
                $result = true;
            } elseif ($label_slug === sanitize_title($theme['stylesheet']) || $label_slug === sanitize_title($theme['template'])) {
                $result = true;
            }
        }
    }

    if (!$result) {
        $themes = cbdc_get_installed_themes_info();

        $result =
            isset($themes['slugs'][$label_lc]) ||
            isset($themes['slugs'][$label_slug]) ||
            isset($themes['names'][$label_lc]) ||
            isset($themes['names'][$label_slug]);
    }

    return $memo[$memo_key] = $result;
}

function cbdc_is_external_origin_label($label)
{
    $label = trim((string) $label);
    return '' !== $label && in_array($label, ['Freemius', 'Softaculous', 'Easy Digital Downloads'], true);
}

function cbdc_is_external_tool_active($label, $context = [], &$hosts = null)
{
    $label_lc = strtolower(trim((string) $label));
    $active_plugins = cbdc_get_active_plugin_basenames();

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
                if (null !== $hosts) {
                    $hosts = cbdc_get_softaculous_host_plugins();
                }

                return true;
            }
        }

        $softaculous_hosts = cbdc_get_softaculous_host_plugins();

        if (!empty($softaculous_hosts)) {
            if (null !== $hosts) {
                $hosts = $softaculous_hosts;
            }

            return true;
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

        if ('softaculous' === $label_lc) {
            foreach (cbdc_get_softaculous_host_plugins() as $host) {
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

    if ($has_installed_match) {
        usort($resolved_candidates, static function ($a, $b) {
            return (int) !empty($b['installed']) - (int) !empty($a['installed']);
        });
    }

    foreach ($resolved_candidates as $resolved) {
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
    if (isset($all_plugins[$plugin_basename]['Name']) && '' !== $all_plugins[$plugin_basename]['Name']) {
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

    $pi = cbdc_collect_plugins_info();

    return isset($pi['slug_to_name'][$slug_lc]) ? (string) $pi['slug_to_name'][$slug_lc] : '';
}

function cbdc_get_slug_variant_suffixes()
{
    static $suffixes = null;

    if (null !== $suffixes) {
        return $suffixes;
    }

    $suffixes = (array) CBDC_SLUG_VARIANT_SUFFIXES;

    usort($suffixes, static function ($a, $b) {
        return mb_strlen((string) $b, 'UTF-8') - mb_strlen((string) $a, 'UTF-8');
    });

    return $suffixes;
}

function cbdc_canonicalize_slug_variant($slug_lc)
{
    $slug_lc = (string) $slug_lc;

    if ('' === $slug_lc) {
        return '';
    }

    $suffixes = cbdc_get_slug_variant_suffixes();
    $changed = true;

    while ($changed) {
        $changed = false;

        foreach ($suffixes as $suffix) {
            $len = strlen((string) $suffix);

            if ($len > 0 && $len <= strlen($slug_lc) && 0 === substr_compare($slug_lc, $suffix, -$len, $len)) {
                $slug_lc = substr($slug_lc, 0, strlen($slug_lc) - $len);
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

    $pi = cbdc_collect_plugins_info();

    return $pi['canonical_slug_map'][$target_base] ?? [];
}

function cbdc_resolve_theme_name_from_slug_lc(string $slug_lc): string
{
    if ('' === $slug_lc) {
        return '';
    }

    $theme = cbdc_get_active_theme_info();

    if ('' !== $theme['name'] && ($slug_lc === $theme['stylesheet'] || $slug_lc === $theme['template'])) {
        return $theme['name'];
    }

    $themes = cbdc_get_installed_themes_info();

    if (isset($themes['slug_to_name'][$slug_lc])) {
        return (string) $themes['slug_to_name'][$slug_lc];
    }

    $slug_sanitized = sanitize_title($slug_lc);

    if (isset($themes['slug_to_name'][$slug_sanitized])) {
        return (string) $themes['slug_to_name'][$slug_sanitized];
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
        return [
            [
                'name' => (string) $raw['name'],
                'slug' => !empty($raw['slug']) ? (string) $raw['slug'] : null,
            ],
        ];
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

function cbdc_normalize_multisite_table_needle($needle, $type)
{
    $needle_str = (string) $needle;

    if ('table' !== $type) {
        return $needle_str;
    }

    global $wpdb;

    if (empty($wpdb) || empty($wpdb->base_prefix)) {
        return $needle_str;
    }

    static $pattern = null;
    static $base_prefix = null;

    if (null === $pattern || $base_prefix !== (string) $wpdb->base_prefix) {
        $base_prefix = (string) $wpdb->base_prefix;
        $pattern = '/^' . preg_quote($base_prefix, '/') . '\d+_/';
    }

    if (preg_match($pattern, $needle_str)) {
        return preg_replace($pattern, $base_prefix, $needle_str, 1);
    }

    return $needle_str;
}

function cbdc_get_origin_cache_version()
{
    static $version = null;

    if (null !== $version) {
        return $version;
    }

    $theme = cbdc_get_active_theme_info();

    return $version = md5(
        cbdc_get_patterns_version() .
            '|' .
            get_current_blog_id() .
            '|' .
            implode(',', cbdc_get_active_plugin_basenames()) .
            '|' .
            $theme['stylesheet'] .
            '|' .
            cbdc_get_plugins_dir_fingerprint() .
            '|' .
            cbdc_get_themes_dir_fingerprint()
    );
}

function cbdc_origin_memo_cache_key()
{
    return CBDC_ORIGIN_MEMO_TRANSIENT;
}

function &cbdc_origin_memo()
{
    static $memo = null;

    if (null === $memo) {
        $stored = get_transient(cbdc_origin_memo_cache_key());
        $memo = is_array($stored) && isset($stored['v'], $stored['memo']) && $stored['v'] === cbdc_get_origin_cache_version() && is_array($stored['memo']) ? $stored['memo'] : [];

        if (function_exists('add_action')) {
            add_action('shutdown', 'cbdc_origin_memo_persist', 99);
        }
    }

    return $memo;
}

function cbdc_flush_origin_memo()
{
    $memo = &cbdc_origin_memo();
    $memo = [];
    cbdc_origin_memo_dirty(false);

    delete_transient(cbdc_origin_memo_cache_key());
}

function cbdc_origin_memo_dirty($set = null)
{
    static $dirty = false;

    if (null !== $set) {
        $dirty = (bool) $set;
    }

    return $dirty;
}

function cbdc_origin_memo_persist()
{
    if (!cbdc_origin_memo_dirty()) {
        return;
    }

    $memo = &cbdc_origin_memo();
    $max = (int) apply_filters('cbdc_origin_memo_max', CBDC_ORIGIN_MEMO_MAX);

    if ($max > 0 && count($memo) > $max) {
        $memo = array_slice($memo, -$max, null, true);
    }

    set_transient(cbdc_origin_memo_cache_key(), ['v' => cbdc_get_origin_cache_version(), 'memo' => $memo], (int) apply_filters('cbdc_origin_memo_ttl', CBDC_ORIGIN_MEMO_TTL));
    cbdc_origin_memo_dirty(false);
}

function cbdc_guess_origin_details($needle, $type = 'table', $raw_value = '')
{
    $normalized_needle = cbdc_normalize_multisite_table_needle($needle, $type);
    $raw_value = (string) $raw_value;
    $memo_key = $type . "\x00" . ('' === $raw_value ? '' : md5($raw_value)) . "\x00" . $normalized_needle;

    $memo = &cbdc_origin_memo();

    if (array_key_exists($memo_key, $memo)) {
        return $memo[$memo_key];
    }

    $result = cbdc_guess_origin_details_compute($normalized_needle, $type, $raw_value);

    $memo[$memo_key] = $result;
    cbdc_origin_memo_dirty(true);

    return $result;
}

function cbdc_guess_origin_details_compute($needle, $type = 'table', $raw_value = '')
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

    $from_acf = function_exists('cbdc_acf_resolve_from_needle') ? cbdc_acf_resolve_from_needle($needle_lc, $type) : [];

    if (!empty($from_acf['origins'])) {
        return $from_acf;
    }

    $from_jet = function_exists('cbdc_jet_resolve_from_needle') ? cbdc_jet_resolve_from_needle($needle_lc, $type) : [];

    if (!empty($from_jet['origins'])) {
        return $from_jet;
    }

    $from_registry = cbdc_object_registry_resolve_from_needle($needle_lc, $type);

    if (!empty($from_registry['origins'])) {
        return $from_registry;
    }

    $hosts_from_softaculous = cbdc_softaculous_resolve_hosts_from_needle($needle_lc);

    if (!empty($hosts_from_softaculous)) {
        return [
            'origins' => array_values(array_unique(array_merge($hosts_from_softaculous, ['Softaculous']))),
            'patterns' => [0 === strpos($needle_lc, 'softwp_') ? 'softwp_' : 'softaculous_'],
        ];
    }

    $hosts_from_freemius = cbdc_freemius_resolve_hosts_from_needle($needle_lc, $raw_value);

    if (!empty($hosts_from_freemius)) {
        return [
            'origins' => array_merge($hosts_from_freemius, ['Freemius']),
            'patterns' => ['fs_'],
        ];
    }

    $candidates = cbdc_collect_pattern_candidates($needle_lc, (string) $needle);

    $origins_matched = [];
    $patterns_matched = [];

    if (empty($candidates)) {
        $origins_matched = [];
        $patterns_matched = [];

        $plugins = cbdc_collect_plugins_info();
        $slug_candidates = [];

        foreach ($plugins['slugs'] as $slug) {
            $slug_lc = mb_strtolower($slug, 'UTF-8');

            if ('' === $slug_lc) {
                continue;
            }

            $position = strpos($needle_lc, $slug_lc);

            if (0 === $position) {
                $slug_candidates[] = ['slug' => $slug, 'score' => 2, 'len' => mb_strlen($slug_lc, 'UTF-8')];
            } elseif (false !== $position) {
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
            $theme = cbdc_get_active_theme_info();

            if ('' !== $theme['name'] && '' !== $theme['name_slug'] && false !== strpos($needle_lc, $theme['name_slug'])) {
                $origins_matched[] = $theme['name'];
                $patterns_matched[] = $theme['name_slug'];
            }
        }

        return ['origins' => $origins_matched, 'patterns' => $patterns_matched];
    }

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

    foreach ($origins_matched as $orig) {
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

                if ('' !== $slug_lc_cmp && false !== strpos($needle_lc, $slug_lc_cmp)) {
                    $host_from_needle = cbdc_resolve_display_name_from_slug_lc($slug_lc_cmp);

                    if ('' !== $host_from_needle && !in_array($host_from_needle, $origins_matched, true)) {
                        $origins_matched[] = $host_from_needle;
                    }
                }
            }
        }

        if ('softaculous' === $orig_lc) {
            foreach (cbdc_softaculous_resolve_hosts_from_needle($needle_lc) ?: cbdc_get_softaculous_host_plugins() as $host) {
                if (!in_array($host, $origins_matched, true)) {
                    $origins_matched[] = $host;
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

    if ('' === $raw) {
        return 'OFF';
    }

    if (function_exists('cbdc_options_is_autoloaded')) {
        return cbdc_options_is_autoloaded($raw) ? 'AUTO' : 'OFF';
    }

    if (in_array($al, ['yes', 'on', 'auto', 'auto-on', '1', 'true'], true)) {
        return 'AUTO';
    }

    if (in_array($al, ['no', 'off', 'auto-off', '0', 'false'], true)) {
        return 'OFF';
    }

    return strtoupper($raw);
}

function cbdc_get_force_deletable_patterns($type = '*')
{
    static $cache = null;

    if (null === $cache) {
        $file = CBDC_PATTERNS_DIR . 'deletable.php';
        $loaded = file_exists($file) && is_readable($file) ? include $file : [];
        $cache = is_array($loaded) && isset($loaded['deletable_patterns']) && is_array($loaded['deletable_patterns']) ? $loaded['deletable_patterns'] : [];
    }

    if ('*' === $type) {
        return $cache;
    }

    return array_values(
        array_filter($cache, static function ($item) use ($type) {
            return is_array($item) && isset($item['type']) && $item['type'] === $type;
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

    $active = [];
    $inactive = [];

    foreach ($origins as $label) {
        if (cbdc_is_origin_installed((string) $label, $context_with_origins)) {
            $active[] = $label;
        } else {
            $inactive[] = $label;
        }
    }

    return array_merge($active, $inactive);
}

function cbdc_legacy_transient_prefixes()
{
    return (array) apply_filters('cbdc_legacy_transient_prefixes', [
        'cbdc_plugins_info_' => [],
        'cbdc_origin_memo_' => [],
        'cbdc_pf_' => ['cbdc_pf_remote'],
    ]);
}

function cbdc_cleanup_legacy_transients($force = false)
{
    global $wpdb;

    if (!isset($wpdb) || !is_object($wpdb)) {
        return 0;
    }

    $last = (int) get_site_option(CBDC_LEGACY_TRANSIENTS_GC_OPTION, 0);
    $interval = (int) apply_filters('cbdc_legacy_transients_gc_interval', CBDC_LEGACY_TRANSIENTS_GC_INTERVAL);

    if (!$force && $last > 0 && $interval > 0 && time() - $last < $interval) {
        return 0;
    }

    update_site_option(CBDC_LEGACY_TRANSIENTS_GC_OPTION, time());

    $deleted = 0;

    foreach (cbdc_legacy_transient_prefixes() as $prefix => $keep) {
        $like = $wpdb->esc_like((string) $prefix) . '%';
        $kept = [];

        foreach ((array) $keep as $name) {
            foreach (['_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_'] as $type) {
                $kept[] = $type . $name;
            }
        }

        $kept[] = '';
        $placeholders = implode(', ', array_fill(0, count($kept), '%s'));

        $deleted += (int) $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM ' . $wpdb->options . ' WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ) AND option_name NOT IN ( ' . $placeholders . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                array_merge(['_transient_' . $like, '_transient_timeout_' . $like, '_site_transient_' . $like, '_site_transient_timeout_' . $like], $kept)
            )
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        if (is_multisite() && !empty($wpdb->sitemeta)) {
            $deleted += (int) $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM ' . $wpdb->sitemeta . ' WHERE ( meta_key LIKE %s OR meta_key LIKE %s ) AND meta_key NOT IN ( ' . $placeholders . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
                    array_merge(['_site_transient_' . $like, '_site_transient_timeout_' . $like], $kept)
                )
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    if (class_exists('CBDC_Cache_Bucket') && method_exists('CBDC_Cache_Bucket', 'gc')) {
        foreach (cbdc_cache_bucket_namespaces() as $namespace) {
            CBDC_Cache_Bucket::gc($namespace);
        }
    }

    if ($deleted > 0 && function_exists('wp_cache_delete')) {
        wp_cache_delete('alloptions', 'options');
    }

    return $deleted;
}

function cbdc_cache_bucket_namespaces()
{
    $namespaces = [
        'cbdc_actionscheduler_',
        'cbdc_aslogs_',
        'cbdc_commentmeta_',
        'cbdc_comments_',
        'cbdc_cron_',
        'cbdc_oembed_',
        'cbdc_options_',
        'cbdc_postmeta_',
        'cbdc_posts_',
        'cbdc_posttypes_',
        'cbdc_termrel_',
        'cbdc_tables_',
        'cbdc_termmeta_',
        'cbdc_transients_cache_',
        'cbdc_usermeta_',
        'cbdc_wc_',
    ];

    return array_values(array_unique(array_filter(array_map('strval', (array) apply_filters('cbdc_cache_bucket_namespaces', $namespaces)))));
}

function cbdc_maybe_cleanup_legacy_transients()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    cbdc_cleanup_legacy_transients(false);
}
add_action('admin_init', 'cbdc_maybe_cleanup_legacy_transients');

function cbdc_data_cache_flushers()
{
    return (array) apply_filters('cbdc_data_cache_flushers', [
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
        'cbdc_flush_wc_cache',
        'cbdc_flush_origin_memo',
        'cbdc_flush_object_registry',
    ]);
}

function cbdc_flush_every_data_cache()
{
    foreach (cbdc_data_cache_flushers() as $fn) {
        if (is_string($fn) && function_exists($fn)) {
            $fn();
        }
    }

    delete_site_transient(defined('CBDC_SUMMARY_TRANSIENT') ? CBDC_SUMMARY_TRANSIENT : 'cbdc_cleanup_summary_v2');
    delete_site_transient(defined('CBDC_INSIGHT_TRANSIENT') ? CBDC_INSIGHT_TRANSIENT : 'cbdc_insight_cache_v2');

    if (function_exists('cbdc_data_cache_signature')) {
        cbdc_data_cache_signature(true);
    }
}

function cbdc_queue_cache_invalidation($flusher = null, $run = false)
{
    static $queue = [];
    static $hooked = false;

    if ($run) {
        $pending = array_keys($queue);
        $queue = [];

        foreach ($pending as $fn) {
            if (function_exists($fn)) {
                $fn();
            }
        }

        if (!empty($pending) && function_exists('cbdc_data_cache_signature')) {
            cbdc_data_cache_signature(true);
        }

        return $pending;
    }

    if (null === $flusher) {
        return array_keys($queue);
    }

    $queue[(string) $flusher] = true;

    if (!$hooked && function_exists('add_action')) {
        $hooked = true;
        add_action('shutdown', 'cbdc_run_cache_invalidation', -10);
    }

    return array_keys($queue);
}

function cbdc_run_cache_invalidation()
{
    return cbdc_queue_cache_invalidation(null, true);
}

function cbdc_post_type_is_tracked($post_type)
{
    $post_type = (string) $post_type;

    if ('' === $post_type) {
        return false;
    }

    return !in_array($post_type, array_map('strval', (array) apply_filters('cbdc_posts_excluded_post_types', [])), true);
}

function cbdc_invalidate_on_post_change($post_id, $post = null)
{
    $type = is_object($post) && isset($post->post_type) ? (string) $post->post_type : (function_exists('get_post_type') ? (string) get_post_type((int) $post_id) : '');

    if (cbdc_post_type_is_tracked($type)) {
        cbdc_queue_cache_invalidation('cbdc_flush_posts_cache');
    }
}

function cbdc_invalidate_on_comment_change($comment_id, $comment = null)
{
    if (!is_object($comment) || !isset($comment->comment_type)) {
        $comment = function_exists('get_comment') ? get_comment((int) $comment_id) : null;
    }

    if (is_object($comment) && isset($comment->comment_type) && in_array((string) $comment->comment_type, (array) apply_filters('cbdc_comments_excluded_types', []), true)) {
        return;
    }

    cbdc_queue_cache_invalidation('cbdc_flush_comments_cache');
}

function cbdc_register_data_invalidation_hooks()
{
    if (!function_exists('add_action')) {
        return;
    }

    add_action('wp_insert_post', 'cbdc_invalidate_on_post_change', 20, 2);
    add_action('deleted_post', 'cbdc_invalidate_on_post_change', 20, 2);

    foreach (['trashed_post', 'untrashed_post'] as $event) {
        add_action($event, 'cbdc_invalidate_on_post_change', 20, 1);
    }

    foreach (['wp_insert_comment', 'wp_set_comment_status', 'trashed_comment', 'untrashed_comment', 'spammed_comment', 'unspammed_comment', 'deleted_comment'] as $event) {
        add_action($event, 'cbdc_invalidate_on_comment_change', 20, 2);
    }
}
cbdc_register_data_invalidation_hooks();

function cbdc_maybe_flush_on_environment_change()
{
    if (!function_exists('cbdc_get_origin_cache_version')) {
        return false;
    }

    $current = (string) cbdc_get_origin_cache_version();
    $seen = (string) get_option('cbdc_environment_signature', '');

    if ($seen === $current) {
        return false;
    }

    update_option('cbdc_environment_signature', $current, false);

    if ('' === $seen) {
        return false;
    }

    cbdc_flush_every_data_cache();

    return true;
}
add_action('admin_init', 'cbdc_maybe_flush_on_environment_change', 5);

function cbdc_object_registry_option()
{
    return (string) apply_filters('cbdc_object_registry_option', 'cbdc_object_registry');
}

function cbdc_object_registry_max()
{
    return max(10, (int) apply_filters('cbdc_object_registry_max', 500));
}

function cbdc_object_registry_read($refresh = false)
{
    static $registry = null;

    if (!$refresh && null !== $registry) {
        return $registry;
    }

    $stored = get_option(cbdc_object_registry_option(), []);

    if (!is_array($stored)) {
        $stored = [];
    }

    return $registry = [
        'version' => isset($stored['version']) ? (string) $stored['version'] : '',
        'post_type' => isset($stored['post_type']) && is_array($stored['post_type']) ? $stored['post_type'] : [],
        'taxonomy' => isset($stored['taxonomy']) && is_array($stored['taxonomy']) ? $stored['taxonomy'] : [],
    ];
}

function cbdc_object_registry_pending(?array $entries = null)
{
    static $pending = [];

    if (null !== $entries) {
        $pending = $entries;
    }

    return $pending;
}

function cbdc_object_registry_origin_for_file($file)
{
    $file = wp_normalize_path((string) $file);

    if ('' === $file) {
        return [];
    }

    $roots = [];

    if (defined('WPMU_PLUGIN_DIR')) {
        $roots[] = ['path' => wp_normalize_path(WPMU_PLUGIN_DIR), 'kind' => 'mu-plugin'];
    }

    if (defined('WP_PLUGIN_DIR')) {
        $roots[] = ['path' => wp_normalize_path(WP_PLUGIN_DIR), 'kind' => 'plugin'];
    }

    if (function_exists('get_theme_root')) {
        $roots[] = ['path' => wp_normalize_path((string) get_theme_root()), 'kind' => 'theme'];
    }

    foreach ($roots as $root) {
        if ('' === $root['path'] || 0 !== strpos($file, trailingslashit($root['path']))) {
            continue;
        }

        $relative = ltrim(substr($file, strlen(trailingslashit($root['path']))), '/');
        $slug = mb_strtolower((string) strtok($relative, '/'), 'UTF-8');

        if ('' === $slug) {
            continue;
        }

        if ('plugin' === $root['kind'] || 'mu-plugin' === $root['kind']) {
            $name = function_exists('cbdc_resolve_display_name_from_slug_lc') ? cbdc_resolve_display_name_from_slug_lc(preg_replace('/\.php$/', '', $slug)) : '';

            return ['origin' => '' !== $name ? $name : ucwords(str_replace(['-', '_'], ' ', preg_replace('/\.php$/', '', $slug))), 'slug' => preg_replace('/\.php$/', '', $slug)];
        }

        $name = function_exists('cbdc_resolve_theme_name_from_slug_lc') ? cbdc_resolve_theme_name_from_slug_lc($slug) : '';

        return ['origin' => '' !== $name ? $name : ucwords(str_replace(['-', '_'], ' ', $slug)), 'slug' => $slug];
    }

    if (defined('ABSPATH') && 0 === strpos($file, wp_normalize_path(ABSPATH))) {
        return ['origin' => 'WordPress core', 'slug' => ''];
    }

    return [];
}

function cbdc_object_registry_caller()
{
    if (!function_exists('debug_backtrace')) {
        return [];
    }

    $frames = debug_backtrace(defined('DEBUG_BACKTRACE_IGNORE_ARGS') ? DEBUG_BACKTRACE_IGNORE_ARGS : 0);
    $self = wp_normalize_path(__FILE__);

    foreach ((array) $frames as $frame) {
        $file = isset($frame['file']) ? wp_normalize_path((string) $frame['file']) : '';

        if ('' === $file || $file === $self) {
            continue;
        }

        if (false !== strpos($file, '/wp-includes/') || false !== strpos($file, '/wp-admin/')) {
            continue;
        }

        $origin = cbdc_object_registry_origin_for_file($file);

        if (!empty($origin['origin'])) {
            return $origin;
        }
    }

    return [];
}

function cbdc_object_registry_record($kind, $slug)
{
    $slug = mb_strtolower(trim((string) $slug), 'UTF-8');

    if ('' === $slug) {
        return;
    }

    $origin = cbdc_object_registry_caller();

    if (empty($origin['origin'])) {
        return;
    }

    $pending = cbdc_object_registry_pending();
    $pending[(string) $kind][$slug] = ['origin' => (string) $origin['origin'], 'slug' => (string) (isset($origin['slug']) ? $origin['slug'] : ''), 'seen' => time()];

    cbdc_object_registry_pending($pending);
}

function cbdc_object_registry_record_post_type($post_type)
{
    cbdc_object_registry_record('post_type', $post_type);
}

function cbdc_object_registry_record_taxonomy($taxonomy)
{
    cbdc_object_registry_record('taxonomy', $taxonomy);
}

function cbdc_object_registry_trim(array $entries)
{
    $max = cbdc_object_registry_max();

    if (count($entries) <= $max) {
        return $entries;
    }

    uasort($entries, static function ($a, $b) {
        return (int) (isset($b['seen']) ? $b['seen'] : 0) <=> (int) (isset($a['seen']) ? $a['seen'] : 0);
    });

    return array_slice($entries, 0, $max, true);
}

function cbdc_object_registry_persist()
{
    $pending = cbdc_object_registry_pending();

    if (empty($pending)) {
        return false;
    }

    $registry = cbdc_object_registry_read();
    $version = function_exists('cbdc_get_origin_cache_version') ? (string) cbdc_get_origin_cache_version() : '';

    foreach (['post_type', 'taxonomy'] as $kind) {
        if (empty($pending[$kind])) {
            continue;
        }

        $registry[$kind] = cbdc_object_registry_trim(array_merge($registry[$kind], $pending[$kind]));
    }

    $registry['version'] = $version;

    update_option(cbdc_object_registry_option(), $registry, false);
    cbdc_object_registry_pending([]);
    cbdc_object_registry_read(true);

    return true;
}

function cbdc_object_registry_needs_refresh()
{
    if (!is_admin()) {
        return false;
    }

    $registry = cbdc_object_registry_read();
    $version = function_exists('cbdc_get_origin_cache_version') ? (string) cbdc_get_origin_cache_version() : '';

    return $registry['version'] !== $version;
}

function cbdc_object_registry_hooks()
{
    if (!cbdc_object_registry_needs_refresh()) {
        return false;
    }

    add_action('registered_post_type', 'cbdc_object_registry_record_post_type', 10, 1);
    add_action('registered_taxonomy', 'cbdc_object_registry_record_taxonomy', 10, 1);
    add_action('wp_loaded', 'cbdc_object_registry_persist', 100);

    return true;
}
add_action('setup_theme', 'cbdc_object_registry_hooks', 1);

function cbdc_flush_object_registry()
{
    $registry = cbdc_object_registry_read(true);

    if ('' === (string) $registry['version']) {
        return false;
    }

    $registry['version'] = '';

    update_option(cbdc_object_registry_option(), $registry, false);
    cbdc_object_registry_read(true);

    return true;
}

function cbdc_object_registry_lookup($kind, $slug)
{
    $slug = mb_strtolower(trim((string) $slug), 'UTF-8');
    $kind = (string) $kind;

    if ('' === $slug) {
        return [];
    }

    $registry = cbdc_object_registry_read();
    $pending = cbdc_object_registry_pending();

    if (isset($pending[$kind][$slug])) {
        return $pending[$kind][$slug];
    }

    return isset($registry[$kind][$slug]) ? $registry[$kind][$slug] : [];
}

function cbdc_object_registry_resolve_from_needle($needle, $type = '')
{
    $type = (string) $type;

    if ('posttype' === $type) {
        $kind = 'post_type';
    } elseif ('term_relationship' === $type) {
        $kind = 'taxonomy';
    } else {
        return [];
    }

    $entry = cbdc_object_registry_lookup($kind, $needle);

    if (empty($entry['origin'])) {
        return [];
    }

    return ['origins' => [(string) $entry['origin']], 'patterns' => ['registered-in-code']];
}
