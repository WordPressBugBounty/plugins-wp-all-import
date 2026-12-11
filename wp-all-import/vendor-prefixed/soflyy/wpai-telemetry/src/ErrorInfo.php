<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

/** Failure metadata for public analytics; messages stay private on licensing. */
final class ErrorInfo
{
    const CATEGORIES = ['exception', 'php_fatal', 'import_error', 'export_error', 'license_required', 'source_error', 'addon_required', 'php_blocked'];

    public static function from($error, $pluginDir, $category = 'exception', $code = null)
    {
        $exception = $error instanceof \Throwable;
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
        $file = str_replace('\\', '/', $exception ? $error->getFile() : $caller['file']);
        $line = $exception ? $error->getLine() : $caller['line'];
        $prefix = rtrim(str_replace('\\', '/', $pluginDir), '/') . '/';
        $class = $exception ? get_class($error) : '';
        $class = strpos($class, '@anonymous') !== false ? 'anonymous' : substr($class, strrpos('\\' . $class, '\\'));
        $properties = [
            'error_category' => in_array($category, self::CATEGORIES, true) ? $category : 'exception',
            'error_class' => $class,
            'error_location' => strpos($file, $prefix) === 0 ? substr($file, strlen($prefix)) . ':' . $line : '',
        ];
        if (is_string($code) && preg_match('/^[a-z][a-z0-9_]{0,79}$/D', $code)) {
            $properties['error_code'] = $code;
        }

        return ['properties' => $properties, 'private' => ['error_raw' => Redactor::scrub($exception ? $error->getMessage() : (string) $error)]];
    }
}
