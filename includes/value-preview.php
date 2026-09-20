<?php
if (!defined('ABSPATH')) {
    exit();
}

defined('CBDC_PREVIEW_MAX_BYTES') || define('CBDC_PREVIEW_MAX_BYTES', 262144);
defined('CBDC_PREVIEW_MASK') || define('CBDC_PREVIEW_MASK', '••••••••');

add_action('wp_ajax_cbdc_preview_value', 'cbdc_ajax_preview_value');

function cbdc_preview_relative_path($path)
{
    $path = (string) $path;

    if ('' === $path) {
        return '';
    }

    $path = wp_normalize_path($path);
    $root = defined('ABSPATH') ? wp_normalize_path(ABSPATH) : '';

    if ('' !== $root && 0 === strpos($path, $root)) {
        return substr($path, strlen($root));
    }

    return basename($path);
}

function cbdc_callable_to_string($callable): string
{
    if ($callable instanceof Closure) {
        try {
            $ref = new ReflectionFunction($callable);
            $file = cbdc_preview_relative_path($ref->getFileName());
            $line = $ref->getStartLine();
        } catch (ReflectionException $e) {
            return 'Closure';
        }

        return 'Closure in ' . ('' !== $file ? $file : 'unknown') . ':' . $line;
    }

    if (is_string($callable)) {
        $file = '';
        $line = 0;

        try {
            $ref = new ReflectionFunction($callable);
            $file = cbdc_preview_relative_path($ref->getFileName());
            $line = $ref->getStartLine();
        } catch (ReflectionException $e) {
            $file = '';
        }

        $label = $callable . '()';

        if ('' !== $file) {
            $label .= "\nDefined in: " . $file . ':' . $line;
        }

        return $label;
    }

    if (is_array($callable) && 2 === count($callable)) {
        $class_or_obj = $callable[0];
        $method = (string) $callable[1];

        $class = is_object($class_or_obj) ? get_class($class_or_obj) : (string) $class_or_obj;
        $label = $class . (is_object($class_or_obj) ? '->' : '::') . $method . '()';

        try {
            $ref = new ReflectionMethod($class, $method);
            $file = cbdc_preview_relative_path($ref->getFileName());
            $line = $ref->getStartLine();

            if ('' !== $file) {
                $label .= "\nDefined in: " . $file . ':' . $line;
            }
        } catch (ReflectionException $e) {
            $label .= '';
        }

        return $label;
    }

    if (is_object($callable) && method_exists($callable, '__invoke')) {
        $class = get_class($callable);
        $label = $class . '->__invoke()';

        try {
            $ref = new ReflectionMethod($class, '__invoke');
            $file = cbdc_preview_relative_path($ref->getFileName());
            $line = $ref->getStartLine();

            if ('' !== $file) {
                $label .= "\nDefined in: " . $file . ':' . $line;
            }
        } catch (ReflectionException $e) {
            $label .= '';
        }

        return $label;
    }

    return 'unknown';
}

function cbdc_resolve_cron_callbacks(string $hook): array
{
    global $wp_filter;

    if (empty($wp_filter[$hook]) || !isset($wp_filter[$hook]->callbacks)) {
        return [];
    }

    $callbacks = [];

    foreach ($wp_filter[$hook]->callbacks as $priority => $handlers) {
        if (!is_array($handlers)) {
            continue;
        }

        foreach ($handlers as $handler) {
            if (!is_array($handler) || !isset($handler['function'])) {
                continue;
            }

            $callbacks[] = [
                'priority' => (int) $priority,
                'callback' => cbdc_callable_to_string($handler['function']),
                'accepted_args' => isset($handler['accepted_args']) ? (int) $handler['accepted_args'] : 1,
            ];
        }
    }

    usort($callbacks, static function ($a, $b) {
        return $a['priority'] <=> $b['priority'];
    });

    return $callbacks;
}

function cbdc_preview_sensitive_patterns(): array
{
    $defaults = [
        'pass',
        'pwd',
        'secret',
        'token',
        'api_key',
        'apikey',
        'private_key',
        'client_secret',
        'auth_key',
        'auth_salt',
        'nonce_key',
        'nonce_salt',
        'salt',
        'credential',
        'license_key',
        'access_key',
        'session_tokens',
        'user_activation_key',
    ];

    return array_map('strval', (array) apply_filters('cbdc_preview_sensitive_patterns', $defaults));
}

function cbdc_preview_is_sensitive_key($key): bool
{
    $key = strtolower((string) $key);

    if ('' === $key) {
        return false;
    }

    foreach (cbdc_preview_sensitive_patterns() as $needle) {
        if ('' !== $needle && false !== strpos($key, strtolower($needle))) {
            return (bool) apply_filters('cbdc_preview_is_sensitive_key', true, $key);
        }
    }

    return (bool) apply_filters('cbdc_preview_is_sensitive_key', false, $key);
}

function cbdc_preview_mask_enabled(): bool
{
    return (bool) apply_filters('cbdc_preview_mask_sensitive', true);
}

function cbdc_preview_mask_value($value)
{
    if (is_array($value)) {
        $masked = [];

        foreach ($value as $k => $v) {
            $masked[$k] = cbdc_preview_is_sensitive_key($k) ? CBDC_PREVIEW_MASK : cbdc_preview_mask_value($v);
        }

        return $masked;
    }

    return $value;
}

function cbdc_preview_safe_unserialize($value)
{
    if (!is_string($value) || '' === $value) {
        return false;
    }

    if (function_exists('is_serialized') && !is_serialized($value)) {
        return false;
    }

    $result = @unserialize($value, ['allowed_classes' => false]); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

    return $result;
}

function cbdc_preview_maybe_unserialize($value)
{
    $unserialized = cbdc_preview_safe_unserialize($value);

    if (false !== $unserialized || 'b:0;' === $value) {
        return $unserialized;
    }

    return $value;
}

function cbdc_preview_max_bytes(): int
{
    $max = (int) apply_filters('cbdc_preview_max_bytes', CBDC_PREVIEW_MAX_BYTES);

    return $max > 0 ? $max : CBDC_PREVIEW_MAX_BYTES;
}

function cbdc_preview_truncate(string $text): string
{
    $max = cbdc_preview_max_bytes();

    if (strlen($text) <= $max) {
        return $text;
    }

    $cut = function_exists('mb_strcut') ? mb_strcut($text, 0, $max, 'UTF-8') : substr($text, 0, $max);

    return $cut . "\n\n" . sprintf(
        /* translators: %s: Size in bytes */
        __('… truncated, the stored value is larger than %s bytes.', 'codingbunny-database-cleaner'),
        number_format_i18n($max)
    );
}

function cbdc_preview_site_is_allowed($site_id): bool
{
    $site_id = absint($site_id);

    if (!is_multisite()) {
        return $site_id === (int) get_current_blog_id() || $site_id <= 0;
    }

    if ($site_id <= 0 || $site_id === (int) get_current_blog_id()) {
        return true;
    }

    if (!current_user_can('manage_network')) {
        return false;
    }

    return (bool) get_blog_details($site_id, false);
}

function cbdc_ajax_preview_value(): void
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Access denied', 'codingbunny-database-cleaner')], 403);
    }

    check_ajax_referer('cbdc_preview_value', 'nonce');

    $entity = isset($_POST['entity']) ? sanitize_key(wp_unslash($_POST['entity'])) : '';
    $key = isset($_POST['key']) ? sanitize_text_field(wp_unslash($_POST['key'])) : '';
    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    $site_id = isset($_POST['site_id']) ? absint(wp_unslash($_POST['site_id'])) : (int) get_current_blog_id();

    if ('' === $entity || '' === $key) {
        wp_send_json_error(['message' => __('Missing parameters', 'codingbunny-database-cleaner')], 400);
    }

    if (!cbdc_preview_site_is_allowed($site_id)) {
        wp_send_json_error(['message' => __('You do not have permission to read data from that site.', 'codingbunny-database-cleaner')], 403);
    }

    $switched = false;

    if (is_multisite() && $site_id > 0 && $site_id !== (int) get_current_blog_id()) {
        switch_to_blog($site_id);
        $switched = true;
    }

    try {
        $value = cbdc_preview_resolve_value($entity, $key, $id);
    } finally {
        if ($switched) {
            restore_current_blog();
        }
    }

    if (false === $value) {
        wp_send_json_error(['message' => __('Value not found', 'codingbunny-database-cleaner')], 404);
    }

    $masked = cbdc_preview_mask_enabled() && cbdc_preview_is_sensitive_key($key);

    if ($masked) {
        $value = CBDC_PREVIEW_MASK;
    } elseif (cbdc_preview_mask_enabled()) {
        $value = cbdc_preview_mask_value($value);
    }

    wp_send_json_success([
        'entity' => $entity,
        'key' => $key,
        'id' => $id,
        'type' => gettype($value),
        'value' => cbdc_preview_truncate(cbdc_preview_format_value($value)),
        'raw' => is_scalar($value) ? cbdc_preview_truncate((string) $value) : null,
        'masked' => $masked ? 1 : 0,
    ]);
}

function cbdc_preview_read_transient_row(string $option_name)
{
    global $wpdb;

    $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s', $option_name)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

    return null === $raw ? false : cbdc_preview_maybe_unserialize($raw);
}

function cbdc_preview_read_site_transient_row(string $meta_key)
{
    global $wpdb;

    if (is_multisite()) {
        $raw = $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM ' . $wpdb->sitemeta . ' WHERE meta_key = %s AND site_id = %d', $meta_key, get_current_network_id())); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    } else {
        $raw = $wpdb->get_var($wpdb->prepare('SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s', $meta_key)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    return null === $raw ? false : cbdc_preview_maybe_unserialize($raw);
}

function cbdc_preview_resolve_value(string $entity, string $key, int $id)
{
    global $wpdb;

    switch ($entity) {
        case 'as_args':
            if ($id < 1 || !function_exists('cbdc_as_get_table')) {
                return false;
            }

            $table = cbdc_as_get_table();
            $raw = $wpdb->get_var($wpdb->prepare('SELECT args FROM ' . $table . ' WHERE action_id = %d', $id)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            if (null === $raw) {
                return false;
            }

            if ('' === $raw || '[]' === $raw || 'a:0:{}' === $raw || '{}' === $raw) {
                return '[]';
            }

            return cbdc_preview_maybe_unserialize($raw);

        case 'cron':
            $callbacks = cbdc_resolve_cron_callbacks($key);

            if (empty($callbacks)) {
                return __('No callbacks registered for this hook.', 'codingbunny-database-cleaner');
            }

            return implode(
                "\n",
                array_map(static function ($cb) {
                    return $cb['callback'];
                }, $callbacks)
            );

        case 'option':
            $v = get_option($key);
            return false === $v ? false : $v;

        case 'usermeta':
            if ($id < 1) {
                return false;
            }
            $v = get_user_meta($id, $key, true);
            return '' === $v ? false : $v;

        case 'postmeta':
            if ($id < 1) {
                return false;
            }
            $v = get_post_meta($id, $key, true);
            return '' === $v ? false : $v;

        case 'commentmeta':
            if ($id < 1) {
                return false;
            }
            $v = get_comment_meta($id, $key, true);
            return '' === $v ? false : $v;

        case 'termmeta':
            if ($id < 1) {
                return false;
            }
            $v = get_term_meta($id, $key, true);
            return '' === $v ? false : $v;

        case 'sitemeta':
            $v = get_site_option($key);
            return false === $v ? false : $v;

        case 'transient':
            $base = 0 === strpos($key, '_transient_') ? substr($key, strlen('_transient_')) : $key;
            return cbdc_preview_read_transient_row('_transient_' . $base);

        case 'site_transient':
            $base = 0 === strpos($key, '_site_transient_') ? substr($key, strlen('_site_transient_')) : $key;
            return cbdc_preview_read_site_transient_row('_site_transient_' . $base);

        default:
            return apply_filters('cbdc_preview_resolve_value', false, $entity, $key, $id);
    }
}

function cbdc_preview_format_value($value): string
{
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    if (is_string($value)) {
        $unserialized = cbdc_preview_safe_unserialize($value);

        if (is_array($unserialized) || is_object($unserialized)) {
            return (string) wp_json_encode(cbdc_preview_mask_enabled() ? cbdc_preview_mask_value((array) $unserialized) : $unserialized, $flags);
        }

        $decoded = json_decode($value, true);

        if (JSON_ERROR_NONE === json_last_error() && (is_array($decoded) || is_object($decoded))) {
            return (string) wp_json_encode(cbdc_preview_mask_enabled() ? cbdc_preview_mask_value((array) $decoded) : $decoded, $flags);
        }

        return $value;
    }

    if (is_array($value) || is_object($value)) {
        $data = is_object($value) ? (array) $value : $value;

        return (string) wp_json_encode(cbdc_preview_mask_enabled() ? cbdc_preview_mask_value($data) : $data, $flags);
    }

    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }

    if (null === $value) {
        return 'null';
    }

    return (string) $value;
}
