<?php

declare(strict_types=1);

namespace App\Core;

/**
 * JSON response envelope used by every endpoint:
 *   success: { "success": true,  "data": ..., "meta": {...}? }
 *   failure: { "success": false, "message": "...", "errors": {...}? }
 */
final class Response
{
    /** @param array<string, mixed> $meta */
    public static function json(mixed $data, int $status = 200, array $meta = []): never
    {
        $payload = ['success' => true, 'data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        self::send($payload, $status);
    }

    /** @param array<string, string[]> $errors */
    public static function error(string $message, int $status, array $errors = []): never
    {
        $payload = ['success' => false, 'message' => $message];
        if ($errors !== []) {
            $payload['errors'] = $errors;
        }
        self::send($payload, $status);
    }

    /** @param array<string, mixed> $payload */
    private static function send(array $payload, int $status): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        exit;
    }
}
