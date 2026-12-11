<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Uuid
{
    /** Namespace for every v5 id the package makes. Changing it re-sends every backfill. */
    const NAMESPACE_ID = '7d0a6d39-5a51-4b8a-9f61-3c0f6c2f9a11';

    public static function v4()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return self::format($bytes);
    }

    public static function v5($name)
    {
        $ns = hex2bin(str_replace('-', '', self::NAMESPACE_ID));
        $hash = sha1($ns . $name, true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return self::format($bytes);
    }

    private static function format($bytes)
    {
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
