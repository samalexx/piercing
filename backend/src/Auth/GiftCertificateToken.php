<?php

namespace App\Auth;

/**
 * Durable certificate proof independent of the login JWT and its expiry.
 * The manual code is a secret 128-bit bearer identifier. The QR additionally
 * carries a server-authenticated tag; it contains no amount or client data.
 */
final class GiftCertificateToken
{
    private const PREFIX = 'SOROUSH-GC1:';
    private const DOMAIN = 'soroush:gift-certificate:v1:';

    public static function newCode(): string
    {
        return strtoupper(bin2hex(random_bytes(16)));
    }

    public static function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function tag(string $code, string $key): string
    {
        return strtoupper(substr(hash_hmac('sha256', self::DOMAIN . $code, hex2bin($key)), 0, 32));
    }

    public static function make(string $code, string $key): string
    {
        return self::PREFIX . $code . '.' . self::tag($code, $key);
    }

    /** @return ?array{code:string,tag:?string} */
    public static function parse(string $value): ?array
    {
        if (strlen($value) > 320) return null;
        $signed = trim($value, " \t\r\n");
        if (preg_match('/\ASOROUSH-GC1:([A-F0-9]{32})\.([A-F0-9]{32})\z/', $signed, $matches)) {
            return ['code' => $matches[1], 'tag' => $matches[2]];
        }

        // Accept copy/paste from the two-line certificate and ordinary/formatted manual codes.
        // Separators are optional ONLY at the 8-hex boundaries: a browser may strip a newline.
        // A malformed signed QR or URL can never pass the strictly anchored manual pattern.
        if (!preg_match('/\A.{0,80}\z/us', $value)) return null;
        $space = '[ \t\r\n\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';
        $separator = '(?:' . $space . '+|' . $space . '*[-\x{2010}-\x{2014}\x{2212}]' . $space . '*)?';
        $block = '([0-9A-Fa-f]{8})';
        $pattern = '/\A' . $space . '*' . implode($separator, array_fill(0, 4, $block)) . $space . '*\z/u';
        if (!preg_match($pattern, $value, $matches)) return null;
        return ['code' => strtoupper($matches[1] . $matches[2] . $matches[3] . $matches[4]), 'tag' => null];
    }

    /** Verify against the canonical DB row; a raw manual code is itself high-entropy proof. */
    public static function verify(array $proof, string $code, string $key): bool
    {
        if (!hash_equals($code, $proof['code'])) return false;
        return $proof['tag'] === null || hash_equals(self::tag($code, $key), $proof['tag']);
    }
}
