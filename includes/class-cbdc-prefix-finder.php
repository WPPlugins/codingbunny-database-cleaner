<?php
if (!defined('ABSPATH')) {
	exit();
}

trait CBDC_Admin_PrefixFinder {

	public function register_prefix_finder_hooks(): void {
		add_action('wp_ajax_cbdc_pf_scan', [$this, 'ajax_pf_scan']);
		add_action('wp_ajax_cbdc_pf_deep_scan', [$this, 'ajax_pf_deep_scan']);
	}

	private function pf_collect_targets(): array {
		$targets = [];

		cbdc_load_get_plugins();

		if (function_exists('get_plugins')) {
			foreach (get_plugins() as $path => $data) {
				$slug     = cbdc_normalize_path_slug($path);
				$dir_part = dirname($path);
				$target   = [
					'type'        => 'plugin',
					'name'        => isset($data['Name']) ? html_entity_decode((string) $data['Name'], ENT_QUOTES, 'UTF-8') : $slug,
					'slug'        => $slug,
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
				$slug      = sanitize_title(str_replace('.php', '', basename((string) $file)));
				$targets[] = [
					'type'        => 'plugin',
					'name'        => isset($data['Name']) && '' !== $data['Name'] ? html_entity_decode((string) $data['Name'], ENT_QUOTES, 'UTF-8') : $slug,
					'slug'        => $slug,
					'text_domain' => isset($data['TextDomain']) ? (string) $data['TextDomain'] : '',
					'file'        => defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR . '/' . ltrim((string) $file, '/') : '',
				];
			}
		}

		if (function_exists('wp_get_themes')) {
			foreach (wp_get_themes() as $stylesheet => $theme) {
				$targets[] = [
					'type'        => 'theme',
					'name'        => html_entity_decode((string) $theme->get('Name'), ENT_QUOTES, 'UTF-8'),
					'slug'        => (string) $stylesheet,
					'text_domain' => (string) $theme->get('TextDomain'),
					'dir'         => (string) $theme->get_stylesheet_directory(),
				];
			}
		}

		$seen   = [];
		$unique = [];

		foreach ($targets as $target) {
			$key = $target['type'] . '|' . mb_strtolower($target['slug'], 'UTF-8');
			if (isset($seen[$key])) {
				continue;
			}

			$seen[$key] = true;
			$unique[]   = $target;
		}

		return $unique;
	}

	private function pf_tokenize(string $str): array {
		$str   = mb_strtolower($str, 'UTF-8');
		$str   = (string) preg_replace('/[^a-z0-9]+/u', ' ', $str);
		$parts = array_filter(
			explode(' ', trim($str)),
			static function ($token) {
				return mb_strlen($token, 'UTF-8') >= 2;
			}
		);

		return array_values(array_unique($parts));
	}

	private function pf_similarity_score(string $prefix, string $slug, string $name, string $text_domain = ''): float {
		$prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');

		if (mb_strlen($prefix_bare, 'UTF-8') < 2) {
			return 0.0;
		}

		$slug_lc         = mb_strtolower(trim($slug), 'UTF-8');
		$name_slug_lc    = sanitize_title($name);
		$text_domain_lc  = mb_strtolower(trim($text_domain), 'UTF-8');

		$slug_collapsed        = str_replace(['-', '_'], '', $slug_lc);
		$name_slug_collapsed   = str_replace(['-', '_'], '', $name_slug_lc);
		$text_domain_collapsed = str_replace(['-', '_'], '', $text_domain_lc);
		$prefix_collapsed      = str_replace(['-', '_'], '', $prefix_bare);

		$targets = array_values(array_unique(array_filter([
			$slug_lc,
			$name_slug_lc,
			$text_domain_lc,
			$slug_collapsed,
			$name_slug_collapsed,
			$text_domain_collapsed,
		])));

		if (empty($targets)) {
			return 0.0;
		}

		$prefix_tokens = $this->pf_tokenize($prefix_bare);
		$best          = 0.0;
		$name_tokens   = $this->pf_tokenize($name);

		if (count($name_tokens) >= 2) {
			$initials = '';
			foreach ($name_tokens as $token) {
				$initials .= mb_substr($token, 0, 1, 'UTF-8');
			}

			if ($initials === $prefix_bare || $initials === $prefix_collapsed) {
				$best = max($best, 90.0);
			} elseif ('' !== $initials && 0 === mb_strpos($initials, $prefix_bare, 0, 'UTF-8') && mb_strlen($prefix_bare, 'UTF-8') >= 2) {
				$ratio = mb_strlen($prefix_bare, 'UTF-8') / mb_strlen($initials, 'UTF-8');
				$best  = max($best, 60.0 + (25.0 * $ratio));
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
			$shorter    = min($len_prefix, $len_target);
			$longer     = max($len_prefix, $len_target);

			if (0 === mb_strpos($target, $prefix_bare, 0, 'UTF-8') || 0 === mb_strpos($prefix_bare, $target, 0, 'UTF-8')) {
				$ratio = $longer > 0 ? $shorter / $longer : 0;
				if ($ratio >= 0.4) {
					$best = max($best, 65.0 + (30.0 * $ratio));
				}
			}

			$target_tokens = $this->pf_tokenize($target);
			if (!empty($prefix_tokens) && !empty($target_tokens)) {
				$intersection = array_intersect($prefix_tokens, $target_tokens);
				$union        = array_unique(array_merge($prefix_tokens, $target_tokens));
				if (!empty($union) && !empty($intersection)) {
					$jaccard = count($intersection) / count($union);
					$best    = max($best, 15.0 + (75.0 * $jaccard));
				}
			}

			if ($longer > 0 && abs($len_prefix - $len_target) <= max(3, (int) round($longer * 0.5))) {
				$distance   = levenshtein(substr($prefix_bare, 0, 255), substr($target, 0, 255));
				$similarity = (1 - ($distance / $longer)) * 100;
				if ($similarity > 0) {
					$best = max($best, $similarity * 0.75);
				}
			}
		}

		return round(min(100.0, $best), 1);
	}

	private function pf_curated_matches(string $prefix): array {
		if (!function_exists('cbdc_get_recognition_patterns') || !function_exists('cbdc_pattern_match_score')) {
			return [];
		}

		$prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');
		if ('' === $prefix_bare) {
			return [];
		}

		$needle_with_us = $prefix_bare . '_';
		$patterns       = cbdc_get_recognition_patterns();
		$matches        = [];

		foreach ($patterns as $pattern => $label) {
			$res_with_us = cbdc_pattern_match_score((string) $pattern, $needle_with_us, $needle_with_us);
			$res_bare    = cbdc_pattern_match_score((string) $pattern, $prefix_bare, $prefix_bare);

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
				$is_plain    = '' !== $pattern_str
					&& !in_array($pattern_str[0], ['=', '^'], true)
					&& '$' !== substr($pattern_str, -1)
					&& false === strpos($pattern_str, '*');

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

			$base_by_tier = [4 => 97.0, 3 => 88.0, 2 => 80.0, 1 => 62.0, 0 => 45.0];
			$score        = $base_by_tier[$result['score']] ?? 55.0;
			$prefix_len   = mb_strlen($prefix_bare, 'UTF-8');
			$len_ratio    = $prefix_len > 0 ? min(1, $result['len'] / ($prefix_len + 1)) : 0;
			$score        = min(100.0, $score + ($len_ratio * 3));

			$labels = is_array($label) ? $label : [$label];
			foreach ($labels as $name_label) {
				$name = function_exists('cbdc_normalize_origin_label') ? cbdc_normalize_origin_label($name_label) : trim((string) $name_label);
				if ('' === $name) {
					continue;
				}

				$installed = function_exists('cbdc_is_origin_installed') ? cbdc_is_origin_installed($name, ['origins' => $labels]) : false;
				$matches[] = [
					'type'      => 'known',
					'name'      => $name,
					'slug'      => (string) $pattern,
					'score'     => round($score, 1),
					'installed' => (bool) $installed,
				];
			}
		}

		return $matches;
	}

	private function pf_file_contains(string $file, string $needle): bool {
		$handle = @fopen($file, 'rb');
		if (!$handle) {
			return false;
		}

		$needle_len = strlen($needle);
		$tail       = '';
		$found      = false;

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

	private function pf_scan_path_for_prefix(string $path, string $needle, float $deadline, array $exclude_dirs = []): ?string {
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

		$exclude_dirs_norm = array_values(array_filter(array_map(static function ($dir) {
			return rtrim(str_replace('\\', '/', (string) $dir), '/');
		}, $exclude_dirs)));

		try {
			$dir_iterator = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS);
			$filter       = new RecursiveCallbackFilterIterator(
				$dir_iterator,
				static function ($current) use ($skip_dirs, $exclude_dirs_norm) {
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
				}
			);
			$iterator = new RecursiveIteratorIterator($filter);
		} catch (\Exception $exception) {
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

	private function pf_relative_path(string $path): string {
		$path    = str_replace('\\', '/', $path);
		$abspath = str_replace('\\', '/', (string) ABSPATH);

		if (0 === strpos($path, $abspath)) {
			return substr($path, strlen($abspath));
		}

		return basename($path);
	}

	private function pf_code_scan_chunk(string $prefix, array $targets, array $skip_names, int $offset, float $budget = 12.0): array {
		$prefix_bare = rtrim(mb_strtolower(trim($prefix), 'UTF-8'), '_-');
		$total       = count($targets);

		if (mb_strlen($prefix_bare, 'UTF-8') < 3) {
			return [
				'matches'     => [],
				'next_offset' => $total,
				'done'        => true,
				'total'       => $total,
			];
		}

		$needle = $prefix_bare . '_';

		if (function_exists('set_time_limit')) {
			@set_time_limit((int) ceil($budget) + 15);
		}

		usort($targets, function ($a, $b) use ($prefix_bare) {
			$score_a = $this->pf_similarity_score($prefix_bare, $a['slug'], $a['name'], $a['text_domain'] ?? '');
			$score_b = $this->pf_similarity_score($prefix_bare, $b['slug'], $b['name'], $b['text_domain'] ?? '');

			return $score_b <=> $score_a;
		});

		$cbdc_dir          = defined('CBDC_PLUGIN_DIR') ? rtrim(str_replace('\\', '/', CBDC_PLUGIN_DIR), '/') : '';
		$cbdc_patterns_dir = '' !== $cbdc_dir ? $cbdc_dir . '/includes/patterns' : '';

		$deadline = microtime(true) + $budget;
		$matches  = [];
		$i        = max(0, $offset);

		while ($i < $total) {
			if (microtime(true) > $deadline) {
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
				$matches[] = [
					'type'      => $target['type'],
					'name'      => $target['name'],
					'slug'      => $target['slug'],
					'score'     => 96.0,
					'installed' => true,
					'evidence'  => $this->pf_relative_path($found_in),
				];

				break;
			}
		}

		return [
			'matches'     => $matches,
			'next_offset' => $i,
			'done'        => $i >= $total || !empty($matches),
			'total'       => $total,
		];
	}

	private function pf_is_installed(array $targets, string $slug, string $name): bool {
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

	private function pf_search_wporg(string $prefix, array $targets = []): array|WP_Error {
		$prefix_clean  = rtrim(trim($prefix), '_-');
		$prefix_hyphen = str_replace('_', '-', $prefix_clean);

		$slug_candidates = array_values(array_unique([$prefix_clean, $prefix_hyphen]));

		foreach ($slug_candidates as $slug) {
			$result = $this->pf_wporg_lookup_by_slug($slug, $prefix_clean, $targets);
			if (!is_wp_error($result)) {
				return $result;
			}
		}

		$best       = null;
		$best_score = 0.0;

		foreach (['plugin', 'theme'] as $type) {
			foreach ($slug_candidates as $query) {
				$result = $this->pf_wporg_search_single($query, $type, $prefix_clean, $targets);

				if (is_wp_error($result)) {
					continue;
				}

				if (!empty($result) && $result['confidence'] > $best_score) {
					$best       = $result;
					$best_score = $result['confidence'];
				}
			}
		}

		if (null !== $best) {
			return $best;
		}

		return new WP_Error(
			'cbdc_pf_wporg_no_match',
			__('No match found on WordPress.org.', 'codingbunny-database-cleaner')
		);
	}

	private function pf_wporg_lookup_by_slug(string $slug, string $prefix_clean, array $targets = []): array|WP_Error {
		$url = add_query_arg(
			[
				'action'                => 'plugin_information',
				'request[slug]'         => $slug,
				'request[fields][name]' => 1,
				'request[fields][slug]' => 1,
			],
			'https://api.wordpress.org/plugins/info/1.2/'
		);

		$response = wp_remote_get($url, ['timeout' => 10]);

		if (is_wp_error($response)) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code >= 400) {
			return new WP_Error('cbdc_pf_wporg_slug_http', 'HTTP ' . $code);
		}

		$body = json_decode((string) wp_remote_retrieve_body($response), true);

		if (!is_array($body) || empty($body['name']) || empty($body['slug'])) {
			return new WP_Error('cbdc_pf_wporg_slug_not_found', 'Slug not found.');
		}

		$item_name = html_entity_decode(sanitize_text_field((string) $body['name']), ENT_QUOTES, 'UTF-8');
		$item_slug = sanitize_text_field((string) $body['slug']);
		$score     = $this->pf_similarity_score($prefix_clean, $item_slug, $item_name);

		return [
			'name'        => $item_name,
			'slug'        => $item_slug,
			'origin_type' => 'plugin',
			'confidence'  => min(100.0, round(max($score, 85.0), 1)),
			'reasoning'   => sprintf(
				/* translators: %s: plugin slug found on WordPress.org */
				__('Direct slug match on WordPress.org plugins: "%s".', 'codingbunny-database-cleaner'),
				$item_slug
			),
			'source'    => 'web',
			'installed' => $this->pf_is_installed($targets, $item_slug, $item_name),
		];
	}

	private function pf_wporg_search_single(string $query, string $type, string $prefix_clean, array $targets = []): array|WP_Error {
		if ('plugin' === $type) {
			$url = add_query_arg(
				[
					'action'                             => 'query_plugins',
					'request[search]'                    => $query,
					'request[per_page]'                  => 5,
					'request[fields][slug]'              => 1,
					'request[fields][name]'              => 1,
					'request[fields][short_description]' => 0,
					'request[fields][sections]'          => 0,
					'request[fields][tags]'              => 0,
				],
				'https://api.wordpress.org/plugins/info/1.2/'
			);
		} else {
			$url = add_query_arg(
				[
					'action'                => 'query_themes',
					'request[search]'       => $query,
					'request[per_page]'     => 5,
					'request[fields][slug]' => 1,
					'request[fields][name]' => 1,
				],
				'https://api.wordpress.org/themes/info/1.2/'
			);
		}

		$response = wp_remote_get($url, ['timeout' => 10]);

		if (is_wp_error($response)) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code($response);
		if ($code >= 400) {
			return new WP_Error(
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
			return new WP_Error(
				'cbdc_pf_wporg_empty',
				__('No results from WordPress.org.', 'codingbunny-database-cleaner')
			);
		}

		$best       = null;
		$best_score = 0.0;

		foreach ($items as $item) {
			$item_slug = isset($item['slug']) ? (string) $item['slug'] : '';
			$item_name = isset($item['name']) ? html_entity_decode(sanitize_text_field((string) $item['name']), ENT_QUOTES, 'UTF-8') : '';

			if ('' === $item_slug || '' === $item_name) {
				continue;
			}

			$score = $this->pf_similarity_score($prefix_clean, $item_slug, $item_name);

			if ($score > $best_score) {
				$best_score = $score;
				$best       = [
					'name'        => $item_name,
					'slug'        => $item_slug,
					'origin_type' => $type,
					'confidence'  => min(100.0, round($score, 1)),
					'reasoning'   => sprintf(
						/* translators: 1: plugin or theme slug, 2: source label e.g. "WordPress.org plugins" */
						__('Found on %2$s as "%1$s".', 'codingbunny-database-cleaner'),
						$item_slug,
						'plugin' === $type
							? __('WordPress.org plugins', 'codingbunny-database-cleaner')
							: __('WordPress.org themes', 'codingbunny-database-cleaner')
					),
					'source'    => 'web',
					'installed' => $this->pf_is_installed($targets, $item_slug, $item_name),
				];
			}
		}

		if (null === $best || $best_score < 30.0) {
			return new WP_Error(
				'cbdc_pf_wporg_low_score',
				__('No sufficiently similar result found on WordPress.org.', 'codingbunny-database-cleaner')
			);
		}

		return $best;
	}

	public function ajax_pf_scan(): void {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
		}

		check_ajax_referer('cbdc_pf_action', 'nonce');

		$prefix = isset($_POST['prefix']) ? trim(sanitize_text_field(wp_unslash($_POST['prefix']))) : '';

		if ('' === $prefix) {
			wp_send_json_error(['message' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner')]);
		}

		$merged = [];
		foreach ($this->pf_curated_matches($prefix) as $row) {
			$this->pf_merge_row($merged, $row);
		}

		$result = $this->pf_best_match($merged);

		wp_send_json_success([
			'prefix'       => $prefix,
			'result'       => $result,
			'strong_match' => null !== $result && $result['score'] >= 75.0,
			'stage'        => 'pattern',
		]);
	}

	public function ajax_pf_deep_scan(): void {
		if (!current_user_can('manage_options')) {
			wp_send_json_error(['message' => __('Access denied.', 'codingbunny-database-cleaner')], 403);
		}

		check_ajax_referer('cbdc_pf_action', 'nonce');

		if (function_exists('set_time_limit')) {
			@set_time_limit(30);
		}

		$prefix = isset($_POST['prefix']) ? trim(sanitize_text_field(wp_unslash($_POST['prefix']))) : '';
		$offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0;

		if ('' === $prefix) {
			wp_send_json_error(['message' => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner')]);
		}

		$targets = $this->pf_collect_targets();

		$merged = [];
		foreach ($this->pf_curated_matches($prefix) as $row) {
			$this->pf_merge_row($merged, $row);
		}

		$chunk = $this->pf_code_scan_chunk($prefix, $targets, array_keys($merged), $offset);
		foreach ($chunk['matches'] as $row) {
			$this->pf_merge_row($merged, $row);
		}

		$result = $this->pf_best_match($merged);

		if (null !== $result && $result['score'] >= 75.0) {
			wp_send_json_success([
				'prefix'       => $prefix,
				'result'       => $result,
				'strong_match' => true,
				'finished'     => true,
				'stage'        => 'code',
			]);
		}

		if (!$chunk['done']) {
			wp_send_json_success([
				'prefix'      => $prefix,
				'finished'    => false,
				'next_offset' => $chunk['next_offset'],
				'total'       => $chunk['total'],
				'stage'       => 'code',
			]);
		}

		$web_result = $this->pf_search_wporg($prefix, $targets);
		if (!is_wp_error($web_result)) {
			$this->pf_merge_row($merged, [
				'type'      => $web_result['origin_type'],
				'name'      => $web_result['name'],
				'slug'      => $web_result['slug'] ?? sanitize_title($web_result['name']),
				'score'     => $web_result['confidence'],
				'installed' => $web_result['installed'],
				'source'    => 'web',
			]);
			$result = $this->pf_best_match($merged);
		}

		wp_send_json_success([
			'prefix'       => $prefix,
			'result'       => $result,
			'strong_match' => null !== $result && $result['score'] >= 75.0,
			'finished'     => true,
			'stage'        => 'web',
		]);
	}

	private function pf_merge_row(array &$merged, array $row): void {
		$key = mb_strtolower($row['name'], 'UTF-8');
		if (!isset($merged[$key]) || $row['score'] > $merged[$key]['score']) {
			$merged[$key] = $row;
		} elseif (!empty($row['installed']) && empty($merged[$key]['installed'])) {
			$merged[$key]['installed'] = true;
		}
	}

	private function pf_best_match(array $merged): ?array {
		$results = array_values($merged);

		if (empty($results)) {
			return null;
		}

		usort($results, static function ($a, $b) {
			return $b['score'] <=> $a['score'];
		});

		return $results[0];
	}

	public function enqueue_prefix_finder_assets($hook): void {
		if (false === strpos((string) $hook, 'cbdc-report-match')) {
			return;
		}

		$js_file = CBDC_PLUGIN_DIR . 'assets/js/cbdc-prefix-finder.js';
		$js_ver  = file_exists($js_file) ? filemtime($js_file) : CBDC_PLUGIN_VERSION;

		wp_enqueue_script('cbdc-prefix-finder', CBDC_PLUGIN_URL . 'assets/js/cbdc-prefix-finder.js', [], $js_ver, true);
		wp_localize_script(
			'cbdc-prefix-finder',
			'cbdcPrefixFinder',
			[
				'nonce'   => wp_create_nonce('cbdc_pf_action'),
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'i18n'    => [
					'enterPrefix'           => __('Please enter a prefix to search for.', 'codingbunny-database-cleaner'),
					'noResults'             => __('No matching plugin or theme found, even after checking the source code and the WordPress.org repository.', 'codingbunny-database-cleaner'),
					'genericError'          => __('Something went wrong. Please try again.', 'codingbunny-database-cleaner'),
					'plugin'                => __('plugin', 'codingbunny-database-cleaner'),
					'theme'                 => __('theme', 'codingbunny-database-cleaner'),
					'known'                 => __('known plugin/theme', 'codingbunny-database-cleaner'),
					'unknown'               => __('unknown plugin/theme', 'codingbunny-database-cleaner'),
					'installed'             => __('Installed', 'codingbunny-database-cleaner'),
					'notInstalled'          => __('Not installed', 'codingbunny-database-cleaner'),
					'stepPattern'           => __('Checking known file patterns…', 'codingbunny-database-cleaner'),
					'stepCode'              => __('Scanning plugin/theme source code…', 'codingbunny-database-cleaner'),
					'stepWeb'               => __('Searching the WordPress.org repository…', 'codingbunny-database-cleaner'),
					'reportMatch'           => __('Report this match', 'codingbunny-database-cleaner'),
					/* translators: %s: name of the plugin/theme/software this match refers to */
					'reportMatchFor'        => __('Report match: %s', 'codingbunny-database-cleaner'),
					/* translators: %s: the searched prefix */
					'narrativeIntro'        => __('Here is what I found for the prefix "%s":', 'codingbunny-database-cleaner'),
					'narrativeMatch'        => __('The most accurate match is the', 'codingbunny-database-cleaner'),
					'narrativeInstalled'    => __('which is currently installed on this site', 'codingbunny-database-cleaner'),
					'narrativeNotInstalled' => __('which does not appear to be installed here', 'codingbunny-database-cleaner'),
					'narrativeWithScore'    => __('with a match confidence of', 'codingbunny-database-cleaner'),
					'partialScan'           => __('The code scan ran out of time before checking every installed plugin and theme, so a more accurate match may still exist.', 'codingbunny-database-cleaner'),
					/* translators: 1: searched prefix, 2: plugin/theme type label, 3: matched name, 4: match score, 5: installed status text */
					'reportNotesTemplate'   => __('Prefix "%1$s" matched %2$s "%3$s" with %4$s%% confidence (%5$s).', 'codingbunny-database-cleaner'),
					'reportInstalledText'    => __('installed on this site', 'codingbunny-database-cleaner'),
					'reportNotInstalledText' => __('not installed on this site', 'codingbunny-database-cleaner'),
				],
			]
		);
	}

	public function render_prefix_finder_panel(): void {
		echo '<p class="cbdc-pf-intro">' . esc_html__('The scan will identify which plugins or themes the entered prefix is associated with. Prefix Scanner performs both a local scan and a secure remote scan, using the official WordPress APIs to query the WordPress repository.', 'codingbunny-database-cleaner') . '</p>';
		echo '<div class="cbdc-pf-card">';
		echo '<label class="cbdc-pf-label" for="cbdc-pf-prefix-input">' . esc_html__('Prefix to scan', 'codingbunny-database-cleaner') . '</label>';
		echo '<div class="cbdc-pf-search-row">';
		printf(
			'<input type="text" id="cbdc-pf-prefix-input" class="regular-text" placeholder="%s" />',
			esc_attr__('e.g. wpforms_', 'codingbunny-database-cleaner')
		);
		echo '<button type="button" id="cbdc-pf-scan-btn" class="button button-primary">' . esc_html__('Start scan', 'codingbunny-database-cleaner') . '</button>';
		echo '</div>';
		echo '<div id="cbdc-pf-progress" class="cbdc-pf-progress" style="display:none;">';
		echo '<div class="cbdc-pf-progress__bar"><div class="cbdc-pf-progress__fill"></div></div>';
		echo '<p id="cbdc-pf-progress-label" class="cbdc-pf-progress__label"></p>';
		echo '</div>';
		echo '<div id="cbdc-pf-results"></div>';
		echo '</div>';
	}
}