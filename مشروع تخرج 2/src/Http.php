<?php
declare(strict_types=1);

namespace Dawri;

final class Http
{
    public static function method(string $expected): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== strtoupper($expected)) {
            header('Allow: ' . strtoupper($expected));
            throw new HttpException(405, 'طريقة الطلب غير مسموحة.');
        }
    }

    /** @return array<string, mixed> */
    public static function input(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new HttpException(400, 'صيغة الطلب غير صالحة.');
        }
        return $decoded;
    }

    public static function respond(array $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }

    public static function ok(mixed $data = null, int $status = 200): never
    {
        self::respond(['ok' => true, 'data' => $data], $status);
    }

    public static function fail(string $message, int $status, array $extra = []): never
    {
        self::respond(['ok' => false, 'error' => $message] + $extra, $status);
    }

    public static function requireText(array $input, string $key, int $max, int $min = 1): string
    {
        $value = trim((string)($input[$key] ?? ''));
        if (mb_strlen($value) < $min || mb_strlen($value) > $max) {
            throw new HttpException(422, 'تحقق من الحقول المطلوبة.');
        }
        return $value;
    }

    public static function requireInt(array $input, string $key, int $min = 1): int
    {
        $value = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT);
        if ($value === false || $value < $min) {
            throw new HttpException(422, 'قيمة رقمية غير صالحة.');
        }
        return $value;
    }
}
