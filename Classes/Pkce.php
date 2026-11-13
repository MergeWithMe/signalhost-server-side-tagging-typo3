<?php

declare(strict_types=1);

namespace Signalhost\ServerSideTagging;

/**
 * PKCE (S256) for "Connect with SignalHost".
 *
 * The verifier never leaves this server.
 */
final class Pkce
{
    public static function verifier(): string
    {
        return self::b64(random_bytes(32));
    }

    public static function state(): string
    {
        return self::b64(random_bytes(24));
    }

    /**
     * The S256 challenge of a verifier.
     */
    public static function challenge(string $verifier): string
    {
        return self::b64(hash('sha256', $verifier, true));
    }

    /**
     * Base64url without padding, as PKCE (RFC 7636) spells it.
     */
    private static function b64(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }
}
