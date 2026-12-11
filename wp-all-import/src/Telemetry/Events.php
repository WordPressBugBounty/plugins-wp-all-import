<?php

namespace Wpai\Telemetry;

final class Events
{
    public static function woocommerce(array $run)
    {
        $counts = [];
        foreach (($run['products_by_type'] ?? []) as $type => $count) {
            $type = sanitize_key($type);
            if ($type !== '' && (int) $count > 0) {
                $counts[$type] = ($counts[$type] ?? 0) + (int) $count;
            }
        }
        ksort($counts, SORT_STRING);
        return [
            'product_types_seen' => array_keys($counts),
            'products_by_type' => (object) $counts,
            'variations_created' => max(0, (int) ($run['variations_created'] ?? 0)),
        ];
    }

    public static function feedSource($type, $path, array $options)
    {
        if ($type === 'ftp') {
            $host = $options['ftp_host'] ?? '';
            if (!is_string($host) || $host === '') return null;
            $path = (strpos($host, '://') === false ? 'ftp://' : '') . rtrim($host, '/')
                . '/' . trim($options['ftp_root'] ?? '', '/') . '/' . ltrim($options['ftp_path'] ?? '', '/');
        } elseif ($type !== 'url') {
            return null;
        }
        if (!is_string($path) || $path === '') return null;
        $url = wp_parse_url(strpos($path, '://') === false ? 'https://' . ltrim($path, '/') : $path);
        if (empty($url['host'])) return null;
        $port = $url['port'] ?? null;
        if ($type === 'ftp' && !empty($options['ftp_port'])) $port = (int) $options['ftp_port'];
        $source = strtolower(preg_replace('/^www\./i', '', $url['host']));
        if ($port !== null) $source .= ':' . $port;
        $feedPath = $url['path'] ?? '';
        if ($type === 'ftp') $feedPath = '/' . ltrim($feedPath, '/');
        $source .= rtrim($feedPath, '/');
        if (isset($url['query']) && $url['query'] !== '') {
            $parameters = [];
            foreach (explode('&', $url['query']) as $pair) {
                $parts = explode('=', $pair, 2);
                $key = strtolower(urldecode($parts[0]));
                $name = str_replace(['-', '_'], '', $key);
                if (preg_match('/^(?:token|key|apikey|accesstoken|auth|authorization|signature|sig|secret|password|pass|pwd|nonce|expires|expiry|timestamp|ts|hash|session|sessionid|sid)$/D', $name)
                    || preg_match('/(?:token|apikey|secret|password|signature)$/D', $name)) {
                    continue;
                }
                $parameters[$key][] = rawurlencode($key) . (isset($parts[1]) ? '=' . $parts[1] : '');
            }
            ksort($parameters, SORT_STRING);
            if ($parameters) $source .= '?' . implode('&', array_merge(...array_values($parameters)));
        }
        return $source;
    }

    public static function metadata(array $import)
    {
        $options = isset($import['options']) && is_array($import['options']) ? $import['options'] : [];
        $type = isset($import['type']) ? $import['type'] : '';
        $source = ['upload' => 'upload', 'url' => 'url', 'ftp' => 'ftp', 'file' => 'file'];

        return [
            'import_id' => isset($import['id']) ? (int) $import['id'] : 0,
            'post_type' => self::slug(isset($options['custom_type']) ? $options['custom_type'] : ''),
            'source_type' => isset($source[$type]) ? $source[$type] : null,
            'file_format' => self::fileFormat($import),
        ] + self::features($import, $options);
    }

    private static function fileFormat(array $import)
    {
        $formats = ['csv', 'xml', 'json', 'xlsx', 'xls', 'ods', 'txt', 'tsv', 'psv', 'dat', 'zip', 'gz'];
        $feed = $import['feed_type'] ?? '';
        if ($feed !== '') {
            $feed = is_string($feed) ? strtolower($feed) : null;
            return in_array($feed, $formats, true) ? $feed : null;
        }

        $archive = null;
        // The stored source name survives conversion to XML. For an archive,
        // prefer an extracted file's stored path when its type is known.
        // Inspect extensions only: never read a file, fetch a URL or emit a path.
        foreach (['name', 'path'] as $field) {
            $file = $import[$field] ?? null;
            if (!is_string($file) || strpos($file, "\0") !== false) {
                continue;
            }
            $path = wp_parse_url($file, PHP_URL_PATH);
            $extension = is_string($path) ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
            if (!in_array($extension, $formats, true)) {
                continue;
            }
            if (in_array($extension, ['zip', 'gz'], true)) {
                $archive = $extension;
                continue;
            }
            return $extension;
        }
        return $archive;
    }

    private static function features(array $import, array $options)
    {
        $props = ['file_size_bucket' => self::fileSizeBucket($import['path'] ?? null)];
        // These are the process() insert/skip gates. Wizard origin, selective field
        // updates and missing-record handling do not change the create/update mode.
        if (isset($options['create_new_records'], $options['is_keep_former_posts'])
            && in_array($options['is_keep_former_posts'], ['yes', 'no'], true)) {
            $creates = !empty($options['create_new_records']);
            $updates = $options['is_keep_former_posts'] === 'no';
            if ($creates || $updates) {
                $props['update_mode'] = $creates ? ($updates ? 'create_and_update' : 'create_only') : 'update_existing';
            }
        }
        if (isset($options['is_delete_missing'])) {
            // The checkbox also enables status/custom-field changes instead of deletion.
            $props['deletes_missing'] = !empty($options['is_delete_missing']) && ($options['delete_missing_action'] ?? '') === 'remove';
        }
        if (($options['duplicate_matching'] ?? '') === 'manual') {
            $props['unique_key_kind'] = 'custom';
        } elseif (($options['duplicate_matching'] ?? '') === 'auto' && isset($options['unique_key']) && is_string($options['unique_key'])) {
            // Auto/manual are the matching engines, not provenance of an edited key.
            $props['unique_key_kind'] = trim($options['unique_key']) === '' ? 'none' : 'auto';
        }

        $images = [
            'yes' => ['url', 'download_featured_image', 'download_featured_delim'],
            'gallery' => ['media_library', 'gallery_featured_image', 'gallery_featured_delim'],
            'no' => ['local', 'featured_image', 'featured_delim'],
        ];
        $mode = $options['download_images'] ?? null;
        if (is_string($mode) && isset($images[$mode])) {
            list($source, $field, $delimiter) = $images[$mode];
            if (isset($options[$field]) && is_string($options[$field])) {
                $count = self::imageSlots($options[$field], $options[$delimiter] ?? ',');
                $props['images_enabled'] = $count > 0;
                $props['image_source'] = $count > 0 ? $source : 'none';
                $props['images_count_per_record'] = $count;
            }
        }
        if (isset($options['custom_name'], $options['custom_value']) && is_array($options['custom_name']) && is_array($options['custom_value'])) {
            $props['custom_fields_count'] = 0;
            foreach ($options['custom_name'] as $index => $name) {
                if (self::filled($name) && array_key_exists($index, $options['custom_value'])) {
                    ++$props['custom_fields_count'];
                }
            }
        }
        if (isset($options['tax_assing']) && is_array($options['tax_assing'])) {
            $props['taxonomies_count'] = 0;
            foreach ($options['tax_assing'] as $taxonomy => $assigned) {
                if ($assigned && self::taxonomyMapped($options, $taxonomy)) {
                    ++$props['taxonomies_count'];
                }
            }
        }
        if ($options) {
            // Function Editor is shared across imports, so its existence is not
            // evidence of usage by this import. Inspect mappings, never that file.
            $props['uses_custom_php'] = self::hasPhp($options);
        }
        if (isset($import['xpath']) && is_string($import['xpath']) && trim($import['xpath']) !== '') {
            // xml_find_repeating() adds [1] on ancestor nodes automatically.
            $xpath = preg_replace('/\[\s*1\s*\](?=\/)/', '', trim($import['xpath']));
            $props['uses_xpath_filter'] = (bool) preg_match('/[\[|()]|::/', $xpath);
        }
        return $props;
    }

    private static function filled($value)
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    private static function taxonomyMapped(array $options, $taxonomy)
    {
        $logic = $options['tax_logic'][$taxonomy] ?? '';
        if (in_array($logic, ['single', 'multiple'], true)) {
            return self::filled($options['tax_' . $logic . '_xpath'][$taxonomy] ?? '');
        }
        if ($logic === 'hierarchical') {
            if (!empty($options['tax_hierarchical_logic_entire'][$taxonomy])) {
                foreach ((array) ($options['tax_hierarchical_xpath'][$taxonomy] ?? []) as $path) {
                    if (self::filled($path)) {
                        return true;
                    }
                }
            }
            if (!empty($options['tax_hierarchical_logic_manual'][$taxonomy])) {
                $tree = $options['post_taxonomies'][$taxonomy] ?? '';
                $tree = is_string($tree) ? json_decode($tree, true) : null;
                foreach (is_array($tree) ? $tree : [] as $node) {
                    if (is_array($node) && (!empty($node['assign']) || self::filled($node['xpath'] ?? ''))) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function hasPhp($values)
    {
        if (is_array($values)) {
            foreach ($values as $value) {
                if (self::hasPhp($value)) {
                    return true;
                }
            }
            return false;
        }
        if (!is_string($values)) {
            return false;
        }
        if (stripos($values, '<?php') !== false || strpos($values, '<?=') !== false) {
            return true;
        }
        // XPath functions inside {...} are not PHP. Bracketed PHP calls can
        // themselves contain XPath predicates, nested calls and quoted arguments.
        $template = preg_replace('/\{[^{}]*\}/s', '', $values);
        return (bool) preg_match('/\[\s*[a-z_\\\\][a-z0-9_\\\\:]*\s*\([\s\S]*\]/i', $template);
    }

    private static function imageSlots($template, $delimiter)
    {
        $delimiter = is_string($delimiter) && $delimiter !== '' ? $delimiter[0] : null;
        $depth = 0;
        $quoted = false;
        $slot = '';
        $count = 0;
        for ($i = 0, $length = strlen($template); $i < $length; ++$i) {
            $char = $template[$i];
            if ($char === '"' && $depth === 0) {
                $quoted = !$quoted;
            }
            if (!$quoted) {
                if ($char === '{' || $char === '[') {
                    ++$depth;
                } elseif ($char === '}' || $char === ']') {
                    $depth = max(0, $depth - 1);
                }
                if ($depth === 0 && ($char === $delimiter || $char === "\n" || $char === "\r")) {
                    $count += self::filled(trim($slot, " \t\"")) ? 1 : 0;
                    $slot = '';
                    continue;
                }
            }
            $slot .= $char;
        }
        return $count + (self::filled(trim($slot, " \t\"")) ? 1 : 0);
    }

    private static function fileSizeBucket($path)
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false
            || preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $path)) {
            return 'unknown';
        }
        if (!is_file($path) && function_exists('wp_all_import_get_absolute_path')) {
            $path = wp_all_import_get_absolute_path($path);
        }
        if (!is_string($path) || !is_file($path)) {
            return 'unknown';
        }
        $size = @filesize($path);
        if ($size === false) {
            return 'unknown';
        }
        if ($size < 102400) return '<100KB';
        if ($size < 1048576) return '100KB-1MB';
        if ($size < 10485760) return '1-10MB';
        return $size <= 104857600 ? '10-100MB' : '>100MB';
    }

    public static function created(array $import, $via = 'wizard')
    {
        $props = self::metadata($import);
        if (isset($import['count']) && (int) $import['count'] > 0) {
            $props['records_total'] = (int) $import['count'];
        }
        $props['created_via'] = in_array($via, ['wizard', 'automatic_setup', 'duplicate'], true) ? $via : 'wizard';
        if ($via === 'automatic_setup') {
            $props['source_type'] = 'automatic_setup';
        }
        return $props;
    }

    public static function wizardStep($action, $wizardId, $wizard, array $import = [])
    {
        $steps = ['index' => 'upload', 'element' => 'element', 'template' => 'template', 'options' => 'options', 'confirm' => 'confirm', 'process' => 'process'];
        if (!isset($steps[$action]) || !is_string($wizardId) || !preg_match('/^[a-f0-9]{32}$/D', $wizardId)) {
            return [];
        }
        $props = [
            'step' => $steps[$action],
            'step_number' => array_search($action, array_keys($steps), true) + 1,
            'wizard' => $wizard === 'edit' ? 'edit' : 'new',
            'wizard_id' => $wizardId,
        ];
        $meta = self::metadata($import);
        if ($meta['import_id'] > 0) {
            $props['import_id'] = $meta['import_id'];
        }
        if (in_array($meta['source_type'], ['upload', 'url', 'ftp', 'file'], true)) {
            $props['source_type'] = $meta['source_type'];
        }
        if ($meta['post_type'] !== null) {
            $props['post_type'] = $meta['post_type'];
        }
        return $props;
    }

    public static function trigger($cli = false, $scheduling = false, $historyType = '')
    {
        if ($cli || $historyType === 'cli') {
            return 'cli';
        }
        if ($scheduling) {
            return 'scheduling';
        }
        return in_array($historyType, ['processing', 'trigger'], true) ? 'cron' : 'manual';
    }

    public static function completed(array $import, $trigger, $duration, $runNumber, array $addons = [])
    {
        $props = self::metadata($import);
        $props['trigger'] = $trigger;
        foreach (['total' => 'count', 'created' => 'created', 'updated' => 'updated', 'skipped' => 'skipped', 'deleted' => 'deleted'] as $property => $field) {
            $props['records_' . $property] = isset($import[$field]) ? max(0, (int) $import[$field]) : null;
        }
        $props['duration_s'] = $duration === null ? null : max(0, (int) $duration);
        $props['addons_used'] = array_values(array_filter(array_map([__CLASS__, 'slug'], $addons)));
        $props['run_number'] = $runNumber === null ? null : max(1, (int) $runNumber);
        return $props;
    }

    public static function historyCounters($summary, array $templates)
    {
        foreach ($templates as $template => $fields) {
            $pattern = preg_quote($template, '~');
            $placeholder = 0;
            $pattern = preg_replace_callback('/%[ds]/', function () use (&$placeholder) {
                // The second placeholder is the post-type label; all others are counters,
                // including the %s counters used by the cron completion templates.
                return ++$placeholder === 2 ? '.+?' : '([0-9]+)';
            }, $pattern);
            if (preg_match('~^' . $pattern . '$~u', $summary, $matches)) {
                array_shift($matches);
                return array_combine($fields, array_map('intval', $matches));
            }
        }
        return [];
    }

    public static function failed(array $import, $trigger)
    {
        $meta = self::metadata($import);
        return [
            'import_id' => $meta['import_id'],
            'post_type' => $meta['post_type'],
            'file_format' => $meta['file_format'],
            'trigger' => $trigger,
        ];
    }

    private static function slug($value)
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_\-]{1,100}$/D', $value) ? $value : null;
    }
}
