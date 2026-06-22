<?php

namespace App\Auth;

class JWT
{
    private const ALGO = 'sha256';
    private const EXPIRY = 86400;

    private static function getSecret(): string
    {
        return getenv('JWT_SECRET') ?: 'piercing-dashboard-secret-2026';
    }

    public static function encode(array $payload): string
    {
        $header = self::base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload['iat'] = time();
        $payload['exp'] = time() + self::EXPIRY;
        $payloadEncoded = self::base64url(json_encode($payload));
        $signature = self::base64url(
            hash_hmac(self::ALGO, "{$header}.{$payloadEncoded}", self::getSecret(), true)
        );
        return "{$header}.{$payloadEncoded}.{$signature}";
    }

    public static function decode(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        [$header, $payload, $signature] = $parts;
        $expected = self::base64url(
            hash_hmac(self::ALGO, "{$header}.{$payload}", self::getSecret(), true)
        );
        if (!hash_equals($expected, $signature)) return null;
        $data = json_decode(self::base64urlDecode($payload), true);
        if (!$data || !isset($data['exp']) || $data['exp'] < time()) return null;
        return $data;
    }

    private static function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $data): string
    {
        return base64_decode(strtr($data, '-_', '+/'));
    }
}