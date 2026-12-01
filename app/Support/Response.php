<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\JsonResponse;

/** The `{status, message?, ...data}` JSON envelope used by the dashboard endpoints. */
class Response
{
    public static function fail(string $message = '', array $data = [], int $code = 422): JsonResponse
    {
        return self::respond(false, $message, $data, $code);
    }

    public static function success(string $message, array $data = []): JsonResponse
    {
        return self::respond(true, $message, $data, 200);
    }

    public static function done(array $data = []): JsonResponse
    {
        return self::respond(true, '', $data, 200);
    }

    private static function respond(bool $status, string $message, array $data, int $code): JsonResponse
    {
        $response = ['status' => $status];
        if ($message !== '') {
            $response['message'] = $message;
        }

        return new JsonResponse(array_merge($data, $response), $code, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
