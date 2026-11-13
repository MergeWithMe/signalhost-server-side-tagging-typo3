<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

/**
 * The two values the loader is built from, validated as SignalHost does.
 *
 * The patterns are the SignalHost app's own (src/lib/signalhost/tenantHost.ts
 * there); its tests/typo3/extension-contract.test.ts compares them with these.
 */
final class Validate
{
    public const DOMAIN_PATTERN = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/';

    public const LOADER_PATH_PATTERN = '/^[abcdefghjkmnpqrstvwxyz0123456789]{12}$/';

    public const GOOGLE_ID_PATTERN = '/^(G|GTM|AW)-[A-Z0-9]{4,12}$/';

    /**
     * A tagging host name, lower-cased, or null.
     */
    public static function host(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $host = strtolower(trim($value));
        return preg_match(self::DOMAIN_PATTERN, $host) === 1 ? $host : null;
    }

    /**
     * A loader path (twelve characters of the tenant alphabet), or null.
     */
    public static function loaderPath(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::LOADER_PATH_PATTERN, $value) === 1 ? $value : null;
    }

    /**
     * A Google tag id (G-, GTM- or AW-), upper-cased, or null.
     */
    public static function googleId(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $id = strtoupper(trim($value));
        return preg_match(self::GOOGLE_ID_PATTERN, $id) === 1 ? $id : null;
    }
}
