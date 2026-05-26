<?php

namespace Utils;

class Helpers {

    public static function slug(string $text, string $separator = '-'): string {
        // Transliterate accented characters
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\s-]/u', '', $text);
        $text = preg_replace('/[\s-]+/', $separator, trim($text));
        return $text;
    }

    public static function uniqueSlug(string $text, string $table, string $column = 'slug', ?int $excludeId = null): string {
        $db   = \Database::getInstance();
        $base = self::slug($text);
        $slug = $base;
        $i    = 1;

        while (true) {
            $where  = "`$column` = ?";
            $params = [$slug];
            if ($excludeId) {
                $where   .= ' AND id != ?';
                $params[] = $excludeId;
            }
            if ($db->count($table, $where, $params) === 0) {
                break;
            }
            $slug = $base . $separator . $i++;
        }

        return $slug;
    }

    public static function uuid(): string {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function hashPassword(string $plain): string {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
    }

    public static function verifyPassword(string $plain, string $hash): bool {
        return password_verify($plain, $hash);
    }

    public static function formatDuration(int $seconds): string {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        if ($h > 0) {
            return sprintf('%d:%02d:%02d', $h, $m, $s);
        }
        return sprintf('%d:%02d', $m, $s);
    }

    public static function jsonDecode(string $json, mixed $default = []): mixed {
        $result = json_decode($json, true);
        return (json_last_error() === JSON_ERROR_NONE) ? $result : $default;
    }


    public static function e(string $str): string {
        return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function splitRevenue(float $amount): array {
        $feePct          = (float) PLATFORM_FEE_PERCENT;
        $platformFee     = round($amount * $feePct / 100, 2);
        $instructorShare = round($amount - $platformFee, 2);
        return ['platform_fee' => $platformFee, 'instructor_amount' => $instructorShare];
    }

    public static function certificateNumber(int $userId, int $courseId): string {
        return strtoupper(sprintf(
            'CERT-%04d-%04d-%s',
            $courseId,
            $userId,
            strtoupper(bin2hex(random_bytes(4)))
        ));
    }

    public static function sanitizeFilename(string $name): string {
        return preg_replace('/[^a-zA-Z0-9._\- ]/', '', $name);
    }

   
    public static function arrayCsvRow(array $row): string {
        $fp = fopen('php://temp', 'r+');
        fputcsv($fp, $row);
        rewind($fp);
        return rtrim(stream_get_contents($fp));
    }

    public static function maskEmail(string $email): string {
        [$user, $domain] = explode('@', $email, 2);
        $visible = substr($user, 0, min(2, strlen($user)));
        return $visible . str_repeat('*', max(0, strlen($user) - 2)) . '@' . $domain;
    }
}