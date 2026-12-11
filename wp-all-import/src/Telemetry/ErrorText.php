<?php

namespace Wpai\Telemetry;

defined('ABSPATH') || exit;

final class ErrorText
{
    const MAX_LENGTH = 500;

    const REMOVED = '[removed]';

    public static function scrub($text, $pluginDir)
    {
        $text = (string) $text;
        $text = preg_replace_callback('#\b[a-z][a-z0-9+.-]*://[^\s<>]+#i', [__CLASS__, 'url'], $text);
        $text = preg_replace('#[a-z0-9._%+-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,}#i', '[email]', $text);
        $plugins = rtrim(str_replace('\\', '/', dirname((string) $pluginDir)), '/');
        if ($plugins !== '' && $plugins !== '.') {
            $text = str_ireplace([$plugins . '/', str_replace('/', '\\', $plugins) . '\\'], '', $text);
        }
        $text = preg_replace('#(?<![\w.:/@~-])/(?:[^\s/\'"<>:;,()]+/)+[^\s\'"<>:;,()]*#', '[path]', $text);
        $text = preg_replace('#(?<![\w.-])(?:[\w.-]+[\\\\/])*wp-content[\\\\/](?:uploads|mu-plugins)(?![\w-])(?:[\\\\/](?:[^\s\'"<>:;,()]*[^\s\'"<>:;,().])?)?#i', '[path]', $text);
        $text = preg_replace('#\b[a-z]:[\\\\/](?:[^\s\\\\/\'"<>:;,()]+[\\\\/])*[^\s\'"<>:;,()]*#i', '[path]', $text);
        $text = preg_replace_callback('#\b([a-z_-]*(?:password|passwd|pwd|token|secret|api[_-]?key|apikey|signature|authorization))(\s*[=:]\s*)(?:(?:basic|bearer)\s+)?("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|[^\s&,;]+)#i', function ($m) {
            return $m[1] . $m[2] . self::REMOVED . self::closing($m[3][0] === '"' || $m[3][0] === "'" ? '' : $m[3]);
        }, $text);
        $text = preg_replace('#\b(bearer)\s+[a-z0-9._~+/=-]{8,}#i', '$1 ' . self::REMOVED, $text);

        return self::cap(trim($text));
    }

    private static function url(array $match)
    {
        $close = self::closing($match[0]);
        $url = substr($match[0], 0, strlen($match[0]) - strlen($close));
        $scheme = substr($url, 0, strpos($url, '://') + 3);
        $rest = substr($url, strlen($scheme));
        $authority = substr($rest, 0, strcspn($rest, '/?#'));
        $tail = substr($rest, strlen($authority));
        // An "@" after the first "/" means a password with a "/" in it, or a path we cannot tell from one.
        if (strpos(substr($tail, 0, strcspn($tail, '?#')), '@') !== false) {
            return $scheme . self::REMOVED . $close;
        }
        $at = strrpos($authority, '@');
        $host = self::host($at === false ? $authority : substr($authority, $at + 1));
        if ($host === self::REMOVED) {
            return $scheme . self::REMOVED . $close;
        }

        return $scheme . $host . ($tail === '' || $tail === '/' ? $tail : '/' . self::REMOVED) . $close;
    }

    private static function host($authority)
    {
        if (!preg_match('#^(\[[0-9a-f:.]+\]|\[\[ip\]\]|\[ip\]|[^\[\]:]+)(:\d{1,5})?$#iD', $authority, $m)) {
            return self::REMOVED;
        }
        $port = isset($m[2]) ? $m[2] : '';
        if ($m[1][0] === '[' || preg_match('#^\d{1,3}(?:\.\d{1,3}){3}$#D', $m[1])) {
            return '[ip]' . $port;
        }

        return preg_match('#^[a-z0-9\x80-\xff][a-z0-9\x80-\xff.-]*$#iD', $m[1]) ? $m[1] . $port : self::REMOVED;
    }

    /** A value runs to the next separator; give back only the punctuation that closes the surrounding prose. */
    private static function closing($value)
    {
        if (!preg_match('#[)\]"\'.,;]+$#', $value, $m)) {
            return '';
        }
        // A "]" that closes a placeholder inside the value, such as [redacted], is not prose.
        $unmatched = max(0, substr_count($value, ']') - substr_count($value, '['));
        $close = '';
        for ($i = strlen($m[0]) - 1; $i >= 0; $i--) {
            if ($m[0][$i] === ']' && $unmatched-- <= 0) {
                break;
            }
            $close = $m[0][$i] . $close;
        }

        return $close;
    }

    private static function cap($text)
    {
        $multibyte = function_exists('mb_strlen') && function_exists('mb_substr');
        $body = substr($text, -3) === '...' ? substr($text, 0, -3) : $text;
        if (($multibyte ? mb_strlen($body, 'UTF-8') : strlen($body)) <= self::MAX_LENGTH) {
            return $text;
        }

        return ($multibyte ? mb_substr($body, 0, self::MAX_LENGTH, 'UTF-8') : substr($body, 0, self::MAX_LENGTH)) . '...';
    }
}
