<?php
if (!defined('ABSPATH')) {
    exit();
}

if (!defined('CBDC_PF_SCAN_BUDGET')) {
    define('CBDC_PF_SCAN_BUDGET', 12.0);
}

if (!defined('CBDC_PF_FILES_PER_TARGET')) {
    define('CBDC_PF_FILES_PER_TARGET', 400);
}

if (!defined('CBDC_PF_MAX_FILE_BYTES')) {
    define('CBDC_PF_MAX_FILE_BYTES', 1500000);
}

if (!defined('CBDC_PF_REMOTE_STORE')) {
    define('CBDC_PF_REMOTE_STORE', 'cbdc_pf_remote');
}

if (!defined('CBDC_PF_REMOTE_MAX')) {
    define('CBDC_PF_REMOTE_MAX', 200);
}

if (!defined('CBDC_PF_REMOTE_TTL')) {
    define('CBDC_PF_REMOTE_TTL', 21600);
}

if (!defined('CBDC_PF_HTTP_TIMEOUT')) {
    define('CBDC_PF_HTTP_TIMEOUT', 10);
}

if (!defined('CBDC_PF_REMOTE_SEARCH_URL')) {
    define('CBDC_PF_REMOTE_SEARCH_URL', 'https://veloria.dev/mcp');
}

if (!defined('CBDC_PF_REMOTE_SERVICE_NAME')) {
    define('CBDC_PF_REMOTE_SERVICE_NAME', 'Veloria');
}

if (!defined('CBDC_PF_REMOTE_TERMS_URL')) {
    define('CBDC_PF_REMOTE_TERMS_URL', 'https://veloria.dev/terms');
}

if (!defined('CBDC_PF_REMOTE_PRIVACY_URL')) {
    define('CBDC_PF_REMOTE_PRIVACY_URL', 'https://veloria.dev/privacy');
}

if (!defined('CBDC_PF_CONSENT_OPTION')) {
    define('CBDC_PF_CONSENT_OPTION', 'cbdc_pf_remote_consent');
}

trait CBDC_Admin_PrefixFinder
{
    private $pf_targets_cache = null;

    private $pf_score_cache = [];

    public function register_prefix_finder_hooks(): void
    {
        add_action('wp_ajax_cbdc_pf_scan', [$this, 'ajax_pf_scan']);
        add_action('wp_ajax_cbdc_pf_veloria_scan', [$this, 'ajax_pf_veloria_scan']);
        add_action('wp_ajax_cbdc_pf_deep_scan', [$this, 'ajax_pf_deep_scan']);
        add_action('wp_ajax_cbdc_pf_web_scan', [$this, 'ajax_pf_web_scan']);
        add_action('wp_ajax_cbdc_pf_set_consent', [$this, 'ajax_pf_set_consent']);
    }

    protected function pf_remote_search_available(): bool
    {
        return (bool) apply_filters('cbdc_pf_remote_search_available', true);
    }

    protected function pf_remote_consent_given(): bool
    {
        return 1 === (int) get_site_option(CBDC_PF_CONSENT_OPTION, 0);
    }

    protected function pf_set_remote_consent(bool $granted): void
    {
        update_site_option(CBDC_PF_CONSENT_OPTION, $granted ? 1 : 0);
    }

    protected function pf_remote_search_enabled(): bool
    {
        $enabled = $this->pf_remote_search_available() && $this->pf_remote_consent_given();

        return (bool) apply_filters('cbdc_pf_remote_search_enabled', $enabled);
    }

    protected function get_remote_service_details(): array
    {
        return [
            'name' => (string) apply_filters('cbdc_pf_remote_service_name', CBDC_PF_REMOTE_SERVICE_NAME),
            'terms' => (string) apply_filters('cbdc_pf_remote_terms_url', CBDC_PF_REMOTE_TERMS_URL),
            'privacy' => (string) apply_filters('cbdc_pf_remote_privacy_url', CBDC_PF_REMOTE_PRIVACY_URL),
        ];
    }

    public function ajax_pf_set_consent(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
        }

        check_ajax_referer('cbdc_pf_action', 'nonce');

        if (!$this->pf_remote_search_available()) {
            wp_send_json_error(['message' => __('The extended code search is not available on this site.', 'codingbunny-database-cleaner')], 403);
        }

        $granted = isset($_POST['consent']) && '1' === (string) wp_unslash($_POST['consent']); // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $this->pf_set_remote_consent($granted);

        wp_send_json_success(['consent' => $granted]);
    }

    protected function pf_wporg_search_enabled(): bool
    {
        return (bool) apply_filters('cbdc_pf_wporg_search_enabled', true);
    }

    private function pf_collect_targets(): array
    {
        if (null !== $this->pf_targets_cache) {
            return $this->pf_targets_cache;
        }

        $targets = [];

        if (function_exists('cbdc_load_get_plugins')) {
            cbdc_load_get_plugins();
        }

        if (function_exists('get_plugins')) {
            foreach (get_plugins() as $path => $data) {
                $slug = function_exists('cbdc_normalize_path_slug') ? cbdc_normalize_path_slug($path) : sanitize_title(dirname((string) $path));
                $dir_part = dirname((string) $path);
                $target = [
                    'type' => 'plugin',
                    'name' => isset($data['Name']) ? html_entity_decode((string) $data['Name'], ENT_QUOTES, 'UTF-8') : $slug,
                    'slug' => $slug,
                    'text_domain' => isset($data['TextDomain']) ? (string) $data['TextDomain'] : '',
                ];

                if ('.' === $dir_part) {
                    $target['file'] = WP_PLUGIN_DIR . '/' . $path;
                } else {
                    $target['dir'] = WP_PLUGIN_DIR . '/' . $dir_part;
                }

                $targets[] = $target;
            }
        }

        if (function_exists('get_mu_plugins')) {
            foreach (get_mu_plugins() as $file => $data) {
                $slug = sanitize_title(str_replace('.php', '', basename((string) $file)));
                $targets[] = [
                    'type' => 'plugin',
                    'name' => isset($data['Name']) && '' !== $data['Name'] ? html_entity_decode((string) $data['Name'], ENT_QUOTES, 'UTF-8') : $slug,
                    'slug' => $slug,
                    'text_domain' => isset($data['TextDomain']) ? (string) $data['TextDomain'] : '',
                    'file' => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR . '/' . ltrim((string) $file, '/') : '',
                ];
            }
        }

        if (function_exists('wp_get_themes')) {
            foreach (wp_get_themes() as $stylesheet => $theme) {
                $targets[] = [
                    'type' => 'theme',
                    'name' => html_entity_decode((string) $theme->get('Name'), ENT_QUOTES, 'UTF-8'),
                    'slug' => (string) $stylesheet,
                    'text_domain' => (string) $theme->get('TextDomain'),
                    'dir' => (string) $theme->get_stylesheet_directory(),
                ];
            }
        }

        $seen = [];
        $unique = [];

        foreach ($targets as $target) {
            $key = $target['type'] . '|' . mb_strtolower($target['slug'], 'UTF-8');

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $target;
        }

        $this->pf_targets_cache = $unique;

        return $unique;
    }

    private function pf_tokenize(string $str): array
    {
        $str = mb_strtolower($str, 'UTF-8');
        $str = (string) preg_replace('/[^a-z0-9]+/u', ' ', $str);
        $parts = array_filter(explode(' ', trim($str)), static function ($token) {
            return mb_strlen($token, 'UTF-8') >= 2;
        });

        return array_values(array_unique($parts));
    }

    private function pf_similarity_score(string $prefix, string $slug, string $name, string $text_domain = ''): float
    {
        $cache_key = $prefix . "\0" . $slug . "\0" . $name . "\0" . $text_domain;

        if (isset($this->pf_score_cache[$cache_key])) {
            return $this->pf_score_cache[$cache_key];
        }

        $prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');

        if (mb_strlen($prefix_bare, 'UTF-8') < 2) {
            $this->pf_score_cache[$cache_key] = 0.0;

            return 0.0;
        }

        $slug_lc = mb_strtolower(trim($slug), 'UTF-8');
        $name_slug_lc = sanitize_title($name);
        $text_domain_lc = mb_strtolower(trim($text_domain), 'UTF-8');

        $slug_collapsed = str_replace(['-', '_'], '', $slug_lc);
        $name_slug_collapsed = str_replace(['-', '_'], '', $name_slug_lc);
        $text_domain_collapsed = str_replace(['-', '_'], '', $text_domain_lc);
        $prefix_collapsed = str_replace(['-', '_'], '', $prefix_bare);

        $targets = array_values(array_unique(array_filter([$slug_lc, $name_slug_lc, $text_domain_lc, $slug_collapsed, $name_slug_collapsed, $text_domain_collapsed])));

        if (empty($targets)) {
            $this->pf_score_cache[$cache_key] = 0.0;

            return 0.0;
        }

        $prefix_tokens = $this->pf_tokenize($prefix_bare);
        $best = 0.0;
        $name_tokens = $this->pf_tokenize($name);

        if (count($name_tokens) >= 2) {
            $initials = '';

            foreach ($name_tokens as $token) {
                $initials .= mb_substr($token, 0, 1, 'UTF-8');
            }

            if ($initials === $prefix_bare || $initials === $prefix_collapsed) {
                $best = max($best, 90.0);
            } elseif ('' !== $initials && 0 === mb_strpos($initials, $prefix_bare, 0, 'UTF-8') && mb_strlen($prefix_bare, 'UTF-8') >= 2) {
                $ratio = mb_strlen($prefix_bare, 'UTF-8') / mb_strlen($initials, 'UTF-8');
                $best = max($best, 60.0 + 25.0 * $ratio);
            }
        }

        if ($prefix_collapsed === $name_slug_collapsed || $prefix_collapsed === $slug_collapsed || $prefix_collapsed === $text_domain_collapsed) {
            $best = max($best, 95.0);
        }

        foreach ($targets as $target) {
            $target_collapsed = str_replace(['-', '_'], '', $target);

            if ($prefix_bare === $target || $prefix_collapsed === $target_collapsed) {
                $best = max($best, 100.0);
                continue;
            }

            $len_prefix = mb_strlen($prefix_bare, 'UTF-8');
            $len_target = mb_strlen($target, 'UTF-8');
            $shorter = min($len_prefix, $len_target);
            $longer = max($len_prefix, $len_target);

            if (0 === mb_strpos($target, $prefix_bare, 0, 'UTF-8') || 0 === mb_strpos($prefix_bare, $target, 0, 'UTF-8')) {
                $ratio = $longer > 0 ? $shorter / $longer : 0;

                if ($ratio >= 0.4) {
                    $best = max($best, 65.0 + 30.0 * $ratio);
                }
            }

            $target_tokens = $this->pf_tokenize($target);

            if (!empty($prefix_tokens) && !empty($target_tokens)) {
                $intersection = array_intersect($prefix_tokens, $target_tokens);
                $union = array_unique(array_merge($prefix_tokens, $target_tokens));

                if (!empty($union) && !empty($intersection)) {
                    $jaccard = count($intersection) / count($union);
                    $best = max($best, 15.0 + 75.0 * $jaccard);
                }
            }

            if ($longer > 0 && abs($len_prefix - $len_target) <= max(3, (int) round($longer * 0.5))) {
                $distance = levenshtein(mb_substr($prefix_bare, 0, 255, 'UTF-8'), mb_substr($target, 0, 255, 'UTF-8'));
                $similarity = (1 - $distance / $longer) * 100;

                if ($similarity > 0) {
                    $best = max($best, $similarity * 0.75);
                }
            }
        }

        $score = round(min(100.0, $best), 1);
        $this->pf_score_cache[$cache_key] = $score;

        return $score;
    }

    private function pf_flatten_labels(mixed $label): array
    {
        if (is_scalar($label)) {
            $value = trim((string) $label);

            return '' !== $value ? [$value] : [];
        }

        if (!is_array($label)) {
            return [];
        }

        $flat = [];

        array_walk_recursive($label, static function ($item) use (&$flat): void {
            if (is_scalar($item)) {
                $value = trim((string) $item);

                if ('' !== $value) {
                    $flat[] = $value;
                }
            }
        });

        return array_values(array_unique($flat));
    }

    private function pf_curated_matches(string $prefix): array
    {
        if (!function_exists('cbdc_get_recognition_patterns') || !function_exists('cbdc_pattern_match_score')) {
            return [];
        }

        $prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');

        if ('' === $prefix_bare) {
            return [];
        }

        $needle_with_us = $prefix_bare . '_';
        $patterns = cbdc_get_recognition_patterns();
        $matches = [];

        foreach ($patterns as $pattern => $label) {
            $res_with_us = cbdc_pattern_match_score((string) $pattern, $needle_with_us, $needle_with_us);
            $res_bare = cbdc_pattern_match_score((string) $pattern, $prefix_bare, $prefix_bare);

            $result = null;

            foreach ([$res_with_us, $res_bare] as $candidate) {
                if (null === $candidate) {
                    continue;
                }

                if (null === $result || $candidate['score'] > $result['score'] || ($candidate['score'] === $result['score'] && $candidate['len'] > $result['len'])) {
                    $result = $candidate;
                }
            }

            if (null === $result) {
                $pattern_str = (string) $pattern;
                $is_plain = '' !== $pattern_str && !in_array($pattern_str[0], ['=', '^'], true) && '$' !== substr($pattern_str, -1) && false === strpos($pattern_str, '*');

                if ($is_plain) {
                    $pattern_lc = mb_strtolower($pattern_str, 'UTF-8');

                    if ($pattern_lc !== $needle_with_us && 0 === mb_strpos($pattern_lc, $needle_with_us, 0, 'UTF-8')) {
                        $result = ['score' => 0, 'len' => mb_strlen($prefix_bare, 'UTF-8')];
                    }
                }

                if (null === $result) {
                    continue;
                }
            }

            $tier = (int) $result['score'];
            $base_by_tier = [4 => 90.0, 3 => 78.0, 2 => 66.0, 1 => 50.0, 0 => 34.0];
            $score = $base_by_tier[$tier] ?? 45.0;

            $prefix_len = mb_strlen($prefix_bare, 'UTF-8');
            $len_ratio = $prefix_len > 0 ? min(1, $result['len'] / ($prefix_len + 1)) : 0;

            $pattern_similarity = $this->pf_similarity_score($prefix_bare, (string) $pattern, (string) $pattern);
            $score = min(100.0, $score + $len_ratio * 4 + ($pattern_similarity / 100) * 6);

            $is_known_exact = 4 === $tier && $len_ratio >= 0.98;

            $labels = $this->pf_flatten_labels($label);
            $primary_label = '';

            foreach ($labels as $candidate_label) {
                $normalized = preg_replace('/[^a-z0-9]/i', '', $candidate_label);

                if ('' !== $normalized) {
                    $primary_label = $candidate_label;
                    break;
                }
            }

            if ('' === $primary_label) {
                continue;
            }

            $name = function_exists('cbdc_normalize_origin_label') ? cbdc_normalize_origin_label($primary_label) : trim($primary_label);

            if ('' === $name) {
                continue;
            }

            $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($name, ['origins' => $labels]) : false;

            $matches[] = [
                'type' => 'known',
                'name' => $name,
                'slug' => (string) $pattern,
                'score' => round($score, 1),
                'installed' => (bool) $installed,
                'source' => 'pattern',
                'exact' => $is_known_exact,
            ];
        }

        return $matches;
    }

    private function pf_file_contains(string $file, string $needle): bool
    {
        $handle = @fopen($file, 'rb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen

        if (!$handle) {
            return false;
        }

        $needle_len = strlen($needle);
        $tail = '';
        $found = false;

        while (!feof($handle)) {
            $chunk = fread($handle, 131072); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread

            if (false === $chunk || '' === $chunk) {
                break;
            }

            $buffer = $tail . $chunk;

            if (false !== stripos($buffer, $needle)) {
                $found = true;
                break;
            }

            $tail = $needle_len > 1 ? substr($buffer, -($needle_len - 1)) : '';
        }

        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        return $found;
    }

    private function pf_scan_path_for_prefix(string $path, string $needle, float $deadline, array $exclude_dirs = []): ?string
    {
        if (microtime(true) >= $deadline) {
            return null;
        }

        if (is_file($path)) {
            return $this->pf_file_contains($path, $needle) ? $path : null;
        }

        if (!is_dir($path)) {
            return null;
        }

        $skip_dirs = (array) apply_filters('cbdc_pf_skip_dirs', ['vendor', 'node_modules', '.git', 'tests', 'test', 'languages', 'dist', 'build', 'assets', 'vendor_prefixed']);

        $exclude_dirs_norm = array_values(
            array_filter(
                array_map(static function ($dir) {
                    return rtrim(str_replace('\\', '/', (string) $dir), '/');
                }, $exclude_dirs)
            )
        );

        try {
            $dir_iterator = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
            $filter = new RecursiveCallbackFilterIterator($dir_iterator, static function ($current) use ($skip_dirs, $exclude_dirs_norm) {
                if ($current->isDir()) {
                    if (in_array(strtolower($current->getFilename()), $skip_dirs, true)) {
                        return false;
                    }

                    $current_path = rtrim(str_replace('\\', '/', $current->getPathname()), '/');

                    foreach ($exclude_dirs_norm as $excluded) {
                        if ($current_path === $excluded || 0 === strpos($current_path . '/', $excluded . '/')) {
                            return false;
                        }
                    }

                    return true;
                }

                return 'php' === strtolower($current->getExtension());
            });
            $iterator = new RecursiveIteratorIterator($filter);
        } catch (\Exception $exception) {
            return null;
        }

        $max_files = (int) apply_filters('cbdc_pf_files_per_target', CBDC_PF_FILES_PER_TARGET);
        $max_bytes = (int) apply_filters('cbdc_pf_max_file_bytes', CBDC_PF_MAX_FILE_BYTES);
        $checked = 0;

        foreach ($iterator as $item) {
            if (microtime(true) >= $deadline) {
                break;
            }

            try {
                $size = (int) $item->getSize();
            } catch (\Exception $exception) {
                continue;
            }

            if ($max_bytes > 0 && $size > $max_bytes) {
                continue;
            }

            $checked++;

            if ($max_files > 0 && $checked > $max_files) {
                break;
            }

            if ($this->pf_file_contains($item->getPathname(), $needle)) {
                return $item->getPathname();
            }
        }

        return null;
    }

    private function pf_relative_path(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $abspath = str_replace('\\', '/', (string) ABSPATH);

        if (0 === strpos($path, $abspath)) {
            return substr($path, strlen($abspath));
        }

        return basename($path);
    }

    private function pf_sort_targets_by_similarity(string $prefix_bare, array $targets): array
    {
        $decorated = [];

        foreach ($targets as $index => $target) {
            $decorated[] = [
                'score' => $this->pf_similarity_score($prefix_bare, $target['slug'], $target['name'], $target['text_domain'] ?? ''),
                'index' => $index,
                'target' => $target,
            ];
        }

        usort($decorated, static function ($a, $b) {
            if ($a['score'] === $b['score']) {
                return $a['index'] <=> $b['index'];
            }

            return $b['score'] <=> $a['score'];
        });

        return array_column($decorated, 'target');
    }

    private function pf_code_scan_chunk(string $prefix, array $targets, array $skip_names, int $offset, float $budget = CBDC_PF_SCAN_BUDGET): array
    {
        $prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');
        $total = count($targets);

        if (mb_strlen($prefix_bare, 'UTF-8') < 3) {
            return ['matches' => [], 'next_offset' => $total, 'done' => true, 'total' => $total];
        }

        $needle = $prefix_bare . '_';
        $budget = max(0.0, (float) apply_filters('cbdc_pf_scan_budget', $budget));

        if (function_exists('set_time_limit')) {
            @set_time_limit((int) ceil($budget) + 15); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }

        $targets = $this->pf_sort_targets_by_similarity($prefix_bare, $targets);

        $cbdc_dir = defined('CBDC_PLUGIN_DIR') ? rtrim(str_replace('\\', '/', CBDC_PLUGIN_DIR), '/') : '';
        $cbdc_patterns_dir = '' !== $cbdc_dir ? $cbdc_dir . '/includes/patterns' : '';

        $deadline = microtime(true) + $budget;
        $matches = [];
        $i = max(0, $offset);

        while ($i < $total) {
            if (microtime(true) >= $deadline) {
                break;
            }

            $target = $targets[$i];
            $i++;

            $key = mb_strtolower($target['name'], 'UTF-8');

            if (in_array($key, $skip_names, true)) {
                continue;
            }

            $path = $target['dir'] ?? ($target['file'] ?? '');

            if ('' === $path) {
                continue;
            }

            $exclude_dirs = [];

            if ('' !== $cbdc_patterns_dir) {
                $target_path_norm = rtrim(str_replace('\\', '/', $path), '/');

                if ($target_path_norm === $cbdc_dir) {
                    $exclude_dirs[] = $cbdc_patterns_dir;
                }
            }

            $found_in = $this->pf_scan_path_for_prefix($path, $needle, $deadline, $exclude_dirs);

            if (null !== $found_in) {
                $name_similarity = $this->pf_similarity_score($prefix_bare, $target['slug'], $target['name'], $target['text_domain'] ?? '');
                $score = min(99.0, round(74.0 + ($name_similarity / 100) * 24, 1));

                $matches[] = [
                    'type' => $target['type'],
                    'name' => $target['name'],
                    'slug' => $target['slug'],
                    'score' => $score,
                    'installed' => true,
                    'source' => 'code',
                    'evidence' => $this->pf_relative_path($found_in),
                ];
            }
        }

        return ['matches' => $matches, 'next_offset' => $i, 'done' => $i >= $total, 'total' => $total];
    }

    private function pf_is_installed(array $targets, string $slug, string $name): bool
    {
        $slug_lc = mb_strtolower(trim($slug), 'UTF-8');
        $name_lc = mb_strtolower(trim($name), 'UTF-8');

        foreach ($targets as $target) {
            if ('' !== $slug_lc && mb_strtolower($target['slug'], 'UTF-8') === $slug_lc) {
                return true;
            }

            if ('' !== $name_lc && mb_strtolower($target['name'], 'UTF-8') === $name_lc) {
                return true;
            }
        }

        return false;
    }

    protected function pf_remote_cache_key(string $scope, string $prefix): string
    {
        return sanitize_key($scope) . '_' . md5(mb_strtolower(trim($prefix), 'UTF-8'));
    }

    protected function pf_remote_store(): array
    {
        $store = get_site_transient(CBDC_PF_REMOTE_STORE);

        return is_array($store) ? $store : [];
    }

    protected function pf_get_cached_remote(string $scope, string $prefix)
    {
        $ttl = (int) apply_filters('cbdc_pf_remote_cache_ttl', CBDC_PF_REMOTE_TTL, $scope);

        if ($ttl <= 0) {
            return false;
        }

        $store = $this->pf_remote_store();
        $key = $this->pf_remote_cache_key($scope, $prefix);

        if (!isset($store[$key]['e'], $store[$key]['p']) || (int) $store[$key]['e'] < time() || !is_array($store[$key]['p'])) {
            return false;
        }

        return $store[$key]['p'];
    }

    protected function pf_set_cached_remote(string $scope, string $prefix, array $payload): void
    {
        $ttl = (int) apply_filters('cbdc_pf_remote_cache_ttl', CBDC_PF_REMOTE_TTL, $scope);

        if ($ttl <= 0) {
            return;
        }

        $now = time();
        $store = $this->pf_remote_store();
        $key = $this->pf_remote_cache_key($scope, $prefix);

        foreach ($store as $entry_key => $entry) {
            if (!isset($entry['e']) || (int) $entry['e'] < $now) {
                unset($store[$entry_key]);
            }
        }

        unset($store[$key]);
        $store[$key] = ['e' => $now + $ttl, 'p' => $payload];

        $max = (int) apply_filters('cbdc_pf_remote_cache_max', CBDC_PF_REMOTE_MAX);

        if ($max > 0 && count($store) > $max) {
            $store = array_slice($store, -$max, null, true);
        }

        $expires = 0;

        foreach ($store as $entry) {
            $expires = max($expires, (int) $entry['e']);
        }

        set_site_transient(CBDC_PF_REMOTE_STORE, $store, max(300, $expires - $now));
    }

    private function pf_http_timeout(): int
    {
        return max(1, (int) apply_filters('cbdc_pf_http_timeout', CBDC_PF_HTTP_TIMEOUT));
    }

    private function pf_search_wporg(string $prefix, array $targets = []): array
    {
        $prefix_clean = rtrim(trim($prefix), '_-');
        $prefix_hyphen = str_replace('_', '-', $prefix_clean);

        $slug_candidates = array_values(array_unique(array_filter([$prefix_clean, $prefix_hyphen])));

        $items = [];
        $last_hard_error = null;

        foreach ($slug_candidates as $slug) {
            $result = $this->pf_wporg_lookup_by_slug($slug, $prefix_clean, $targets);

            if (is_wp_error($result)) {
                if ($this->pf_is_hard_wporg_error($result)) {
                    $last_hard_error = $result;
                }
                continue;
            }

            if (!empty($result)) {
                $items[] = $result;
            }
        }

        foreach (['plugin', 'theme'] as $type) {
            foreach ($slug_candidates as $query) {
                $result = $this->pf_wporg_search_single($query, $type, $prefix_clean, $targets);

                if (is_wp_error($result)) {
                    if ($this->pf_is_hard_wporg_error($result)) {
                        $last_hard_error = $result;
                    }
                    continue;
                }

                foreach ($result as $row) {
                    $items[] = $row;
                }
            }
        }

        return [
            'items' => $items,
            'error' => empty($items) && null !== $last_hard_error ? $last_hard_error : null,
        ];
    }

    private function pf_is_hard_wporg_error(\WP_Error $error): bool
    {
        $soft_codes = ['cbdc_pf_wporg_slug_not_found', 'cbdc_pf_wporg_empty', 'cbdc_pf_wporg_low_score'];

        return !in_array($error->get_error_code(), $soft_codes, true);
    }

    private function pf_wporg_lookup_by_slug(string $slug, string $prefix_clean, array $targets = []): array|\WP_Error
    {
        $url = add_query_arg(
            [
                'action' => 'plugin_information',
                'request[slug]' => $slug,
                'request[fields][name]' => 1,
                'request[fields][slug]' => 1,
            ],
            'https://api.wordpress.org/plugins/info/1.2/'
        );

        $response = wp_remote_get($url, ['timeout' => $this->pf_http_timeout()]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if (404 === $code) {
            return new \WP_Error('cbdc_pf_wporg_slug_not_found', __('No plugin found with this exact slug on WordPress.org.', 'codingbunny-database-cleaner'));
        }

        if ($code >= 400) {
            return new \WP_Error(
                'cbdc_pf_wporg_slug_http',
                sprintf(
                    /* translators: %d: HTTP status code returned by the WordPress.org API */
                    __('WordPress.org did not respond correctly (HTTP %d).', 'codingbunny-database-cleaner'),
                    $code
                )
            );
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if (!is_array($body) || empty($body['name']) || empty($body['slug'])) {
            return new \WP_Error('cbdc_pf_wporg_slug_not_found', __('No plugin found with this exact slug on WordPress.org.', 'codingbunny-database-cleaner'));
        }

        $item_name = html_entity_decode(sanitize_text_field((string) $body['name']), ENT_QUOTES, 'UTF-8');
        $item_slug = sanitize_text_field((string) $body['slug']);
        $score = $this->pf_similarity_score($prefix_clean, $item_slug, $item_name);

        $confidence = 80.0 + ($score / 100) * 20;

        return [
            'name' => $item_name,
            'slug' => $item_slug,
            'origin_type' => 'plugin',
            'confidence' => min(100.0, round($confidence, 1)),
            'reasoning' => sprintf(
                /* translators: %s: plugin slug found on WordPress.org */
                __('Direct slug match on WordPress.org plugins: "%s".', 'codingbunny-database-cleaner'),
                $item_slug
            ),
            'source' => 'web',
            'installed' => $this->pf_is_installed($targets, $item_slug, $item_name),
        ];
    }

    private function pf_wporg_search_single(string $query, string $type, string $prefix_clean, array $targets = []): array|\WP_Error
    {
        if ('plugin' === $type) {
            $url = add_query_arg(
                [
                    'action' => 'query_plugins',
                    'request[search]' => $query,
                    'request[per_page]' => 5,
                    'request[fields][slug]' => 1,
                    'request[fields][name]' => 1,
                    'request[fields][short_description]' => 0,
                    'request[fields][sections]' => 0,
                    'request[fields][tags]' => 0,
                ],
                'https://api.wordpress.org/plugins/info/1.2/'
            );
        } else {
            $url = add_query_arg(
                [
                    'action' => 'query_themes',
                    'request[search]' => $query,
                    'request[per_page]' => 5,
                    'request[fields][slug]' => 1,
                    'request[fields][name]' => 1,
                ],
                'https://api.wordpress.org/themes/info/1.2/'
            );
        }

        $response = wp_remote_get($url, ['timeout' => $this->pf_http_timeout()]);

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code >= 400) {
            return new \WP_Error(
                'cbdc_pf_wporg_http',
                sprintf(
                    /* translators: 1: HTTP status code, 2: WordPress.org API type (plugin or theme) */
                    __('WordPress.org %2$s API returned HTTP %1$d.', 'codingbunny-database-cleaner'),
                    $code,
                    $type
                )
            );
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        $items = [];

        if ('plugin' === $type && isset($body['plugins']) && is_array($body['plugins'])) {
            $items = $body['plugins'];
        } elseif ('theme' === $type && isset($body['themes']) && is_array($body['themes'])) {
            $items = $body['themes'];
        }

        if (empty($items)) {
            return new \WP_Error('cbdc_pf_wporg_empty', __('No results from WordPress.org.', 'codingbunny-database-cleaner'));
        }

        $candidates = [];

        foreach ($items as $item) {
            $item_slug = isset($item['slug']) ? (string) $item['slug'] : '';
            $item_name = isset($item['name']) ? html_entity_decode(sanitize_text_field((string) $item['name']), ENT_QUOTES, 'UTF-8') : '';

            if ('' === $item_slug || '' === $item_name) {
                continue;
            }

            $score = $this->pf_similarity_score($prefix_clean, $item_slug, $item_name);

            if ($score < 30.0) {
                continue;
            }

            $candidates[] = [
                'name' => $item_name,
                'slug' => $item_slug,
                'origin_type' => $type,
                'confidence' => min(100.0, round($score, 1)),
                'reasoning' => sprintf(
                    /* translators: 1: plugin or theme slug, 2: source label e.g. "WordPress.org plugins" */
                    __('Found on %2$s as "%1$s".', 'codingbunny-database-cleaner'),
                    $item_slug,
                    'plugin' === $type ? __('WordPress.org plugins', 'codingbunny-database-cleaner') : __('WordPress.org themes', 'codingbunny-database-cleaner')
                ),
                'source' => 'web',
                'installed' => $this->pf_is_installed($targets, $item_slug, $item_name),
            ];
        }

        if (empty($candidates)) {
            return new \WP_Error('cbdc_pf_wporg_low_score', __('No sufficiently similar result found on WordPress.org.', 'codingbunny-database-cleaner'));
        }

        usort($candidates, static function ($a, $b) {
            return $b['confidence'] <=> $a['confidence'];
        });

        return array_slice($candidates, 0, 3);
    }

    private function pf_veloria_mcp_call(string $method, array $params = [], string $session_id = '', bool $notification = false): array|\WP_Error
    {
        $payload = [
            'jsonrpc' => '2.0',
            'method' => $method,
            'params' => (object) $params,
        ];

        if (!$notification) {
            $payload['id'] = wp_generate_uuid4();
        }

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ];

        if ('' !== $session_id) {
            $headers['Mcp-Session-Id'] = $session_id;
        }

        $response = wp_remote_post(
            (string) apply_filters('cbdc_pf_remote_search_url', CBDC_PF_REMOTE_SEARCH_URL),
            [
                'timeout' => $this->pf_http_timeout() + 5,
                'headers' => $headers,
                'body' => wp_json_encode($payload),
            ]
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code >= 400) {
            return new \WP_Error(
                'cbdc_pf_veloria_http',
                sprintf(
                    /* translators: %d: HTTP status code returned by the remote search service */
                    __('The remote search service did not respond correctly (HTTP %d).', 'codingbunny-database-cleaner'),
                    $code
                )
            );
        }

        $returned_session = (string) wp_remote_retrieve_header($response, 'mcp-session-id');

        return [
            'session_id' => '' !== $returned_session ? $returned_session : $session_id,
            'body' => (string) wp_remote_retrieve_body($response),
        ];
    }

    private function pf_veloria_parse_body(string $body): ?array
    {
        $trimmed = trim($body);

        if ('' === $trimmed) {
            return null;
        }

        if ('{' === substr($trimmed, 0, 1)) {
            $decoded = json_decode($trimmed, true);

            return is_array($decoded) ? $decoded : null;
        }

        $last_json = null;

        foreach (preg_split('/\r?\n/', $trimmed) as $line) {
            if (0 === strpos($line, 'data:')) {
                $decoded = json_decode(trim(substr($line, 5)), true);

                if (is_array($decoded)) {
                    $last_json = $decoded;
                }
            }
        }

        return $last_json;
    }

    private function pf_veloria_search_source(string $session_id, string $prefix_clean, string $source, array $targets): array
    {
        $call = $this->pf_veloria_mcp_call(
            'tools/call',
            [
                'name' => 'search_code',
                'arguments' => [
                    'query' => preg_quote($prefix_clean, '/'),
                    'repo' => $source,
                    'file_match' => '\.php$',
                    'case_sensitive' => true,
                    'limit' => 100,
                ],
            ],
            $session_id
        );

        if (is_wp_error($call)) {
            return ['items' => [], 'error' => $call];
        }

        $decoded = $this->pf_veloria_parse_body($call['body']);

        if (!is_array($decoded)) {
            return [
                'items' => [],
                'error' => new \WP_Error('cbdc_pf_veloria_bad_response', __('The remote search service returned an unexpected response.', 'codingbunny-database-cleaner')),
            ];
        }

        if (isset($decoded['error'])) {
            $message = isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : __('The remote search service returned an error.', 'codingbunny-database-cleaner');

            return ['items' => [], 'error' => new \WP_Error('cbdc_pf_veloria_rpc_error', $message)];
        }

        $content_text = null;
        $result = $decoded['result'] ?? null;

        if (is_array($result) && isset($result['content']) && is_array($result['content'])) {
            foreach ($result['content'] as $block) {
                if (isset($block['type'], $block['text']) && 'text' === $block['type']) {
                    $content_text = (string) $block['text'];
                    break;
                }
            }
        }

        if (null === $content_text) {
            return ['items' => [], 'error' => null];
        }

        if (!empty($result['isError'])) {
            return ['items' => [], 'error' => new \WP_Error('cbdc_pf_veloria_tool_error', trim($content_text))];
        }

        return ['items' => $this->pf_veloria_parse_summary($content_text, $prefix_clean, $source, $targets), 'error' => null];
    }

    private function pf_veloria_parse_summary(string $text, string $prefix_clean, string $source, array $targets): array
    {
        $items = [];

        foreach (preg_split('/\r?\n/', $text) as $line) {
            if (!preg_match('/^\s*(.+?)\s+\(([a-z0-9\-]+)\)\s+v\S+\s+—\s+(\d+)\s+matches/u', $line, $m)) {
                continue;
            }

            $name = html_entity_decode(sanitize_text_field(trim($m[1])), ENT_QUOTES, 'UTF-8');
            $slug = sanitize_title($m[2]);
            $hit_count = (int) $m[3];

            if ('' === $slug || $hit_count < 1) {
                continue;
            }

            $name_similarity = $this->pf_similarity_score($prefix_clean, $slug, $name);

            if ($name_similarity < 20.0 && $hit_count < 2) {
                continue;
            }

            $confidence = min(99.0, round(65.0 + min($hit_count, 5) * 3 + ($name_similarity / 100) * 20, 1));

            $items[] = [
                'name' => $name,
                'slug' => $slug,
                'origin_type' => 'themes' === $source ? 'theme' : 'plugin',
                'confidence' => $confidence,
                'reasoning' => sprintf(
                    /* translators: %s: plugin or theme slug found via the WordPress.org-wide code search */
                    __('Found via extended source code search: "%s".', 'codingbunny-database-cleaner'),
                    $slug
                ),
                'source' => 'veloria',
                'installed' => $this->pf_is_installed($targets, $slug, $name),
            ];
        }

        return $items;
    }

    private function pf_veloria_scan(string $prefix, array $targets = []): array
    {
        $prefix_clean = rtrim(trim($prefix), '_-');

        if (mb_strlen($prefix_clean, 'UTF-8') < 3) {
            return ['items' => [], 'error' => null];
        }

        if (!$this->pf_remote_search_enabled()) {
            return [
                'items' => [],
                'error' => new \WP_Error('cbdc_pf_veloria_disabled', __('The extended code search is disabled on this site.', 'codingbunny-database-cleaner')),
            ];
        }

        $init = $this->pf_veloria_mcp_call(
            'initialize',
            [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => [
                    'name' => 'CodingBunny Database Cleaner',
                    'version' => defined('CBDC_PLUGIN_VERSION') ? CBDC_PLUGIN_VERSION : '1.0.0',
                ],
            ]
        );

        if (is_wp_error($init)) {
            return ['items' => [], 'error' => $init];
        }

        $init_body = $this->pf_veloria_parse_body($init['body']);

        if (is_array($init_body) && isset($init_body['error'])) {
            $message = isset($init_body['error']['message']) ? (string) $init_body['error']['message'] : __('The remote search service returned an error.', 'codingbunny-database-cleaner');

            return ['items' => [], 'error' => new \WP_Error('cbdc_pf_veloria_rpc_error', $message)];
        }

        if ('' === $init['session_id'] && !is_array($init_body)) {
            return [
                'items' => [],
                'error' => new \WP_Error('cbdc_pf_veloria_no_session', __('The remote search service did not return a session.', 'codingbunny-database-cleaner')),
            ];
        }

        $session_id = $init['session_id'];

        $this->pf_veloria_mcp_call('notifications/initialized', [], $session_id, true);

        $items = [];
        $last_error = null;

        foreach (['plugins', 'themes'] as $source) {
            $result = $this->pf_veloria_search_source($session_id, $prefix_clean, $source, $targets);

            if ($result['error'] instanceof \WP_Error) {
                $last_error = $result['error'];
                continue;
            }

            foreach ($result['items'] as $item) {
                $items[] = $item;
            }
        }

        usort($items, static function ($a, $b) {
            return $b['confidence'] <=> $a['confidence'];
        });

        return [
            'items' => array_slice($items, 0, 5),
            'error' => empty($items) && null !== $last_error ? $last_error : null,
        ];
    }

    private function pf_merge_row(array &$merged, array $row): void
    {
        $key = mb_strtolower($row['name'], 'UTF-8');

        if (!isset($merged[$key]) || $row['score'] > $merged[$key]['score']) {
            if (isset($merged[$key]) && !empty($merged[$key]['exact'])) {
                $row['exact'] = true;
            }

            $merged[$key] = $row;

            return;
        }

        if (!empty($row['installed']) && empty($merged[$key]['installed'])) {
            $merged[$key]['installed'] = true;
        }

        if (!empty($row['exact']) && empty($merged[$key]['exact'])) {
            $merged[$key]['exact'] = true;
        }
    }

    private function pf_is_known_exact_match(?array $result): bool
    {
        return null !== $result && 'pattern' === ($result['source'] ?? '') && !empty($result['exact']);
    }

    private function pf_best_match(array $merged): ?array
    {
        $results = array_values($merged);

        if (empty($results)) {
            return null;
        }

        usort($results, static function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $results[0];
    }

    protected function pf_verify_request(): string
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
        }

        check_ajax_referer('cbdc_pf_action', 'nonce');

        $prefix = isset($_POST['prefix']) ? trim(sanitize_text_field(wp_unslash($_POST['prefix']))) : '';

        if ('' === $prefix) {
            wp_send_json_error(['message' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner')]);
        }

        return mb_substr($prefix, 0, 191);
    }

    public function ajax_pf_scan(): void
    {
        $prefix = $this->pf_verify_request();

        $merged = [];

        foreach ($this->pf_curated_matches($prefix) as $row) {
            $this->pf_merge_row($merged, $row);
        }

        $result = $this->pf_best_match($merged);

        wp_send_json_success([
            'prefix' => $prefix,
            'result' => $result,
            'all_results' => array_values($merged),
            'strong_match' => $this->pf_is_known_exact_match($result),
            'stage' => 'pattern',
        ]);
    }

    public function ajax_pf_veloria_scan(): void
    {
        $prefix = $this->pf_verify_request();

        if (!$this->pf_remote_search_enabled()) {
            wp_send_json_success([
                'prefix' => $prefix,
                'matches' => [],
                'error' => null,
                'skipped' => true,
                'stage' => 'veloria',
            ]);
        }

        $cached = $this->pf_get_cached_remote('veloria', $prefix);

        if (false !== $cached) {
            $cached['prefix'] = $prefix;
            $cached['stage'] = 'veloria';
            $cached['cached'] = true;

            wp_send_json_success($cached);
        }

        $targets = $this->pf_collect_targets();
        $veloria_result = $this->pf_veloria_scan($prefix, $targets);

        $matches = [];

        foreach ($veloria_result['items'] as $item) {
            $matches[] = [
                'type' => $item['origin_type'],
                'name' => $item['name'],
                'slug' => $item['slug'],
                'score' => $item['confidence'],
                'installed' => $item['installed'],
                'source' => 'veloria',
            ];
        }

        $payload = [
            'matches' => $matches,
            'error' => $veloria_result['error'] instanceof \WP_Error ? $veloria_result['error']->get_error_message() : null,
        ];

        if (null === $payload['error']) {
            $this->pf_set_cached_remote('veloria', $prefix, $payload);
        }

        $payload['prefix'] = $prefix;
        $payload['stage'] = 'veloria';

        wp_send_json_success($payload);
    }

    public function ajax_pf_deep_scan(): void
    {
        $prefix = $this->pf_verify_request();

        $offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $targets = $this->pf_collect_targets();

        $known_names = [];

        foreach ($this->pf_curated_matches($prefix) as $row) {
            if (!empty($row['exact'])) {
                $known_names[] = mb_strtolower($row['name'], 'UTF-8');
            }
        }

        $chunk = $this->pf_code_scan_chunk($prefix, $targets, $known_names, $offset);

        wp_send_json_success([
            'prefix' => $prefix,
            'matches' => $chunk['matches'],
            'finished' => $chunk['done'],
            'next_offset' => $chunk['next_offset'],
            'total' => $chunk['total'],
            'stage' => 'code',
        ]);
    }

    public function ajax_pf_web_scan(): void
    {
        $prefix = $this->pf_verify_request();

        if (!$this->pf_wporg_search_enabled()) {
            wp_send_json_success([
                'prefix' => $prefix,
                'matches' => [],
                'error' => null,
                'skipped' => true,
                'stage' => 'web',
            ]);
        }

        $cached = $this->pf_get_cached_remote('wporg', $prefix);

        if (false !== $cached) {
            $cached['prefix'] = $prefix;
            $cached['stage'] = 'web';
            $cached['cached'] = true;

            wp_send_json_success($cached);
        }

        $targets = $this->pf_collect_targets();
        $web_result = $this->pf_search_wporg($prefix, $targets);

        $matches = [];

        foreach ($web_result['items'] as $item) {
            $matches[] = [
                'type' => $item['origin_type'],
                'name' => $item['name'],
                'slug' => $item['slug'] ?? sanitize_title($item['name']),
                'score' => $item['confidence'],
                'installed' => $item['installed'],
                'source' => 'web',
            ];
        }

        $payload = [
            'matches' => $matches,
            'error' => $web_result['error'] instanceof \WP_Error ? $web_result['error']->get_error_message() : null,
        ];

        if (null === $payload['error']) {
            $this->pf_set_cached_remote('wporg', $prefix, $payload);
        }

        $payload['prefix'] = $prefix;
        $payload['stage'] = 'web';

        wp_send_json_success($payload);
    }

    protected function get_prefix_finder_strings(): array
    {
        return [
            'enterPrefix' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner'),
            'noResults' => __('No matching plugin or theme found, even after checking the source code and the WordPress.org repository.', 'codingbunny-database-cleaner'),
            'genericError' => __('Something went wrong. Please try again.', 'codingbunny-database-cleaner'),
            'resultsHeading' => __('Top matches', 'codingbunny-database-cleaner'),
            'colName' => __('Name', 'codingbunny-database-cleaner'),
            'colScore' => __('Score', 'codingbunny-database-cleaner'),
            'colSource' => __('Source', 'codingbunny-database-cleaner'),
            'colInstalled' => __('Installed', 'codingbunny-database-cleaner'),
            'colActions' => __('Actions', 'codingbunny-database-cleaner'),
            'plugin' => __('Plugin', 'codingbunny-database-cleaner'),
            'theme' => __('Theme', 'codingbunny-database-cleaner'),
            'installed' => __('Yes', 'codingbunny-database-cleaner'),
            'notInstalled' => __('No', 'codingbunny-database-cleaner'),
            'source_pattern' => __('Local database', 'codingbunny-database-cleaner'),
            'source_veloria' => __('Extended code search', 'codingbunny-database-cleaner'),
            'source_code' => __('Code scan', 'codingbunny-database-cleaner'),
            'source_web' => __('WordPress.org', 'codingbunny-database-cleaner'),
            'reportMatch' => __('Report this match', 'codingbunny-database-cleaner'),
            'scanning' => __('Scanning…', 'codingbunny-database-cleaner'),
            'startScan' => __('Start scan', 'codingbunny-database-cleaner'),
            'cancelScan' => __('Cancel', 'codingbunny-database-cleaner'),
            'scanCancelled' => __('Scan cancelled.', 'codingbunny-database-cleaner'),
            'stagePending' => __('Waiting…', 'codingbunny-database-cleaner'),
            'stageRunning' => __('Scanning…', 'codingbunny-database-cleaner'),
            'stageSkipped' => __('Skipped — an exact match was already found', 'codingbunny-database-cleaner'),
            'stageDisabled' => __('Disabled on this site', 'codingbunny-database-cleaner'),
            'stageNoConsent' => __('Not enabled — no consent given', 'codingbunny-database-cleaner'),
            'consentSaveError' => __('The setting could not be saved.', 'codingbunny-database-cleaner'),
            'stageCached' => __('Served from cache', 'codingbunny-database-cleaner'),
            'stageErrorGeneric' => __('Could not complete this step', 'codingbunny-database-cleaner'),
            /* translators: %d: number of matches found in this stage */
            'stageFoundCount' => __('%d match(es) found', 'codingbunny-database-cleaner'),
            'stageNoneFound' => __('No matches found', 'codingbunny-database-cleaner'),
            'stagePartial' => __('Stopped early (time limit) — not every plugin/theme was checked', 'codingbunny-database-cleaner'),
            'partialScan' => __('The code scan ran out of time before checking every installed plugin and theme, so a more accurate match may still exist.', 'codingbunny-database-cleaner'),
            /* translators: 1: searched prefix, 2: matched plugin/theme name, 3: match score percentage */
            'reportNotesTemplate' => __('Prefix "%1$s" matched "%2$s" with %3$s%% confidence.', 'codingbunny-database-cleaner'),
        ];
    }

    public function enqueue_prefix_finder_assets($hook): void
    {
        if (false === strpos((string) $hook, 'cbdc-report-match')) {
            return;
        }

        $js_file = CBDC_PLUGIN_DIR . 'assets/js/cbdc-prefix-finder.js';
        $js_ver = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG && file_exists($js_file) ? (string) filemtime($js_file) : (defined('CBDC_PLUGIN_VERSION') ? CBDC_PLUGIN_VERSION : '1.0.0');

        wp_enqueue_script('cbdc-prefix-finder', CBDC_PLUGIN_URL . 'assets/js/cbdc-prefix-finder.js', [], $js_ver, true);
        wp_localize_script('cbdc-prefix-finder', 'cbdcPrefixFinder', [
            'nonce' => wp_create_nonce('cbdc_pf_action'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'remoteSearch' => $this->pf_remote_search_enabled(),
            'remoteAvailable' => $this->pf_remote_search_available(),
            'wporgSearch' => $this->pf_wporg_search_enabled(),
            'i18n' => $this->get_prefix_finder_strings(),
        ]);
    }

    protected function render_remote_search_consent(): void
    {
        if (!$this->pf_remote_search_available()) {
            return;
        }

        $service = $this->get_remote_service_details();
        $granted = $this->pf_remote_consent_given();

        echo '<div class="cbdc-pf-consent">';

        printf(
            '<label class="cbdc-pf-consent__label" for="cbdc-pf-consent"><input type="checkbox" id="cbdc-pf-consent" %1$s /> <strong>%2$s</strong></label>',
            checked($granted, true, false),
            esc_html(
                sprintf(
                    /* translators: %s: name of the external code search service. */
                    __('Enable the extended code search (%s)', 'codingbunny-database-cleaner'),
                    $service['name']
                )
            )
        );

        echo '<p class="cbdc-pf-consent__text">';

        printf(
            /* translators: 1: name of the external service, 2: link to the terms of service, 3: link to the privacy policy. */
            esc_html__(
                'When enabled, the prefix you type is sent to %1$s, an external code search engine for public WordPress plugins and themes. Nothing else from your site is transmitted. %1$s stores the query and keeps temporary server logs that include your IP address. See its %2$s and %3$s. This option is off by default and the rest of the scan works without it.',
                'codingbunny-database-cleaner'
            ),
            esc_html($service['name']),
            '<a href="' . esc_url($service['terms']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('terms of service', 'codingbunny-database-cleaner') . '</a>',
            '<a href="' . esc_url($service['privacy']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('privacy policy', 'codingbunny-database-cleaner') . '</a>'
        );

        echo '</p>';
        echo '<span id="cbdc-pf-consent-feedback" class="cbdc-pf-consent__feedback" role="status" aria-live="polite"></span>';
        echo '</div>';
    }

    public function render_prefix_finder_panel(): void
    {
        echo '<p class="cbdc-pf-intro">' .
            esc_html__(
                'The scan will identify which plugins or themes the entered prefix is associated with. Prefix Scanner performs both a local scan and a secure remote scan, using the official WordPress APIs to query the WordPress repository.',
                'codingbunny-database-cleaner'
            ) .
            '</p>';

        echo '<div class="cbdc-pf-card">';

        $this->render_remote_search_consent();

        echo '<label class="cbdc-pf-label" for="cbdc-pf-prefix-input">' . esc_html__('Prefix to scan', 'codingbunny-database-cleaner') . '</label>';
        echo '<div class="cbdc-pf-search-row">';
        printf('<input type="text" id="cbdc-pf-prefix-input" class="regular-text" placeholder="%s" />', esc_attr__('e.g. wpforms_', 'codingbunny-database-cleaner'));
        echo '<button type="button" id="cbdc-pf-scan-btn" class="button button-primary">' . esc_html__('Start scan', 'codingbunny-database-cleaner') . '</button>';
        echo '</div>';
        echo '<div id="cbdc-pf-stages" class="cbdc-pf-stages" style="display:none;">';
        echo '<ul class="cbdc-pf-stages__list">';

        $stages = [
            'pattern' => __('Local database', 'codingbunny-database-cleaner'),
            'code' => __('Local source code', 'codingbunny-database-cleaner'),
            'veloria' => __('Extended code search', 'codingbunny-database-cleaner'),
            'web' => __('WordPress.org repository', 'codingbunny-database-cleaner'),
        ];

        foreach ($stages as $stage_key => $stage_label) {
            printf(
                '<li class="cbdc-pf-stage is-pending" data-stage="%s">' .
                    '<span class="cbdc-pf-stage__icon" aria-hidden="true"></span>' .
                    '<span class="cbdc-pf-stage__body">' .
                    '<span class="cbdc-pf-stage__label">%s</span>' .
                    '<span class="cbdc-pf-stage__detail"></span>' .
                    '</span>' .
                    '</li>',
                esc_attr($stage_key),
                esc_html($stage_label)
            );
        }

        echo '</ul>';
        echo '</div>';
        echo '<div id="cbdc-pf-results" aria-live="polite"></div>';
        echo '</div>';
    }
}