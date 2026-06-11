<?php
if (!defined('ABSPATH')) {
    exit();
}

add_action('wp_ajax_cbdc_preview_value', 'cbdc_ajax_preview_value');

function cbdc_callable_to_string($callable): string
{
    if ($callable instanceof Closure) {
        $ref = new ReflectionFunction($callable);
        $file = $ref->getFileName();
        $line = $ref->getStartLine();
        $short = $file ? basename($file) : 'unknown';
        return 'Closure in ' . $short . ':' . $line;
    }

    if (is_string($callable)) {
        try {
            $ref = new ReflectionFunction($callable);
            $file = $ref->getFileName();
            $line = $ref->getStartLine();
        } catch (ReflectionException $e) {
            $file = null;
            $line = null;
        }
        $label = $callable . '()';
        if ($file) {
            $label .= "\nDefined in: " . $file . ':' . $line;
        }
        return $label;
    }

    if (is_array($callable) && count($callable) === 2) {
        [$class_or_obj, $method] = $callable;

        if (is_object($class_or_obj)) {
            $class = get_class($class_or_obj);
            $label = $class . '->' . $method . '()';
            try {
                $ref = new ReflectionMethod($class, $method);
                $file = $ref->getFileName();
                $line = $ref->getStartLine();
                if ($file) {
                    $label .= "\nDefined in: " . $file . ':' . $line;
                }
            } catch (ReflectionException $e) {
            }
            return $label;
        }

        if (is_string($class_or_obj)) {
            $label = $class_or_obj . '::' . $method . '()';
            try {
                $ref = new ReflectionMethod($class_or_obj, $method);
                $file = $ref->getFileName();
                $line = $ref->getStartLine();
                if ($file) {
                    $label .= "\nDefined in: " . $file . ':' . $line;
                }
            } catch (ReflectionException $e) {
            }
            return $label;
        }
    }

    if (is_object($callable) && method_exists($callable, '__invoke')) {
        $class = get_class($callable);
        $label = $class . '->__invoke()';
        try {
            $ref = new ReflectionMethod($class, '__invoke');
            $file = $ref->getFileName();
            $line = $ref->getStartLine();
            if ($file) {
                $label .= "\nDefined in: " . $file . ':' . $line;
            }
        } catch (ReflectionException $e) {
        }
        return $label;
    }

    return 'unknown';
}

function cbdc_resolve_cron_callbacks(string $hook): array
{
    global $wp_filter;

    if (empty($wp_filter[$hook])) {
        return [];
    }

    $callbacks = [];

    foreach ($wp_filter[$hook]->callbacks as $priority => $handlers) {
        foreach ($handlers as $handler) {
            $callbacks[] = [
                'priority' => (int) $priority,
                'callback' => cbdc_callable_to_string($handler['function']),
                'accepted_args' => (int) $handler['accepted_args'],
            ];
        }
    }

    usort($callbacks, static function ($a, $b) {
        return $a['priority'] <=> $b['priority'];
    });

    return $callbacks;
}

function cbdc_ajax_preview_value(): void
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Access denied'], 403);
    }

    check_ajax_referer('cbdc_preview_value', 'nonce');

    $entity = isset($_POST['entity']) ? sanitize_key(wp_unslash($_POST['entity'])) : '';
    $key = isset($_POST['key']) ? sanitize_text_field(wp_unslash($_POST['key'])) : '';
    $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
    $site_id = isset($_POST['site_id']) ? absint(wp_unslash($_POST['site_id'])) : get_current_blog_id();

    if ('' === $entity || '' === $key) {
        wp_send_json_error(['message' => 'Missing parameters'], 400);
    }

    if (is_multisite()) {
        switch_to_blog($site_id);
    }

    $value = cbdc_preview_resolve_value($entity, $key, $id);

    if (is_multisite()) {
        restore_current_blog();
    }

    if (false === $value) {
        wp_send_json_error(['message' => 'Value not found'], 404);
    }

    wp_send_json_success([
        'entity' => $entity,
        'key' => $key,
        'id' => $id,
        'type' => gettype($value),
        'value' => cbdc_preview_format_value($value),
        'raw' => is_scalar($value) ? (string) $value : null,
    ]);
}

function cbdc_preview_resolve_value(string $entity, string $key, int $id)
{
    global $wpdb;

    switch ($entity) {
        case 'as_args':
            if ($id < 1) {
                return false;
            }
            if (function_exists('cbdc_as_get_table')) {
                $table = cbdc_as_get_table();
                $raw = $wpdb->get_var($wpdb->prepare("SELECT args FROM {$table} WHERE action_id = %d", $id));
                if (null === $raw) {
                    return false;
                }
                if ('' === $raw || '[]' === $raw || 'a:0:{}' === $raw || '{}' === $raw) {
                    return '[]';
                }
                $unserialized = maybe_unserialize($raw);
                return false !== $unserialized ? $unserialized : $raw;
            }
            return false;

        case 'cron':
            if ('' === $key) {
                return false;
            }
            $callbacks = cbdc_resolve_cron_callbacks($key);
            if (empty($callbacks)) {
                return 'No callbacks registered for this hook.';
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
            $v = get_transient($base);
            return false === $v ? false : $v;

        case 'site_transient':
            $base = str_starts_with($key, '_site_transient_') ? substr($key, 16) : $key;
            $v = get_site_transient($base);
            if (false !== $v) {
                return $v;
            }
            $meta_key = '_site_transient_' . $base;
            if (is_multisite()) {
                $raw = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", $meta_key, get_current_network_id()));
            } else {
                $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $meta_key));
            }
            return null === $raw ? false : maybe_unserialize($raw);

        default:
            return apply_filters('cbdc_preview_resolve_value', false, $entity, $key, $id);
    }
}

function cbdc_preview_format_value($value): string
{
    if (is_string($value)) {
        $unserialized = @unserialize($value);
        if (false !== $unserialized && (is_array($unserialized) || is_object($unserialized))) {
            return wp_json_encode($unserialized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return $value;
    }
    if (is_array($value) || is_object($value)) {
        return wp_json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    return (string) $value;
}