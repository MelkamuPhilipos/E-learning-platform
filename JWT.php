<?php

namespace Utils;

class JWT {

    public static function encode(array $payload, ?string $secret = null, int $ttl = JWT_EXPIRY): string {
        $secret ??= JWT_SECRET;

        $header = self::base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $now    = time();
        $payload = array_merge($payload, [
            'iat' => $now,
            'exp' => $now + $ttl,
        ]);
        $payloadEncoded = self::base64url(json_encode($payload));
        $sig  = self::sign("$header.$payloadEncoded", $secret);
        return "$header.$payloadEncoded.$sig";
    }

    
    public static function decode(string $token, ?string $secret = null): array {
        $secret ??= JWT_SECRET;

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Invalid token format.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;

        $expected = self::sign("$headerB64.$payloadB64", $secret);
        if (!hash_equals($expected, $sigB64)) {
            throw new \RuntimeException('Token signature mismatch.');
        }

        $payload = json_decode(self::base64urlDecode($payloadB64), true);

        if (!is_array($payload)) {
            throw new \RuntimeException('Invalid token payload.');
        }

        if (isset($payload['exp']) && $payload['exp'] < time()) {
            throw new \RuntimeException('Token has expired.');
        }

        return $payload;
    }

    
    public static function randomToken(int $bytes = 32): string {
        return bin2hex(random_bytes($bytes));
    }

    private static function base64url(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $data): string {
        return base64_decode(strtr($data, '-_', '+/'));
    }

    private static function sign(string $data, string $secret): string {
        return self::base64url(hash_hmac('sha256', $data, $secret, true));
    }
}