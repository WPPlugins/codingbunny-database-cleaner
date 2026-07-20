<?php
if (!defined('ABSPATH')) {
    exit();
}

trait CBDC_Admin_PrefixFinder
{
    const CBDC_PF_OPT_PROVIDER = 'cbdc_pf_ai_provider';

    private function pf_provider_defs(): array
    {
        return [
            'openai' => [
                'label' => __('OpenAI (ChatGPT)', 'codingbunny-database-cleaner'),
                'fields' => ['key', 'model'],
                'default_model' => 'gpt-4o-mini',
                'key_placeholder' => 'sk-...',
            ],
            'claude' => [
                'label' => __('Anthropic (Claude)', 'codingbunny-database-cleaner'),
                'fields' => ['key', 'model'],
                'default_model' => 'claude-3-5-haiku-latest',
                'key_placeholder' => 'sk-ant-...',
            ],
            'gemini' => [
                'label' => __('Google (Gemini)', 'codingbunny-database-cleaner'),
                'fields' => ['key', 'model'],
                'default_model' => 'gemini-2.0-flash',
                'key_placeholder' => 'AIza...',
            ],
            'groq' => [
                'label' => __('Groq', 'codingbunny-database-cleaner'),
                'fields' => ['key', 'model'],
                'default_model' => 'llama-3.1-8b-instant',
                'key_placeholder' => 'gsk_...',
            ],
        ];
    }

    private function pf_option_name(string $provider, string $field): string
    {
        return 'cbdc_pf_' . $provider . '_' . $field;
    }

    public function register_prefix_finder_hooks(): void
    {
        add_action('admin_post_cbdc_pf_save_settings', [$this, 'handle_pf_save_settings']);
        add_action('wp_ajax_cbdc_pf_scan', [$this, 'ajax_pf_scan']);
        add_action('wp_ajax_cbdc_pf_ai_guess', [$this, 'ajax_pf_ai_guess']);
    }

    private function pf_get_settings(): array
    {
        $providers = [];
        foreach ($this->pf_provider_defs() as $id => $def) {
            $providers[$id] = [
                'key' => (string) get_option($this->pf_option_name($id, 'key'), ''),
                'model' => (string) get_option($this->pf_option_name($id, 'model'), $def['default_model']),
            ];
        }

        return [
            'provider' => (string) get_option(self::CBDC_PF_OPT_PROVIDER, 'openai'),
            'providers' => $providers,
        ];
    }

    public function handle_pf_save_settings(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Access denied.', 'codingbunny-database-cleaner'));
        }
        check_admin_referer('cbdc_pf_save_settings');

        $defs = $this->pf_provider_defs();

        $provider = isset($_POST['cbdc_pf_provider']) ? sanitize_key(wp_unslash($_POST['cbdc_pf_provider'])) : 'openai';
        if (!isset($defs[$provider])) {
            $provider = 'openai';
        }
        update_option(self::CBDC_PF_OPT_PROVIDER, $provider, false);

        foreach ($defs as $id => $def) {
            $key_field = 'cbdc_pf_' . $id . '_key';
            $model_field = 'cbdc_pf_' . $id . '_model';

            $posted_key = isset($_POST[$key_field]) ? sanitize_text_field(wp_unslash($_POST[$key_field])) : '';
            if ('' !== $posted_key && false === (bool) preg_match('/^\*+$/', $posted_key)) {
                update_option($this->pf_option_name($id, 'key'), $posted_key, false);
            }

            $posted_model = isset($_POST[$model_field]) ? sanitize_text_field(wp_unslash($_POST[$model_field])) : '';
            update_option($this->pf_option_name($id, 'model'), '' !== $posted_model ? $posted_model : $def['default_model'], false);
        }

        wp_safe_redirect(
            add_query_arg(
                // NOTE: there is no registered admin page with slug
                // 'cbdc-prefix-finder' — the prefix finder panel (and this
                // settings form) live on the 'cbdc-report-match' page
                // registered in class-cbdc-report.php. Redirecting to a
                // non-existent page slug makes WordPress core fail the
                // page-hook lookup in admin.php and die with "Sorry, you
                // are not allowed to access this page."
                ['page' => 'cbdc-report-match', 'cbdc_pf_notice' => 'settings_saved'],
                admin_url('admin.php')
            )
        );
        exit();
    }

    private function pf_collect_targets(): array
    {
        $targets = [];

        cbdc_load_get_plugins();

        if (function_exists('get_plugins')) {
            foreach (get_plugins() as $path => $data) {
                $slug = cbdc_normalize_path_slug($path);
                $dir_part = dirname($path);
                $target = [
                    'type' => 'plugin',
                    'name' => isset($data['Name']) ? (string) $data['Name'] : $slug,
                    'slug' => $slug,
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
                    'name' => isset($data['Name']) && '' !== $data['Name'] ? (string) $data['Name'] : $slug,
                    'slug' => $slug,
                    'file' => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR . '/' . ltrim((string) $file, '/') : '',
                ];
            }
        }

        if (function_exists('wp_get_themes')) {
            foreach (wp_get_themes() as $stylesheet => $theme) {
                $targets[] = [
                    'type' => 'theme',
                    'name' => (string) $theme->get('Name'),
                    'slug' => (string) $stylesheet,
                    'dir' => (string) $theme->get_stylesheet_directory(),
                ];
            }
        }

        $seen = [];
        $unique = [];
        foreach ($targets as $t) {
            $key = $t['type'] . '|' . mb_strtolower($t['slug'], 'UTF-8');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $t;
        }

        return $unique;
    }

    private function pf_tokenize(string $str): array
    {
        $str = mb_strtolower($str, 'UTF-8');
        $str = (string) preg_replace('/[^a-z0-9]+/u', ' ', $str);
        $parts = array_filter(explode(' ', trim($str)), static function ($t) {
            return mb_strlen($t, 'UTF-8') >= 2;
        });

        return array_values(array_unique($parts));
    }

    private function pf_similarity_score(string $prefix, string $slug, string $name): float
    {
        $prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');

        if (mb_strlen($prefix_bare, 'UTF-8') < 2) {
            return 0.0;
        }

        $slug_lc = mb_strtolower(trim($slug), 'UTF-8');
        $name_slug_lc = sanitize_title($name);

        $targets = array_values(array_unique(array_filter([$slug_lc, $name_slug_lc])));
        if (empty($targets)) {
            return 0.0;
        }

        $prefix_tokens = $this->pf_tokenize($prefix_bare);
        $best = 0.0;

        $name_tokens = $this->pf_tokenize($name);
        if (count($name_tokens) >= 2) {
            $initials = '';
            foreach ($name_tokens as $tok) {
                $initials .= mb_substr($tok, 0, 1, 'UTF-8');
            }
            if ($initials === $prefix_bare) {
                // Exact acronym match, e.g. "Simple Author Box" -> "sab".
                $best = max($best, 90.0);
            } elseif ('' !== $initials && 0 === mb_strpos($initials, $prefix_bare, 0, 'UTF-8') && mb_strlen($prefix_bare, 'UTF-8') >= 2) {
                // Prefix matches the leading initials of a longer name.
                $ratio = mb_strlen($prefix_bare, 'UTF-8') / mb_strlen($initials, 'UTF-8');
                $best = max($best, 60.0 + (25.0 * $ratio));
            }
        }

        foreach ($targets as $target) {
            if ($prefix_bare === $target) {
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
                    $best = max($best, 65.0 + (30.0 * $ratio));
                }
            }

            $target_tokens = $this->pf_tokenize($target);
            if (!empty($prefix_tokens) && !empty($target_tokens)) {
                $intersection = array_intersect($prefix_tokens, $target_tokens);
                $union = array_unique(array_merge($prefix_tokens, $target_tokens));
                if (!empty($union) && !empty($intersection)) {
                    $jaccard = count($intersection) / count($union);
                    $best = max($best, 15.0 + (75.0 * $jaccard));
                }
            }

            if ($longer > 0 && abs($len_prefix - $len_target) <= max(3, (int) round($longer * 0.5))) {
                $distance = levenshtein(substr($prefix_bare, 0, 255), substr($target, 0, 255));
                $similarity = (1 - ($distance / $longer)) * 100;
                if ($similarity > 0) {
                    $best = max($best, $similarity * 0.75);
                }
            }
        }

        return round(min(100.0, $best), 1);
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

        foreach ($patterns as $p => $label) {
            $res_with_us = cbdc_pattern_match_score((string) $p, $needle_with_us, $needle_with_us);
            $res_bare = cbdc_pattern_match_score((string) $p, $prefix_bare, $prefix_bare);

            $res = null;
            foreach ([$res_with_us, $res_bare] as $candidate) {
                if (null === $candidate) {
                    continue;
                }
                if (null === $res || $candidate['score'] > $res['score'] || ($candidate['score'] === $res['score'] && $candidate['len'] > $res['len'])) {
                    $res = $candidate;
                }
            }

            if (null === $res) {
                continue;
            }

            $base_by_tier = [4 => 97.0, 3 => 88.0, 2 => 80.0, 1 => 62.0];
            $score = $base_by_tier[$res['score']] ?? 55.0;
            $prefix_len = mb_strlen($prefix_bare, 'UTF-8');
            $len_ratio = $prefix_len > 0 ? min(1, $res['len'] / ($prefix_len + 1)) : 0;
            $score = min(100.0, $score + ($len_ratio * 3));

            $labels = is_array($label) ? $label : [$label];
            foreach ($labels as $l) {
                $name = function_exists('cbdc_normalize_origin_label') ? cbdc_normalize_origin_label($l) : trim((string) $l);
                if ('' === $name) {
                    continue;
                }
                $installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($name, ['origins' => $labels]) : false;
                $matches[] = [
                    'type' => 'known',
                    'name' => $name,
                    'slug' => (string) $p,
                    'score' => round($score, 1),
                    'installed' => (bool) $installed,
                ];
            }
        }

        return $matches;
    }

    private function pf_file_contains(string $file, string $needle): bool
    {
        $handle = @fopen($file, 'rb');
        if (!$handle) {
            return false;
        }

        $needle_len = strlen($needle);
        $tail = '';
        $found = false;

        while (!feof($handle)) {
            $chunk = fread($handle, 131072);
            if (false === $chunk) {
                break;
            }
            $buffer = $tail . $chunk;
            if (false !== stripos($buffer, $needle)) {
                $found = true;
                break;
            }
            $tail = $needle_len > 1 ? substr($buffer, -($needle_len - 1)) : '';
        }

        fclose($handle);

        return $found;
    }

    private function pf_scan_path_for_prefix(string $path, string $needle, float $deadline): ?string
    {
        if (microtime(true) > $deadline) {
            return null;
        }

        if (is_file($path)) {
            return $this->pf_file_contains($path, $needle) ? $path : null;
        }

        if (!is_dir($path)) {
            return null;
        }

        $skip_dirs = ['vendor', 'node_modules', '.git', 'tests', 'test', 'languages', 'dist', 'build', 'assets', 'vendor_prefixed'];

        try {
            $dir_iterator = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
            $filter = new RecursiveCallbackFilterIterator($dir_iterator, static function ($current) use ($skip_dirs) {
                if ($current->isDir()) {
                    return !in_array(strtolower($current->getFilename()), $skip_dirs, true);
                }

                return 'php' === strtolower($current->getExtension());
            });
            $iterator = new RecursiveIteratorIterator($filter);
        } catch (\Exception $e) {
            return null;
        }

        $checked = 0;

        foreach ($iterator as $item) {
            if (microtime(true) > $deadline) {
                break;
            }

            if ($item->getSize() > 1500000) {
                continue;
            }

            $checked++;
            if ($checked > 400) {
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

    private function pf_code_scan(string $prefix, array $targets, array $skip_names): array
    {
        $prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');

        if (mb_strlen($prefix_bare, 'UTF-8') < 3) {
            return ['matches' => [], 'partial' => false];
        }

        // Search for the prefix together with its trailing underscore, since that is
        // how DB prefixes actually appear in source (e.g. "sab_option_name"). This is
        // far less likely to false-positive on ordinary words than a bare substring
        // (e.g. "sab" alone also matches inside "disable", "usable", etc).
        $needle = $prefix_bare . '_';

        if (function_exists('set_time_limit')) {
            @set_time_limit(30);
        }

        $deadline = microtime(true) + 8.0;
        $matches = [];
        $partial = false;

        // Randomize order so a shared deadline doesn't always skip the same
        // targets (e.g. everything alphabetically after "S") when there are
        // many installed plugins/themes to check.
        shuffle($targets);

        foreach ($targets as $t) {
            if (microtime(true) > $deadline) {
                $partial = true;
                break;
            }

            $key = mb_strtolower($t['name'], 'UTF-8');
            if (in_array($key, $skip_names, true)) {
                continue;
            }

            $path = $t['dir'] ?? ($t['file'] ?? '');
            if ('' === $path) {
                continue;
            }

            $found_in = $this->pf_scan_path_for_prefix($path, $needle, $deadline);
            if (null !== $found_in) {
                $matches[] = [
                    'type' => $t['type'],
                    'name' => $t['name'],
                    'slug' => $t['slug'],
                    'score' => 96.0,
                    'installed' => true,
                    'evidence' => $this->pf_relative_path($found_in),
                ];
            }
        }

        return ['matches' => $matches, 'partial' => $partial];
    }

    public function ajax_pf_scan(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
        }
        check_ajax_referer('cbdc_pf_action', 'nonce');

        $prefix = isset($_POST['prefix']) ? trim(sanitize_text_field(wp_unslash($_POST['prefix']))) : '';

        if ('' === $prefix) {
            wp_send_json_error(['message' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner')]);
        }

        $targets = $this->pf_collect_targets();

        $fuzzy = [];
        foreach ($targets as $t) {
            $score = $this->pf_similarity_score($prefix, $t['slug'], $t['name']);
            if ($score >= 30.0) {
                $fuzzy[] = [
                    'type' => $t['type'],
                    'name' => $t['name'],
                    'slug' => $t['slug'],
                    'score' => $score,
                    'installed' => true,
                ];
            }
        }

        $curated = $this->pf_curated_matches($prefix);

        $merged = [];
        foreach (array_merge($fuzzy, $curated) as $row) {
            $key = mb_strtolower($row['name'], 'UTF-8');
            if (!isset($merged[$key]) || $row['score'] > $merged[$key]['score']) {
                $merged[$key] = $row;
            } elseif (!empty($row['installed']) && empty($merged[$key]['installed'])) {
                $merged[$key]['installed'] = true;
            }
        }

        $strong_local_match = false;
        foreach ($merged as $m) {
            if ($m['score'] >= 75.0) {
                $strong_local_match = true;
                break;
            }
        }

        $code_scan_partial = false;

        if (!$strong_local_match) {
            $code_scan = $this->pf_code_scan($prefix, $targets, array_keys($merged));
            $code_scan_partial = !empty($code_scan['partial']);

            foreach ($code_scan['matches'] as $row) {
                $key = mb_strtolower($row['name'], 'UTF-8');
                if (!isset($merged[$key]) || $row['score'] > $merged[$key]['score']) {
                    $merged[$key] = $row;
                } elseif (!empty($row['installed']) && empty($merged[$key]['installed'])) {
                    $merged[$key]['installed'] = true;
                }
            }
        }

        $results = array_values($merged);
        usort($results, static function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        $results = array_slice($results, 0, 3);

        wp_send_json_success([
            'prefix' => $prefix,
            'results' => $results,
            'strong_match' => !empty($results) && $results[0]['score'] >= 75.0,
            'partial_scan' => $code_scan_partial,
        ]);
    }

    public function ajax_pf_ai_guess(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
        }
        check_ajax_referer('cbdc_pf_action', 'nonce');

        // A retried provider call (25s timeout + 1.5s pause + another 25s
        // timeout in the worst case) can exceed PHP's default 30s execution
        // limit, which would otherwise turn a clean error message into a
        // fatal timeout. Best-effort only: hosts that hard-cap this via
        // php.ini or a webserver-level limit will still be bound by that.
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }

        $prefix = isset($_POST['prefix']) ? trim(sanitize_text_field(wp_unslash($_POST['prefix']))) : '';
        if ('' === $prefix) {
            wp_send_json_error(['message' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner')]);
        }

        $defs = $this->pf_provider_defs();
        $settings = $this->pf_get_settings();

        $provider = isset($_POST['provider']) ? sanitize_key(wp_unslash($_POST['provider'])) : $settings['provider'];
        if (!isset($defs[$provider])) {
            $provider = $settings['provider'];
        }

        $provider_settings = $settings['providers'][$provider] ?? [];
        $api_key = $provider_settings['key'] ?? '';
        $model = $provider_settings['model'] ?? $defs[$provider]['default_model'];

        if ('' === $api_key) {
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: %s: AI provider name */
                    __('No API key configured for %s. Add one in the settings below and save.', 'codingbunny-database-cleaner'),
                    $defs[$provider]['label']
                ),
            ]);
        }

        $catalog = array_map(
            static function ($t) {
                return sprintf('%s: %s (%s)', 'plugin' === $t['type'] ? 'Plugin' : 'Theme', $t['name'], $t['slug']);
            },
            $this->pf_collect_targets()
        );
        $catalog = array_slice($catalog, 0, 400);

        switch ($provider) {
            case 'claude':
                $result = $this->pf_call_claude($prefix, $catalog, $api_key, $model);
                break;
            case 'gemini':
                $result = $this->pf_call_gemini($prefix, $catalog, $api_key, $model);
                break;
            case 'groq':
                $result = $this->pf_call_groq($prefix, $catalog, $api_key, $model);
                break;
            case 'openai':
            default:
                $result = $this->pf_call_openai($prefix, $catalog, $api_key, $model);
                break;
        }

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        $result['provider_label'] = $defs[$provider]['label'];

        wp_send_json_success($result);
    }

    private function pf_build_prompt(string $prefix, array $catalog): array
    {
        $system = 'You identify which installed WordPress plugin or theme most likely created a given database table prefix. '
            . 'Reply ONLY with a compact JSON object, no prose, no markdown fences, matching exactly this shape: '
            . '{"name": string, "type": "plugin"|"theme"|"unknown", "confidence": number between 0 and 100, "reasoning": string under 200 characters}. '
            . 'If nothing in the provided list plausibly matches, set "type" to "unknown", give your best guess of the software in "name" anyway, and lower the confidence accordingly.';

        $user = "Database prefix to identify: \"{$prefix}\"\n\nInstalled plugins and themes:\n" . implode("\n", $catalog);

        return [$system, $user];
    }

    private function pf_parse_ai_json(string $raw): ?array
    {
        $clean = trim($raw);
        $clean = (string) preg_replace('/^```(?:json)?/i', '', $clean);
        $clean = (string) preg_replace('/```$/', '', $clean);
        $clean = trim($clean);

        $decoded = json_decode($clean, true);

        if (!is_array($decoded)) {
            // The model may have added a stray sentence before/after the JSON
            // (e.g. "Sure, here is my guess: {...}") despite being told not to.
            // Fall back to extracting the outermost {...} block instead of
            // requiring the whole string to be pure JSON.
            $start = strpos($clean, '{');
            $end = strrpos($clean, '}');
            if (false !== $start && false !== $end && $end > $start) {
                $decoded = json_decode(substr($clean, $start, $end - $start + 1), true);
            }
        }

        if (!is_array($decoded)) {
            return null;
        }

        return [
            'name' => isset($decoded['name']) ? sanitize_text_field((string) $decoded['name']) : __('Unknown', 'codingbunny-database-cleaner'),
            'origin_type' => isset($decoded['type']) && in_array($decoded['type'], ['plugin', 'theme', 'unknown'], true) ? $decoded['type'] : 'unknown',
            'confidence' => isset($decoded['confidence']) ? max(0, min(100, (float) $decoded['confidence'])) : 0.0,
            'reasoning' => isset($decoded['reasoning']) ? sanitize_text_field((string) $decoded['reasoning']) : '',
        ];
    }

    /**
     * Builds a "could not parse" error that includes a short snippet of what the
     * AI actually returned, so the admin has something to go on instead of a
     * bare generic message.
     */
    private function pf_parse_error(string $code, string $raw_content): WP_Error
    {
        $snippet = trim($raw_content);
        if ('' === $snippet) {
            return new WP_Error(
                $code,
                __('Could not parse the AI response: the provider returned an empty reply.', 'codingbunny-database-cleaner')
            );
        }

        $snippet = mb_substr($snippet, 0, 200, 'UTF-8') . (mb_strlen($snippet, 'UTF-8') > 200 ? '…' : '');

        return new WP_Error(
            $code,
            sprintf(
                /* translators: %s: raw text returned by the AI provider */
                __('Could not parse the AI response. The provider replied: "%s"', 'codingbunny-database-cleaner'),
                $snippet
            )
        );
    }

    /**
     * wp_remote_post() wrapper that retries once after a short pause when the
     * request fails transiently: either a network-level failure (cURL timeout,
     * connection reset, DNS hiccup — surfaced by WordPress as a WP_Error with
     * no response code at all) or a provider-side overload/rate-limit status
     * code (429, 500/502/503/529). A single short-lived spike is common with
     * third-party AI APIs and usually clears within a second or two.
     */
    private function pf_http_post_with_retry(string $url, array $args)
    {
        $retryable_codes = [429, 500, 502, 503, 529];

        $response = wp_remote_post($url, $args);

        $is_network_failure = is_wp_error($response);
        $is_overload = !$is_network_failure && in_array((int) wp_remote_retrieve_response_code($response), $retryable_codes, true);

        if ($is_network_failure || $is_overload) {
            usleep(1500000); // 1.5s pause before the single retry attempt.
            $retry = wp_remote_post($url, $args);

            // Use the retry's outcome unless it failed at the network level
            // while the original at least got an HTTP response back — in that
            // case the original (with its provider error body) is more useful.
            if (!is_wp_error($retry) || $is_network_failure) {
                return $retry;
            }
        }

        return $response;
    }

    private function pf_network_error(string $code_id, WP_Error $error): WP_Error
    {
        return new WP_Error(
            $code_id,
            sprintf(
                /* translators: %s: raw connection error message */
                __('Could not reach the AI provider after a retry (%s). This is usually a temporary network or timeout issue — please try again in a moment.', 'codingbunny-database-cleaner'),
                $error->get_error_message()
            )
        );
    }

    private function pf_provider_error(string $code_id, int $http_code, ?array $body): WP_Error
    {
        $raw_message = isset($body['error']['message'])
            ? (string) $body['error']['message']
            : __('The AI provider returned an error.', 'codingbunny-database-cleaner');

        if (in_array($http_code, [429, 500, 502, 503, 529], true)) {
            $message = sprintf(
                /* translators: %s: raw error message from the AI provider */
                __('The AI provider is temporarily overloaded and a retry already failed once. This is usually short-lived — please try again in a moment. (%s)', 'codingbunny-database-cleaner'),
                $raw_message
            );
        } else {
            $message = $raw_message;
        }

        return new WP_Error($code_id, $message);
    }

    private function pf_call_openai(string $prefix, array $catalog, string $api_key, string $model)
    {
        [$system, $user] = $this->pf_build_prompt($prefix, $catalog);

        $response = $this->pf_http_post_with_retry(
            'https://api.openai.com/v1/chat/completions',
            [
                'timeout' => 25,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $api_key,
                ],
                'body' => wp_json_encode([
                    'model' => '' !== $model ? $model : 'gpt-4o-mini',
                    'temperature' => 0,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                ]),
            ]
        );

        if (is_wp_error($response)) {
            return $this->pf_network_error('cbdc_pf_openai_network', $response);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            return $this->pf_provider_error('cbdc_pf_openai_error', $code, $body);
        }

        $content = isset($body['choices'][0]['message']['content']) ? (string) $body['choices'][0]['message']['content'] : '';
        $parsed = $this->pf_parse_ai_json($content);

        if (null === $parsed) {
            return $this->pf_parse_error('cbdc_pf_openai_parse', $content);
        }

        return $parsed;
    }

    private function pf_call_groq(string $prefix, array $catalog, string $api_key, string $model)
    {
        // Groq exposes an OpenAI-compatible Chat Completions endpoint, including
        // JSON Object Mode, so this mirrors pf_call_openai() almost exactly.
        [$system, $user] = $this->pf_build_prompt($prefix, $catalog);

        $response = $this->pf_http_post_with_retry(
            'https://api.groq.com/openai/v1/chat/completions',
            [
                'timeout' => 25,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer ' . $api_key,
                ],
                'body' => wp_json_encode([
                    'model' => '' !== $model ? $model : 'llama-3.1-8b-instant',
                    'temperature' => 0,
                    'response_format' => ['type' => 'json_object'],
                    'messages' => [
                        ['role' => 'system', 'content' => $system],
                        ['role' => 'user', 'content' => $user],
                    ],
                ]),
            ]
        );

        if (is_wp_error($response)) {
            return $this->pf_network_error('cbdc_pf_groq_network', $response);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            return $this->pf_provider_error('cbdc_pf_groq_error', $code, $body);
        }

        $content = isset($body['choices'][0]['message']['content']) ? (string) $body['choices'][0]['message']['content'] : '';
        $parsed = $this->pf_parse_ai_json($content);

        if (null === $parsed) {
            return $this->pf_parse_error('cbdc_pf_groq_parse', $content);
        }

        return $parsed;
    }

    private function pf_call_claude(string $prefix, array $catalog, string $api_key, string $model)
    {
        [$system, $user] = $this->pf_build_prompt($prefix, $catalog);

        $response = $this->pf_http_post_with_retry(
            'https://api.anthropic.com/v1/messages',
            [
                'timeout' => 25,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'x-api-key' => $api_key,
                    'anthropic-version' => '2023-06-01',
                ],
                'body' => wp_json_encode([
                    'model' => '' !== $model ? $model : 'claude-3-5-haiku-latest',
                    'max_tokens' => 300,
                    'system' => $system,
                    'messages' => [
                        ['role' => 'user', 'content' => $user],
                        // Prefilling the assistant turn forces Claude to continue
                        // directly with JSON instead of adding an intro sentence,
                        // since Claude (unlike OpenAI/Gemini) has no dedicated
                        // "JSON mode" to fall back on.
                        ['role' => 'assistant', 'content' => '{'],
                    ],
                ]),
            ]
        );

        if (is_wp_error($response)) {
            return $this->pf_network_error('cbdc_pf_claude_network', $response);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            return $this->pf_provider_error('cbdc_pf_claude_error', $code, $body);
        }

        $content = '';
        if (isset($body['content']) && is_array($body['content'])) {
            foreach ($body['content'] as $block) {
                if (isset($block['type'], $block['text']) && 'text' === $block['type']) {
                    $content .= (string) $block['text'];
                }
            }
        }

        // Claude's continuation doesn't repeat the "{" we prefilled, so add it
        // back before attempting to parse.
        if ('' !== $content && '{' !== substr(ltrim($content), 0, 1)) {
            $content = '{' . $content;
        }

        $parsed = $this->pf_parse_ai_json($content);

        if (null === $parsed) {
            return $this->pf_parse_error('cbdc_pf_claude_parse', $content);
        }

        return $parsed;
    }

    private function pf_call_gemini(string $prefix, array $catalog, string $api_key, string $model)
    {
        [$system, $user] = $this->pf_build_prompt($prefix, $catalog);
        $model = '' !== $model ? $model : 'gemini-2.0-flash';

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($api_key);

        $response = $this->pf_http_post_with_retry(
            $url,
            [
                'timeout' => 25,
                'headers' => [
                    'Content-Type' => 'application/json',
                ],
                'body' => wp_json_encode([
                    'system_instruction' => [
                        'parts' => [['text' => $system]],
                    ],
                    'contents' => [
                        ['role' => 'user', 'parts' => [['text' => $user]]],
                    ],
                    'generationConfig' => [
                        'temperature' => 0,
                        'responseMimeType' => 'application/json',
                    ],
                ]),
            ]
        );

        if (is_wp_error($response)) {
            return $this->pf_network_error('cbdc_pf_gemini_network', $response);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($code >= 400) {
            return $this->pf_provider_error('cbdc_pf_gemini_error', $code, $body);
        }

        $content = isset($body['candidates'][0]['content']['parts'][0]['text'])
            ? (string) $body['candidates'][0]['content']['parts'][0]['text']
            : '';

        $parsed = $this->pf_parse_ai_json($content);

        if (null === $parsed) {
            return $this->pf_parse_error('cbdc_pf_gemini_parse', $content);
        }

        return $parsed;
    }

    public function enqueue_prefix_finder_assets($hook): void
    {
        if (false === strpos((string) $hook, 'cbdc-report-match')) {
            return;
        }

        $js_file = CBDC_PLUGIN_DIR . 'assets/js/cbdc-prefix-finder.js';
        $js_ver = file_exists($js_file) ? filemtime($js_file) : CBDC_PLUGIN_VERSION;

        wp_enqueue_script('cbdc-prefix-finder', CBDC_PLUGIN_URL . 'assets/js/cbdc-prefix-finder.js', [], $js_ver, true);
        wp_localize_script('cbdc-prefix-finder', 'cbdcPrefixFinder', [
            'nonce' => wp_create_nonce('cbdc_pf_action'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'defaultProvider' => (string) get_option(self::CBDC_PF_OPT_PROVIDER, 'openai'),
            'i18n' => [
                'enterPrefix' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner'),
                'noResults' => __('No matching plugin or theme found locally.', 'codingbunny-database-cleaner'),
                'genericError' => __('Something went wrong. Please try again.', 'codingbunny-database-cleaner'),
                'plugin' => __('plugin', 'codingbunny-database-cleaner'),
                'theme' => __('theme', 'codingbunny-database-cleaner'),
                'known' => __('known software', 'codingbunny-database-cleaner'),
                'unknown' => __('unknown software', 'codingbunny-database-cleaner'),
                'installed' => __('Installed', 'codingbunny-database-cleaner'),
                'notInstalled' => __('Not installed', 'codingbunny-database-cleaner'),
                'aiConfidence' => __('AI confidence', 'codingbunny-database-cleaner'),
                'aiAnswerFrom' => __('Answer from', 'codingbunny-database-cleaner'),
                'reportMatch' => __('Report this match', 'codingbunny-database-cleaner'),
                'reportAiGuess' => __('Report this AI guess', 'codingbunny-database-cleaner'),
                /* translators: %s: name of the plugin/theme/software this match refers to */
                'reportMatchFor' => __('Report match: %s', 'codingbunny-database-cleaner'),
                /* translators: %s: name of the plugin/theme/software the AI guessed */
                'reportAiGuessFor' => __('Report AI guess: %s', 'codingbunny-database-cleaner'),
                /* translators: %s: the searched prefix */
                'narrativeIntro' => __('Here is what I found for the prefix "%s":', 'codingbunny-database-cleaner'),
                'narrativeMostLikely' => __('The most likely match is the', 'codingbunny-database-cleaner'),
                'narrativeAlternative' => __('Another possibility is the', 'codingbunny-database-cleaner'),
                'narrativeInstalled' => __('which is currently installed on this site', 'codingbunny-database-cleaner'),
                'narrativeNotInstalled' => __('which does not appear to be installed here', 'codingbunny-database-cleaner'),
                'narrativeWithScore' => __('with a match confidence of', 'codingbunny-database-cleaner'),
                'narrativeAnd' => __('and', 'codingbunny-database-cleaner'),
                'partialScan' => __('The code scan ran out of time before checking every installed plugin and theme, so the real match may be missing from this list. Try again, or check manually if you suspect a specific plugin.', 'codingbunny-database-cleaner'),
            ],
        ]);
    }

    public function render_prefix_finder_panel(): void
    {
        $notice = isset($_GET['cbdc_pf_notice']) ? sanitize_key(wp_unslash($_GET['cbdc_pf_notice'])) : '';

        if ('settings_saved' === $notice) {
            echo '<div class="notice updated is-dismissible"><p>' . esc_html__('AI settings saved.', 'codingbunny-database-cleaner') . '</p></div>';
        }

        echo '<p class="cbdc-pf-intro">'
            . esc_html__('Enter the prefix you want to identify. CodingBunny will scan your installed plugins and themes for a match. If nothing is found locally, you can ask an AI to come up with a plausible guess.', 'codingbunny-database-cleaner')
            . '</p>';

        echo '<div class="cbdc-pf-card">';
        echo '<label class="cbdc-pf-label" for="cbdc-pf-prefix-input">' . esc_html__('Prefix to search for', 'codingbunny-database-cleaner') . '</label>';
        echo '<div class="cbdc-pf-search-row">';
        printf(
            '<input type="text" id="cbdc-pf-prefix-input" class="regular-text" placeholder="%s" />',
            esc_attr__('e.g. wpforms_ or acme_', 'codingbunny-database-cleaner')
        );
        echo '<button type="button" id="cbdc-pf-scan-btn" class="button button-primary">' . esc_html__('Scan installed plugins & themes', 'codingbunny-database-cleaner') . '</button>';
        echo '</div>';

        echo '<div id="cbdc-pf-spinner" class="cbdc-pf-spinner" style="display:none;">' . esc_html__('Scanning…', 'codingbunny-database-cleaner') . '</div>';
        echo '<div id="cbdc-pf-results"></div>';

        echo '<div id="cbdc-pf-ai-block" class="cbdc-pf-ai-block" style="display:none;">';
        echo '<p>' . esc_html__('No strong local match found.', 'codingbunny-database-cleaner') . '</p>';
        echo '<button type="button" id="cbdc-pf-ai-btn" class="button">' . esc_html__('Ask AI for a guess', 'codingbunny-database-cleaner') . '</button>';
        echo '<div id="cbdc-pf-ai-spinner" class="cbdc-pf-spinner" style="display:none;">' . esc_html__('Asking the AI…', 'codingbunny-database-cleaner') . '</div>';
        echo '<div id="cbdc-pf-ai-result"></div>';
        echo '</div>';
        echo '</div>';
    }

    public function render_prefix_finder_settings_panel(): void
    {
        $settings = $this->pf_get_settings();
        $defs = $this->pf_provider_defs();

        echo '<h2>' . esc_html__('AI Settings', 'codingbunny-database-cleaner') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="cbdc-pf-card">';
        echo '<input type="hidden" name="action" value="cbdc_pf_save_settings" />';
        wp_nonce_field('cbdc_pf_save_settings');

        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="cbdc-pf-provider">' . esc_html__('Preferred AI provider', 'codingbunny-database-cleaner') . '</label></th><td>';
        echo '<select name="cbdc_pf_provider" id="cbdc-pf-provider">';
        foreach ($defs as $id => $def) {
            printf('<option value="%s"%s>%s</option>', esc_attr($id), selected($settings['provider'], $id, false), esc_html($def['label']));
        }
        echo '</select></td></tr>';
        echo '</tbody></table>';

        foreach ($defs as $id => $def) {
            $provider_settings = $settings['providers'][$id];
            $hidden = $settings['provider'] !== $id;

            printf(
                '<div class="cbdc-pf-provider-fields" data-provider="%s" style="%s">',
                esc_attr($id),
                $hidden ? 'display:none;' : ''
            );
            echo '<table class="form-table" role="presentation"><tbody>';

            if (in_array('key', $def['fields'], true)) {
                printf(
                    '<tr><th scope="row"><label for="cbdc-pf-%1$s-key">%2$s %3$s</label></th><td>',
                    esc_attr($id),
                    esc_html($def['label']),
                    esc_html__('API key', 'codingbunny-database-cleaner')
                );
                printf(
                    '<input type="password" id="cbdc-pf-%1$s-key" name="cbdc_pf_%1$s_key" class="regular-text" autocomplete="off" placeholder="%2$s" value="%3$s" />',
                    esc_attr($id),
                    esc_attr($def['key_placeholder']),
                    esc_attr($provider_settings['key'] ? '********' : '')
                );
                echo '<p class="description">' . esc_html__('Leave the masked value untouched to keep the current key.', 'codingbunny-database-cleaner') . '</p>';
                echo '</td></tr>';
            }

            if (in_array('model', $def['fields'], true)) {
                printf(
                    '<tr><th scope="row"><label for="cbdc-pf-%1$s-model">%2$s %3$s</label></th><td>',
                    esc_attr($id),
                    esc_html($def['label']),
                    esc_html__('model', 'codingbunny-database-cleaner')
                );
                printf(
                    '<input type="text" id="cbdc-pf-%1$s-model" name="cbdc_pf_%1$s_model" class="regular-text" placeholder="%2$s" value="%3$s" />',
                    esc_attr($id),
                    esc_attr($def['default_model']),
                    esc_attr($provider_settings['model'])
                );
                echo '</td></tr>';
            }

            echo '</tbody></table>';
            echo '</div>';
        }

        submit_button(__('Save AI settings', 'codingbunny-database-cleaner'));
        echo '</form>';
    }
}