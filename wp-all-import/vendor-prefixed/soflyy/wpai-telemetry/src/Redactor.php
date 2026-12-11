<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

/** Client-side scrubbing of free-text error messages before they are queued. */
final class Redactor
{
    const MAX_LENGTH = 500;

    private const SECRET_NAME = '[\w-]*(?:api[_-]?key|access[_-]?key|private[_-]?key|license[_-]?key|secret|token|passw(?:or)?d|pwd|credentials?|signature|authorization|auth|bearer|cookie|session[_-]?id|key)(?![a-z])';

    public static function scrub($text, $maxLength = self::MAX_LENGTH)
    {
        $text = (string) $text;
        $text = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/', ' ', $text);
        $text = (string) preg_replace_callback('~\b[a-z][a-z0-9+.-]*://[^\s"\'<>)\]]+~i', [self::class, 'url'], $text);
        $text = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{6,}/i', '$1 [redacted]', $text);
        $text = preg_replace('/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', '[redacted]', $text);
        $text = preg_replace('/(' . self::SECRET_NAME . ')(\s*[=:]\s*)(?!\[redacted\])("[^"]*"|\'[^\']*\'|[^\s,;&"\'\])]+)/i', '$1$2[redacted]', $text);
        $text = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+/', '[email]', $text);
        $text = preg_replace('~\b(?:[A-Za-z]:[\\\\/]|\\\\\\\\)[^\s"\'<>:*?|]+~', '[path]', $text);
        $text = (string) preg_replace_callback('~(?<![\w.:/\\\\-])(?:/[\w.@+\~-]+){2,}/?~', [self::class, 'path'], $text);
        $text = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', $text);
        $text = preg_replace('/(?<![\w:])(?=[0-9a-f:]*(?:::|[a-f]))(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}(?![\w:])/i', '[ip]', $text);
        $text = preg_replace('/\b[A-Fa-f0-9]{32,}\b/', '[redacted]', $text);
        $text = preg_replace('~(?<![\w/+=-])(?=[A-Za-z0-9+/_-]*\d)(?=[A-Za-z0-9+/_-]*[A-Z])(?=[A-Za-z0-9+/_-]*[a-z])[A-Za-z0-9+/_-]{32,}={0,2}(?![\w/+=-])~', '[redacted]', $text);
        $text = preg_replace('/(?<!\w)\'(?:[^\'\\\\]|\\\\.)*\'(?!\w)/s', "'?'", $text);
        $text = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $text);
        $text = trim(preg_replace('/\s+/', ' ', $text));

        return self::cap($text, $maxLength);
    }

    private static function url(array $match)
    {
        $url = rtrim($match[0], '.,:;!?');
        $trailing = substr($match[0], strlen($url));
        $fragment = strpos($url, '#');
        if ($fragment !== false) {
            $url = substr($url, 0, $fragment);
        }
        $url = preg_replace('~^([a-z][a-z0-9+.-]*://)[^/?@]*@~i', '$1', $url);
        $query = strpos($url, '?');
        if ($query === false) {
            return $url . $trailing;
        }
        $pairs = preg_replace('/([^&=;]+)=[^&;]*/', '$1=[redacted]', substr($url, $query + 1));

        return substr($url, 0, $query + 1) . $pairs . $trailing;
    }

    private static function path(array $match)
    {
        $path = rtrim($match[0], '/');
        if (preg_match('~/(wp-content|wp-includes|wp-admin)/.*$~', $path, $tail)) {
            return ltrim($tail[0], '/');
        }
        $base = basename($path);

        return $base !== '' ? $base : '[path]';
    }

    private static function cap($text, $maxLength)
    {
        if ($maxLength < 1) {
            return '';
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length <= $maxLength) {
            return $text;
        }

        return function_exists('mb_substr') ? mb_substr($text, 0, $maxLength, 'UTF-8') . '...' : substr($text, 0, $maxLength) . '...';
    }
}
